<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Enums\AnswerStatus;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\NumericProvenanceChecker;
use Generator;
use Illuminate\Support\Facades\Log;

/**
 * Движок ответов по SQL: вопрос → подсказки → запрос модели → проверка и исполнение → текст и виджеты.
 *
 * Возвращает `SqlOutcome`; события этапов (для потока) отдаёт по ходу работы. Всё, что человек увидит как факт
 * (период, оговорки, числа, «Как получено»), собирает код; модель только пишет запрос и связный текст по таблице.
 */
final class SqlChatEngine
{
    public function __construct(
        private readonly SemanticCatalog $catalog,
        private readonly SqlRunLoop $loop,
        private readonly SqlAnswerComposer $composer,
        private readonly SqlWidgetBuilder $widgets,
        private readonly ColumnMeanings $columns,
        private readonly EntityHints $hints,
    ) {}

    /**
     * @return Generator<int, array{id: string, title: string, status: string}, mixed, SqlOutcome>
     */
    public function answer(SqlQuestion $question): Generator
    {
        try {
            return yield from $this->answerWithin($question);
        } catch (SqlAccessDeniedException $e) {
            // Роли закрыт доступ к этим данным: текст исключения написан для человека.
            return new SqlOutcome(SqlOutcome::DIALOGUE, $e->getMessage(), AnswerStatus::Forbidden, extra: ['engine' => 'sql']);
        }
    }

    /**
     * @return Generator<int, array{id: string, title: string, status: string}, mixed, SqlOutcome>
     */
    private function answerWithin(SqlQuestion $question): Generator
    {
        if ($question->user !== null && ! $question->user->can('module.analytics')) {
            throw SqlAccessDeniedException::noAnalytics();
        }
        $scope = AccessScope::forUser($question->user);
        $request = new SqlPlanRequest(
            question: $question->text,
            today: now()->format('Y-m-d'),
            catalogText: $this->catalog->promptText(),
            windows: $this->windows(),
            history: $question->history,
            turns: $question->turns,
            hints: $this->hints->for($question->text, $question->user),
            roleNote: $this->roleNote($scope),
            periodOverride: $question->periodOverride,
            language: $question->language,
        );

        $run = yield from $this->loop->run($request, $scope);

        if ($run->failure !== null) {
            Log::warning('SQL-чат: запрос не удалось построить', ['problems' => $run->problems, 'question' => mb_substr($question->text, 0, 200)]);

            return new SqlOutcome(
                SqlOutcome::DIALOGUE,
                __('Не получилось надёжно построить запрос к данным по этому вопросу, поэтому числа я не называю. Уточните, что именно посчитать: показатель, период и магазины или товары.', [], $question->language),
                AnswerStatus::NeedsClarification,
                extra: ['engine' => 'sql', 'sql_failed' => true],
            );
        }

        $plan = $run->plan;

        if ($plan->refusal !== null) {
            return $this->refusal($plan, $question);
        }

        if ($plan->clarification !== null) {
            return new SqlOutcome(
                SqlOutcome::DIALOGUE,
                $plan->clarification['question'],
                AnswerStatus::NeedsClarification,
                clarification: $plan->clarification,
                extra: ['engine' => 'sql', 'interpretation' => $plan->interpretation],
            );
        }

        if ($run->absent !== null) {
            return $this->absent($run, $question);
        }

        yield ['id' => 'answer', 'title' => 'Формулирую ответ', 'status' => 'running'];

        $meanings = $this->columns->resolve($plan, $run->result, $run->validated);
        $composed = $this->composer->compose($question->text, $run, $meanings, $question->language);
        $data = $composed->toolCall->result['data'] ?? [];

        $widgets = $this->widgets->build($run->result, $meanings, $plan->period, $data['data_last_available_date'] ?? null, (string) ($data['currency'] ?? ''));

        return new SqlOutcome(
            SqlOutcome::ANSWER,
            $composed->content,
            $composed->status,
            toolCalls: [$composed->toolCall],
            widgets: $widgets,
            suggestions: $this->suggestions($plan, $question),
            extra: ['engine' => 'sql', 'interpretation' => $plan->interpretation, 'sql_turn' => $this->turn($question, $plan), 'sql_fixes' => count($run->problems)],
        );
    }

    /**
     * @return array<string, array{last_date: string|null, last_day_complete: bool}>
     */
    private function windows(): array
    {
        $windows = [];

        foreach ($this->catalog->viewNames() as $view) {
            $windows[$view] = $this->catalog->dataWindow($view);
        }

        return $windows;
    }

    private function roleNote(AccessScope $scope): string
    {
        $notes = [];

        if ($scope->categories !== null) {
            $notes[] = 'видны только категории: '.$this->listed($scope->categories);
        }

        if ($scope->stores !== null) {
            $notes[] = 'видны только магазины: '.$this->listed($scope->stores);
        }

        return implode('; ', $notes);
    }

    /**
     * @param  list<string>  $names
     */
    private function listed(array $names): string
    {
        $shown = array_slice($names, 0, 15);

        return implode(', ', array_map(static fn (string $name): string => '«'.$name.'»', $shown)).(count($names) > 15 ? ' и ещё '.(count($names) - 15) : '');
    }

    private function refusal(SqlPlan $plan, SqlQuestion $question): SqlOutcome
    {
        $refusal = $plan->refusal ?? ['kind' => SqlPlan::REFUSAL_OUT_OF_SCOPE, 'reason' => ''];
        $reason = $refusal['reason'];

        // Отказ не должен нести чисел: у него нет вызова с данными, и проверять их нечем.
        if ((new NumericProvenanceChecker(new AnswerExtractor))->statesMaterialNumbers($reason, $question->text) !== []) {
            $reason = '';
        }

        $text = match ($refusal['kind']) {
            SqlPlan::REFUSAL_FORECAST => __('Могу оценить будущую выручку, количество проданного товара или число чеков. Укажите показатель и будущий период.', [], $question->language),
            SqlPlan::REFUSAL_NO_DATA => $reason === '' ? __('Таких данных в витрине нет, поэтому ответить на этот вопрос не могу.', [], $question->language) : $reason,
            default => $reason === '' ? __('Этот вопрос не про данные сети, поэтому ответить на него я не могу. Спросите про продажи, остатки, закупки или поставщиков.', [], $question->language) : $reason,
        };

        return new SqlOutcome(
            SqlOutcome::DIALOGUE,
            $text,
            $refusal['kind'] === SqlPlan::REFUSAL_NO_DATA ? AnswerStatus::DataGap : AnswerStatus::OutOfScope,
            extra: ['engine' => 'sql', 'interpretation' => $plan->interpretation],
        );
    }

    /**
     * Запрошенное окно целиком позже последнего загруженного дня: числа нет, называется, что есть, и предлагается показать.
     */
    private function absent(SqlRun $run, SqlQuestion $question): SqlOutcome
    {
        $absent = $run->absent ?? ['start' => '', 'end' => '', 'last' => ''];
        $language = $question->language;
        $period = $run->plan->period;
        $named = $period['named'] ?? null;
        $dates = SqlValueFormat::rangeText($absent['start'], $absent['end'], $language);
        $label = $named === null ? $dates : '«'.$named.'» ('.$dates.')';
        $today = now()->format('Y-m-d');

        if ($absent['start'] > $today) {
            $text = __('За :label фактических данных ещё нет. Данные загружены по :last. Для оценки будущих продаж попросите прогноз.', ['label' => $label, 'last' => SqlValueFormat::humanDate($absent['last'], $language)], $language);
            $options = [];
        } else {
            $days = max(1, (int) (new \DateTimeImmutable($absent['start']))->diff(new \DateTimeImmutable($absent['end']))->days + 1);
            $offerStart = SqlPeriod::shift($absent['last'], -($days - 1));
            $offer = SqlValueFormat::rangeText($offerStart, $absent['last'], $language);
            $text = __('За :label данных нет: последние данные — за :last. Показать :offer?', ['label' => $label, 'last' => SqlValueFormat::humanDate($absent['last'], $language), 'offer' => $offer], $language);
            $options = [__('Покажи то же самое за :offer', ['offer' => $offer], $language)];
        }

        return new SqlOutcome(
            SqlOutcome::DIALOGUE,
            $text,
            AnswerStatus::NoData,
            clarification: $options === [] ? null : ['question' => $text, 'options' => $options],
            extra: ['engine' => 'sql', 'interpretation' => $run->plan->interpretation, 'sql_turn' => $this->turn($question, $run->plan), 'period_absent' => $absent],
        );
    }

    /**
     * Ход для памяти диалога: следующая реплика («а за октябрь?») продолжает его запрос.
     *
     * @return array{question: string, interpretation: string, sql: string|null, period: array<string, mixed>|null}
     */
    private function turn(SqlQuestion $question, SqlPlan $plan): array
    {
        return [
            'question' => mb_substr($question->text, 0, 500),
            'interpretation' => $plan->interpretation,
            'sql' => $plan->sql,
            'period' => $plan->period,
        ];
    }

    /**
     * «Что спросить дальше»: вопросы, которые предложила модель по этому ответу, без тех, что уже были.
     *
     * @return list<string>
     */
    private function suggestions(SqlPlan $plan, SqlQuestion $question): array
    {
        $seen = array_map(static fn (string $text): string => mb_strtolower(trim($text)), [...$question->askedBefore, $question->text]);

        return array_values(array_filter(
            $plan->followups,
            static fn (string $text): bool => mb_strlen($text) <= 200 && ! in_array(mb_strtolower(trim($text)), $seen, true),
        ));
    }
}

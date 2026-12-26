<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\DTO\ToolCall;
use App\Enums\AnswerStatus;
use App\Exceptions\LlmConnectionException;
use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\Llm\LlmRouter;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\NumericProvenanceChecker;
use App\Support\PlainTerms;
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
        private readonly SalesConsultation $consultant,
        private readonly SupplierOverview $suppliers,
        private readonly RefusalReview $refusals,
        private readonly ?LlmRouter $router = null,
    ) {}

    /**
     * @return Generator<int, array{id: string, title: string, status: string}, mixed, SqlOutcome>
     */
    public function answer(SqlQuestion $question): Generator
    {
        ViewAccess::actingAs($question->user);

        try {
            $outcome = yield from $this->answerWithin($question);
        } catch (SqlAccessDeniedException $e) {
            // Роли закрыт доступ к этим данным: текст исключения написан для человека.
            $outcome = new SqlOutcome(SqlOutcome::DIALOGUE, $e->getMessage(), AnswerStatus::Forbidden, extra: ['engine' => 'sql']);
        } finally {
            ViewAccess::actingAs(null);
        }

        // Текст модели (ответ, уточнение, отказ) может назвать колонку витрины: человеку она показывается словами.
        $content = PlainTerms::clean($outcome->content, $question->language);
        $widgets = $outcome->isAnswer() || $outcome->widgets !== []
            ? $outcome->widgets
            : $this->widgets->guidance($outcome->status, $content, $outcome->clarification['options'] ?? []);

        $toolCalls = $outcome->toolCalls;
        $note = $outcome->isAnswer() ? $this->scopeNote($question, $toolCalls) : null;

        // Цифры по закреплённым категориям читаются как по всей сети, если об этом сказано только внизу ответа.
        if ($note !== null) {
            $content = $note."\n\n".$content;
            // Число и названия из этой строки — тоже данные ответа: без них проверка чисел их не найдёт.
            $toolCalls = array_map(static fn (ToolCall $call): ToolCall => new ToolCall(
                $call->id, $call->name, $call->arguments, array_replace_recursive($call->result ?? [], ['data' => ['access_note' => $note]]),
            ), $toolCalls);
        }

        return new SqlOutcome(
            $outcome->kind, $content, $outcome->status, $toolCalls, $widgets,
            $outcome->suggestions, $outcome->clarification, $outcome->extra,
        );
    }

    /**
     * Первая строка ответа для того, кому открыта только часть категорий или магазинов.
     *
     * @param  list<ToolCall>  $toolCalls
     */
    private function scopeNote(SqlQuestion $question, array $toolCalls): ?string
    {
        $listed = static fn (array $names): string => count($names).': '
            .implode(', ', array_map(static fn (string $name): string => '«'.$name.'»', array_slice($names, 0, 5))).(count($names) > 5 ? ', …' : '');
        $language = $question->language;
        $views = array_values(array_unique(array_merge([], ...array_map(static fn (ToolCall $call): array => (array) ($call->result['data']['views'] ?? []), $toolCalls))));
        $base = AccessScope::forUser($question->user);
        $warehouse = array_values(array_intersect($views, ViewAccess::WAREHOUSE_VIEWS));
        $other = array_values(array_diff($views, ViewAccess::WAREHOUSE_VIEWS));
        $scope = ViewAccess::scope($question->user, $other === [] ? $views : $other, $base);
        $stock = $other === [] || $warehouse === [] ? null : ViewAccess::scope($question->user, $warehouse, $base);
        $stockNote = $stock !== null && $stock->categories !== null && $stock->categories !== $scope->categories
            ? ' '.__('**Остатки и списания — только по категориям** (:list).', ['list' => $listed($stock->categories)], $language)
            : '';

        $note = match (true) {
            $scope->categories !== null && $scope->stores !== null => __('**Только по вашим категориям** (:categories) **и магазинам** (:stores) — это не вся сеть.', ['categories' => $listed($scope->categories), 'stores' => $listed($scope->stores)], $language),
            $scope->categories !== null => __('**Только по вашим категориям** (:list) — это не вся сеть.', ['list' => $listed($scope->categories)], $language),
            $scope->stores !== null => __('**Только по вашим магазинам** (:list) — это не вся сеть.', ['list' => $listed($scope->stores)], $language),
            default => null,
        };

        return $note === null ? (trim($stockNote) === '' ? null : trim($stockNote)) : $note.$stockNote;
    }

    /**
     * @return Generator<int, array{id: string, title: string, status: string}, mixed, SqlOutcome>
     */
    private function answerWithin(SqlQuestion $question): Generator
    {
        if ($question->user !== null && ! ViewAccess::hasAnyData($question->user)) {
            throw SqlAccessDeniedException::noAnalytics();
        }
        $scope = AccessScope::forUser($question->user);
        $topic = AbsentTopics::find($question->text);
        if ($topic !== null) {
            $absent = AbsentTopics::answer($topic, $question->language);

            return new SqlOutcome(
                SqlOutcome::DIALOGUE,
                $absent['text'],
                AnswerStatus::DataGap,
                clarification: ['question' => $absent['text'], 'options' => [$absent['offer']]],
                extra: ['engine' => 'sql', 'absent_topic' => $topic],
            );
        }
        $supplierLimit = $this->suppliers->requestedLimit($question);
        if ($supplierLimit !== null) {
            yield ['id' => 'fetch', 'title' => 'Проверяю справочник поставщиков', 'status' => 'running'];
            $outcome = $this->suppliers->answer($question, $supplierLimit, $scope);
            yield ['id' => 'fetch', 'title' => 'Проверка завершена', 'status' => 'done'];

            return $outcome;
        }
        if ($question->turns === [] && $question->history === []
            && preg_match('/^как\s+(?:повысить|поднять|увеличить|улучшить)\s+(?:их продажи|продажи этих товаров)[?.! ]*$/iu', trim($question->text))) {
            return new SqlOutcome(
                SqlOutcome::DIALOGUE, 'Какие товары вы имеете в виду?', AnswerStatus::NeedsClarification,
                widgets: [
                    ['type' => 'empty', 'title' => 'По одному товару', 'caption' => 'Напишите название или артикул. Добавьте магазин, если нужно проверить одну точку.'],
                    ['type' => 'empty', 'title' => 'По группе товаров', 'caption' => 'Укажите категорию или попросите найти товары с самой низкой выручкой за нужный месяц.'],
                    ['type' => 'empty', 'title' => 'По списку', 'caption' => 'Запросите список товаров в этом чате и задайте вопрос о росте продаж следующим сообщением.'],
                ],
                extra: ['engine' => 'sql'],
            );
        }
        $hints = $this->hints->for($question->text, $question->user);

        // Магазина с названным номером нет и никакого другого магазина в вопросе нет: отвечает код, без модели.
        $missing = $this->hints->missingStore();

        if ($missing !== null && ! $this->hints->namesKnownStore()) {
            return $this->missingStore($missing, $question);
        }

        $catalog = $this->catalog->promptText();
        $request = new SqlPlanRequest(
            question: $question->text,
            today: now()->companyTime()->format('Y-m-d'),
            catalogText: $catalog.$this->categoryList($scope, $question->text, 40999 - mb_strlen($catalog)),
            windows: $this->windows(),
            history: $question->history,
            turns: $question->turns,
            hints: $hints,
            roleNote: $this->roleNote($scope, $question->user),
            periodOverride: $question->periodOverride,
            language: $question->language,
            candidates: $this->hints->candidates(),
        );

        $run = yield from $this->loop->run($request, $scope);
        $stronger = $run->failure === null ? null : $this->router?->strongerId();

        if ($stronger !== null) {
            yield ['id' => 'plan', 'title' => 'Пробую модель посильнее', 'status' => 'running'];
            $run = yield from $this->runWith($stronger, $request, $scope, $run);
        }

        $this->journal($run, $question);

        if ($run->joinFailure !== null) {
            Log::warning('SQL-чат: соединение размножает строки', ['question' => mb_substr($question->text, 0, 200), 'problems' => $run->problems]);

            return new SqlOutcome(
                SqlOutcome::DIALOGUE,
                __('Не могу посчитать это надёжно: соединение двух источников размножает строки, и суммы получаются завышенными. Числа не называю. Разбейте вопрос на два (каждый показатель отдельно) или уточните, по какому ключу их нужно связать.', [], $question->language),
                AnswerStatus::InsufficientData,
                extra: ['engine' => 'sql', 'interpretation' => $run->plan->interpretation, 'join_failed' => true],
            );
        }

        if ($run->missingDimensions !== []) {
            return $this->missingDimension($run, $question);
        }

        if ($run->unresolved !== []) {
            $words = '«'.implode('», «', $run->unresolved).'»';

            return new SqlOutcome(
                SqlOutcome::DIALOGUE,
                __('Не понял, что значит :words: это не похоже на название товара, категории или магазина. Уточните, что именно посчитать, и я отвечу.', ['words' => $words], $question->language),
                AnswerStatus::NeedsClarification,
                extra: ['engine' => 'sql', 'interpretation' => $run->plan->interpretation],
            );
        }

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

        if ($plan->consultation !== null) {
            // Совет строится по продажам; про залежи и списания без права на остатки советовать не по чему.
            ViewAccess::assert($question->user, ['sales'], true, $scope);

            if (in_array($plan->consultation['goal'], ['stock', 'writeoffs'], true)) {
                ViewAccess::assert($question->user, ['stock_coverage'], true, $scope);
            }

            yield ['id' => 'fetch', 'title' => 'Проверяю продажи, чеки и запас', 'status' => 'running'];
            $outcome = $this->consultant->answer($request, $plan, $scope);
            yield ['id' => 'fetch', 'title' => 'Проверка завершена', 'status' => 'done'];

            return $outcome;
        }

        if ($plan->refusal !== null) {
            return $this->refusal($plan, $question);
        }

        if ($plan->clarification !== null) {
            return new SqlOutcome(
                SqlOutcome::DIALOGUE,
                $plan->clarification['question'],
                AnswerStatus::NeedsClarification,
                clarification: ['question' => $plan->clarification['question'], 'options' => $plan->clarification['options']],
                extra: ['engine' => 'sql', 'interpretation' => $plan->interpretation],
            );
        }

        if ($run->absent !== null) {
            return $this->absent($run, $question);
        }

        yield ['id' => 'answer', 'title' => 'Формулирую ответ', 'status' => 'running'];

        $run = CalendarLabels::apply($run, $question->language);
        $plan = $run->plan;
        $meanings = $this->columns->resolve($plan, $run->result, $run->validated);
        $composed = $this->composer->compose($question->text, $run, $meanings, $question->language);
        $data = $composed->toolCall->result['data'] ?? [];

        $widgets = $this->widgets->build($run->result, $meanings, $this->panelPeriod($plan), $data['data_last_available_date'] ?? null, (string) ($data['currency'] ?? ''), $run->totalRows, $data, $question->text, $run->validated);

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
     * Выбранная облегчённая модель не составила запрос: тот же вопрос один раз получает модель посильнее того же
     * поставщика. Выбор человека после этого возвращается.
     *
     * @return Generator<int, array{id: string, title: string, status: string}, mixed, SqlRun>
     */
    private function runWith(string $model, SqlPlanRequest $request, ?AccessScope $scope, SqlRun $failed): Generator
    {
        $chosen = $this->router->selectedId();

        try {
            $this->router->select($model);
            $run = yield from $this->loop->run($request, $scope);
        } catch (LlmConnectionException $e) {
            Log::warning('SQL-чат: модель посильнее недоступна', ['model' => $model, 'error' => $e->getMessage()]);

            return $failed;
        } finally {
            $this->router->select($chosen);
        }

        Log::info('SQL-чат: выбранная модель не составила запрос, составляла модель посильнее', ['model' => $model, 'solved' => $run->failure === null, 'problems' => $failed->problems]);

        return $run->failure !== null ? $failed : new SqlRun(...array_merge(get_object_vars($run), [
            'notes' => [...$run->notes, __('Выбранная модель не смогла составить запрос, поэтому его составила модель посильнее.', [], $request->language)],
        ]));
    }

    /**
     * Период для панели над виджетами. У ответов, где сравниваются окна или несколько частей с разными периодами, он не
     * показывается: смена одной пары дат не сдвигает остальные окна, и человек получил бы число за другой период, чем он думает.
     *
     * @return array{start: string, end: string, named: string|null}|null
     */
    private function panelPeriod(SqlPlan $plan): ?array
    {
        $partsWithPeriod = count(array_filter($plan->parts, static fn (array $part): bool => $part['period'] !== null));

        if ($plan->comparison !== null || $partsWithPeriod >= 2 || count(SqlPeriod::datesIn((string) $plan->sql)) >= 3) {
            return null;
        }

        return $plan->period;
    }

    /**
     * Условия вопроса, которые не удалось применить: общий итог вместо них не показывается.
     */
    private function missingDimension(SqlRun $run, SqlQuestion $question): SqlOutcome
    {
        $missing = array_values(array_filter($run->missingDimensions, static fn (array $item): bool => ! $item['exists']));
        $names = implode(', ', array_map(static fn (array $item): string => '«'.$item['column'].'»', $run->missingDimensions));
        $views = $run->validated?->views ?? [];
        $dimensions = [];
        $titles = ['store' => 'магазин', 'category' => 'категория', 'product_name' => 'товар', 'supplier' => 'поставщик', 'unit' => 'единица измерения', 'date' => 'дата', 'hour' => 'час'];

        foreach ($views as $view) {
            foreach ($titles as $column => $title) {
                if (in_array($column, $this->catalog->columnsOf($view), true)) {
                    $dimensions[$title] = $title;
                }
            }
        }

        $text = $missing !== []
            ? __('Такого разреза в данных нет: :names. Общий итог без этого условия не показываю: он ответил бы на другой вопрос.', ['names' => $names], $question->language)
                .($dimensions === [] ? '' : ' '.__('По этой теме в данных есть: :list.', ['list' => implode(', ', $dimensions)], $question->language))
            : __('Не удалось применить условие :names к данным, поэтому общий итог без него не показываю: он ответил бы на другой вопрос. Уточните условие.', ['names' => $names], $question->language);

        return new SqlOutcome(
            SqlOutcome::DIALOGUE,
            $text,
            $missing !== [] ? AnswerStatus::NoData : AnswerStatus::NeedsClarification,
            extra: ['engine' => 'sql', 'interpretation' => $run->plan->interpretation],
        );
    }

    /**
     * Магазина с таким номером нет: прямо так и сказано, с ближайшими.
     *
     * @param  array{number: string, similar: list<string>}  $missing
     */
    private function missingStore(array $missing, SqlQuestion $question): SqlOutcome
    {
        $similar = $missing['similar'] === [] ? '' : ' '.__('Ближайшие: :names.', ['names' => implode('; ', array_map(static fn (string $name): string => '«'.$name.'»', $missing['similar']))], $question->language);

        return new SqlOutcome(
            SqlOutcome::DIALOGUE,
            __('Магазина с номером :number в данных нет.', ['number' => $missing['number']], $question->language).$similar,
            AnswerStatus::NoData,
            extra: ['engine' => 'sql'],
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

    /**
     * Передаём точные названия в пределах роли. Если справочник велик, приоритет у распознанных групп и слов вопроса.
     */
    private function categoryList(AccessScope $scope, string $question = '', int $budget = 40999): string
    {
        $names = $this->catalog->categoryNames();
        if ($scope->categories !== null) {
            $names = array_values(array_intersect($names, $scope->categories));
        }
        sort($names);

        $full = "\n\nКАТЕГОРИИ ТОВАРОВ — все доступные названия. Собирай группу по смыслу категории.\n".implode('; ', $names);
        if ($names === [] || mb_strlen($full) <= $budget) {
            return $names === [] ? '' : $full;
        }

        $prefix = "\n\nКАТЕГОРИИ ТОВАРОВ. Список неполный. Не считай его всей группой. Уточняй состав через SELECT DISTINCT category FROM products.\n";
        $terms = array_map('mb_strtolower', $this->hints->candidates());
        preg_match_all('/[\p{L}\d]{4,}/u', mb_strtolower($question), $words);
        $stems = array_unique(array_map(static fn (string $word): string => mb_substr($word, 0, max(4, mb_strlen($word) - 2)), $words[0]));
        $preferred = [];
        $matches = [];
        foreach ($names as $name) {
            $lower = mb_strtolower($name);
            if (in_array($lower, $terms, true) || str_contains(mb_strtolower($question), $lower)) {
                $preferred[] = $name;
            } elseif (array_filter($stems, static fn (string $stem): bool => str_contains($lower, $stem))) {
                $matches[] = $name;
            }
        }

        $text = $prefix;
        foreach ([...$preferred, ...$matches] as $name) {
            $next = $text.($text === $prefix ? '' : '; ').$name;
            if (mb_strlen($next) <= $budget) {
                $text = $next;
            }
        }

        return $text === $prefix ? '' : $text;
    }

    private function roleNote(AccessScope $scope, ?User $user): string
    {
        $notes = [];

        if ($scope->categories !== null) {
            $notes[] = 'видны только категории: '.$this->listed($scope->categories);
        }

        if ($scope->stores !== null) {
            $notes[] = 'видны только магазины: '.$this->listed($scope->stores);
        }

        // Закрытые разделы: модель пишет обычный запрос, а отказ объясняет код — так вместо остатков не подставят продажи.
        if (! ViewAccess::allows($user, ViewAccess::WAREHOUSE_VIEWS)) {
            $notes[] = 'нет права на остатки, движения, списания, перемещения и пересчёты: если вопрос о них, всё равно пиши запрос к stock, stock_coverage, writeoffs, transfers, recounts или stock_movements — приложение само объяснит отказ, не подменяй их продажами';
        } elseif (($stock = ViewAccess::scope($user, ViewAccess::WAREHOUSE_VIEWS, $scope))->categories !== $scope->categories) {
            $notes[] = 'остатки, движения, списания, перемещения и пересчёты видны только по категориям: '.$this->listed($stock->categories);
        }

        if (! ViewAccess::allows($user, ViewAccess::ADMIN_VIEWS)) {
            $notes[] = 'нет доступа к ledger: если спрашивают именно о бухгалтерии, проводках, оплате труда, НДС, деньгах в кассе или на расчётном счёте, всё равно пиши запрос к ledger — приложение объяснит отказ; обычные вопросы о выручке, марже и закупках — по sales и purchases';
        }

        if (! ViewAccess::allows($user, ['products'])) {
            $notes[] = 'нет права на справочник товаров сам по себе: товары и категории бери из sales и других представлений, products только вместе с ними; вопрос только о справочнике всё равно запиши запросом к products — приложение объяснит отказ';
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

    /**
     * Журнал пробелов: что не удалось ответить по существу (отказ, уточнение, исчерпанные исправления, пустой результат).
     */
    private function journal(SqlRun $run, SqlQuestion $question): void
    {
        $plan = $run->plan;
        $interpretation = $plan->interpretation;
        $problems = array_map(static fn (array $problem): array => array_filter(['kind' => $problem['kind'], 'error' => $problem['error'], 'sql' => $problem['sql'] ?? null]), array_slice($run->problems, 0, 4));

        [$class, $checked] = match (true) {
            $run->joinFailure !== null => [GapLog::JOIN_FAILED, ['problems' => $problems]],
            $run->missingDimensions !== [] => [GapLog::MISSING_DIMENSION, [
                'dimensions' => array_column($run->missingDimensions, 'column'),
                'filters' => $plan->filters,
                'sql' => mb_substr((string) $plan->sql, 0, 1500),
            ]],
            $run->unresolved !== [] => [GapLog::UNRESOLVED_WORD, ['words' => $run->unresolved]],
            $run->failure !== null => [GapLog::FIX_BUDGET_EXHAUSTED, ['problems' => $problems, 'failure' => $run->failure]],
            $plan->refusal !== null && $plan->refusal['kind'] !== SqlPlan::REFUSAL_FORECAST => [GapLog::REFUSAL_AFTER_CHECK, [
                'kind' => $plan->refusal['kind'],
                'reason' => $plan->refusal['reason'],
                'reviewed' => in_array('refusal', $run->reviews, true),
                'topic_views' => $this->refusals->topicViews($question->text),
                'name_attributes' => array_keys($this->refusals->attributesIn($question->text)),
            ]],
            $plan->clarification !== null => [GapLog::CLARIFICATION, ['question' => $plan->clarification['question'], 'options' => $plan->clarification['options'], 'reviews' => $run->reviews]],
            $run->result !== null && ($run->result->isEmpty() || SqlRunLoop::isZero($run->result)) => [GapLog::EMPTY_AFTER_DIAGNOSTICS, [
                'views' => $run->validated?->views ?? [],
                'diagnostics' => array_slice($run->diagnostics, 0, 4),
                'sql' => mb_substr((string) $plan->sql, 0, 600),
            ]],
            default => [null, []],
        };

        if ($class !== null) {
            GapLog::record($class, $question->text, $interpretation, $checked);
        }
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

        // Отказ «нет данных» показывается вместе с тем, что в данных есть, и готовыми вопросами, которые чат выполнит.
        if ($refusal['kind'] === SqlPlan::REFUSAL_NO_DATA) {
            $text .= "\n\n".$this->refusals->dataFacts($question->text, $question->language);
            $options = $this->refusals->readyQuestions($question->text, $question->language);
        }

        return new SqlOutcome(
            SqlOutcome::DIALOGUE,
            $text,
            $refusal['kind'] === SqlPlan::REFUSAL_NO_DATA ? AnswerStatus::DataGap : AnswerStatus::OutOfScope,
            clarification: ($options ?? []) === [] ? null : ['question' => $text, 'options' => $options],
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
        $today = now()->companyTime()->format('Y-m-d');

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
            ...($plan->selection === null ? [] : ['selection' => $plan->selection]),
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
        // Вопрос о закрытом разделе не предлагается: нажатие кончилось бы отказом.
        $closed = implode('|', array_filter([
            ViewAccess::allows($question->user, ViewAccess::WAREHOUSE_VIEWS) ? null : 'остат|запас|списан|перемещ|не хватает|залеж|склад|движени|пересч[её]т|инвентаризац|недостач|излиш|оприход',
            ViewAccess::allows($question->user, ViewAccess::ADMIN_VIEWS) ? null : 'бухгалтер|проводк|зарплат|оплат\p{L}* труда|ндс|расч[её]тн\p{L}* сч|кассов\p{L}* ордер|движени\p{L}* денег',
        ]));

        return array_values(array_filter(
            $plan->followups,
            static fn (string $text): bool => mb_strlen($text) <= 200 && ! in_array(mb_strtolower(trim($text)), $seen, true)
                && ! ($closed !== '' && preg_match('/'.$closed.'/iu', $text) === 1),
        ));
    }
}

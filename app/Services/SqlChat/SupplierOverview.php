<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\DTO\ToolCall;
use App\Enums\AnswerStatus;
use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Support\NumberFormat;
use Illuminate\Support\Facades\Log;

final readonly class SupplierOverview
{
    private const DIRECTORY = "SELECT uniqExactIf(supplier, supplier != '') AS names_count,
        count() AS cards, countIf(is_deleted = 1) AS marked FROM suppliers";

    public function __construct(
        private SqlValidator $validator,
        private SqlExecutor $executor,
        private SemanticCatalog $catalog,
        private SqlWidgetBuilder $widgets,
    ) {}

    /** Ноль означает запрос только по справочнику. Любые дополнительные условия разбирает общий планировщик. */
    public function requestedLimit(SqlQuestion $question): ?int
    {
        if ($question->language !== 'ru') {
            return null;
        }

        $text = trim((string) preg_replace('/[\s?!.,:;–—-]+/u', ' ', mb_strtolower($question->text)));
        $text = str_replace('поставшик', 'поставщик', $text);
        $count = '(?:(?:покажи|скажи|подскажи|посчитай) )?(?:сколько|какое количество|количество|число)';
        $context = '(?: всего| у нас| есть| в (?:нашей )?(?:базе(?: данных)?|справочнике)| числится| зарегистрировано)*';
        $rank = '(?: (?:и |а также )?(?:какие |кто |покажи |назови |выведи )?(?:топ ?|первые |(?=\d+ (?:самых |крупных|крупнейших|главных)))([1-9]\d?|100)(?: самых)?(?: крупных| крупнейших| главных)?(?: поставщиков)?(?: по сумме закупок)?)?';
        if (! preg_match("/^{$count}{$context} (?:поставщиков|контрагентов){$context}{$rank}$/uD", $text, $match)) {
            return null;
        }

        return (int) ($match[1] ?? 0);
    }

    public function answer(SqlQuestion $question, int $limit, AccessScope $scope): SqlOutcome
    {
        try {
            $directory = $this->executor->run($this->validator->validate(self::DIRECTORY), $scope)->rows[0] ?? null;
        } catch (SqlExecutionException|UnsafeSqlException|DataSourceUnavailableException $error) {
            Log::warning('Не удалось проверить справочник поставщиков', ['error' => $error->getMessage()]);
            $directory = null;
        }
        if (! isset($directory['names_count'], $directory['cards'], $directory['marked'])) {
            return new SqlOutcome(SqlOutcome::DIALOGUE, 'Не удалось проверить справочник поставщиков. Повторите запрос после проверки загрузки данных.', AnswerStatus::SourceUnavailable, extra: ['engine' => 'sql']);
        }

        $names = NumberFormat::number((int) $directory['names_count'], 0, 'ru', "\u{00A0}");
        $cards = NumberFormat::number((int) $directory['cards'], 0, 'ru', "\u{00A0}");
        $text = "**В справочнике поставщиков — {$names} разных непустых названий.** Всего карточек контрагентов — {$cards}, из них помечено на удаление — {$directory['marked']}. Одинаковые названия учтены один раз. Запись в справочнике сама по себе не подтверждает закупки.";
        $widgets = [
            ['type' => 'kpi', 'title' => 'Поставщики в справочнике', 'value' => (int) $directory['names_count'], 'caption' => 'Разные непустые названия'],
            ['type' => 'kpi', 'title' => 'Карточки контрагентов', 'value' => (int) $directory['cards'], 'caption' => 'Включая повторяющиеся названия'],
            ['type' => 'kpi', 'title' => 'Помечено на удаление', 'value' => (int) $directory['marked'], 'caption' => 'Включены в общее число карточек'],
        ];
        $period = null;
        $periodText = 'справочник целиком';
        $views = ['suppliers'];
        $queries = [self::DIRECTORY];
        $ranking = null;
        $status = (int) $directory['cards'] === 0 ? AnswerStatus::OkZero : AnswerStatus::Ok;
        $interpretation = 'Разные названия поставщиков во всём справочнике';
        if ($limit > 0) {
            try {
                $period = $this->period($question);
                if ($period !== null) {
                    $until = SqlPeriod::shift($period['end'], 1);
                    $sql = "SELECT supplier, round(sum(amount), 2) AS bought, count() OVER () AS named_suppliers
                        FROM purchases WHERE date >= '{$period['start']}' AND date < '{$until}' AND supplier != ''
                        GROUP BY supplier ORDER BY sum(amount) DESC, supplier ASC LIMIT {$limit}";
                    $ranking = $this->executor->run($this->validator->validate($sql), $scope);
                    $queries[] = $sql;
                }
            } catch (SqlExecutionException|UnsafeSqlException|DataSourceUnavailableException $error) {
                Log::warning('Не удалось проверить рейтинг поставщиков', ['error' => $error->getMessage()]);
            }

            if ($ranking === null) {
                $period = null;
                $status = AnswerStatus::Partial;
                $text .= "\n\nРейтинг не удалось проверить. Убедитесь, что закупки за нужные даты загружены полностью.";
            } else {
                $views[] = 'purchases';
                $dates = SqlValueFormat::rangeText($period['start'], $period['end'], 'ru');
                $periodText .= ', закупки за '.$dates;
                $interpretation .= " и первые {$limit} по сумме закупок за {$dates}";
                $text .= "\n\n".$this->rankingText($ranking, $dates, $limit);
                if ($ranking->isEmpty()) {
                    $status = AnswerStatus::Partial;
                } else {
                    $widgets[] = ['type' => 'kpi', 'title' => 'С записями о закупках', 'value' => (int) $ranking->rows[0]['named_suppliers'], 'caption' => $dates];
                    $widgets = [...$widgets, ...$this->widgets->build($ranking, [
                        'supplier' => new ColumnMeaning('supplier', 'Поставщик', ColumnMeaning::LABEL, null, null),
                        'bought' => new ColumnMeaning('bought', 'Сумма закупок', ColumnMeaning::MONEY, 'сомони', null),
                    ], $period, null, context: ['filters_text' => ['Только поставщики с названием'], 'view_titles' => [$this->catalog->viewTitle('purchases')]])];
                }
            }
        }

        $rows = $ranking?->rows ?? [$directory];
        $data = [
            'rows' => $rows, 'row_count' => count($rows), 'total_rows' => count($rows), 'directory' => $directory,
            'columns' => $ranking?->columns ?? array_keys($directory), 'truncated' => false,
            'views' => $views, 'view_titles' => array_map($this->catalog->viewTitle(...), $views),
            'period' => $period, 'period_text' => $periodText, 'currency' => $ranking === null ? null : 'сомони',
            'filters_text' => ['при подсчёте разных названий исключены пустые значения'],
            'answer_appendix' => "**Как получено.** Карточки посчитаны по всему справочнику. Названия сравниваются без лишних пробелов.\n\n"
                .implode("\n\n", array_map(static fn (string $query): string => "```sqlquery\n{$query}\n```", $queries)),
        ];
        $call = new ToolCall(
            id: 'sql_'.bin2hex(random_bytes(4)), name: 'sql_query',
            arguments: ['question' => $question->text, 'filters' => []],
            result: ['success' => true, 'data' => $data],
        );
        $turn = ['question' => $question->text, 'interpretation' => $interpretation, 'sql' => end($queries), 'period' => $period];

        return new SqlOutcome(SqlOutcome::ANSWER, $text, $status, toolCalls: [$call], widgets: $widgets,
            extra: ['engine' => 'sql', 'interpretation' => $interpretation, 'sql_turn' => $turn]);
    }

    /** @return array{start:string,end:string,named:null}|null */
    private function period(SqlQuestion $question): ?array
    {
        $window = $this->catalog->dataWindow('purchases');
        if (empty($window['last_date'])) {
            return null;
        }
        $today = now()->companyTime()->toDateString();
        $last = SqlPeriod::lastCompleteDate($window, $today);
        $end = $question->periodOverride['end'] ?? min($last, SqlPeriod::lastCompleteDate($this->catalog->dataWindow('sales'), $today));
        $start = $question->periodOverride['start'] ?? SqlPeriod::shift($end, -29);
        if ($start > $end || $end > $last || $start < ($window['first_date'] ?? $start)) {
            return null;
        }

        return ['start' => $start, 'end' => $end, 'named' => null];
    }

    private function rankingText(SqlResult $ranking, string $dates, int $limit): string
    {
        if ($ranking->isEmpty()) {
            return "За {$dates} в регистре закупок нет записей с названием поставщика.";
        }
        $total = NumberFormat::number((int) $ranking->rows[0]['named_suppliers'], 0, 'ru', "\u{00A0}");
        $lines = ["**Поставщиков по названиям в регистре закупок — {$total}.** Период закупок — {$dates}.", ''];
        $lines[] = count($ranking->rows) < $limit ? '**Все поставщики за период по сумме закупок**' : "**Топ-{$limit} по сумме закупок**";
        foreach ($ranking->rows as $row) {
            $name = str_replace(["\n", "\r", '|'], [' ', ' ', '\|'], (string) $row['supplier']);
            $lines[] = '- '.$name.' — '.NumberFormat::number((float) $row['bought'], 2, 'ru', "\u{00A0}").' сомони';
        }
        $lines[] = "\nСуммы учитывают возвраты и корректировки. Внутренний распределительный центр «Амид РЦ» из отбора не исключался.";

        return implode("\n", $lines);
    }
}

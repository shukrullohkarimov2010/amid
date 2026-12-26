<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Support\NumberFormat;
use Throwable;

/**
 * Сравнение периодов, в котором не все магазины работали весь отрезок: открытый или простоявший магазин меняет итог сильнее
 * товаров, и без этой строки рост сети читается как рост продаж в тех же магазинах.
 *
 * Когда без таких магазинов вывод другой (рост вместо падения или заметно иная величина), строка называется первой.
 */
final class StoreCohort
{
    /** Запрос сравнивает отрезки: раскладывает по месяцам или неделям либо суммирует по условию на дату. */
    private const COMPARES = '/\b(?:toStartOfMonth|toStartOfWeek|toMonth|toYYYYMM)\s*\(|\b(?:sum|uniqExact|count)If\s*\([^()]*\bdate\b/i';

    /** Магазин «работал не весь месяц», когда дней с продажами меньше этой доли от самого полного магазина. */
    private const FULL_SHARE = 0.8;

    /** На сколько процентных пунктов должно расходиться изменение, чтобы оно меняло вывод. */
    private const DECISIVE_POINTS = 3.0;

    private const MONTHS = [1 => 'январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

    public function __construct(
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    /**
     * @return array{text: string, decisive: bool}|null
     */
    public function note(SqlPlan $plan, ValidatedSql $validated, ?AccessScope $scope, string $language): ?array
    {
        $period = $plan->period;

        if ($period === null || ! in_array('sales', $validated->views, true) || substr($period['start'], 0, 7) === substr($period['end'], 0, 7)
            || ($plan->comparison === null && preg_match(self::COMPARES, $validated->sql) !== 1) || StoreActivity::numbersIn($validated->sql) !== []
            || preg_match('/\bGROUP\s+BY\s+(?:(?!\b(?:HAVING|ORDER|LIMIT|SELECT|WHERE)\b)[^()])*?\bstore(?:_number)?\b/i', $validated->sql)
            || preg_match_all("/'\d{4}-\d{2}-\d{2}'/", $validated->sql, $dates) && count(array_unique($dates[0])) > 3) {
            return null;
        }

        try {
            $result = $this->executor->run($this->validator->validate(
                'SELECT store, toStartOfMonth(date) AS month, uniqExact(date) AS days, sum(revenue) AS month_revenue FROM sales '
                ."WHERE date >= '{$period['start']}' AND date < '".SqlPeriod::shift($period['end'], 1)."' GROUP BY store, month"
            ), $scope);
        } catch (Throwable) {
            return null;
        }

        if ($result->truncated) {
            return null;
        }

        $days = [];
        $revenue = [];

        foreach ($result->rows as $row) {
            if (! isset($row['store'], $row['month'], $row['days'])) {
                return null;
            }

            $month = substr((string) $row['month'], 0, 7);
            $days[(string) $row['store']][$month] = (int) $row['days'];
            $revenue[(string) $row['store']][$month] = (float) ($row['month_revenue'] ?? 0);
        }

        $months = array_values(array_unique(array_merge(...array_values(array_map('array_keys', $days)) ?: [[]])));
        sort($months);
        $full = [];

        foreach ($months as $month) {
            $full[$month] = max(array_map(static fn (array $store): int => $store[$month] ?? 0, $days));
        }

        $months = array_values(array_filter($months, static fn (string $month): bool => $full[$month] >= 7));
        $partial = [];

        foreach ($days as $store => $byMonth) {
            $short = array_values(array_filter($months, static fn (string $month): bool => ($byMonth[$month] ?? 0) < self::FULL_SHARE * $full[$month]));

            // Неполный каждый месяц — это режим работы точки, а не перемена между периодами.
            if ($short !== [] && count($short) < count($months)) {
                $partial[$store] = $short;
            }
        }

        if ($partial === []) {
            return null;
        }

        $named = [];

        foreach (array_slice($partial, 0, 3, true) as $store => $short) {
            $month = $short[0];
            $named[] = __('«:store» (:month — :days из :full дней)', ['store' => $store, 'month' => __(self::MONTHS[(int) substr($month, 5, 2)], [], $language), 'days' => $days[$store][$month] ?? 0, 'full' => $full[$month]], $language);
        }

        $note = __('Не все магазины работали весь отрезок: :stores. Часть изменения по сети связана с этим, а не с продажами в остальных магазинах.', ['stores' => implode(', ', $named)], $language);
        $same = $this->comparable($validated, $months, $full, $revenue, array_keys($partial), $language);

        if ($same === null) {
            return ['text' => $note, 'decisive' => false];
        }

        $text = $note.' '.$same['text'];

        return ['text' => $same['decisive'] ? __('**Главное:**', [], $language).' '.$text : $text, 'decisive' => $same['decisive']];
    }

    /**
     * Изменение выручки по тем же магазинам — только когда запрос ничего, кроме дат, не отбирает: иначе это другая величина.
     *
     * @param  list<string>  $months
     * @param  array<string, int>  $full
     * @param  array<string, array<string, float>>  $revenue
     * @param  list<string>  $excluded
     * @return array{text: string, decisive: bool}|null
     */
    private function comparable(ValidatedSql $validated, array $months, array $full, array $revenue, array $excluded, string $language): ?array
    {
        $whole = array_values(array_filter($months, static fn (string $month): bool => $full[$month] >= (int) date('t', (int) strtotime($month.'-01'))));

        if (count($whole) < 2 || array_diff(SqlClauses::predicateColumns($validated->sql), ['date', 'day_complete', 'and']) !== []
            || ! in_array('revenue', $validated->columns['sales'] ?? [], true)) {
            return null;
        }

        $first = $whole[0];
        $last = $whole[count($whole) - 1];
        $same = array_diff_key($revenue, array_flip($excluded));
        $total = static fn (array $stores, string $month): float => array_sum(array_map(static fn (array $store): float => $store[$month] ?? 0.0, $stores));
        $before = $total($same, $first);
        $network = $total($revenue, $first);

        if ($before <= 0 || $network <= 0) {
            return null;
        }

        $change = static fn (float $now, float $before): float => 100 * ($now - $before) / $before;
        $percent = static function (float $now, float $before) use ($change, $language): string {
            $value = $change($now, $before);

            return ($value > 0 ? '+' : ($value < 0 ? '−' : '')).NumberFormat::number(abs($value), 1, $language, "\u{00A0}").' %';
        };
        $name = static fn (string $month): string => __(self::MONTHS[(int) substr($month, 5, 2)], [], $language);

        $sameChange = $change($total($same, $last), $before);
        $networkChange = $change($total($revenue, $last), $network);

        return [
            'text' => __('Выручка (:first → :last): по магазинам, работавшим весь отрезок, :same, по всей сети :network.', [
                'first' => $name($first), 'last' => $name($last), 'same' => $percent($total($same, $last), $before), 'network' => $percent($total($revenue, $last), $network),
            ], $language),
            'decisive' => ($sameChange > 0) !== ($networkChange > 0) || abs($sameChange - $networkChange) >= self::DECISIVE_POINTS,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Support\NumberFormat;
use App\Support\PermissionCatalog;
use Illuminate\Support\Facades\Log;

/**
 * Факты для рекомендации: код сам считает по отбору то, что относится к теме вопроса.
 *
 * Каждый раздел — отдельный запрос под правами пользователя: раздел, который роли недоступен или не выполнился,
 * просто отсутствует и называется среди непроверенного. Модель рекомендации пишет только по этим строкам.
 * Разделы не по теме не считаются: это лишние секунды ожидания и повод перенести вывод из чужих цифр.
 */
final readonly class BusinessFacts
{
    public const TOTALS = 'Итоги продаж';

    public const COLUMNS = [
        'period_name' => 'период', 'revenue_total' => 'выручка', 'receipts' => 'чеков', 'avg_receipt' => 'средний чек',
        'lines_per_receipt' => 'позиций в чеке', 'margin_percent' => 'маржа %', 'without_cost_percent' => 'выручка без себестоимости %',
        'category' => 'категория', 'revenue_now' => 'выручка сейчас', 'revenue_before' => 'выручка раньше', 'difference' => 'изменение',
        'store' => 'магазин', 'product_name' => 'товар', 'available' => 'остаток', 'days_of_supply' => 'дней запаса',
        'value_at_cost' => 'стоимость по себестоимости', 'positions' => 'позиций', 'days_without_sales' => 'дней без продаж',
        'operation' => 'вид списания', 'amount_total' => 'сумма', 'weekday' => 'день недели', 'revenue_per_day' => 'выручка в день',
        'receipts_per_day' => 'чеков в день', 'unit' => 'единица', 'sold' => 'количество', 'turnover' => 'выручка', 'locations' => 'магазинов', 'stock_left' => 'остаток', 'stock_cost' => 'запас по себестоимости',
        'days' => 'дней с продажами', 'store_share' => 'здесь, % чеков', 'network_share' => 'по всей сети, % чеков',
    ];

    /** Что считать по каждой теме, кроме общих итогов продаж. */
    private const PARTS = [
        'lists' => [],
        'sales' => ['categories', 'stores', 'top', 'shortage', 'weekdays'],
        'basket' => ['categories', 'top', 'weekdays'],
        'margin' => ['categories', 'top', 'low_margin', 'writeoffs'],
        'price' => ['categories', 'top', 'low_margin'],
        'stock' => ['shortage', 'idle'],
        'writeoffs' => ['writeoffs'],
        'general' => ['categories', 'stores', 'low_margin', 'shortage', 'idle', 'writeoffs', 'weekdays'],
    ];

    public function __construct(private SqlValidator $validator, private SqlExecutor $executor) {}

    /**
     * @param  string  $filter  условия отбора вида ' AND …' по общим колонкам (store, category, product_name, unit)
     * @param  array{start: string, end: string, baseline: string|null, base_end: string|null}  $window
     * @param  array{peers: string, condition: string}|null  $focus  разбирается один магазин: peers — отбор без него (для
     *                                                               сравнения с остальными), condition — условие самого магазина
     * @return array{sections: list<array{title: string, note: string|null, rows: list<array<string, scalar|null>>}>, skipped: list<string>, warnings: list<string>, queries: list<string>}
     */
    public function collect(string $filter, array $window, ?AccessScope $scope, string $goal = 'general', ?array $focus = null): array
    {
        $parts = self::PARTS[$goal] ?? self::PARTS['general'];
        // Один магазин без сравнения с остальными разобрать нельзя: «мало» и «много» видно только рядом с ними.
        $parts = $focus === null || $goal === 'lists' ? $parts : array_values(array_unique([...$parts, 'stores', 'gaps']));
        $sections = [];
        $skipped = [];
        $warnings = [];
        $queries = [];
        $stockParts = array_intersect($parts, ['shortage', 'idle', 'writeoffs']);

        if ($stockParts !== [] && ! ViewAccess::allows(ViewAccess::actor(), ['stock_coverage', 'writeoffs'])) {
            $parts = array_values(array_diff($parts, $stockParts));
            $warnings[] = 'остатки и списания не проверялись: у вашей роли нет права «'.PermissionCatalog::label(ViewAccess::WAREHOUSE).'»';
        }

        $add = function (string $title, ?array $rows, ?string $note = null) use (&$sections, &$skipped): void {
            if ($rows === null) {
                $skipped[] = $title;
            } elseif ($rows !== []) {
                $sections[] = ['title' => $title, 'note' => $note, 'rows' => $rows];
            }
        };
        $read = function (string $sql) use (&$queries, $scope): ?array {
            return $this->read($sql, $scope, $queries);
        };

        $current = "date >= '{$window['start']}' AND date <= '{$window['end']}'";
        $compare = $window['baseline'] !== null;
        $range = $compare ? "(({$current}) OR (date >= '{$window['baseline']}' AND date <= '{$window['base_end']}'))" : $current;
        $sales = "FROM sales WHERE day_complete = 1 AND {$current}{$filter}";
        $both = "FROM sales WHERE day_complete = 1 AND {$range}{$filter}";

        $totals = $read("SELECT if(date >= '{$window['start']}', 'выбранный период', 'период сравнения') AS period_name,
            round(sum(revenue), 2) AS revenue_total, uniqExact(document_id) AS receipts,
            round(sum(revenue) / nullIf(uniqExact(document_id), 0), 2) AS avg_receipt,
            round(count() / nullIf(uniqExact(document_id), 0), 2) AS lines_per_receipt,
            round(100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0), 2) AS margin_percent,
            round(100 * sumIf(revenue, cost_known = 0) / nullIf(sum(revenue), 0), 2) AS without_cost_percent
            {$both} GROUP BY period_name ORDER BY period_name");
        // При отборе по товарам сумма на чек — это только они: назвать её средним чеком магазина значит ввести в заблуждение.
        $note = 'margin_percent — только по строкам с известной себестоимостью'.(preg_match('/\b(?:product_name|category|sku)\b/', $filter) !== 1 ? ''
            : '; отбор по товарам: «средний чек» здесь — сумма только этих товаров в одном чеке, «позиций в чеке» — только эти позиции, не называй это средним чеком магазина');
        $add(self::TOTALS, $totals === null || $totals === [] ? $totals : [...$totals, ...$this->changes($totals)], $note);

        if ($compare && in_array('categories', $parts, true)) {
            $rows = $read("SELECT category, round(sumIf(revenue, date >= '{$window['start']}'), 2) AS revenue_now,
                round(sumIf(revenue, date < '{$window['start']}'), 2) AS revenue_before, round(revenue_now - revenue_before, 2) AS difference,
                row_number() OVER (ORDER BY difference, category) AS fall_rank, row_number() OVER (ORDER BY difference DESC, category) AS rise_rank
                {$both} GROUP BY category QUALIFY fall_rank <= 6 OR rise_rank <= 4 ORDER BY difference, category");

            if ($rows === null) {
                $skipped[] = 'изменение по категориям';
            } else {
                $plain = static fn (array $row): array => array_diff_key($row, ['fall_rank' => 0, 'rise_rank' => 0]);
                $falls = array_filter($rows, static fn (array $row): bool => (float) $row['difference'] < 0 && (int) ($row['fall_rank'] ?? 1) <= 6);
                $rises = array_filter($rows, static fn (array $row): bool => (float) $row['difference'] > 0 && (int) ($row['rise_rank'] ?? 1) <= 4);
                $add('Категории с самым большим падением выручки', array_values(array_map($plain, $falls)));
                $add('Категории с самым большим ростом выручки', array_values(array_reverse(array_map($plain, $rises))));
            }
        }

        if (($compare || $focus !== null) && in_array('stores', $parts, true)) {
            // Число чеков и средний чек есть у каждого магазина: без них совет говорит, что таких данных нет.
            $peers = $focus['peers'] ?? $filter;
            $now = "date >= '{$window['start']}'";
            $before = $compare ? "round(sumIf(revenue, date < '{$window['start']}'), 2) AS revenue_before, round(revenue_now - revenue_before, 2) AS difference," : '';
            $add('Магазины: выручка, чеки и средний чек', $read("SELECT store, round(sumIf(revenue, {$now}), 2) AS revenue_now, {$before}
                uniqExactIf(date, {$now}) AS days, round(sumIf(revenue, {$now}) / nullIf(uniqExactIf(date, {$now}), 0), 2) AS revenue_per_day,
                round(uniqExactIf(document_id, {$now}) / nullIf(uniqExactIf(date, {$now}), 0), 0) AS receipts_per_day,
                round(sumIf(revenue, {$now}) / nullIf(uniqExactIf(document_id, {$now}), 0), 2) AS avg_receipt,
                round(countIf({$now}) / nullIf(uniqExactIf(document_id, {$now}), 0), 2) AS lines_per_receipt
                FROM sales WHERE day_complete = 1 AND {$range}{$peers} AND store_number IS NOT NULL GROUP BY store ORDER BY ".($compare ? 'difference' : 'revenue_per_day').', store LIMIT 30'),
                'чеки, средний чек и значения «в день» — за выбранный период');

            if ($focus !== null) {
                $add('В среднем на один магазин по всей сети', $read("SELECT round(sum(revenue) / uniqExact(store, date), 2) AS revenue_per_day,
                    round(uniqExact(document_id) / uniqExact(store, date), 0) AS receipts_per_day,
                    round(sum(revenue) / nullIf(uniqExact(document_id), 0), 2) AS avg_receipt,
                    round(count() / nullIf(uniqExact(document_id), 0), 2) AS lines_per_receipt
                    FROM sales WHERE day_complete = 1 AND {$current}{$peers} AND store_number IS NOT NULL"));
            }
        }

        if ($focus !== null && in_array('gaps', $parts, true)) {
            $own = $focus['condition'];
            $all = "FROM sales WHERE day_complete = 1 AND {$current}{$focus['peers']}";
            $add('Категории, которые в этом магазине берут реже, чем по сети', $read("SELECT category,
                round(100 * uniqExactIf(document_id, {$own}) / nullIf((SELECT uniqExact(document_id) {$all} AND {$own}), 0), 2) AS store_share,
                round(100 * uniqExact(document_id) / nullIf((SELECT uniqExact(document_id) {$all} AND store_number IS NOT NULL), 0), 2) AS network_share
                {$all} AND store_number IS NOT NULL AND ".Popularity::WITHOUT_BAGS.' GROUP BY category HAVING network_share >= 3 AND network_share > store_share
                ORDER BY network_share - store_share DESC, category LIMIT 6'), 'доля чеков, в которых есть товар категории');
        }

        if (in_array('top', $parts, true)) {
            $add('Товары с самой большой выручкой', $read("SELECT product_name, round(sum(revenue), 2) AS revenue_total,
                round(100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0), 2) AS margin_percent
                {$sales} GROUP BY product_name ORDER BY revenue_total DESC, product_name LIMIT 8"));
        }

        if (in_array('low_margin', $parts, true)) {
            $add('Крупные товары с маржой ниже 5 %', $read("SELECT product_name, round(sum(revenue), 2) AS revenue_total,
                round(100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0), 2) AS margin_percent
                {$sales} AND cost_known = 1 GROUP BY product_name HAVING margin_percent < 5 ORDER BY revenue_total DESC, product_name LIMIT 6"));
        }

        if (in_array('shortage', $parts, true)) {
            $add('Ходовые товары, которых мало на полке', $read("SELECT s.product_name AS product_name, s.store AS store, s.revenue_total AS revenue_total,
                round(c.available, 3) AS available, round(c.supply_days, 1) AS days_of_supply
                FROM (SELECT store_number, sku, any(store) AS store, any(product_name) AS product_name, round(sum(revenue), 2) AS revenue_total
                    {$sales} AND store_number IS NOT NULL GROUP BY store_number, sku ORDER BY revenue_total DESC LIMIT 300) AS s
                INNER JOIN (SELECT store_number, sku, any(available_real) AS available, any(days_of_supply) AS supply_days
                    FROM stock_coverage WHERE is_shortage = 1 AND available_real >= 0 GROUP BY store_number, sku) AS c
                    ON s.store_number = c.store_number AND s.sku = c.sku
                ORDER BY s.revenue_total DESC, s.product_name LIMIT 8"), 'выручка — за выбранный период, остаток — на дату последней выгрузки; отрицательные остатки сюда не входят, это ошибки учёта');
        }

        if (in_array('idle', $parts, true)) {
            // Один проход по запасам: итог по всем позициям считается окном вместе с самыми дорогими.
            $rows = $read("SELECT product_name, store, days_without_sales, round(value_at_cost, 2) AS cost_value,
                round(sum(value_at_cost) OVER (), 2) AS total_value, count() OVER () AS total_positions
                FROM stock_coverage WHERE store_number IS NOT NULL AND available_real > 0 AND days_without_sales >= 30{$filter}
                ORDER BY cost_value DESC NULLS LAST, product_name, store LIMIT 6");

            if ($rows === null) {
                $skipped[] = 'товары без продаж';
            } elseif ($rows !== []) {
                $add('Товары без продаж 30 дней и больше: всего', [['value_at_cost' => $rows[0]['total_value'] ?? null, 'positions' => $rows[0]['total_positions'] ?? null]]);
                $add('Товары без продаж 30 дней и больше: самые дорогие', array_map(static fn (array $row): array => [
                    'product_name' => $row['product_name'] ?? null, 'store' => $row['store'] ?? null,
                    'days_without_sales' => $row['days_without_sales'] ?? null, 'value_at_cost' => $row['cost_value'] ?? null,
                ], $rows), 'для скоропортящихся товаров такой срок скорее означает ошибку учёта остатка');
            }
        }

        if (in_array('writeoffs', $parts, true)) {
            $before = count($sections);
            $lost = "FROM writeoffs WHERE {$current}{$filter}";
            $add('Списания по видам', $read("SELECT operation, round(sum(amount), 2) AS amount_total {$lost}
                GROUP BY operation ORDER BY amount_total DESC, operation LIMIT 6"), '«Инвентаризация-недостача» — пропажа при пересчёте, а не порча');
            $add('Списания по магазинам', $read("SELECT store, round(sum(amount), 2) AS amount_total {$lost} AND store_number IS NOT NULL
                GROUP BY store ORDER BY amount_total DESC, store LIMIT 25"));
            $add('Списания по товарам', $read("SELECT product_name, round(sum(amount), 2) AS amount_total {$lost}
                GROUP BY product_name ORDER BY amount_total DESC, product_name LIMIT 6"));

            // Списания выгружаются отдельно от продаж и могут отставать: об этом человек должен знать.
            $last = count($sections) > $before ? ($read('SELECT max(date) AS last_date FROM writeoffs')[0]['last_date'] ?? null) : null;

            if (is_string($last) && $last < $window['end']) {
                $warnings[] = 'списания в базе есть только по '.NumberFormat::date($last, 'ru');
            }
        }

        if (in_array('weekdays', $parts, true)) {
            $add('По дням недели, в среднем за день', $read("SELECT toDayOfWeek(date) AS weekday, round(sum(revenue) / uniqExact(date), 2) AS revenue_per_day,
                round(uniqExact(document_id) / uniqExact(date), 0) AS receipts_per_day {$sales} GROUP BY weekday ORDER BY weekday"), '1 — понедельник, 7 — воскресенье');
        }

        return ['sections' => $sections, 'skipped' => $skipped, 'warnings' => $warnings, 'queries' => $queries];
    }

    /**
     * Итоги выбранного периода и периода сравнения в виде, который читают виджеты.
     *
     * @param  list<array{title: string, note: string|null, rows: list<array<string, scalar|null>>}>  $sections
     * @return array{array<string, int|float>|null, array<string, int|float>|null}
     */
    public static function periods(array $sections): array
    {
        $rows = [];

        foreach ($sections as $section) {
            if ($section['title'] === self::TOTALS) {
                $rows = array_column($section['rows'], null, 'period_name');
            }
        }

        $period = static fn (?array $row): ?array => $row === null ? null : [
            'turnover' => (float) ($row['revenue_total'] ?? 0),
            'receipts' => (int) ($row['receipts'] ?? 0),
            'per_receipt' => (float) ($row['avg_receipt'] ?? 0),
        ];

        return [$period($rows['выбранный период'] ?? null), $period($rows['период сравнения'] ?? null)];
    }

    /**
     * Изменения между периодами считает код: модели складывать и делить запрещено.
     *
     * @param  list<array<string, scalar|null>>  $totals
     * @return list<array<string, scalar|null>>
     */
    private function changes(array $totals): array
    {
        $byName = array_column($totals, null, 'period_name');
        $now = $byName['выбранный период'] ?? null;
        $before = $byName['период сравнения'] ?? null;

        if ($now === null || $before === null) {
            return [];
        }

        $change = ['period_name' => 'изменение в процентах'];

        foreach (['revenue_total', 'receipts', 'avg_receipt', 'lines_per_receipt'] as $key) {
            $change[$key] = (float) $before[$key] > 0 ? round(100 * ((float) $now[$key] - (float) $before[$key]) / (float) $before[$key], 2) : null;
        }

        return [$change];
    }

    /**
     * Разделы текстом для модели: числа записаны так, как их нужно повторить.
     *
     * @param  list<array{title: string, note: string|null, rows: list<array<string, scalar|null>>}>  $sections
     */
    public static function asText(array $sections, string $language): string
    {
        $blocks = [];

        foreach ($sections as $section) {
            $columns = array_keys($section['rows'][0]);
            $lines = ['## '.$section['title'].($section['note'] === null ? '' : ' ('.$section['note'].')')];
            $lines[] = implode(' | ', array_map(static fn (string $column): string => self::COLUMNS[$column] ?? $column, $columns));

            foreach ($section['rows'] as $row) {
                $lines[] = implode(' | ', array_map(static fn (string $column): string => self::cell($row[$column] ?? null, $language), $columns));
            }

            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks);
    }

    private static function cell(mixed $value, string $language): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (! is_numeric($value)) {
            return str_replace(['|', "\n", "\r"], ['/', ' ', ' '], (string) $value);
        }

        $number = (float) $value;
        $decimals = $number === round($number) ? 0 : 2;

        return NumberFormat::number($number, $decimals, $language, "\u{00A0}");
    }

    /**
     * @param  list<string>  $queries
     * @return list<array<string, scalar|null>>|null
     */
    private function read(string $sql, ?AccessScope $scope, array &$queries): ?array
    {
        try {
            $statement = $this->validator->validate($sql);
            $result = $this->executor->run($statement, $scope);
            $queries[] = $statement->sql;

            return $result->rows;
        } catch (UnsafeSqlException|SqlExecutionException|SqlAccessDeniedException|DataSourceUnavailableException $e) {
            Log::warning('SQL-чат: раздел фактов для рекомендации не получен', ['error' => $e->getMessage()]);

            return null;
        }
    }
}

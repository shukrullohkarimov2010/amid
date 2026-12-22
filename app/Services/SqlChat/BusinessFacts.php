<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Support\NumberFormat;
use Illuminate\Support\Facades\Log;

/**
 * Факты для рекомендации: код сам считает по отбору продажи, динамику, запас, списания и маржу.
 *
 * Каждый раздел — отдельный запрос под правами пользователя: раздел, который роли недоступен или не выполнился,
 * просто отсутствует и называется среди непроверенного. Модель рекомендации пишет только по этим строкам.
 */
final readonly class BusinessFacts
{
    public function __construct(private SqlValidator $validator, private SqlExecutor $executor) {}

    /**
     * @param  string  $filter  условия отбора вида ' AND …' по общим колонкам (store, category, product_name, unit)
     * @param  array{start: string, end: string, baseline: string|null, base_end: string|null}  $window
     * @return array{sections: list<array{title: string, note: string|null, rows: list<array<string, scalar|null>>}>, skipped: list<string>, queries: list<string>}
     */
    public function collect(string $filter, array $window, ?AccessScope $scope): array
    {
        $sections = [];
        $skipped = [];
        $queries = [];
        $add = function (string $title, string $sql, ?string $note = null) use (&$sections, &$skipped, &$queries, $scope): void {
            $rows = $this->read($sql, $scope, $queries);

            if ($rows === null) {
                $skipped[] = $title;
            } elseif ($rows !== []) {
                $sections[] = ['title' => $title, 'note' => $note, 'rows' => $rows];
            }
        };

        $current = "date >= '{$window['start']}' AND date <= '{$window['end']}'";
        $compare = $window['baseline'] !== null;
        $range = $compare ? "(({$current}) OR (date >= '{$window['baseline']}' AND date <= '{$window['base_end']}'))" : $current;
        $sales = "FROM sales WHERE day_complete = 1 AND {$current}{$filter}";
        $both = "FROM sales WHERE day_complete = 1 AND {$range}{$filter}";

        $totals = $this->read("SELECT if(date >= '{$window['start']}', 'выбранный период', 'период сравнения') AS period_name,
            round(sum(revenue), 2) AS revenue_total, uniqExact(document_id) AS receipts,
            round(sum(revenue) / nullIf(uniqExact(document_id), 0), 2) AS avg_receipt,
            round(count() / nullIf(uniqExact(document_id), 0), 2) AS lines_per_receipt,
            round(100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0), 2) AS margin_percent,
            round(100 * sumIf(revenue, cost_known = 0) / nullIf(sum(revenue), 0), 2) AS without_cost_percent
            {$both} GROUP BY period_name ORDER BY period_name", $scope, $queries);

        if ($totals === null) {
            $skipped[] = 'итоги продаж';
        } elseif ($totals !== []) {
            $sections[] = ['title' => 'Итоги продаж', 'note' => 'margin_percent — только по строкам с известной себестоимостью', 'rows' => [...$totals, ...$this->changes($totals)]];
        }

        if ($compare) {
            $categories = "SELECT category, round(sumIf(revenue, date >= '{$window['start']}'), 2) AS revenue_now,
                round(sumIf(revenue, date < '{$window['start']}'), 2) AS revenue_before, round(revenue_now - revenue_before, 2) AS difference
                {$both} GROUP BY category";
            $add('Категории с самым большим падением выручки', "{$categories} HAVING difference < 0 ORDER BY difference, category LIMIT 6");
            $add('Категории с самым большим ростом выручки', "{$categories} HAVING difference > 0 ORDER BY difference DESC, category LIMIT 4");
            $add('Магазины: изменение выручки', "SELECT store, round(sumIf(revenue, date >= '{$window['start']}'), 2) AS revenue_now,
                round(sumIf(revenue, date < '{$window['start']}'), 2) AS revenue_before, round(revenue_now - revenue_before, 2) AS difference
                {$both} AND store_number IS NOT NULL GROUP BY store ORDER BY difference, store LIMIT 25");
        }

        $add('Самые продаваемые товары', "SELECT product_name, round(sum(revenue), 2) AS revenue_total,
            round(100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0), 2) AS margin_percent
            {$sales} GROUP BY product_name ORDER BY revenue_total DESC, product_name LIMIT 8");
        $add('Крупные товары с маржой ниже 5 %', "SELECT product_name, round(sum(revenue), 2) AS revenue_total,
            round(100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0), 2) AS margin_percent
            {$sales} AND cost_known = 1 GROUP BY product_name HAVING margin_percent < 5 ORDER BY revenue_total DESC, product_name LIMIT 6");
        $add('Ходовые товары, которых мало на полке', "SELECT s.product_name AS product_name, s.store AS store, s.revenue_total AS revenue_total,
            round(c.available, 3) AS available, round(c.supply_days, 1) AS days_of_supply
            FROM (SELECT store_number, sku, any(store) AS store, any(product_name) AS product_name, round(sum(revenue), 2) AS revenue_total
                {$sales} AND store_number IS NOT NULL GROUP BY store_number, sku ORDER BY revenue_total DESC LIMIT 300) AS s
            INNER JOIN (SELECT store_number, sku, any(available_real) AS available, any(days_of_supply) AS supply_days
                FROM stock_coverage WHERE is_shortage = 1 AND available_real >= 0 GROUP BY store_number, sku) AS c
                ON s.store_number = c.store_number AND s.sku = c.sku
            ORDER BY s.revenue_total DESC, s.product_name LIMIT 8", 'выручка — за выбранный период, остаток — на дату последней выгрузки; отрицательные остатки сюда не входят, это ошибки учёта');
        $add('Товары без продаж 30 дней и больше: всего', "SELECT round(sum(value_at_cost), 2) AS value_at_cost, count() AS positions
            FROM stock_coverage WHERE store_number IS NOT NULL AND available_real > 0 AND days_without_sales >= 30{$filter}");
        $add('Товары без продаж 30 дней и больше: самые дорогие', "SELECT product_name, store, days_without_sales, round(value_at_cost, 2) AS value_at_cost
            FROM stock_coverage WHERE store_number IS NOT NULL AND available_real > 0 AND days_without_sales >= 30{$filter}
            ORDER BY value_at_cost DESC NULLS LAST, product_name, store LIMIT 6", 'для скоропортящихся товаров такой срок скорее означает ошибку учёта остатка');
        $add('Списания по видам', "SELECT operation, round(sum(amount), 2) AS amount_total FROM writeoffs WHERE {$current}{$filter}
            GROUP BY operation ORDER BY amount_total DESC, operation LIMIT 6", '«Инвентаризация-недостача» — пропажа при пересчёте, а не порча');
        $add('Списания по товарам', "SELECT product_name, round(sum(amount), 2) AS amount_total FROM writeoffs WHERE {$current}{$filter}
            GROUP BY product_name ORDER BY amount_total DESC, product_name LIMIT 6");
        $add('По дням недели, в среднем за день', "SELECT toDayOfWeek(date) AS weekday, round(sum(revenue) / uniqExact(date), 2) AS revenue_per_day,
            round(uniqExact(document_id) / uniqExact(date), 0) AS receipts_per_day {$sales} GROUP BY weekday ORDER BY weekday", '1 — понедельник, 7 — воскресенье');

        return ['sections' => $sections, 'skipped' => $skipped, 'queries' => $queries];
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
        $titles = [
            'period_name' => 'период', 'revenue_total' => 'выручка', 'receipts' => 'чеков', 'avg_receipt' => 'средний чек',
            'lines_per_receipt' => 'позиций в чеке', 'margin_percent' => 'маржа %', 'without_cost_percent' => 'выручка без себестоимости %',
            'category' => 'категория', 'revenue_now' => 'выручка сейчас', 'revenue_before' => 'выручка раньше', 'difference' => 'изменение',
            'store' => 'магазин', 'product_name' => 'товар', 'available' => 'остаток', 'days_of_supply' => 'дней запаса',
            'value_at_cost' => 'стоимость по себестоимости', 'positions' => 'позиций', 'days_without_sales' => 'дней без продаж',
            'operation' => 'вид списания', 'amount_total' => 'сумма', 'weekday' => 'день недели', 'revenue_per_day' => 'выручка в день',
            'receipts_per_day' => 'чеков в день',
        ];
        $blocks = [];

        foreach ($sections as $section) {
            $columns = array_keys($section['rows'][0]);
            $lines = ['## '.$section['title'].($section['note'] === null ? '' : ' ('.$section['note'].')')];
            $lines[] = implode(' | ', array_map(static fn (string $column): string => $titles[$column] ?? $column, $columns));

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

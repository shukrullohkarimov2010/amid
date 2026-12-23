<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Support\NumberFormat;

final class SalesAdviceWidgets
{
    /**
     * Восстановление старых консультаций только из сохранённых фактов, без повторного запроса в витрину.
     *
     * @param  array<string,mixed>|null  $meta
     * @return array<string,mixed>|null
     */
    public function forHistory(?array $meta): ?array
    {
        if (($meta['engine'] ?? null) !== 'sql' || ! empty($meta['widgets_hidden']) || ! empty($meta['widgets_replaced'])) {
            return $meta;
        }
        $data = $meta['tool_calls'][0]['result']['data'] ?? [];
        $widgets = $meta['widgets'] ?? [];
        if (count($widgets) < SqlWidgetBuilder::MIN_WIDGETS) {
            if (is_array($data['consultation'] ?? null)) {
                $meta['widgets'] = $this->build($data['consultation']);
            } elseif ($widgets !== []) {
                $meta['widgets'] = SqlWidgetBuilder::complete($widgets, $data);
            }
        }

        return $meta;
    }

    /**
     * @param  array<string,mixed>  $facts
     * @return list<array<string,mixed>>
     */
    public function build(array $facts): array
    {
        $widgets = [];
        $now = $facts['current'] ?? null;
        $before = $facts['previous'] ?? null;
        $goal = $facts['goal'] ?? 'sales';
        $period = $facts['period_text'] ?? '';
        $base = $facts['comparison_text'] ?? '';
        $metrics = match ($goal) {
            'basket' => ['per_receipt' => 'Сумма на чек по отбору', 'receipts' => 'Чеки с покупкой'],
            'margin' => ['turnover' => 'Выручка', 'missing_cost' => 'Строк без себестоимости'],
            default => ['turnover' => 'Выручка', 'receipts' => 'Чеки с покупкой'],
        };
        foreach ($metrics as $key => $title) {
            if (! is_numeric($now[$key] ?? null)) {
                continue;
            }
            $money = in_array($key, ['per_receipt', 'turnover'], true);
            $value = (float) $now[$key];
            if (is_numeric($before[$key] ?? null) && $before[$key] > 0 && $base !== '') {
                $previous = (float) $before[$key];
                $widgets[] = [
                    'type' => 'comparison', 'title' => $title, 'unit' => $money ? 'money' : 'count',
                    'before' => $previous, 'before_label' => $base,
                    'after' => $value, 'after_label' => $period,
                    'growth_percent' => round(100 * ($value - $previous) / $previous, 2),
                ];
            } else {
                $widgets[] = [
                    'type' => 'kpi', 'title' => $title, 'value' => $value,
                    'caption' => ($money ? 'сомони · ' : '').$period,
                ];
            }
        }

        if ($now === null) {
            $widgets[] = ['type' => 'empty', 'title' => 'Продажи за выбранный период', 'caption' => 'Нет строк продаж за полные дни. '.$period];
        }
        if (isset($facts['pair']['with_pct'], $facts['pair']['without_pct'], $facts['spot']['product_name'])) {
            $pair = $facts['pair'];
            $spot = $facts['spot'];
            $widgets[] = [
                'type' => 'bar', 'title' => 'Доля чеков с «'.$pair['product_name'].'», % · '.$spot['store'],
                'labels' => ['С товаром', 'Без товара'], 'label_field' => 'basket',
                'datasets' => [['label' => 'share', 'title' => $spot['product_name'].', %', 'unit' => 'percent', 'data' => [$pair['with_pct'], $pair['without_pct']]]],
            ];
        } elseif ($goal === 'price' && isset($facts['spot']['price_now'], $facts['spot']['unit'])) {
            $spot = $facts['spot'];
            $widgets[] = [
                'type' => 'kpi', 'title' => 'Средняя цена за '.$spot['unit'].', сомони', 'value' => (float) $spot['price_now'],
                'caption' => $spot['product_name'].' · '.$spot['store'].' · '.$period,
            ];
        }

        if (! empty($facts['products'])) {
            $products = $this->table('Продажи по товарам · '.$period, [
                'product_name' => 'Товар', 'sold' => 'Продано', 'unit' => 'Ед.', 'turnover' => 'Выручка',
            ] + (isset($facts['products'][0]['receipts']) ? ['receipts' => 'Чеков'] : []), $facts['products'], ['turnover' => 'money']);
            array_splice($widgets, 1, 0, [$products]);
        }

        if (! empty($facts['stock']) && (in_array($goal, ['sales', 'stock'], true) || $now === null)) {
            $rows = [];
            $dates = array_unique(array_column($facts['stock'], 'as_of'));
            $sameDate = count($dates) === 1;
            foreach ($facts['stock'] as $row) {
                $quantity = rtrim(rtrim(NumberFormat::number((float) $row['available'], 3, 'ru'), '0'), ',');
                $rows[] = [
                    'product' => $row['product_name'], 'store' => $row['store'],
                    'available' => $quantity.' '.$row['unit'].($sameDate ? '' : ' на '.NumberFormat::date($row['as_of'], 'ru')),
                    'check' => match (true) {
                        $row['available'] < 0 => 'Сверить учёт',
                        (bool) $row['is_shortage'] => 'Риск нехватки',
                        default => 'Без продаж '.$row['days_without_sales'].' дн. по '.NumberFormat::date($row['sales_through'], 'ru'),
                    },
                ];
            }
            $widgets[] = $this->table('Где проверить запас'.($sameDate ? ' · '.NumberFormat::date($dates[0], 'ru') : ''), [
                'product' => 'Товар', 'store' => 'Магазин', 'available' => 'Запас', 'check' => 'Проверка',
            ], $rows);
        }

        if ($now !== null) {
            $extra = [
                'per_receipt' => ['Сумма на чек по отбору', 'сомони'],
                'locations' => ['Точки с продажами', ''],
                'items' => ['Артикулы с продажами', ''],
                'pieces' => ['Продано в штуках', 'шт'],
                'weight' => ['Продано по весу', 'кг'],
            ];
            if (isset($now['missing_cost']) && (int) $now['missing_cost'] === 0) {
                $extra['known_profit'] = ['Валовая маржа', 'сомони'];
            }
            foreach (array_diff_key($extra, $metrics) as $key => [$title, $unit]) {
                if (! is_numeric($now[$key] ?? null) || (in_array($key, ['pieces', 'weight'], true) && (float) $now[$key] === 0.0)) {
                    continue;
                }
                $widgets[] = [
                    'type' => 'kpi', 'title' => $title, 'value' => (float) $now[$key],
                    'caption' => ($unit === '' ? '' : $unit.' · ').$period,
                ];
            }
            if (($now['missing_cost'] ?? 0) > 0 && $now['missing_cost'] <= ($now['sales_lines'] ?? 0)) {
                $widgets[] = [
                    'type' => 'doughnut', 'title' => 'Себестоимость в строках продаж',
                    'labels' => ['Известна', 'Не указана'], 'label_field' => 'cost_known',
                    'datasets' => [['label' => 'sales_lines', 'title' => 'Строки продаж', 'unit' => 'count',
                        'data' => [$now['sales_lines'] - $now['missing_cost'], (int) $now['missing_cost']]]],
                ];
            }
        }

        foreach ($facts['sections'] ?? [] as $section) {
            if ($section['title'] !== BusinessFacts::TOTALS) {
                $widgets[] = $this->sectionTable($section);
            }
        }

        $widgets = SqlWidgetBuilder::complete($widgets, ['period_text' => $period, 'view_titles' => $facts['view_titles'] ?? (empty($facts['stock']) ? ['Продажи'] : ['Продажи', 'Запасы'])]);

        return array_map(static fn (array $widget): array => $widget + ['currency' => 'сомони'], $widgets);
    }

    /**
     * Таблица с теми же строками, по которым написан совет: человек может проверить каждое число.
     *
     * @param  array{title: string, note: string|null, rows: list<array<string, scalar|null>>}  $section
     * @return array<string,mixed>
     */
    private function sectionTable(array $section): array
    {
        $columns = array_keys($section['rows'][0]);
        $days = [1 => 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];
        $rows = array_map(static function (array $row) use ($days): array {
            foreach ($row as $column => $value) {
                if ($column === 'weekday') {
                    $row[$column] = $days[(int) $value] ?? $value;
                } elseif (is_numeric($value) && ! in_array($column, ['product_name', 'category', 'store', 'operation'], true)) {
                    $row[$column] = $value + 0;
                }
            }

            return $row;
        }, $section['rows']);
        $titles = array_map(static fn (string $column): string => mb_ucfirst(BusinessFacts::COLUMNS[$column] ?? $column), $columns);
        $money = array_intersect($columns, ['revenue_total', 'revenue_now', 'revenue_before', 'difference', 'value_at_cost', 'amount_total', 'revenue_per_day', 'turnover', 'stock_cost']);

        $units = array_fill_keys($money, 'money') + array_fill_keys(array_intersect($columns, ['margin_percent']), 'percent');

        return $this->table($section['title'], array_combine($columns, $titles), $rows, $units);
    }

    /**
     * @param  array<string,string>  $titles
     * @param  list<array<string,scalar|null>>  $rows
     * @param  array<string,string>  $units
     * @return array<string,mixed>
     */
    private function table(string $title, array $titles, array $rows, array $units = []): array
    {
        return [
            'type' => 'table', 'title' => $title, 'columns' => array_keys($titles),
            'column_titles' => $titles, 'units' => $units, 'rows' => $rows, 'footer' => null,
        ];
    }
}

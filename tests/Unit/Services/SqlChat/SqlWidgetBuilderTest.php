<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\SqlWidgetBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Виджеты из таблицы результата: форма данных выбирает вид, валюта и период едут с каждым виджетом.
 */
final class SqlWidgetBuilderTest extends TestCase
{
    private const NOVEMBER = ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'];

    /**
     * @return array<string, ColumnMeaning>
     */
    private function meanings(): array
    {
        return [
            'day' => new ColumnMeaning('day', 'День', ColumnMeaning::DATE, null, null),
            'store' => new ColumnMeaning('store', 'Магазин', ColumnMeaning::LABEL, null, null),
            'matches_total' => new ColumnMeaning('matches_total', 'Всего магазинов', ColumnMeaning::COUNT, null, null),
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
            'quantity' => new ColumnMeaning('quantity', 'Количество', ColumnMeaning::QUANTITY, null, 'шт'),
            'share' => new ColumnMeaning('share', 'Доля', ColumnMeaning::PERCENT, null, '%'),
            'row_id' => new ColumnMeaning('row_id', 'Номер', ColumnMeaning::NUMBER, null, null),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $widgets
     * @return array<string, mixed>
     */
    private function first(array $widgets, string $type): array
    {
        foreach ($widgets as $widget) {
            if ($widget['type'] === $type) {
                return $widget;
            }
        }

        $this->fail('Нет виджета '.$type.': '.implode(', ', array_column($widgets, 'type')));
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, scalar|null>>  $rows
     */
    private function build(array $columns, array $rows, ?array $period = self::NOVEMBER): array
    {
        $types = array_map(fn (string $column): string => in_array($column, ['day'], true) ? 'Date' : (in_array($column, ['store'], true) ? 'String' : 'Float64'), $columns);
        $meanings = array_intersect_key($this->meanings(), array_flip($columns));

        return (new SqlWidgetBuilder)->build(new SqlResult($columns, $types, $rows, 0.1, false), $meanings, $period, '2026-12-10');
    }

    public function test_rankings_have_a_separate_total_and_no_repeated_count_in_the_chart_or_table(): void
    {
        $rows = [['store' => 'Центр', 'revenue' => 105, 'matches_total' => 55], ['store' => 'Юг', 'revenue' => 80, 'matches_total' => 55]];
        $widgets = $this->build(array_keys($rows[0]), $rows);
        $this->assertSame('Всего магазинов', $widgets[0]['title']);
        $this->assertSame(55, $widgets[0]['value']);
        $this->assertSame([105.0, 80.0], $widgets[1]['datasets'][0]['data']);
        $this->assertSame(['store', 'revenue'], $widgets[array_key_last($widgets)]['columns']);
        $rows[1]['matches_total'] = 43;
        $this->assertNull((new SqlResult(array_keys($rows[0]), [], $rows, 0.1, false))->matchesTotal());
    }

    public function test_one_value_is_a_card_with_unit_and_period_and_the_table_follows(): void
    {
        $widgets = $this->build(['revenue'], [['revenue' => '114143306.481']]);

        $this->assertCount(3, $widgets);
        $this->assertSame('Условия расчёта', $widgets[2]['title']);
        $this->assertSame('table', $widgets[1]['type']);
        $this->assertSame('kpi', $widgets[0]['type']);
        $this->assertSame('Выручка', $widgets[0]['title']);
        $this->assertSame(114143306.48, $widgets[0]['value']);
        $this->assertSame('сомони · 01.11.2026 – 30.11.2026', $widgets[0]['caption']);
        $this->assertSame('сомони', $widgets[0]['currency']);
        $this->assertSame(['start' => '2026-11-01', 'end' => '2026-11-30', 'label' => 'ноябрь 2026', 'data_first' => null, 'data_last' => '2026-12-10'], $widgets[0]['period']);
    }

    public function test_several_values_of_one_row_do_not_share_a_misleading_period_caption(): void
    {
        $widgets = $this->build(['revenue', 'quantity'], [['revenue' => 100, 'quantity' => 5]], ['start' => '2026-10-01', 'end' => '2026-11-30', 'named' => null]);

        $this->assertSame('kpi', $widgets[0]['type']);
        $this->assertSame('сомони', $widgets[0]['caption']);
        $this->assertSame('шт', $widgets[1]['caption']);
        $this->assertSame('table', $widgets[2]['type']);
    }

    public function test_a_percent_card_has_the_percent_unit_and_no_currency_in_its_caption(): void
    {
        $widgets = $this->build(['share'], [['share' => 17.5]], null);

        $this->assertSame('%', $widgets[0]['unit']);
        $this->assertArrayNotHasKey('period', $widgets[0]);
    }

    public function test_a_date_and_a_number_make_a_line_in_time_order_with_readable_dates(): void
    {
        $widgets = $this->build(['day', 'revenue'], [
            ['day' => '2026-11-03', 'revenue' => 30],
            ['day' => '2026-11-01', 'revenue' => 10],
            ['day' => '2026-11-02', 'revenue' => 20],
        ]);

        $this->assertSame(['trend-badge', 'line', 'stat-summary', 'table'], array_column($widgets, 'type'));
        $this->assertTrue($widgets[1]['label_is_time']);
        $this->assertSame(['01.11.2026', '02.11.2026', '03.11.2026'], $widgets[1]['labels']);
        $this->assertSame([10.0, 20.0, 30.0], $widgets[1]['datasets'][0]['data']);
        $this->assertSame('money', $widgets[1]['datasets'][0]['unit']);
        $this->assertSame(20.0, $widgets[2]['mean']);
    }

    public function test_months_on_the_first_day_are_named_as_months(): void
    {
        $widgets = $this->build(['day', 'revenue'], [['day' => '2026-10-01', 'revenue' => 1], ['day' => '2026-11-01', 'revenue' => 2], ['day' => '2026-12-01', 'revenue' => 3]]);

        $this->assertSame(['октябрь 2026', 'ноябрь 2026', 'декабрь 2026'], $this->first($widgets, 'line')['labels']);
    }

    public function test_a_category_and_a_number_make_bars_sorted_by_value_and_cut_to_fifteen(): void
    {
        $rows = [];

        for ($i = 1; $i <= 20; $i++) {
            $rows[] = ['store' => 'Амид-'.$i, 'revenue' => ($i * 7) % 20 + $i];
        }

        $widgets = $this->build(['store', 'revenue'], $rows);

        $this->assertSame('hbar', $widgets[0]['type']);
        $this->assertCount(15, $widgets[0]['labels']);
        $data = $widgets[0]['datasets'][0]['data'];
        $sorted = $data;
        rsort($sorted);
        $this->assertSame($sorted, $data);
        $this->assertStringContainsString('первые 15 из 20', $widgets[0]['title']);
        $this->assertCount(20, end($widgets)['rows']);
    }

    public function test_an_already_ranked_result_keeps_its_order(): void
    {
        $widgets = $this->build(['store', 'revenue'], [['store' => 'А', 'revenue' => 1], ['store' => 'Б', 'revenue' => 2], ['store' => 'В', 'revenue' => 3]]);

        $this->assertSame(['А', 'Б', 'В'], $widgets[0]['labels']);
    }

    public function test_money_and_quantity_are_never_drawn_on_one_chart(): void
    {
        $widgets = $this->build(['store', 'revenue', 'quantity'], [['store' => 'А', 'revenue' => 10, 'quantity' => 3], ['store' => 'Б', 'revenue' => 20, 'quantity' => 4]]);
        $charts = array_values(array_filter($widgets, static fn (array $widget): bool => isset($widget['datasets'])));

        $this->assertCount(2, $charts);
        $this->assertSame(['revenue'], array_column($charts[0]['datasets'], 'label'));
        $this->assertSame(['quantity'], array_column($charts[1]['datasets'], 'label'));
    }

    public function test_shares_that_make_a_whole_are_a_ring_and_other_percents_are_bars(): void
    {
        $ring = $this->build(['store', 'share'], [['store' => 'А', 'share' => 60.0], ['store' => 'Б', 'share' => 40.0]]);
        $bars = $this->build(['store', 'share'], [['store' => 'А', 'share' => 12.0], ['store' => 'Б', 'share' => 8.0]]);

        $this->assertSame('doughnut', $ring[0]['type']);
        $this->assertNotSame('doughnut', $bars[0]['type']);
    }

    public function test_service_columns_are_hidden_and_no_margin_appears_unasked(): void
    {
        $widgets = $this->build(['row_id', 'store', 'revenue'], [['row_id' => 1, 'store' => 'А', 'revenue' => 5], ['row_id' => 2, 'store' => 'Б', 'revenue' => 6]]);
        $table = end($widgets);

        $this->assertSame(['store', 'revenue'], $table['columns']);
        $this->assertSame(['revenue' => 'money'], $table['units']);
        $this->assertStringNotContainsString('Маржа', (string) json_encode($widgets, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_zero_one_flag_column_is_not_drawn_or_listed(): void
    {
        $meanings = [
            'day' => new ColumnMeaning('day', 'День', ColumnMeaning::DATE, null, null),
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
            'complete_day' => new ColumnMeaning('complete_day', 'День загружен', ColumnMeaning::NUMBER, null, null),
            'whole' => new ColumnMeaning('whole', 'Целиком', ColumnMeaning::NUMBER, null, null),
        ];
        $rows = [
            ['day' => '2026-12-08', 'revenue' => 10, 'complete_day' => 1, 'whole' => 1],
            ['day' => '2026-12-09', 'revenue' => 20, 'complete_day' => 1, 'whole' => 1],
            ['day' => '2026-12-10', 'revenue' => 5, 'complete_day' => 0, 'whole' => 0],
        ];
        $widgets = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), ['Date', 'Float64', 'UInt8', 'UInt8'], $rows, 0.1, false), $meanings, null, null);

        $this->assertSame(['revenue'], array_column($this->first($widgets, 'line')['datasets'], 'label'));
        $this->assertSame(['day', 'revenue'], end($widgets)['columns']);
    }

    public function test_a_text_zero_one_flag_does_not_stop_the_time_chart(): void
    {
        $meanings = [
            'day' => new ColumnMeaning('day', 'День', ColumnMeaning::DATE, null, null),
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
            'day_status' => new ColumnMeaning('day_status', 'Статус', ColumnMeaning::LABEL, null, null),
        ];
        $rows = [['day' => '2026-12-08', 'revenue' => 10, 'day_status' => '1'], ['day' => '2026-12-09', 'revenue' => 20, 'day_status' => '1'], ['day' => '2026-12-10', 'revenue' => 5, 'day_status' => '0']];
        $widgets = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), ['Date', 'Float64', 'String'], $rows, 0.1, false), $meanings, null, null);

        $this->assertContains('line', array_column($widgets, 'type'));
        $this->assertSame(['day', 'revenue'], end($widgets)['columns']);
    }

    public function test_all_three_measures_have_their_own_chart_and_range(): void
    {
        $widgets = $this->build(['store', 'revenue', 'quantity', 'share'], [['store' => 'А', 'revenue' => 10, 'quantity' => 3, 'share' => 5], ['store' => 'Б', 'revenue' => 20, 'quantity' => 4, 'share' => 7]]);

        $this->assertCount(7, $widgets);

        foreach ($widgets as $widget) {
            if (isset($widget['datasets'])) {
                $this->assertArrayHasKey('max_slices', $widget);
                $this->assertArrayHasKey('max_rows', $widget);
            }
        }
    }

    public function test_a_wide_result_stops_at_eighteen_widgets_including_the_table(): void
    {
        $meanings = [];
        $row = [];
        foreach (range(1, 24) as $i) {
            $key = 'metric_'.$i;
            $meanings[$key] = new ColumnMeaning($key, 'Показатель '.$i, ColumnMeaning::COUNT, null, null);
            $row[$key] = $i;
        }
        $builder = new SqlWidgetBuilder;
        $cards = $builder->build(new SqlResult(array_keys($row), [], [$row], 0.1, false), $meanings, null, null);
        $this->assertCount(18, $cards);
        $this->assertSame('table', $cards[17]['type']);
        $this->assertSame(17.0, $cards[16]['value']);
        $this->assertSame(24.0, $cards[17]['rows'][0]['metric_24']);

        $meanings['store'] = $this->meanings()['store'];
        $rows = [['store' => 'А'] + $row, ['store' => 'Б'] + array_map(static fn (int $value): int => $value + 1, $row)];
        $charts = $builder->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, null);
        $this->assertCount(18, $charts);
        $this->assertSame('table', $charts[17]['type']);
    }

    public function test_multiple_dimensions_can_be_charted_without_combining_rows_or_units(): void
    {
        $meanings = [
            'product_name' => new ColumnMeaning('product_name', 'Товар', ColumnMeaning::LABEL, null, null),
            'unit' => new ColumnMeaning('unit', 'Единица', ColumnMeaning::LABEL, null, null),
            'sold' => new ColumnMeaning('sold', 'Количество', ColumnMeaning::QUANTITY, null, null),
            'revenue' => $this->meanings()['revenue'],
        ];
        $rows = [
            ['product_name' => 'Сыр', 'unit' => 'кг', 'sold' => 0.062, 'revenue' => 3],
            ['product_name' => 'Молоко', 'unit' => 'шт', 'sold' => 1, 'revenue' => 9],
        ];
        $panel = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, null);
        $this->assertSame(['bar', 'range', 'table'], array_column($panel, 'type'));
        $this->assertSame(['Сыр', 'Молоко'], $panel[0]['labels']);
        $this->assertSame(['revenue'], array_column($panel[0]['datasets'], 'label'));
        $this->assertSame(0.062, $panel[2]['rows'][0]['sold']);
    }

    public function test_a_quantity_in_two_units_gets_a_chart_for_each_unit_first(): void
    {
        $meanings = [
            'product_name' => new ColumnMeaning('product_name', 'Товар', ColumnMeaning::LABEL, null, null),
            'unit' => new ColumnMeaning('unit', 'Единица', ColumnMeaning::LABEL, null, null),
            'sold' => new ColumnMeaning('sold', 'Количество', ColumnMeaning::QUANTITY, null, null),
            'revenue' => $this->meanings()['revenue'],
        ];
        $rows = [
            ['product_name' => 'Банан', 'unit' => 'кг', 'sold' => 90.5, 'revenue' => 30],
            ['product_name' => 'Лук', 'unit' => 'кг', 'sold' => 40.25, 'revenue' => 10],
            ['product_name' => 'Кола', 'unit' => 'шт', 'sold' => 70, 'revenue' => 50],
            ['product_name' => 'Хлеб', 'unit' => 'шт', 'sold' => 20, 'revenue' => 5],
        ];
        $result = new SqlResult(array_keys($meanings), [], $rows, 0.1, false);
        $panel = (new SqlWidgetBuilder)->build($result, $meanings, null, null, question: 'что берут больше всего по количеству');
        $other = (new SqlWidgetBuilder)->build($result, $meanings, null, null, question: 'что заказать в первую очередь');

        $ranked = (new SqlWidgetBuilder)->build($result, $meanings, null, null, question: 'а в магазине 3?',
            query: new ValidatedSql('SELECT unit, product_name, sum ( quantity ) AS sold FROM sales GROUP BY unit, product_name ORDER BY sum ( quantity ) DESC LIMIT 200', ['sales'], [], 200));
        $this->assertSame('Количество, кг · товар', $ranked[0]['title']);
        $this->assertStringNotContainsString('Количество', $other[0]['title']);
        $this->assertContains('Количество, шт · товар', array_column($other, 'title'));
        $this->assertSame('Количество, кг · товар', $panel[0]['title']);
        $this->assertSame(['Банан', 'Лук'], $panel[0]['labels']);
        $this->assertSame([90.5, 40.25], $panel[0]['datasets'][0]['data']);
        $this->assertSame('Количество, шт · товар', $panel[1]['title']);
        $this->assertSame([70.0, 20.0], $panel[1]['datasets'][0]['data']);
        $this->assertSame('table', end($panel)['type']);
    }

    public function test_a_place_in_the_ranking_is_not_part_of_the_chart_label(): void
    {
        $meanings = [
            'place' => new ColumnMeaning('place', 'Место', ColumnMeaning::LABEL, null, null),
            'product_name' => new ColumnMeaning('product_name', 'Товар', ColumnMeaning::LABEL, null, null),
            'revenue' => $this->meanings()['revenue'],
        ];
        $rows = [['place' => '1', 'product_name' => 'Банан', 'revenue' => 30], ['place' => '2', 'product_name' => 'Лук', 'revenue' => 10]];
        $panel = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, null);

        $this->assertSame(['Банан', 'Лук'], $panel[0]['labels']);
        $this->assertStringNotContainsString('место', $panel[0]['title']);
    }

    public function test_weight_is_graphed_instead_of_an_all_zero_pieces_column(): void
    {
        $meanings = [
            'store' => $this->meanings()['store'],
            'revenue' => $this->meanings()['revenue'],
            'quantity' => $this->meanings()['quantity'],
            'weight' => new ColumnMeaning('weight', 'Вес', ColumnMeaning::QUANTITY, null, 'кг'),
        ];
        $rows = [
            ['store' => 'А', 'revenue' => 35, 'quantity' => 0, 'weight' => 1.5],
            ['store' => 'Б', 'revenue' => 20, 'quantity' => 0, 'weight' => null],
        ];
        $panel = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, null);
        $this->assertSame('weight', $panel[1]['datasets'][0]['label']);
        $this->assertSame([1.5, null], $panel[1]['datasets'][0]['data']);
        $this->assertSame(0.0, end($panel)['rows'][0]['quantity']);
    }

    public function test_product_and_store_labels_stay_together_on_a_chart(): void
    {
        $meanings = [
            'sku' => new ColumnMeaning('sku', 'Артикул', ColumnMeaning::LABEL, null, null),
            'product_name' => new ColumnMeaning('product_name', 'Товар', ColumnMeaning::LABEL, null, null),
            'store' => $this->meanings()['store'],
            'revenue' => $this->meanings()['revenue'],
        ];
        $rows = [
            ['sku' => '001', 'product_name' => 'Сыр', 'store' => 'Амид-1', 'revenue' => 35],
            ['sku' => '002', 'product_name' => 'Хлеб', 'store' => 'Амид-2', 'revenue' => 20],
        ];
        $panel = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, null);
        $this->assertSame(['Сыр · Амид-1', 'Хлеб · Амид-2'], $panel[0]['labels']);
        $this->assertSame('001', end($panel)['rows'][0]['sku']);
    }

    public function test_text_lists_and_unlabelled_numeric_results_get_a_count_and_a_table(): void
    {
        $this->assertSame(['kpi', 'table', 'table'], array_column($this->build(['store'], [['store' => 'А'], ['store' => 'Б']]), 'type'));
        $this->assertSame(['kpi', 'table', 'table'], array_column($this->build(['quantity'], [['quantity' => 3], ['quantity' => 4]]), 'type'));
        $this->assertSame(['kpi', 'empty', 'table'], array_column($this->build(['row_id'], [['row_id' => 18]]), 'type'));
    }

    public function test_an_empty_result_describes_the_search_and_next_step_without_zero_sales(): void
    {
        $widgets = $this->build(['revenue'], []);

        $this->assertSame('empty', $widgets[0]['type']);
        $this->assertCount(3, $widgets);
        $this->assertSame('Следующий шаг', $widgets[1]['title']);
        $this->assertSame([], array_column($widgets, 'value'));
        $this->assertSame('сомони', $widgets[0]['currency']);
        $this->assertSame('2026-11-01', $widgets[0]['period']['start']);
    }
}

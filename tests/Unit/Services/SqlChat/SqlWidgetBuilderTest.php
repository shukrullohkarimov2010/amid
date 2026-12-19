<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\Contracts\SqlResult;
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
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
            'quantity' => new ColumnMeaning('quantity', 'Количество', ColumnMeaning::QUANTITY, null, 'шт'),
            'share' => new ColumnMeaning('share', 'Доля', ColumnMeaning::PERCENT, null, '%'),
            'row_id' => new ColumnMeaning('row_id', 'Номер', ColumnMeaning::NUMBER, null, null),
        ];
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

    public function test_one_value_is_a_card_with_unit_and_period_and_the_table_follows(): void
    {
        $widgets = $this->build(['revenue'], [['revenue' => '114143306.481']]);

        $this->assertCount(2, $widgets);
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

        $this->assertSame('line', $widgets[0]['type']);
        $this->assertTrue($widgets[0]['label_is_time']);
        $this->assertSame(['01.11.2026', '02.11.2026', '03.11.2026'], $widgets[0]['labels']);
        $this->assertSame([10.0, 20.0, 30.0], $widgets[0]['datasets'][0]['data']);
        $this->assertSame('money', $widgets[0]['datasets'][0]['unit']);
        $this->assertSame('table', $widgets[1]['type']);
    }

    public function test_months_on_the_first_day_are_named_as_months(): void
    {
        $widgets = $this->build(['day', 'revenue'], [['day' => '2026-10-01', 'revenue' => 1], ['day' => '2026-11-01', 'revenue' => 2], ['day' => '2026-12-01', 'revenue' => 3]]);

        $this->assertSame(['октябрь 2026', 'ноябрь 2026', 'декабрь 2026'], $widgets[0]['labels']);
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
        $this->assertCount(20, $widgets[1]['rows']);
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

        $this->assertSame(['revenue'], array_column($widgets[0]['datasets'], 'label'));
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

        $this->assertSame('line', $widgets[0]['type']);
        $this->assertSame(['day', 'revenue'], end($widgets)['columns']);
    }

    public function test_no_more_than_four_widgets_and_every_chart_carries_its_limits(): void
    {
        $widgets = $this->build(['store', 'revenue', 'quantity', 'share'], [['store' => 'А', 'revenue' => 10, 'quantity' => 3, 'share' => 5], ['store' => 'Б', 'revenue' => 20, 'quantity' => 4, 'share' => 7]]);

        $this->assertLessThanOrEqual(4, count($widgets));

        foreach ($widgets as $widget) {
            if (isset($widget['datasets'])) {
                $this->assertArrayHasKey('max_slices', $widget);
                $this->assertArrayHasKey('max_rows', $widget);
            }
        }
    }

    public function test_an_empty_result_is_one_empty_card_with_currency_and_period(): void
    {
        $widgets = $this->build(['revenue'], []);

        $this->assertSame('empty', $widgets[0]['type']);
        $this->assertSame('сомони', $widgets[0]['currency']);
        $this->assertSame('2026-11-01', $widgets[0]['period']['start']);
    }
}

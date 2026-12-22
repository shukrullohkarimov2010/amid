<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\SqlWidgetBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Профессиональные виджеты панели: набор зависит от формы данных, а доли и итоги — только по полной выдаче.
 */
final class SqlAnalyticsWidgetsTest extends TestCase
{
    /**
     * @param  array<string, ColumnMeaning>  $meanings
     * @param  list<array<string, scalar|null>>  $rows
     * @param  array{start: string, end: string, named: string|null}|null  $period
     * @return list<array<string, mixed>>
     */
    private function build(array $meanings, array $rows, ?string $question = null, int $limit = 1000, ?array $period = null, array $context = []): array
    {
        $query = new ValidatedSql('SELECT x FROM sales LIMIT '.$limit, ['sales'], [], $limit);

        return (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, $period, '2026-12-10', 'сомони', null, $context, $question, $query);
    }

    /** @return array<string, ColumnMeaning> */
    private function ranking(): array
    {
        return [
            'category' => new ColumnMeaning('category', 'Категория', ColumnMeaning::LABEL, null, null),
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
            'receipts' => new ColumnMeaning('receipts', 'Чеков', ColumnMeaning::COUNT, null, null),
        ];
    }

    /** @return list<array<string, scalar|null>> */
    private function categories(int $count = 9): array
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['category' => 'Категория '.($i + 1), 'revenue' => 1000 - $i * 90 + ($i === 0 ? 2000 : 0), 'receipts' => 500 - $i * 31 + $i * $i];
        }

        return $rows;
    }

    public function test_a_complete_ranking_gets_analytical_widgets_without_internal_names(): void
    {
        $widgets = $this->build($this->ranking(), $this->categories());
        $types = array_column($widgets, 'type');

        foreach (['hbar', 'stat-summary', 'top-list', 'treemap', 'pareto', 'quadrant', 'table'] as $type) {
            $this->assertContains($type, $types);
        }
        $this->assertNotContains('range', $types);
        $this->assertDoesNotMatchRegularExpression('/avg_m\d|"m\d"/', (string) json_encode($widgets, JSON_UNESCAPED_UNICODE));
        $this->assertSame('money', $widgets[array_search('stat-summary', $types, true)]['unit']);
    }

    public function test_a_top_n_result_gets_no_shares_or_totals(): void
    {
        $widgets = $this->build($this->ranking(), $this->categories(), null, 9);
        $types = array_column($widgets, 'type');

        $this->assertContains('top-list', $types);
        foreach (['stat-summary', 'share-bar', 'treemap', 'pareto', 'abc-classes'] as $type) {
            $this->assertNotContains($type, $types);
        }
    }

    public function test_receipts_by_category_are_not_parts_of_a_whole(): void
    {
        $meanings = $this->ranking();
        unset($meanings['revenue']);
        $rows = array_map(static fn (array $row): array => ['category' => $row['category'], 'receipts' => $row['receipts']], $this->categories());
        $types = array_column($this->build($meanings, $rows), 'type');

        $this->assertContains('top-list', $types);
        foreach (['share-bar', 'treemap', 'pareto'] as $type) {
            $this->assertNotContains($type, $types);
        }
    }

    public function test_a_requested_pie_of_many_parts_keeps_five_and_the_rest(): void
    {
        $widgets = $this->build($this->ranking(), $this->categories(), 'Покажи круговую диаграмму выручки по категориям');
        $pie = $widgets[0];

        $this->assertSame('pie', $pie['type']);
        $this->assertCount(6, $pie['labels']);
        $this->assertSame('Прочее (4)', $pie['labels'][5]);
        $this->assertEquals(array_sum(array_column($this->categories(), 'revenue')), array_sum($pie['datasets'][0]['data']));
        $this->assertNotContains('share-bar', array_column($widgets, 'type'));
    }

    public function test_an_unfit_requested_type_is_explained_under_the_chart(): void
    {
        $widgets = $this->build($this->ranking(), $this->categories(), 'Нарисуй линейный график выручки по категориям');

        $this->assertSame('hbar', $widgets[0]['type']);
        $this->assertStringContainsString('линейный график', $widgets[0]['partial_note']);
    }

    public function test_daily_series_gets_rhythm_widgets_with_russian_dates(): void
    {
        $meanings = [
            'date' => new ColumnMeaning('date', 'Дата', ColumnMeaning::DATE, null, null),
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
        ];
        $rows = [];
        for ($i = 1; $i <= 30; $i++) {
            $rows[] = ['date' => sprintf('2026-11-%02d', $i), 'revenue' => 1000 + ($i % 7) * 100 + $i];
        }

        $widgets = $this->build($meanings, $rows);
        $types = array_column($widgets, 'type');

        foreach (['trend-badge', 'line', 'stat-summary', 'extremes', 'moving-average', 'weekday-profile', 'calendar-heatmap', 'table'] as $type) {
            $this->assertContains($type, $types);
        }
        $calendar = $widgets[array_search('calendar-heatmap', $types, true)];
        $this->assertSame('2026-11-01', $calendar['days'][0]['date']);
        $this->assertStringNotContainsString('2026-11-', (string) json_encode($widgets[array_search('extremes', $types, true)], JSON_UNESCAPED_UNICODE));
    }

    public function test_an_unfinished_month_is_marked_and_does_not_make_a_fake_drop(): void
    {
        $meanings = [
            'month' => new ColumnMeaning('month', 'Месяц', ColumnMeaning::DATE, null, null),
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
        ];
        $rows = [['month' => '2026-09-01', 'revenue' => 100], ['month' => '2026-10-01', 'revenue' => 110], ['month' => '2026-11-01', 'revenue' => 120], ['month' => '2026-12-01', 'revenue' => 30]];

        $widgets = $this->build($meanings, $rows);
        $types = array_column($widgets, 'type');
        $line = $widgets[array_search('line', $types, true)];

        $this->assertSame(['декабрь 2026'], $line['partial_labels']);
        $this->assertSame(20.0, (float) $widgets[array_search('trend-badge', $types, true)]['value']);

        // Данные начались в середине сентября: он тоже неполный, и рост считается от октября.
        $widgets = $this->build($meanings, $rows, context: ['data_first_available_date' => '2026-09-07']);
        $types = array_column($widgets, 'type');

        $this->assertSame(['сентябрь 2026', 'декабрь 2026'], $widgets[array_search('line', $types, true)]['partial_labels']);
        $this->assertNotContains('trend-badge', $types);
    }

    public function test_zero_piece_card_is_not_shown_next_to_kilograms(): void
    {
        $meanings = [
            'weight' => new ColumnMeaning('weight', 'Продано весового', ColumnMeaning::QUANTITY, null, 'кг'),
            'pieces' => new ColumnMeaning('pieces', 'Продано штучного', ColumnMeaning::QUANTITY, null, 'шт'),
            'total' => new ColumnMeaning('total', 'Продано весового', ColumnMeaning::QUANTITY, null, 'кг'),
        ];
        $widgets = $this->build($meanings, [['weight' => 0.148, 'pieces' => 0, 'total' => 0.148]]);

        $this->assertSame(['Продано весового'], array_column(array_filter($widgets, static fn (array $widget): bool => $widget['type'] === 'kpi'), 'title'));
    }

    public function test_hours_keep_the_order_of_the_day_and_are_all_shown(): void
    {
        $meanings = [
            'hour' => new ColumnMeaning('hour', 'Час', ColumnMeaning::LABEL, null, null),
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
        ];
        // Пик вечером: по убыванию выручки порядок суток был бы потерян.
        $rows = array_map(static fn (int $hour): array => ['hour' => $hour, 'revenue' => $hour === 17 ? 9000 : 100 + $hour * 10], range(7, 23));

        $widgets = $this->build($meanings, array_reverse($rows));
        $types = array_column($widgets, 'type');
        $chart = $widgets[array_search('bar', $types, true)];

        $this->assertCount(17, $chart['labels']);
        $this->assertSame(['07:00', '08:00'], array_slice($chart['labels'], 0, 2));
        $this->assertSame('23:00', $chart['labels'][16]);
        $this->assertNotContains('hbar', $types);
        $this->assertContains('top-list', $types);
        foreach (['pareto', 'abc-classes', 'treemap'] as $type) {
            $this->assertNotContains($type, $types);
        }
    }

    public function test_a_total_repeated_in_every_row_is_one_card_not_a_chart_of_equal_bars(): void
    {
        $meanings = [
            'product_name' => new ColumnMeaning('product_name', 'Товар', ColumnMeaning::LABEL, null, null),
            'available' => new ColumnMeaning('available', 'Остаток', ColumnMeaning::QUANTITY, null, 'кг'),
            'negative_total' => new ColumnMeaning('negative_total', 'С отрицательным остатком', ColumnMeaning::COUNT, null, null),
        ];
        $rows = [['product_name' => 'Сыр', 'available' => 1.5, 'negative_total' => 56], ['product_name' => 'Масло', 'available' => 0.5, 'negative_total' => 56]];
        $sql = 'SELECT product_name, available_real AS available, countIf(available_real < 0) OVER () AS negative_total FROM stock_coverage LIMIT 200';

        $widgets = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, '2026-12-10', query: new ValidatedSql($sql, ['stock_coverage'], [], 200));

        $cards = array_values(array_filter($widgets, static fn (array $widget): bool => $widget['type'] === 'kpi'));
        $this->assertSame(['С отрицательным остатком'], array_column($cards, 'title'));
        $table = $widgets[array_search('table', array_column($widgets, 'type'), true)];
        $this->assertSame(['product_name', 'available'], $table['columns']);
        foreach ($widgets as $widget) {
            foreach ($widget['datasets'] ?? [] as $dataset) {
                $this->assertNotSame([56.0, 56.0], array_map('floatval', $dataset['data']));
            }
        }
    }

    public function test_a_list_of_goods_in_mixed_units_is_counted_by_category(): void
    {
        $meanings = [
            'product_name' => new ColumnMeaning('product_name', 'Товар', ColumnMeaning::LABEL, null, null),
            'category' => new ColumnMeaning('category', 'Категория', ColumnMeaning::LABEL, null, null),
            'unit' => new ColumnMeaning('unit', 'Единица', ColumnMeaning::LABEL, null, null),
            'available' => new ColumnMeaning('available', 'Остаток', ColumnMeaning::QUANTITY, null, null),
        ];
        $rows = array_map(static fn (int $i): array => ['product_name' => 'Товар '.$i, 'category' => $i < 5 ? 'Торты' : 'Соления', 'unit' => $i % 2 === 0 ? 'шт' : 'кг', 'available' => -1], range(1, 8));

        $widgets = $this->build($meanings, $rows);
        $chart = $widgets[array_search('hbar', array_column($widgets, 'type'), true)];

        $this->assertSame('Категория: сколько позиций', $chart['title']);
        $this->assertSame(['Торты', 'Соления'], $chart['labels']);
        $this->assertSame([4, 4], $chart['datasets'][0]['data']);
    }

    public function test_a_place_in_the_ranking_is_not_drawn_as_a_value(): void
    {
        $meanings = [
            'place' => new ColumnMeaning('place', 'Место', ColumnMeaning::NUMBER, null, null),
            'product' => new ColumnMeaning('product', 'Товар', ColumnMeaning::LABEL, null, null),
            'revenue' => new ColumnMeaning('revenue', 'Выручка', ColumnMeaning::MONEY, 'сомони', null),
        ];
        $rows = [['place' => 1, 'product' => 'Банан', 'revenue' => 30.0], ['place' => 2, 'product' => 'Нон', 'revenue' => 20.0], ['place' => 3, 'product' => 'Молоко', 'revenue' => 10.0]];
        $widgets = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, '2026-12-10');

        $drawn = array_merge(...array_map(static fn (array $widget): array => array_column($widget['datasets'] ?? [], 'title'), $widgets));

        $this->assertContains('Выручка', $drawn);
        $this->assertNotContains('Место', $drawn);
    }
}

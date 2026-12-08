<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Charts\TopicWidgets;
use App\Services\Charts\WidgetBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Виджеты, привязанные к теме запроса.
 *
 * Каждый проверяется в обе стороны: строится там, где тема совпала, и молчит
 * там, где совпала только форма. Полукруг «доля вернувшихся» по проценту
 * роста, воронка из пересекающихся групп или матрица ABC × XYZ по чужому
 * ответу — виджет, чья тема не совпала с вопросом, сообщает то, чего нет.
 */
class TopicWidgetsTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<int, ToolCall>
     */
    private function calls(array $data, bool $success = true): array
    {
        return [new ToolCall(id: '1', name: 'tool', arguments: [], result: ['success' => $success, 'data' => $data])];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, mixed>>
     */
    private function topical(array $data): array
    {
        return array_column((new TopicWidgets)->fromToolCalls($this->calls($data)), null, 'type');
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array<string, mixed>>
     */
    private function panel(array $result): array
    {
        return (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'tool', arguments: [], result: $result)]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $panel
     * @return array<string, array<string, mixed>>
     */
    private function byType(array $panel): array
    {
        return array_column($panel, null, 'type');
    }

    public function test_named_shares_become_a_gauge_and_progress_bars(): void
    {
        $widgets = (new TopicWidgets)->fromToolCalls($this->calls([
            'customers' => ['total' => 900, 'returned_share_percent' => 100.0, 'churned_share_percent' => 13.0],
        ]));

        $types = array_column($widgets, 'type');

        $this->assertSame('gauge', $types[0]);
        $this->assertSame(100.0, $widgets[0]['value']);
        $this->assertSame('progress', $types[1]);
        $this->assertSame(13.0, $widgets[1]['value']);
        $this->assertSame('Ушли, % клиентов', $widgets[1]['title']);
    }

    public function test_a_growth_percentage_is_not_drawn_as_a_fill_scale(): void
    {
        $widgets = $this->topical(['totals' => [
            'growth_percent' => 120.0,
            'price_change_percent' => -4.0,
            'unknown_share_percent' => 40.0,
            'dead_stock_share_percent' => 140.0,
        ]]);

        $this->assertArrayNotHasKey('gauge', $widgets, 'Шкала «120 %» врёт о том, что заполнено.');
        $this->assertArrayNotHasKey('progress', $widgets, 'Доля без русской подписи ушла бы латиницей; доля за сотню — не доля.');
    }

    public function test_the_funnel_shows_returning_customers_against_all(): void
    {
        $funnel = $this->topical(['customers' => ['total' => 800, 'returned' => 200]])['funnel'];

        $this->assertSame([800, 200], array_column($funnel['stages'], 'value'));
        $this->assertSame([100.0, 25.0], array_column($funnel['stages'], 'share_of_first_percent'));
    }

    public function test_an_impossible_funnel_is_not_built(): void
    {
        $this->assertArrayNotHasKey('funnel', $this->topical(['customers' => ['total' => 100, 'returned' => 150]]));
        $this->assertArrayNotHasKey('funnel', $this->topical(['customers' => ['total' => 0, 'returned' => 0]]));
    }

    public function test_the_abc_xyz_matrix_and_its_summary(): void
    {
        $widgets = $this->topical([
            'unit' => 'RUB',
            'group_summary' => [
                'AX' => ['count' => 10, 'value' => 500.0, 'share_percent' => 50.0],
                'AY' => ['count' => 5, 'value' => 200.0, 'share_percent' => 20.0],
                'BX' => ['count' => 20, 'value' => 150.0, 'share_percent' => 15.0],
                'CZ' => ['count' => 65, 'value' => 150.0, 'share_percent' => 15.0],
            ],
        ]);

        $this->assertSame(['X', 'Y', 'Z'], $widgets['heatmap']['columns']);
        $this->assertSame([10, 5, 0], $widgets['heatmap']['rows'][0]['values']);
        $this->assertSame([20, 0, 0], $widgets['heatmap']['rows'][1]['values']);
        $this->assertSame([0, 0, 65], $widgets['heatmap']['rows'][2]['values']);

        $summary = $widgets['summary-table'];

        $this->assertSame(['AX', 'AY', 'BX', 'CZ'], array_column($summary['rows'], 'group'));
        $this->assertSame(100, $summary['footer']['count']);
        $this->assertSame(1000.0, $summary['footer']['value']);
        $this->assertSame(100.0, $summary['footer']['share_percent']);
        $this->assertSame('money', $summary['units']['value']);
    }

    public function test_causes_get_a_summary_and_a_table_with_the_action(): void
    {
        $widgets = $this->topical([
            'rows' => [
                ['product_name' => 'Пастила', 'warehouse' => 'Склад 1', 'fact' => 100.0, 'expected' => 300.0, 'shortfall' => 200.0, 'cause' => 'спроса нет', 'action' => 'вывести', 'sku' => 'X-1'],
            ],
            'by_cause' => [['cause' => 'спроса нет', 'action' => 'вывести', 'positions' => 1, 'shortfall' => 200.0]],
            'totals' => ['positions' => 1, 'shortfall_total' => 200.0],
        ]);

        $this->assertSame('Недобор по причинам', $widgets['summary-table']['title']);
        $this->assertSame(200.0, $widgets['summary-table']['footer']['shortfall']);
        $this->assertSame(['product_name', 'warehouse', 'shortfall', 'cause', 'action'], $widgets['table']['columns']);
        $this->assertArrayNotHasKey('sku', $widgets['table']['rows'][0], 'В таблицу попали столбцы вне перечня.');
    }

    public function test_a_period_without_data_says_so_in_russian_dates(): void
    {
        $panel = $this->panel(['success' => true, 'data' => [
            'no_data_for_period' => true,
            'requested_period' => 'с 2026-07-01 по 2026-07-31',
            'data_last_available_date' => '2026-01-24',
            'rows' => [],
        ]]);

        $this->assertSame(['empty'], array_column($panel, 'type'));
        $this->assertStringContainsString('01.07.2026', $panel[0]['caption']);
        $this->assertStringContainsString('31.07.2026', $panel[0]['caption']);
        $this->assertStringContainsString('24.01.2026', $panel[0]['hint']);
    }

    public function test_empty_lists_say_nothing_was_found(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['items' => [], 'period' => ['label' => 'последние 90 дней']]]);

        $this->assertSame('Ничего не найдено', $panel[0]['title']);
        $this->assertStringContainsString('последние 90 дней', $panel[0]['hint']);
    }

    public function test_a_failed_or_filled_result_gets_no_empty_state(): void
    {
        $this->assertSame([], (new TopicWidgets)->emptyState($this->calls(['items' => []], false)));
        $this->assertSame([], (new TopicWidgets)->emptyState($this->calls(['items' => [['sku' => 'A']]])));
        $this->assertSame([], (new TopicWidgets)->emptyState($this->calls(['no_lists_here' => true])));
    }

    public function test_a_signed_measure_becomes_a_waterfall_with_the_net(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['rows' => [
            ['category' => 'A', 'deviation_absolute' => 50.0],
            ['category' => 'B', 'deviation_absolute' => -30.0],
            ['category' => 'C', 'deviation_absolute' => 10.0],
            ['category' => 'D', 'deviation_absolute' => -5.0],
        ]]]);

        $waterfall = $this->byType($panel)['waterfall'];

        $this->assertSame(['A', 'B', 'C', 'D'], array_column($waterfall['steps'], 'label'), 'Категории — по силе вклада.');
        $this->assertSame(25.0, $waterfall['net']);
        $this->assertSame(2, $waterfall['positive']);
        $this->assertSame(2, $waterfall['negative']);
    }

    public function test_an_all_positive_measure_has_no_waterfall(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['rows' => [
            ['category' => 'A', 'revenue' => 50.0],
            ['category' => 'B', 'revenue' => 30.0],
            ['category' => 'C', 'revenue' => 10.0],
        ]]]);

        $this->assertArrayNotHasKey('waterfall', $this->byType($panel));
    }

    public function test_a_daily_waterfall_keeps_the_order_of_dates(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['rows' => [
            ['date' => '2026-07-01', 'deviation_absolute' => -5.0],
            ['date' => '2026-07-02', 'deviation_absolute' => 40.0],
            ['date' => '2026-07-03', 'deviation_absolute' => -20.0],
        ]]]);

        $waterfall = $this->byType($panel)['waterfall'];

        $this->assertSame(['01.07.2026', '02.07.2026', '03.07.2026'], array_column($waterfall['steps'], 'label'));
        $this->assertStringStartsWith('Отклонения по периодам', $waterfall['title']);
    }

    public function test_bubbles_need_three_independent_measures(): void
    {
        $rows = [];

        foreach ([[10, 5, 100], [20, 3, 50], [30, 9, 10], [40, 2, 75], [50, 7, 20], [60, 1, 90]] as $index => [$price, $stock, $revenue]) {
            $rows[] = ['sku' => 'SKU-'.$index, 'price' => (float) $price, 'quantity' => (float) $stock, 'revenue' => (float) $revenue];
        }

        $bubble = $this->byType($this->panel(['success' => true, 'data' => ['rows' => $rows]]))['bubble'];

        $this->assertCount(6, $bubble['points']);
        $this->assertSame(100.0, $bubble['points'][0]['size'], 'Пузыри упорядочены по размеру.');
        $this->assertStringContainsString('размер', $bubble['title']);
    }

    public function test_a_derived_measure_does_not_make_a_third_axis(): void
    {
        $rows = [];

        foreach ([10.0, 20.0, 30.0, 40.0, 50.0, 60.0] as $index => $value) {
            $rows[] = ['sku' => 'SKU-'.$index, 'revenue' => $value, 'deviation_absolute' => $value - 35.0, 'profit' => [3.0, 9.0, 4.0, 8.0, 5.0, 7.0][$index]];
        }

        $panel = $this->byType($this->panel(['success' => true, 'data' => ['rows' => $rows]]));

        $this->assertArrayNotHasKey('bubble', $panel, 'Отклонение — та же выручка со сдвигом, третьей оси из него нет.');
    }

    public function test_a_time_series_gets_a_trend_badge_and_sparkline_cards(): void
    {
        $rows = [];

        foreach ([100.0, 110.0, 120.0, 150.0] as $index => $value) {
            $rows[] = ['date' => '2026-07-0'.($index + 1), 'revenue' => $value];
        }

        $panel = $this->panel(['success' => true, 'data' => ['rows' => $rows]]);
        $types = array_column($panel, 'type');
        $badge = $this->byType($panel)['trend-badge'];
        $spark = $this->byType($panel)['kpi-sparkline'];

        $this->assertSame(50.0, $badge['value']);
        $this->assertSame([100.0, 110.0, 120.0, 150.0], $spark['series']);
        $this->assertSame('01.07.2026', $spark['from_label']);
        $this->assertLessThan(array_search('area', $types, true), array_search('trend-badge', $types, true), 'Значок динамики стоит рядом с числами, а не под графиками.');
    }

    /**
     * Длинный ряд не сравнивает два отдельных дня.
     *
     * Значок «последний день к первому» назвал год «снижением на 11 %», хотя день в начале
     * был выше, а год в целом вырос: две точки шума периода не описывают.
     */
    public function test_a_long_daily_series_compares_halves_not_two_single_days(): void
    {
        $rows = [];

        // Первый день высокий, последний низкий, а вторая половина периода выше первой.
        foreach (range(0, 39) as $day) {
            $value = $day < 20 ? 100.0 : 120.0;
            $value = match ($day) {
                0 => 200.0,
                39 => 90.0,
                default => $value,
            };
            $rows[] = ['date' => date('Y-m-d', strtotime('2026-01-01 +'.$day.' days')), 'revenue' => $value];
        }

        $badge = $this->byType($this->panel(['success' => true, 'data' => ['rows' => $rows]]))['trend-badge'];

        // Две точки дали бы -55 %: (90 - 200) / 200. Половины: 2 100 против 2 370 ≈ +12,9 %.
        $this->assertGreaterThan(0, $badge['value']);
        $this->assertEqualsWithDelta(12.86, $badge['value'], 0.1);
        $this->assertStringContainsString('Вторая половина', $badge['title']);
    }

    public function test_growth_from_zero_and_prices_get_no_trend_badge(): void
    {
        $zero = $this->panel(['success' => true, 'data' => ['rows' => [
            ['date' => '2026-07-01', 'revenue' => 0.0], ['date' => '2026-07-02', 'revenue' => 5.0], ['date' => '2026-07-03', 'revenue' => 9.0],
        ]]]);
        $price = $this->panel(['success' => true, 'data' => ['rows' => [
            ['date' => '2026-07-01', 'price' => 10.0], ['date' => '2026-07-02', 'price' => 12.0], ['date' => '2026-07-03', 'price' => 15.0],
        ]]]);

        $this->assertArrayNotHasKey('trend-badge', $this->byType($zero));
        $this->assertArrayNotHasKey('trend-badge', $this->byType($price));
    }

    public function test_a_price_history_is_drawn_in_steps(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['rows' => [
            ['date' => '2026-07-01', 'price' => 10.0], ['date' => '2026-07-02', 'price' => 12.0], ['date' => '2026-07-03', 'price' => 15.0],
        ]]]);

        $this->assertContains('stepped', array_column($panel, 'type'));
        $this->assertNotContains('area', array_column($panel, 'type'));
    }

    public function test_fact_against_expectation_is_bars_and_a_line(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['rows' => [
            ['category' => 'A', 'fact' => 10.0, 'expected' => 12.0],
            ['category' => 'B', 'fact' => 20.0, 'expected' => 18.0],
            ['category' => 'C', 'fact' => 15.0, 'expected' => 15.0],
        ]]]);

        $mixed = $this->byType($panel)['mixed-bar-line'];

        $this->assertSame(['bar', 'line'], array_column($mixed['datasets'], 'as'));
    }

    /** Разница между фактом и ожиданием — на своей шкале и со знаком, а не третьим рядом. */
    public function test_a_derived_deviation_is_not_drawn_beside_fact_and_expectation(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['rows' => [
            ['category' => 'A', 'fact' => 10.0, 'expected' => 12.0, 'deviation_absolute' => -2.0],
            ['category' => 'B', 'fact' => 20.0, 'expected' => 18.0, 'deviation_absolute' => 2.0],
            ['category' => 'C', 'fact' => 15.0, 'expected' => 17.0, 'deviation_absolute' => -2.0],
        ]]]);

        $mixed = $this->byType($panel)['mixed-bar-line'];

        $this->assertSame(['fact', 'expected'], array_column($mixed['datasets'], 'label'));
    }

    public function test_several_measures_on_categories_are_grouped_bars(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['rows' => [
            ['category' => 'A', 'revenue' => 10.0, 'profit' => 4.0],
            ['category' => 'B', 'revenue' => 20.0, 'profit' => 9.0],
            ['category' => 'C', 'revenue' => 15.0, 'profit' => 6.0],
        ]]]);

        $this->assertContains('grouped-bar', array_column($panel, 'type'));
    }

    public function test_a_few_shares_of_one_measure_are_a_ring_without_a_duplicate_bar(): void
    {
        $panel = $this->panel(['success' => true, 'data' => ['rows' => [
            ['category' => 'A', 'revenue' => 10.0],
            ['category' => 'B', 'revenue' => 20.0],
            ['category' => 'C', 'revenue' => 15.0],
        ]]]);

        $types = array_column($panel, 'type');

        $this->assertContains('doughnut', $types);
        $this->assertNotContains('share-bar', $types, 'Кольцо и полоса долей рядом сообщают одно и то же.');
    }

    public function test_a_comparison_of_one_measure_is_a_pair_and_not_a_slope(): void
    {
        $panel = $this->panel(['success' => true, 'data' => [
            'current' => ['revenue' => 120.0],
            'comparison' => ['revenue' => 100.0],
            'current_period' => ['start' => '2026-07-01', 'end' => '2026-07-31'],
            'comparison_period' => ['start' => '2026-06-01', 'end' => '2026-06-30'],
        ]]);

        $widgets = $this->byType($panel);

        $this->assertSame(['kpi-delta', 'comparison', 'delta-table'], array_column($panel, 'type'));
        $this->assertSame(20.0, $widgets['kpi-delta']['delta_percent']);
        $this->assertSame(20.0, $widgets['kpi-delta']['delta']);
        $this->assertSame(100.0, $widgets['comparison']['before']);
        $this->assertSame('Июнь 2026', $widgets['comparison']['before_label']);
        $this->assertSame('Июль 2026', $widgets['comparison']['after_label']);
    }

    public function test_a_comparison_of_several_measures_keeps_the_slope(): void
    {
        $panel = $this->panel(['success' => true, 'data' => [
            'current' => ['revenue' => 120.0, 'profit' => 30.0, 'quantity' => 10.0],
            'comparison' => ['revenue' => 100.0, 'profit' => 40.0, 'quantity' => 0.0],
        ]]);

        $types = array_column($panel, 'type');

        $this->assertSame(['kpi-delta', 'kpi-delta', 'kpi-delta', 'delta-table', 'slope'], $types);
        $undefined = array_filter($panel, static fn (array $widget): bool => $widget['type'] === 'kpi-delta' && $widget['delta_percent'] === null);

        $this->assertCount(1, $undefined, 'Прирост от нулевой базы не определён — и карточка не должна его выдумывать.');
    }
}

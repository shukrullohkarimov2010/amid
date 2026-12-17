<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Charts\ChartSpecBuilder;
use App\Services\Charts\RankedRest;
use App\Services\Charts\RequestedChartType;
use App\Services\Charts\WidgetBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Любое число элементов: хвост рейтинга сворачивается в «Остальные» (сумма сходится), а не обрывается.
 *
 * Складывать можно только то, что складывается: признак берётся из семантического слоя, а не из списка в коде.
 */
final class WidgetsRankedRestTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Рейтинг из $count позиций: показатель убывает, названия уникальны.
     *
     * @return list<array<string, mixed>>
     */
    private function ranking(int $count, string $measure = 'revenue'): array
    {
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['product_name' => 'Товар '.$i, $measure => round(100000 / $i, 2)];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, float>  $totals
     */
    private function pivotCall(array $rows, int $inSelection, array $totals = [], string $measure = 'revenue'): ToolCall
    {
        return new ToolCall(id: 'call_1', name: 'run_pivot_query', arguments: ['measures' => [$measure], 'dimensions' => ['product_name']], result: [
            'success' => true,
            'data' => [
                'dimensions' => ['product_name'],
                'rows' => $rows,
                'row_count' => count($rows),
                'rows_in_selection' => $inSelection,
                'truncated' => $inSelection > count($rows),
                'totals' => $totals,
            ],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $widgets
     * @return array<string, mixed>
     */
    private function rankingChart(array $widgets): array
    {
        foreach ($widgets as $widget) {
            if (isset($widget['labels'], $widget['datasets']) && ($widget['label_is_time'] ?? false) === false) {
                return $widget;
            }
        }

        $this->fail('Графика-рейтинга в панели нет.');
    }

    public function test_a_long_ranking_folds_its_tail_into_one_rest_row_and_the_sum_matches(): void
    {
        $rows = $this->ranking(1000);
        $sum = array_sum(array_column($rows, 'revenue'));

        $chart = $this->rankingChart((new WidgetBuilder)->build([$this->pivotCall($rows, 1000)]));

        $this->assertSame(300, count($chart['labels']), 'Рисуется предел строк, и последняя из них — «Остальные».');
        $this->assertSame('Остальные (701)', $chart['labels'][299]);
        $this->assertSame('Товар 299', $chart['labels'][298]);
        $this->assertSame(['index' => 299, 'count' => 701, 'source' => 'rows'], $chart['rest']);
        $this->assertSame(300, $chart['max_rows']);
        $this->assertEqualsWithDelta($sum, array_sum($chart['datasets'][0]['data']), 0.01, 'Сумма столбцов после свёртки равна сумме исходных строк.');
        $this->assertEqualsWithDelta(array_sum(array_column(array_slice($rows, 299), 'revenue')), $chart['datasets'][0]['data'][299], 0.01);
        $this->assertSame($rows[0]['revenue'], $chart['datasets'][0]['data'][0]);
    }

    public function test_a_tool_sample_is_completed_to_the_tool_total_not_to_the_shown_rows(): void
    {
        $rows = $this->ranking(400);
        $total = 5_000_000.0;

        $chart = $this->rankingChart((new WidgetBuilder)->build([$this->pivotCall($rows, 9000, ['revenue' => $total])]));

        $this->assertSame(300, count($chart['labels']));
        $this->assertSame('Остальные (8701)', $chart['labels'][299]);
        $this->assertSame('totals', $chart['rest']['source']);
        $this->assertEqualsWithDelta($total, array_sum($chart['datasets'][0]['data']), 0.01, 'Сумма столбцов равна итогу инструмента по всей выборке.');
    }

    public function test_a_measure_that_does_not_add_up_is_never_folded_and_the_reason_is_named(): void
    {
        $rows = $this->ranking(400, 'avg_price');

        $chart = $this->rankingChart((new WidgetBuilder)->build([$this->pivotCall($rows, 400, [], 'avg_price')]));

        $this->assertCount(400, $chart['labels'], 'Строки не отброшены и не склеены: средняя цена не складывается.');
        $this->assertArrayNotHasKey('rest', $chart);
        $this->assertStringContainsString('не складывается', $chart['rest_note']);
        $this->assertSame(array_column($rows, 'avg_price'), $chart['datasets'][0]['data']);
    }

    public function test_a_circle_asked_for_by_name_gets_top_and_rest_when_the_measure_adds_up(): void
    {
        $rows = $this->ranking(20);
        $sum = array_sum(array_column($rows, 'revenue'));

        $chart = $this->rankingChart((new WidgetBuilder)->build([$this->pivotCall($rows, 20)], 'покажи круговой диаграммой выручку по товарам'));

        $this->assertContains($chart['type'], ['pie', 'doughnut']);
        $this->assertCount(RequestedChartType::MAX_SLICES, $chart['labels']);
        $this->assertSame('Остальные (15)', $chart['labels'][RequestedChartType::MAX_SLICES - 1]);
        $this->assertEqualsWithDelta($sum, array_sum($chart['datasets'][0]['data']), 0.01, 'Доли круга дают целое, как и исходные строки.');
    }

    public function test_a_circle_is_still_refused_for_a_measure_that_does_not_add_up(): void
    {
        $rows = $this->ranking(20, 'avg_price');

        $chart = $this->rankingChart((new WidgetBuilder)->build([$this->pivotCall($rows, 20, [], 'avg_price')], 'покажи круговой диаграммой среднюю цену по товарам'));

        $this->assertNotContains($chart['type'], ['pie', 'doughnut', 'polar-area']);
        $this->assertCount(20, $chart['labels']);
    }

    public function test_fold_leaves_a_time_axis_and_a_short_series_alone(): void
    {
        $time = RankedRest::fold(
            ['labels' => ['a', 'b', 'c'], 'label_field' => 'date', 'label_is_time' => true],
            [['label' => 'revenue', 'title' => 'Выручка', 'unit' => 'money', 'data' => [1.0, 2.0, 3.0]]],
            1,
        );
        $short = RankedRest::fold(
            ['labels' => ['a', 'b'], 'label_field' => 'product_name'],
            [['label' => 'revenue', 'title' => 'Выручка', 'unit' => 'money', 'data' => [1.0, 2.0]]],
            5,
        );

        $this->assertNull($time['rest']);
        $this->assertSame(['a', 'b', 'c'], $time['labels']);
        $this->assertNull($short['rest']);
        $this->assertSame([1.0, 2.0], $short['datasets'][0]['data']);
    }

    public function test_fold_refuses_a_total_smaller_than_the_shown_rows(): void
    {
        $folded = RankedRest::fold(
            ['labels' => ['a', 'b', 'c'], 'label_field' => 'product_name', 'sample_of' => 10, 'totals' => ['revenue' => 5.0]],
            [['label' => 'revenue', 'title' => 'Выручка', 'unit' => 'money', 'data' => [4.0, 3.0, 2.0]]],
            2,
        );

        $this->assertNull($folded['rest']);
        $this->assertStringContainsString('меньше суммы', (string) $folded['note']);
        $this->assertSame([4.0, 3.0, 2.0], $folded['datasets'][0]['data']);
    }

    public function test_a_sample_without_a_total_is_not_presented_as_the_whole(): void
    {
        $folded = RankedRest::fold(
            ['labels' => ['a', 'b', 'c'], 'label_field' => 'product_name', 'sample_of' => 10],
            [['label' => 'revenue', 'title' => 'Выручка', 'unit' => 'money', 'data' => [4.0, 3.0, 2.0]]],
            2,
        );

        $this->assertNull($folded['rest']);
        $this->assertStringContainsString('не передал итог', (string) $folded['note']);
    }

    public function test_the_six_slices_limit_has_one_source(): void
    {
        $this->assertFalse(
            (new \ReflectionClass(ChartSpecBuilder::class))->hasConstant('MAX_SLICES'),
            'Предел долей круга живёт в RequestedChartType, копия в ChartSpecBuilder недопустима.',
        );

        $chart = $this->rankingChart((new WidgetBuilder)->build([$this->pivotCall($this->ranking(5), 5)]));

        $this->assertSame(RequestedChartType::MAX_SLICES, $chart['max_slices']);

        $script = (string) file_get_contents(resource_path('js/ai-widgets.js'));

        $this->assertStringNotContainsString('MAX_SLICES_IN_CIRCLE', $script, 'Клиент берёт предел из spec.max_slices, а не из своей константы.');
        $this->assertStringContainsString('spec.max_slices', $script);
    }
}

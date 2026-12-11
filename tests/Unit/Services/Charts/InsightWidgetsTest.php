<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\Services\Charts\InsightWidgets;
use PHPUnit\Framework\TestCase;

/**
 * Аналитические виджеты панели.
 *
 * Проверяется арифметика и — не в меньшей степени — отказы. Виджет,
 * построенный по данным, которые его не выдерживают, выглядит как анализ
 * и читается как анализ: «распределение» по трём точкам или «концентрация»
 * по двум позициям сообщают читателю вывод, которого в данных нет.
 */
class InsightWidgetsTest extends TestCase
{
    /**
     * @param  list<float>  $values
     * @return array<string, mixed>
     */
    private function chart(array $values, string $measure = 'revenue', string $labelField = 'sku'): array
    {
        return [
            'label_field' => $labelField,
            // Признак временной оси — часть описания графика, а не догадка
            // по имени поля: разрез по времени приходит из витрины колонкой
            // с именем шага (month, week, day), и сравнение с «date» его
            // не узнавало. Фикстура повторяет настоящую форму спецификации.
            'label_is_time' => in_array($labelField, ['date', 'day', 'week', 'month', 'quarter', 'year'], true),
            'labels' => array_map(static fn (int $i): string => 'SKU-'.$i, range(1, count($values))),
            'datasets' => [['label' => $measure, 'unit' => 'money', 'data' => $values]],
        ];
    }

    /**
     * @param  array<string, mixed>  $chart
     * @return array<string, array<string, mixed>>
     */
    private function widgets(array $chart, string $measure = 'revenue'): array
    {
        return array_column((new InsightWidgets)->build($chart, $measure), null, 'type');
    }

    public function test_pareto_finds_how_many_items_carry_the_total(): void
    {
        // Первая позиция — 80 из 100, остальные по 5.
        $widgets = $this->widgets($this->chart([80.0, 5.0, 5.0, 5.0, 5.0]));

        $this->assertArrayHasKey('pareto', $widgets);
        $this->assertSame(1, $widgets['pareto']['covering_items']);
        $this->assertSame(80.0, $widgets['pareto']['items'][0]['share_percent']);
        $this->assertSame(100.0, $widgets['pareto']['items'][4]['cumulative_percent']);
    }

    /**
     * Накопленная доля обязана расти монотонно и заканчиваться сотней —
     * иначе кривая рисует не то, что означает.
     */
    public function test_the_cumulative_share_grows_to_a_hundred(): void
    {
        $widgets = $this->widgets($this->chart([10.0, 20.0, 30.0, 25.0, 15.0]));
        $shares = array_column($widgets['pareto']['items'], 'cumulative_percent');

        $sorted = $shares;
        sort($sorted);

        $this->assertSame($sorted, $shares);
        $this->assertSame(100.0, end($shares));
    }

    /**
     * Отрицательная позиция (возврат) не доля целого: она утягивала ось графика ниже нуля,
     * а накопленная кривая шла мимо ста процентов.
     */
    public function test_pareto_leaves_negative_positions_out_of_the_shares(): void
    {
        $widgets = $this->widgets($this->chart([50.0, 30.0, 10.0, 5.0, 5.0, -4.0, -1.0]));
        $pareto = $widgets['pareto'];

        $this->assertSame(5, $pareto['items_count']);
        $this->assertSame(2, $pareto['excluded_items']);
        $this->assertSame(100.0, $pareto['total']);
        $this->assertSame(100.0, end($pareto['items'])['cumulative_percent']);
        $this->assertGreaterThanOrEqual(0.0, min(array_column($pareto['items'], 'share_percent')));
    }

    /**
     * Сто позиций рисуются страницами: сервер называет размер страницы, а кривая считается по всем позициям сразу.
     */
    public function test_pareto_carries_all_items_and_the_page_size_for_paging(): void
    {
        $values = array_map(static fn (int $i): float => 1000.0 / $i, range(1, 100));
        $pareto = $this->widgets($this->chart($values))['pareto'];

        $this->assertCount(100, $pareto['items']);
        $this->assertSame(100, $pareto['items_count']);
        $this->assertSame(20, $pareto['page_size']);
        $this->assertSame(0, $pareto['excluded_items']);
        $this->assertSame(100.0, end($pareto['items'])['cumulative_percent']);
    }

    public function test_concentration_reports_top_shares_and_the_index(): void
    {
        $widgets = $this->widgets($this->chart([50.0, 50.0, 0.0, 0.0, 0.0]));
        $levels = array_column($widgets['concentration']['levels'], null, 'items');

        $this->assertSame(50.0, $levels[1]['share_percent']);
        $this->assertSame(100.0, $levels[3]['share_percent']);
        // Две равные половины: 0.5² + 0.5² = 0.5.
        $this->assertSame(0.5, $widgets['concentration']['hhi']);
    }

    public function test_the_tail_of_the_structure_folds_into_other(): void
    {
        $widgets = $this->widgets($this->chart(array_map(static fn (int $i): float => 100.0 - $i, range(1, 20))));
        $items = $widgets['treemap']['items'];

        $this->assertCount(13, $items, 'Хвост не свёрнут: подписей больше, чем читается.');
        $this->assertStringContainsString('Прочее', (string) end($items)['label']);
        // Доли обязаны складываться в сотню — иначе площадь врёт.
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($items, 'share_percent')), 0.05);
    }

    public function test_histogram_covers_every_observation(): void
    {
        $values = array_map(static fn (int $i): float => (float) $i, range(1, 40));
        $widgets = $this->widgets($this->chart($values, 'price'), 'price');
        $histogram = $widgets['histogram'];

        $this->assertSame(40, $histogram['observations']);
        $this->assertSame(40, array_sum(array_column($histogram['bins'], 'count')));
        $this->assertSame(1.0, $histogram['min']);
        $this->assertSame(40.0, $histogram['max']);
    }

    public function test_outliers_are_marked_and_the_rest_is_not(): void
    {
        $values = array_fill(0, 10, 100.0);
        $values[] = 5000.0;

        $widgets = $this->widgets($this->chart($values));
        $marked = array_values(array_filter($widgets['outliers']['points'], static fn (array $p): bool => $p['outlier']));

        $this->assertSame(1, $widgets['outliers']['found']);
        $this->assertSame(5000.0, $marked[0]['value']);
    }

    /**
     * Ровный ряд не порождает карточку: «выбросов нет» занимает место
     * и ничего не сообщает.
     */
    public function test_a_flat_series_produces_no_outliers_widget(): void
    {
        $widgets = $this->widgets($this->chart([100.0, 101.0, 99.0, 100.0, 100.5, 99.5]));

        $this->assertArrayNotHasKey('outliers', $widgets);
    }

    public function test_the_quadrant_splits_by_medians(): void
    {
        $chart = [
            'label_field' => 'sku',
            'labels' => ['A', 'B', 'C', 'D', 'E', 'F'],
            'datasets' => [
                ['label' => 'price', 'unit' => 'money', 'data' => [10.0, 20.0, 30.0, 40.0, 50.0, 60.0]],
                ['label' => 'total_stock', 'unit' => 'count', 'data' => [5.0, 15.0, 25.0, 35.0, 45.0, 55.0]],
            ],
        ];

        $widgets = $this->widgets($chart, 'price');

        $this->assertSame(35.0, $widgets['quadrant']['x_median']);
        $this->assertSame(30.0, $widgets['quadrant']['y_median']);
        $this->assertCount(6, $widgets['quadrant']['points']);
    }

    /**
     * На реальном срезе показателей три — цена, остаток и доступно.
     * Матрица обязана взять осмысленную пару «деньги × штуки», а не
     * отказываться от построения из-за лишнего ряда.
     */
    public function test_the_quadrant_pairs_money_with_counts(): void
    {
        $chart = [
            'label_field' => 'sku',
            'labels' => ['A', 'B', 'C', 'D', 'E', 'F'],
            'datasets' => [
                ['label' => 'price', 'unit' => 'money', 'data' => [10.0, 20.0, 30.0, 40.0, 50.0, 60.0]],
                ['label' => 'total_stock', 'unit' => 'count', 'data' => [5.0, 15.0, 25.0, 35.0, 45.0, 55.0]],
                ['label' => 'total_available', 'unit' => 'count', 'data' => [4.0, 14.0, 24.0, 34.0, 44.0, 54.0]],
            ],
        ];

        $quadrant = $this->widgets($chart, 'price')['quadrant'];

        $this->assertSame('Цена', $quadrant['x_label']);
        $this->assertSame('Остаток', $quadrant['y_label']);
    }

    /**
     * Долевые виджеты не строятся по временному ряду: «топ-1 день» и
     * «структура выручки по датам» подсказывают вывод, которого нет —
     * завтра тот же день окажется в другом месте рейтинга.
     */
    public function test_shares_are_not_built_for_a_time_series(): void
    {
        $values = array_map(static fn (int $i): float => 100.0 + $i, range(1, 30));
        $chart = $this->chart($values, 'revenue', 'date');
        $chart['labels'] = array_map(
            static fn (int $i): string => date('Y-m-d', strtotime('2026-07-01 +'.($i - 1).' day')),
            range(1, 30),
        );

        $widgets = $this->widgets($chart);

        $this->assertArrayNotHasKey('pareto', $widgets);
        $this->assertArrayNotHasKey('treemap', $widgets);
        $this->assertArrayNotHasKey('concentration', $widgets);
        $this->assertArrayHasKey('calendar-heatmap', $widgets);
        $this->assertCount(30, $widgets['calendar-heatmap']['days']);
    }

    /**
     * Календарь нужен для дней, а не для месяцев: по двум точкам он
     * превращается в две клетки.
     */
    public function test_a_short_series_gets_no_calendar(): void
    {
        $chart = $this->chart([1.0, 2.0, 3.0], 'revenue', 'date');
        $chart['labels'] = ['2026-07-01', '2026-07-02', '2026-07-03'];

        $this->assertArrayNotHasKey('calendar-heatmap', $this->widgets($chart));
    }

    public function test_many_measures_are_split_into_facets(): void
    {
        $chart = [
            'label_field' => 'department',
            'labels' => ['A', 'B', 'C'],
            'datasets' => array_map(static fn (int $i): array => [
                'label' => 'measure'.$i,
                'unit' => 'count',
                'data' => [1.0 * $i, 2.0 * $i, 3.0 * $i],
            ], range(1, 5)),
        ];

        $widgets = $this->widgets($chart, 'measure1');

        $this->assertArrayHasKey('small-multiples', $widgets);
        $this->assertCount(5, $widgets['small-multiples']['charts']);
    }

    public function test_comparison_produces_a_delta_table_and_a_slope(): void
    {
        $widgets = array_column((new InsightWidgets)->fromComparison([
            'current' => ['revenue' => 1250000.0, 'margin' => 320000.0],
            'comparison' => ['revenue' => 1100000.0, 'margin' => 350000.0],
            'current_period' => ['start' => '2026-07-01', 'end' => '2026-07-31'],
            'comparison_period' => ['start' => '2026-06-01', 'end' => '2026-06-30'],
        ]), null, 'type');

        $this->assertArrayHasKey('delta-table', $widgets);
        $this->assertArrayHasKey('slope', $widgets);

        $rows = array_column($widgets['delta-table']['rows'], null, 'measure');

        $this->assertSame(150000.0, $rows['Выручка']['delta']);
        $this->assertSame(13.64, $rows['Выручка']['growth_percent']);
        $this->assertSame(-30000.0, $rows['Маржа']['delta']);
        // Период называется по-русски: четыре ISO-даты подряд в заголовке
        // читатель разбирал вручную. Полный месяц называется месяцем.
        $this->assertSame('Июнь 2026', $widgets['delta-table']['period_previous']);

        // Знак рубля ставится по признаку показателя: «26 295 637,24» без
        // него читается как штуки.
        $this->assertSame('money', $rows['Выручка']['unit']);
    }

    /**
     * Кусок месяца называется днями, а не месяцем.
     */
    public function test_a_partial_period_is_named_by_its_days(): void
    {
        $widgets = array_column((new InsightWidgets)->fromComparison([
            'current' => ['revenue' => 1000.0],
            'comparison' => ['revenue' => 900.0],
            'current_period' => ['start' => '2026-07-01', 'end' => '2026-07-13'],
            'comparison_period' => ['start' => '2026-06-18', 'end' => '2026-06-30'],
        ]), null, 'type');

        $this->assertSame('1 июля — 13 июля 2026', $widgets['delta-table']['period_current']);
        $this->assertSame('18 июня — 30 июня 2026', $widgets['delta-table']['period_previous']);
    }

    /**
     * Плитка, которой не хватит места на подпись, уходит в «Прочее».
     *
     * На живом ответе три плитки стояли пустыми голубыми прямоугольниками:
     * доля меньше процента не вмещает даже названия, и читатель видел цвет
     * без единой буквы.
     */
    public function test_slivers_do_not_get_their_own_tile(): void
    {
        // Три крупные позиции и двадцать мелких: мелочь обязана свернуться.
        $values = [4000.0, 3000.0, 2500.0, ...array_fill(0, 20, 25.0)];
        $items = $this->widgets($this->chart($values))['treemap']['items'];

        foreach ($items as $item) {
            if (($item['is_rest'] ?? false) === true) {
                continue;
            }

            $this->assertGreaterThanOrEqual(
                3.0,
                $item['share_percent'],
                "Плитка «{$item['label']}» слишком мала для подписи.",
            );
        }

        $this->assertTrue(end($items)['is_rest']);
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($items, 'share_percent')), 0.05);
    }

    /**
     * Прирост от нуля не определён: «рост на 100 %» с нуля бессмыслен,
     * и null здесь честнее числа.
     */
    public function test_growth_from_zero_stays_undefined(): void
    {
        $widgets = array_column((new InsightWidgets)->fromComparison([
            'current' => ['revenue' => 500.0],
            'comparison' => ['revenue' => 0.0],
        ]), null, 'type');

        $this->assertNull($widgets['delta-table']['rows'][0]['growth_percent']);
        $this->assertSame(500.0, $widgets['delta-table']['rows'][0]['delta']);
    }

    public function test_a_result_without_two_periods_produces_nothing(): void
    {
        $this->assertSame([], (new InsightWidgets)->fromComparison(['rows' => [['revenue' => 1.0]]]));
        $this->assertSame([], (new InsightWidgets)->fromComparison(['current' => ['revenue' => 1.0]]));
    }
}

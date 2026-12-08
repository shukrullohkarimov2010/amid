<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\Services\Analytics\Metrics;
use App\Services\Charts\ProfessionalWidgets;
use PHPUnit\Framework\TestCase;

/**
 * Профессиональные виджеты панели.
 *
 * Числа в ожиданиях посчитаны вручную, а не получены тем же кодом: тест,
 * сверяющий формулу с ней самой, проходит при любой ошибке. Отказы проверены
 * не меньше расчётов — виджет по данным, которых ему мало, выглядит как
 * анализ и читается как анализ.
 */
class ProfessionalWidgetsTest extends TestCase
{
    /**
     * @param  list<float>  $values
     * @return array<string, mixed>
     */
    private function chart(array $values, string $measure = 'revenue', bool $time = false, ?array $labels = null): array
    {
        return [
            'label_field' => $time ? 'date' : 'sku',
            'label_is_time' => $time,
            'labels' => $labels ?? array_map(static fn (int $i): string => 'SKU-'.$i, range(1, count($values))),
            'datasets' => [['label' => $measure, 'unit' => 'money', 'data' => $values]],
        ];
    }

    /**
     * @param  array<string, mixed>  $chart
     * @return array<string, array<string, mixed>>
     */
    private function widgets(array $chart, string $measure = 'revenue'): array
    {
        return array_column((new ProfessionalWidgets)->build($chart, $measure), null, 'type');
    }

    /**
     * @param  list<float>  $values
     * @return array<string, mixed>
     */
    private function series(array $values, string $measure = 'revenue'): array
    {
        $labels = array_map(
            static fn (int $i): string => date('Y-m-d', strtotime('2026-07-01 +'.$i.' days')),
            range(0, count($values) - 1),
        );

        return $this->chart($values, $measure, true, $labels);
    }

    public function test_percentile_interpolates_like_a_spreadsheet(): void
    {
        $this->assertSame(2.0, Metrics::percentile([1.0, 2.0, 3.0, 4.0, 5.0], 0.25));
        $this->assertSame(3.0, Metrics::percentile([5.0, 1.0, 3.0, 2.0, 4.0], 0.5));
        $this->assertSame(2.5, Metrics::percentile([1.0, 2.0, 3.0, 4.0], 0.5));
        $this->assertNull(Metrics::percentile([], 0.5));
    }

    public function test_correlation_is_undefined_for_a_constant_series(): void
    {
        $this->assertSame(1.0, Metrics::correlation([1.0, 2.0, 3.0, 4.0], [2.0, 4.0, 6.0, 8.0]));
        $this->assertSame(-1.0, Metrics::correlation([1.0, 2.0, 3.0, 4.0], [8.0, 6.0, 4.0, 2.0]));
        $this->assertNull(Metrics::correlation([1.0, 2.0, 3.0, 4.0], [5.0, 5.0, 5.0, 5.0]));
    }

    public function test_the_summary_describes_the_series(): void
    {
        $summary = $this->widgets($this->chart([10.0, 20.0, 30.0, 40.0]))['stat-summary'];

        $this->assertSame(4, $summary['count']);
        $this->assertSame(100.0, $summary['sum']);
        $this->assertSame(25.0, $summary['mean']);
        $this->assertSame(25.0, $summary['median']);
        $this->assertSame('SKU-1', $summary['min_label']);
        $this->assertSame('SKU-4', $summary['max_label']);
    }

    /** Сумма цен — не показатель, и карточка её не показывает. */
    public function test_a_non_additive_measure_has_no_sum_and_no_share_based_widgets(): void
    {
        $widgets = $this->widgets($this->chart([155.0, 96.0, 220.0, 310.0, 180.0, 99.0, 250.0, 140.0], 'price'), 'price');

        $this->assertNull($widgets['stat-summary']['sum']);

        foreach (['abc-classes', 'contribution-waterfall', 'lorenz'] as $type) {
            $this->assertArrayNotHasKey($type, $widgets, $type.' построен по показателю, который нельзя складывать.');
        }
    }

    public function test_the_boxplot_finds_quartiles_whiskers_and_the_outlier(): void
    {
        $box = $this->widgets($this->chart([1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 8.0, 9.0, 100.0]))['boxplot'];

        $this->assertSame(3.25, $box['q1']);
        $this->assertSame(5.5, $box['median']);
        $this->assertSame(7.75, $box['q3']);
        $this->assertSame(9.0, $box['whisker_high']);
        $this->assertSame(1, $box['outliers_count']);
        $this->assertSame(100.0, $box['outliers'][0]['value']);
    }

    public function test_the_boxplot_refuses_a_short_or_flat_series(): void
    {
        $this->assertArrayNotHasKey('boxplot', $this->widgets($this->chart([1.0, 2.0, 3.0, 4.0, 5.0])));
        $this->assertArrayNotHasKey('boxplot', $this->widgets($this->chart(array_fill(0, 10, 7.0))));
    }

    public function test_the_bullet_compares_leaders_with_the_mean_and_median(): void
    {
        $bullet = $this->widgets($this->chart([100.0, 50.0, 30.0, 20.0, 10.0, 5.0, 3.0, 2.0, 1.0, 1.0]))['bullet'];

        $this->assertCount(8, $bullet['items']);
        $this->assertSame(100.0, $bullet['items'][0]['value']);
        $this->assertSame(22.2, $bullet['mean']);
        $this->assertSame(7.5, $bullet['median']);
        $this->assertSame(10, $bullet['items_count']);
    }

    public function test_the_bullet_and_deviations_refuse_negative_values(): void
    {
        $widgets = $this->widgets($this->chart([10.0, -5.0, 8.0, 7.0, 9.0, 6.0]));

        $this->assertArrayNotHasKey('bullet', $widgets);
        $this->assertArrayNotHasKey('diverging-bar', $widgets);
    }

    public function test_deviations_are_measured_from_the_mean(): void
    {
        $diverging = $this->widgets($this->chart([50.0, 30.0, 20.0, 10.0, 6.0, 4.0]))['diverging-bar'];

        // Среднее — 20; лидер выше на 150 %, замыкающий ниже на 80 %.
        $this->assertSame(20.0, $diverging['mean']);
        $this->assertSame(150.0, $diverging['items'][0]['deviation_percent']);
        $this->assertSame(-80.0, $diverging['items'][5]['deviation_percent']);
        $this->assertFalse($diverging['truncated']);
    }

    public function test_many_deviations_keep_both_ends(): void
    {
        $diverging = $this->widgets($this->chart(range(100, 1, -5)))['diverging-bar'];

        $this->assertTrue($diverging['truncated']);
        $this->assertCount(10, $diverging['items']);
        $this->assertSame(100.0, $diverging['items'][0]['value']);
        $this->assertSame(5.0, $diverging['items'][9]['value']);
    }

    public function test_abc_classes_use_the_same_boundaries_as_pareto(): void
    {
        $classes = array_column($this->widgets($this->chart([80.0, 10.0, 4.0, 3.0, 3.0]))['abc-classes']['classes'], null, 'class');

        $this->assertSame(1, $classes['A']['items']);
        $this->assertSame(80.0, $classes['A']['share_percent']);
        $this->assertSame(3, $classes['B']['items']);
        $this->assertSame(17.0, $classes['B']['share_percent']);
        $this->assertSame(1, $classes['C']['items']);
        $this->assertSame(3.0, $classes['C']['share_percent']);
    }

    public function test_the_classes_add_up_to_the_whole(): void
    {
        $abc = $this->widgets($this->chart([500.0, 300.0, 90.0, 40.0, 30.0, 20.0, 10.0, 6.0, 3.0, 1.0]))['abc-classes'];

        $this->assertEqualsWithDelta(100.0, array_sum(array_column($abc['classes'], 'share_percent')), 0.05);
        $this->assertSame(10, array_sum(array_column($abc['classes'], 'items')));
    }

    public function test_the_waterfall_chains_steps_and_ends_at_the_total(): void
    {
        $waterfall = $this->widgets($this->chart([50.0, 30.0, 10.0, 5.0, 3.0, 2.0, 1.0, 1.0]))['contribution-waterfall'];
        $steps = $waterfall['steps'];

        $this->assertCount(7, $steps);
        $this->assertSame('Прочее (2)', $steps[6]['label']);
        $this->assertSame(2.0, $steps[6]['value']);

        foreach ($steps as $index => $step) {
            if ($index > 0) {
                $this->assertSame($steps[$index - 1]['end'], $step['start'], 'Ступени не стыкуются.');
            }
        }

        $this->assertSame($waterfall['total'], end($steps)['end']);
        $this->assertSame(102.0, $waterfall['total']);
    }

    public function test_the_gini_index_is_zero_for_equality_and_high_for_one_giant(): void
    {
        $equal = $this->widgets($this->chart([10.0, 10.0, 10.0, 10.0, 10.0]))['lorenz'];
        $giant = $this->widgets($this->chart([0.0, 0.0, 0.0, 0.0, 10.0]))['lorenz'];

        $this->assertSame(0.0, $equal['gini']);
        $this->assertSame(0.8, $giant['gini']);
        $this->assertSame(['items_percent' => 0.0, 'value_percent' => 0.0], $giant['points'][0]);
        $this->assertSame(['items_percent' => 100.0, 'value_percent' => 100.0], end($giant['points']));
    }

    public function test_a_long_lorenz_curve_is_thinned_but_keeps_both_ends(): void
    {
        $lorenz = $this->widgets($this->chart(array_map('floatval', range(1, 400))))['lorenz'];

        $this->assertLessThanOrEqual(41, count($lorenz['points']));
        $this->assertSame(100.0, end($lorenz['points'])['items_percent']);
        $this->assertSame(100.0, end($lorenz['points'])['value_percent']);
    }

    public function test_correlation_pairs_measures_and_skips_constants(): void
    {
        $chart = $this->chart([1.0, 2.0, 3.0, 4.0, 5.0, 6.0]);
        $chart['datasets'][] = ['label' => 'quantity', 'unit' => 'count', 'data' => [1.0, 3.0, 2.0, 5.0, 4.0, 6.0]];
        $chart['datasets'][] = ['label' => 'orders_count', 'unit' => 'count', 'data' => [3.0, 3.0, 3.0, 3.0, 3.0, 3.0]];
        $chart['datasets'][] = ['label' => 'rank', 'unit' => 'count', 'data' => [1.0, 2.0, 3.0, 4.0, 5.0, 6.0]];

        $correlation = $this->widgets($chart)['correlation'];

        $this->assertCount(2, $correlation['measures'], 'Постоянный ряд и ранг не должны попасть в матрицу.');
        $this->assertSame([[1.0, 0.89], [0.89, 1.0]], $correlation['matrix']);
        $this->assertSame(0.89, $correlation['strongest']['r']);
    }

    /**
     * Производный показатель не образует пару со своим источником.
     *
     * Отклонение от среднего и z-оценка выражаются через само значение,
     * и корреляция с ним равна единице по построению, а не по данным.
     */
    public function test_a_measure_derived_from_another_is_not_correlated_with_it(): void
    {
        $chart = $this->chart([10.0, 20.0, 30.0, 45.0, 50.0, 90.0]);
        $chart['datasets'][] = ['label' => 'deviation_absolute', 'unit' => 'money', 'data' => [-30.0, -20.0, -10.0, 5.0, 10.0, 50.0]];
        $chart['datasets'][] = ['label' => 'z_score', 'unit' => 'count', 'data' => [-1.2, -0.8, -0.4, 0.2, 0.4, 2.0]];

        $this->assertArrayNotHasKey('correlation', $this->widgets($chart), 'Матрица из одних единиц — «всё связано со всем».');
    }

    public function test_correlation_needs_two_measures(): void
    {
        $this->assertArrayNotHasKey('correlation', $this->widgets($this->chart([1.0, 2.0, 3.0, 4.0, 5.0, 6.0])));
    }

    public function test_momentum_compares_the_last_period_with_the_previous_and_the_baseline(): void
    {
        $momentum = $this->widgets($this->series([10.0, 20.0, 30.0, 40.0]))['momentum'];

        $this->assertSame(40.0, $momentum['last']['value']);
        $this->assertSame(30.0, $momentum['previous']['value']);
        $this->assertSame(10.0, $momentum['delta']);
        $this->assertSame(33.33, $momentum['growth_percent']);
        $this->assertSame(20.0, $momentum['baseline']);
        $this->assertSame(3, $momentum['baseline_periods']);
        $this->assertSame(100.0, $momentum['baseline_growth_percent']);
    }

    public function test_extremes_name_the_best_and_the_worst_period(): void
    {
        $extremes = $this->widgets($this->series([10.0, 40.0, 20.0, 30.0]))['extremes'];

        $this->assertSame(40.0, $extremes['best']['value']);
        $this->assertSame('2026-07-02', $extremes['best']['label']);
        $this->assertSame(10.0, $extremes['worst']['value']);
        $this->assertSame(25.0, $extremes['mean']);
        $this->assertSame(2, $extremes['above_mean']);
        $this->assertSame(60.0, $extremes['best']['vs_mean_percent']);
    }

    public function test_the_trend_line_follows_the_slope_and_does_not_forecast(): void
    {
        $trend = $this->widgets($this->series([1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 8.0]))['trend-line'];

        $this->assertSame(1.0, $trend['slope']);
        $this->assertSame(1.0, $trend['r_squared']);
        $this->assertSame('up', $trend['direction']);
        $this->assertCount(8, $trend['fitted'], 'Линия продолжена за последнюю точку — это прогноз.');
        $this->assertSame(1.0, $trend['fitted'][0]);
    }

    public function test_a_noisy_series_is_reported_as_flat(): void
    {
        $trend = $this->widgets($this->series([10.0, 30.0, 10.0, 30.0, 10.0, 30.0, 10.0, 30.0]))['trend-line'];

        $this->assertSame('flat', $trend['direction']);
    }

    public function test_a_constant_series_has_no_trend(): void
    {
        $this->assertArrayNotHasKey('trend-line', $this->widgets($this->series(array_fill(0, 8, 5.0))));
    }

    public function test_the_moving_average_leaves_incomplete_windows_empty(): void
    {
        $smooth = $this->widgets($this->series([1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 8.0]))['moving-average'];

        $this->assertSame(3, $smooth['window']);
        $this->assertSame([null, null, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0], $smooth['average']);
    }

    public function test_a_long_daily_series_is_smoothed_by_a_week(): void
    {
        $smooth = $this->widgets($this->series(array_map('floatval', range(1, 30))))['moving-average'];

        $this->assertSame(7, $smooth['window']);
    }

    public function test_growth_bars_measure_each_step_against_the_previous(): void
    {
        $bars = $this->widgets($this->series([100.0, 110.0, 99.0, 148.5]))['growth-bars'];

        $this->assertSame([10.0, -10.0, 50.0], array_column($bars['items'], 'growth_percent'));
    }

    public function test_growth_from_zero_is_not_drawn(): void
    {
        $widgets = $this->widgets($this->series([0.0, 0.0, 0.0, 5.0, 6.0]));

        $this->assertArrayNotHasKey('growth-bars', $widgets, 'Из четырёх шагов три — от нулевой базы.');
    }

    public function test_the_running_total_ends_at_the_sum(): void
    {
        $cumulative = $this->widgets($this->series([10.0, 20.0, 30.0, 40.0]))['cumulative'];

        $this->assertSame([10.0, 30.0, 60.0, 100.0], $cumulative['cumulative']);
        $this->assertSame(100.0, $cumulative['total']);
    }

    public function test_a_running_total_is_not_built_from_negatives_or_prices(): void
    {
        $this->assertArrayNotHasKey('cumulative', $this->widgets($this->series([10.0, -20.0, 30.0, 40.0])));
        $this->assertArrayNotHasKey('cumulative', $this->widgets($this->series([10.0, 20.0, 30.0, 40.0], 'price'), 'price'));
    }

    public function test_the_weekday_profile_averages_each_day_of_the_week(): void
    {
        // 2026-07-06 — понедельник. Три недели: в пятницу всегда 100, в остальные дни 10.
        $labels = [];
        $values = [];

        for ($i = 0; $i < 21; $i++) {
            $date = strtotime('2026-07-06 +'.$i.' days');
            $labels[] = date('Y-m-d', $date);
            $values[] = date('N', $date) === '5' ? 100.0 : 10.0;
        }

        $profile = $this->widgets($this->chart($values, 'revenue', true, $labels))['weekday-profile'];

        $this->assertSame('Пятница', $profile['best']);
        $this->assertSame(100.0, $profile['days'][4]['average']);
        $this->assertSame(10.0, $profile['days'][0]['average']);
        $this->assertSame(3, $profile['days'][0]['observations']);
    }

    /** Средняя цена по дням недели — не показатель: цена не зависит от дня. */
    public function test_a_price_series_has_no_weekday_profile(): void
    {
        $labels = [];
        $values = [];

        for ($i = 0; $i < 21; $i++) {
            $labels[] = date('Y-m-d', strtotime('2026-07-06 +'.$i.' days'));
            $values[] = 100.0 + $i;
        }

        $this->assertArrayNotHasKey('weekday-profile', $this->widgets($this->chart($values, 'price', true, $labels), 'price'));
    }

    public function test_weekly_or_monthly_steps_have_no_weekday_profile(): void
    {
        $labels = [];

        for ($i = 0; $i < 16; $i++) {
            $labels[] = date('Y-m-d', strtotime('2026-01-05 +'.($i * 7).' days'));
        }

        $widgets = $this->widgets($this->chart(array_map('floatval', range(1, 16)), 'revenue', true, $labels));

        $this->assertArrayNotHasKey('weekday-profile', $widgets);
    }

    public function test_a_time_series_gets_time_widgets_and_a_category_list_does_not(): void
    {
        $time = array_keys($this->widgets($this->series([5.0, 9.0, 4.0, 8.0, 7.0, 12.0, 6.0, 10.0])));
        $category = array_keys($this->widgets($this->chart([5.0, 9.0, 4.0, 8.0, 7.0, 12.0, 6.0, 10.0])));

        $this->assertContains('trend-line', $time);
        $this->assertNotContains('bullet', $time);
        $this->assertContains('bullet', $category);
        $this->assertNotContains('trend-line', $category);
    }

    public function test_nothing_is_built_without_a_leading_measure(): void
    {
        $this->assertSame([], (new ProfessionalWidgets)->build($this->chart([1.0, 2.0, 3.0]), null));
        $this->assertSame([], (new ProfessionalWidgets)->build($this->chart([1.0, 2.0, 3.0]), 'no_such_measure'));
    }
}

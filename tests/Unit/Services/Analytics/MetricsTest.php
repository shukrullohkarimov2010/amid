<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\Metrics;
use Tests\TestCase;

/**
 * Вся арифметика ответа считается здесь, поэтому основное внимание —
 * вырожденным случаям. Именно там рождаются «рост на бесконечность
 * процентов» и «запаса на 0 дней» при отсутствии продаж.
 */
class MetricsTest extends TestCase
{
    public function test_growth_is_undefined_when_the_baseline_is_zero(): void
    {
        // Ноль в базе — не повод объявить рост стопроцентным.
        $this->assertNull(Metrics::growth(1000.0, 0.0));
    }

    public function test_growth_handles_a_decline(): void
    {
        $this->assertSame(-20.0, Metrics::growth(800.0, 1000.0));
    }

    public function test_share_is_undefined_when_the_total_is_zero(): void
    {
        $this->assertNull(Metrics::share(50.0, 0.0));
    }

    public function test_share_is_a_percentage(): void
    {
        $this->assertSame(25.0, Metrics::share(250.0, 1000.0));
    }

    public function test_standard_deviation_requires_at_least_two_observations(): void
    {
        // По одной точке разброс не оценить: иначе любое следующее
        // значение стало бы аномалией.
        $this->assertNull(Metrics::standardDeviation([100.0]));
        $this->assertNotNull(Metrics::standardDeviation([100.0, 120.0]));
    }

    public function test_coefficient_of_variation_reflects_stability(): void
    {
        $stable = Metrics::coefficientOfVariation([100.0, 101.0, 99.0, 100.0]);
        $volatile = Metrics::coefficientOfVariation([10.0, 200.0, 5.0, 180.0]);

        $this->assertNotNull($stable);
        $this->assertNotNull($volatile);
        $this->assertLessThan(5.0, $stable);
        $this->assertGreaterThan(50.0, $volatile);
    }

    public function test_moving_average_leaves_incomplete_windows_empty(): void
    {
        $result = Metrics::movingAverage([10.0, 20.0, 30.0, 40.0], 3);

        // Первые две точки не имеют полного окна — среднее по неполному
        // окну не равно трёхдневному среднему и не должно им притворяться.
        $this->assertNull($result[0]);
        $this->assertNull($result[1]);
        $this->assertSame(20.0, $result[2]);
        $this->assertSame(30.0, $result[3]);
    }

    public function test_linear_trend_detects_direction(): void
    {
        $rising = Metrics::linearTrend([10.0, 20.0, 30.0, 40.0]);
        $falling = Metrics::linearTrend([40.0, 30.0, 20.0, 10.0]);

        $this->assertSame(10.0, $rising['slope']);
        $this->assertSame(-10.0, $falling['slope']);
    }

    public function test_linear_trend_needs_at_least_two_points(): void
    {
        $this->assertNull(Metrics::linearTrend([42.0]));
    }

    public function test_z_score_is_undefined_without_spread(): void
    {
        $this->assertNull(Metrics::zScore(100.0, 100.0, 0.0));
        $this->assertSame(2.0, Metrics::zScore(120.0, 100.0, 10.0));
    }

    /**
     * Разбиение, по которому значения расходятся, объясняет разброс почти
     * целиком; разбиение, перемешанное относительно значений, — почти ничего.
     * На этом различии стоит ответ на вопрос «какой признак важнее».
     */
    public function test_variance_explained_separates_a_real_split_from_a_meaningless_one(): void
    {
        $strong = Metrics::varianceExplained([
            'малый объём' => [10.0, 12.0, 11.0, 9.0],
            'большой объём' => [90.0, 95.0, 88.0, 92.0],
        ]);

        $weak = Metrics::varianceExplained([
            'вишня' => [10.0, 90.0],
            'лимон' => [12.0, 95.0],
            'груша' => [11.0, 88.0],
            'мята' => [9.0, 92.0],
        ]);

        $this->assertGreaterThan(90.0, $strong['omega_squared']);
        $this->assertLessThan(10.0, $weak['omega_squared']);
    }

    /**
     * Поправка на число групп обязательна: без неё дробление выборки
     * на пары само по себе выглядело бы сильной связью.
     */
    public function test_the_correction_penalises_splitting_into_tiny_groups(): void
    {
        $result = Metrics::varianceExplained([
            'a' => [10.0, 90.0],
            'b' => [12.0, 95.0],
            'c' => [11.0, 88.0],
            'd' => [9.0, 92.0],
        ]);

        $this->assertGreaterThan($result['omega_squared'], $result['eta_squared']);
    }

    public function test_variance_explained_is_undefined_without_something_to_compare(): void
    {
        // Одна группа: сравнивать не с чем.
        $this->assertNull(Metrics::varianceExplained(['всё' => [1.0, 2.0, 3.0]]));

        // Наблюдений столько же, сколько групп: разброс внутри групп не оценить.
        $this->assertNull(Metrics::varianceExplained(['a' => [1.0], 'b' => [2.0]]));

        // Все значения одинаковы: объяснять нечего.
        $this->assertNull(Metrics::varianceExplained(['a' => [5.0, 5.0], 'b' => [5.0, 5.0]]));
    }

    public function test_rounding_neutralises_negative_zero_and_infinities(): void
    {
        // -0.0 попадает в JSON как «-0» и выглядит в ответе ошибкой.
        $this->assertSame(0.0, Metrics::round(-0.0001, 2));
        $this->assertSame(0.0, Metrics::round(INF));
        $this->assertSame(0.0, Metrics::round(NAN));
    }
}

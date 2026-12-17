<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Insights;

use App\Services\Insights\Statistics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Статистика движка причин: медиана и MAD, робастная z-оценка, сравнение суточных рядов, критическое t.
 * Эталонные значения — из таблиц распределения Стьюдента.
 */
final class StatisticsTest extends TestCase
{
    public function test_median_and_mad_of_odd_and_even_lists(): void
    {
        $this->assertSame(3.0, Statistics::median([5.0, 1.0, 3.0]));
        $this->assertSame(2.5, Statistics::median([4.0, 1.0, 2.0, 3.0]));
        $this->assertSame(0.0, Statistics::median([]));
        $this->assertSame(1.0, Statistics::medianAbsoluteDeviation([1.0, 2.0, 3.0, 4.0, 5.0]));
        $this->assertSame(0.0, Statistics::medianAbsoluteDeviation([2.0, 2.0, 2.0]));
    }

    public function test_modified_z_uses_the_spread_floor_when_all_values_are_equal(): void
    {
        $this->assertEqualsWithDelta(-0.6745 * 10 / 1.0, Statistics::modifiedZ(-8.0, 2.0, 0.0, 1.0), 1.0e-9);
        $this->assertSame(0.0, Statistics::modifiedZ(5.0, 5.0, 0.0, 1.0));
        $this->assertSame(0.0, Statistics::modifiedZ(5.0, 1.0, 0.0, 0.0), 'Нулевой разброс не делит на ноль.');
    }

    public function test_the_inverse_normal_matches_the_tables(): void
    {
        $this->assertEqualsWithDelta(1.959964, Statistics::inverseNormal(0.975), 1.0e-5);
        $this->assertEqualsWithDelta(2.575829, Statistics::inverseNormal(0.995), 1.0e-5);
        $this->assertEqualsWithDelta(0.0, Statistics::inverseNormal(0.5), 1.0e-9);
        $this->assertEqualsWithDelta(-1.644854, Statistics::inverseNormal(0.05), 1.0e-5);
    }

    /**
     * @return array<string, array{float, float, float}>
     */
    public static function criticalValues(): array
    {
        return [
            'alpha 0.05, 10 df' => [0.05, 10.0, 2.228],
            'alpha 0.01, 10 df' => [0.01, 10.0, 3.169],
            'alpha 0.05, 30 df' => [0.05, 30.0, 2.042],
            'alpha 0.01, 6 df' => [0.01, 6.0, 3.707],
            'alpha 0.05, 6 df' => [0.05, 6.0, 2.447],
        ];
    }

    #[DataProvider('criticalValues')]
    public function test_the_critical_t_is_close_to_the_table(float $alpha, float $df, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, Statistics::criticalT($alpha, $df), 0.03);
    }

    public function test_too_few_degrees_of_freedom_never_reach_significance(): void
    {
        $this->assertSame(INF, Statistics::criticalT(0.05, 1.0));
        $this->assertSame(INF, Statistics::criticalT(0.05, 0.0));
    }

    public function test_a_smaller_alpha_demands_a_larger_t(): void
    {
        $this->assertGreaterThan(Statistics::criticalT(0.05, 8.0), Statistics::criticalT(0.01, 8.0));
        $this->assertGreaterThan(Statistics::criticalT(0.01, 30.0), Statistics::criticalT(0.01, 8.0), 'Меньше дней — строже порог.');
    }

    public function test_paired_comparison_cancels_a_common_weekly_pattern(): void
    {
        $pattern = [80.0, 90.0, 95.0, 100.0, 115.0, 135.0, 120.0];
        $basis = $pattern;
        $current = array_map(static fn (float $value): float => $value * 0.9, $pattern);

        $paired = Statistics::compareSeries($current, $basis, true);
        $welch = Statistics::compareSeries($current, $basis, false);

        $this->assertTrue($paired['paired']);
        $this->assertSame(6.0, $paired['df']);
        $this->assertLessThan(-10.0, $paired['t'], 'Парное сравнение видит ровное падение на 10 % сквозь недельный рисунок.');
        $this->assertGreaterThan(-2.0, $welch['t'], 'Без пар недельный рисунок тонет в разбросе: значимости нет.');
        $this->assertFalse($welch['paired']);
    }

    public function test_equal_series_have_zero_t_and_a_constant_shift_does_not_divide_by_zero(): void
    {
        $same = Statistics::compareSeries([10.0, 20.0, 30.0], [10.0, 20.0, 30.0], true);
        $this->assertSame(0.0, $same['t']);

        $shift = Statistics::compareSeries([11.0, 21.0, 31.0], [10.0, 20.0, 30.0], true);
        $this->assertTrue(is_finite($shift['t']));
        $this->assertGreaterThan(100.0, $shift['t'], 'Одинаковый сдвиг при нулевом разбросе — предельно значимый, но конечное число.');
    }

    public function test_different_lengths_fall_back_to_welch(): void
    {
        $result = Statistics::compareSeries([10.0, 12.0, 11.0, 13.0], [10.0, 11.0, 12.0, 10.0, 11.0, 12.0], true);

        $this->assertFalse($result['paired']);
        $this->assertSame(4, $result['days']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Measures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Что можно складывать по строкам, а что нельзя.
 *
 * Плитка «Итого за период» у границ чеков показала сумму нижних границ четырёх групп
 * (9 095,80): число, которого нет ни в одной строке данных, прочитанное как величина.
 */
final class MeasuresAdditiveTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function additive(): array
    {
        return [
            ['revenue'], ['cost'], ['margin'], ['quantity'], ['baskets'], ['orders'], ['stock_value'],
            ['sold_quantity'], ['total_amount'], ['items_count'], ['available'], ['reserved'], ['area_m2'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function notAdditive(): array
    {
        return [
            ['check_from'], ['check_to'], ['average_check'], ['median_check'], ['price'], ['avg_price'],
            ['min_price'], ['max_price'], ['margin_percent'], ['share_percent'], ['growth_percent'],
            ['days_of_supply'], ['turnover_ratio'], ['stock_to_sales'], ['revenue_per_m2'],
            ['variation_percent'], ['rank'], ['average_daily_sales'],
        ];
    }

    #[DataProvider('additive')]
    public function test_money_and_counts_are_summed(string $field): void
    {
        $this->assertTrue(Measures::isAdditive($field), "«{$field}» должно складываться");
    }

    #[DataProvider('notAdditive')]
    public function test_bounds_averages_shares_and_ratios_are_never_summed(string $field): void
    {
        $this->assertFalse(Measures::isAdditive($field), "«{$field}» складывать нельзя");
    }
}

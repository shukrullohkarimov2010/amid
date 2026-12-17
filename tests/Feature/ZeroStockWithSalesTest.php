<?php

declare(strict_types=1);

use App\Services\Data\ClickHouseService;
use App\Services\Tools\InventoryAnalyticsTool;
use Illuminate\Support\Facades\Cache;

/*
 * «Сколько товаров с нулевым остатком, но с продажами в ноябре» — счёт артикулов, а не обзор запаса.
 * Обзор смешивал пары «товар — магазин» с позициями и дописывал к ответу стоимость запаса, о которой не спрашивали.
 */

beforeEach(function (): void {
    Cache::flush();

    Cache::put('analytics:data-freshness', [
        'sales_first_date' => '2026-09-06',
        'sales_last_date' => '2026-12-04',
        'sales_rows' => 100,
        'stock_updated_at' => null,
        'stock_balance_date' => null,
        'lag_days' => 0,
        'checked_at' => '2026-12-04 10:00:00',
        'available' => true,
    ], 300);

    $this->mart = new class extends ClickHouseService
    {
        /** @var list<string> */
        public array $queries = [];

        public function __construct() {}

        public function readQuery(string $query): array
        {
            $this->queries[] = $query;

            return str_contains($query, 'AS with_zero_record')
                ? [['sold' => 23558, 'with_zero_record' => 322, 'without_record' => 1628]]
                : [];
        }
    };

    $this->app->instance(ClickHouseService::class, $this->mart);
});

it('counts the sold articles without available stock and names both parts of the count', function (): void {
    $result = app(InventoryAnalyticsTool::class)->execute([
        'action' => 'overview',
        'zero_stock_with_sales' => true,
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
    ]);

    expect($result['success'])->toBeTrue()
        ->and($result['data']['totals'])->toBe([
            'sold_articles' => 23558,
            'zero_stock_sold_articles' => 1950,
            'zero_stock_with_record' => 322,
            'zero_stock_without_record' => 1628,
        ])
        ->and($result['data']['conclusion'])->toContain('1950')
        ->and($result['data'])->not->toHaveKey('answer_appendix')
        ->and($result['data'])->not->toHaveKey('items');
});

it('asks the mart for sold articles only: sales inside the period, available stock at most zero', function (): void {
    app(InventoryAnalyticsTool::class)->execute([
        'action' => 'overview',
        'zero_stock_with_sales' => true,
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
    ]);

    // Последним может идти запрос полноты последних дней (DayCompleteness): нужный запрос ищется по его условию.
    $sold = array_values(array_filter($this->mart->queries, static fn (string $query): bool => str_contains($query, 'HAVING sum(quantity) > 0')));

    expect($sold)->toHaveCount(1);

    $sql = $sold[0];

    expect($sql)->toContain("date >= '2026-11-01'")
        ->and($sql)->toContain("date <= '2026-11-30'")
        ->and($sql)->toContain('sum(quantity) - sum(reserved) <= 0')
        ->and($sql)->toContain('HAVING sum(quantity) > 0');
});

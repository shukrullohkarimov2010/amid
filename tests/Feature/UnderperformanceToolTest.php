<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Tools\UnderperformanceTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Недобор по парам товар — магазин и его причина.
 *
 * Сам недобор — арифметика, и проверять в ней особо нечего. Проверяется
 * то, ради чего инструмент написан: различение причин. Совет «вывести
 * товар» и совет «довезти товар» противоположны по смыслу, а данные под
 * ними отличаются только остатком на складе — если классификация ошибётся,
 * пользователь получит уверенную рекомендацию сделать ровно обратное.
 */
class UnderperformanceToolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function fake(array $rows, float $available, float $price, float $networkPrice, string $firstSale): void
    {
        Http::fake(function (Request $request) use ($rows, $available, $price, $networkPrice, $firstSale) {
            $sql = $request->body();

            $answer = match (true) {
                str_contains($sql, 'min(date) AS first_date') => [
                    ['first_date' => '2023-08-14', 'last_date' => '2026-08-13', 'rows' => 500000],
                ],
                str_contains($sql, 'max(updated_at)') => [['updated_at' => '2026-08-13 03:15:00']],
                str_contains($sql, 'grouping_level') => $this->overviewRows($rows),
                str_contains($sql, 'any(sku) AS sku') => $this->detailRows($rows),
                str_contains($sql, 'network_price') => [
                    ['product_name' => 'Виски «Купаж» 0,5 л', 'network_price' => $networkPrice],
                ],
                str_contains($sql, 'AS available') => [[
                    'product_name' => 'Виски «Купаж» 0,5 л',
                    'warehouse' => 'Гипермаркет Север',
                    'available' => $available,
                    'price' => $price,
                ]],
                str_contains($sql, 'min(date) AS first_sale') => [
                    ['product_name' => 'Виски «Купаж» 0,5 л', 'first_sale' => $firstSale],
                ],
                default => [],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $answer,
            )));
        });
    }

    /**
     * Ответ общего запроса: пары, магазины и итог приходят одним набором строк, уровень — в grouping_level.
     *
     * @param  array<int, array<string, mixed>>  $pairs
     * @return array<int, array<string, mixed>>
     */
    private function overviewRows(array $pairs): array
    {
        $shortfall = array_sum(array_column($pairs, 'shortfall'));
        $stores = array_values(array_unique(array_column($pairs, 'warehouse')));

        $rows = array_map(
            static fn (array $pair): array => ['grouping_level' => 0] + array_diff_key($pair, ['sku' => 1, 'category' => 1]),
            $pairs,
        );

        foreach ($stores as $store) {
            $rows[] = ['grouping_level' => 2, 'warehouse' => $store, 'pairs' => count($pairs), 'shortfall' => $shortfall];
        }

        $rows[] = ['grouping_level' => 3, 'pairs' => count($pairs), 'stores' => count($stores), 'shortfall' => $shortfall];

        return $rows;
    }

    /**
     * Ответ запроса артикулов и категорий названных пар.
     *
     * @param  array<int, array<string, mixed>>  $pairs
     * @return array<int, array<string, mixed>>
     */
    private function detailRows(array $pairs): array
    {
        return array_map(
            static fn (array $pair): array => array_intersect_key($pair, ['product_name' => 1, 'warehouse' => 1, 'sku' => 1, 'category' => 1]),
            $pairs,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function weakPair(int $monthsWithSales = 3): array
    {
        return [[
            'product_name' => 'Виски «Купаж» 0,5 л',
            'warehouse' => 'Гипермаркет Север',
            'sku' => 'ALCO-00001',
            'category' => 'Алкогольная продукция',
            'fact_total' => 15000.0,
            'expected_total' => 115000.0,
            'shortfall' => 100000.0,
            'quantity_total' => 90.0,
            'weak_months' => 3,
            'months_with_sales' => $monthsWithSales,
        ]];
    }

    /**
     * Пустая полка — это завоз, а не вывод позиции.
     */
    public function test_an_empty_shelf_is_named_as_the_cause(): void
    {
        $this->fake($this->weakPair(), available: 0.0, price: 7500.0, networkPrice: 7500.0, firstSale: '2023-09-01');

        $row = app(UnderperformanceTool::class)->execute(['period' => 'last_90_days'])['data']['rows'][0];

        $this->assertSame('нет на полке', $row['cause']);
        $this->assertSame('довезти', $row['action']);
    }

    /**
     * Цена выше сетевой — объяснение, которое видно в данных и лечится
     * ценой, а не выводом товара.
     */
    public function test_a_higher_local_price_is_named_as_the_cause(): void
    {
        // Остатка на три месяца вперёд: дефицитом это назвать нельзя.
        $this->fake($this->weakPair(), available: 500.0, price: 8600.0, networkPrice: 7500.0, firstSale: '2023-09-01');

        $row = app(UnderperformanceTool::class)->execute(['period' => 'last_90_days'])['data']['rows'][0];

        $this->assertSame('цена выше сетевой', $row['cause']);
        $this->assertStringContainsString('дороже', $row['evidence']);
    }

    /**
     * Продажи не во все месяцы — это перебои поставки. Живой прогон показал
     * товар с помесячной выручкой 74 000 → 7 400 → 58 000 → 7 500: без этой
     * ветки он получил бы совет «вывести».
     */
    public function test_gaps_in_sales_are_named_as_supply_rhythm(): void
    {
        $this->fake($this->weakPair(monthsWithSales: 2), available: 500.0, price: 7500.0, networkPrice: 7500.0, firstSale: '2023-09-01');

        $row = app(UnderperformanceTool::class)->execute([
            'period_start' => '2026-05-16',
            'period_end' => '2026-08-13',
        ])['data']['rows'][0];

        $this->assertSame('продажи с перерывами', $row['cause']);
        $this->assertSame('наладить ритм поставки', $row['action']);
    }

    /**
     * Новинка ещё разгоняется: советовать по ней что-либо рано.
     */
    public function test_a_new_product_is_not_called_a_failure(): void
    {
        $this->fake($this->weakPair(), available: 500.0, price: 7500.0, networkPrice: 7500.0, firstSale: '2026-07-01');

        $row = app(UnderperformanceTool::class)->execute([
            'period_start' => '2026-05-16',
            'period_end' => '2026-08-13',
        ])['data']['rows'][0];

        $this->assertSame('новинка', $row['cause']);
    }

    /**
     * Когда ни одно объяснение не подходит — товар на полке, цена обычная,
     * продажи ровные, — остаётся спрос. Это и есть кандидат на вывод.
     */
    public function test_everything_ruled_out_leaves_demand(): void
    {
        $this->fake($this->weakPair(), available: 500.0, price: 7500.0, networkPrice: 7500.0, firstSale: '2023-09-01');

        $data = app(UnderperformanceTool::class)->execute([
            'period_start' => '2026-05-16',
            'period_end' => '2026-08-13',
        ])['data'];

        $this->assertSame('спроса нет', $data['rows'][0]['cause']);

        // Разрез по действиям — то, ради чего причины и различались.
        $this->assertSame('спроса нет', $data['by_cause'][0]['cause']);
        $this->assertSame(100000.0, $data['by_cause'][0]['shortfall']);
    }

    /**
     * Пусто — это достоверный результат, а не сбой источника.
     */
    public function test_no_underperformance_is_an_honest_answer(): void
    {
        $this->fake([], available: 0.0, price: 0.0, networkPrice: 0.0, firstSale: '2023-09-01');

        $result = app(UnderperformanceTool::class)->execute(['period' => 'last_90_days']);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['data']['found']);
        $this->assertStringContainsString('достоверный результат', $result['data']['conclusion']);
    }
}

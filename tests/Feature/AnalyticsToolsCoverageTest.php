<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Analytics\Metrics;
use App\Services\Analytics\VirtualStockRule;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\AbcXyzAnalysisTool;
use App\Services\Tools\EntityResolutionTool;
use App\Services\Tools\InventoryAnalyticsTool;
use App\Services\Tools\OrderAnalyticsTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Покрытие остальных аналитических инструментов.
 *
 * Помимо корректности расчёта здесь проверяется общее для всех правило:
 * любой запрос к витрине обязан пройти проверку read-only.
 */
class AnalyticsToolsCoverageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @param  array<int, array{match: string, rows: array<int, array<string, mixed>>}>  $routes
     */
    private function fakeClickHouse(array $routes): void
    {
        Http::fake(function (Request $request) use ($routes) {
            foreach ($routes as $route) {
                if (str_contains($request->body(), $route['match'])) {
                    return Http::response(implode("\n", array_map(
                        static fn (array $row): string => json_encode(
                            $row,
                            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                        ),
                        $route['rows'],
                    )));
                }
            }

            return Http::response('');
        });
    }

    /**
     * @return array<int, array{match: string, rows: array<int, array<string, mixed>>}>
     */
    private function freshnessRoutes(): array
    {
        return [
            [
                'match' => 'min(date) AS first_date',
                'rows' => [['first_date' => '2025-01-01', 'last_date' => '2026-08-09', 'rows' => 1000]],
            ],
            [
                'match' => 'max(updated_at) AS updated_at',
                'rows' => [['updated_at' => '2026-08-09 03:00:00']],
            ],
        ];
    }

    private function assertAllQueriesWereReadOnly(): void
    {
        $guard = new ReadOnlyQueryGuard;

        Http::recorded(function (Request $request) use ($guard) {
            $sql = (string) preg_replace('/\s+FORMAT JSONEachRow$/', '', $request->body());

            $this->assertTrue(
                $guard->isReadOnly($sql),
                'Запрос не прошёл проверку read-only: '.$sql,
            );

            return true;
        });
    }

    /**
     * Группа A — позиции, дающие первые 80% результата.
     */
    public function test_abc_analysis_assigns_groups_by_cumulative_contribution(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'HAVING value > 0',
                'rows' => [
                    ['item' => 'Шампунь', 'value' => 800.0],
                    ['item' => 'Мыло', 'value' => 150.0],
                    ['item' => 'Губка', 'value' => 50.0],
                ],
            ],
        ]);

        $result = app(AbcXyzAnalysisTool::class)->execute([
            'dimension' => 'product_name',
            'measure' => 'revenue',
            'include_xyz' => false,
            'period' => 'last_month',
        ]);

        $this->assertTrue($result['success']);

        $items = $result['data']['items'];

        $this->assertSame('A', $items[0]['abc_group']);
        $this->assertSame(80.0, $items[0]['share_percent']);
        $this->assertSame('B', $items[1]['abc_group']);
        $this->assertSame('C', $items[2]['abc_group']);
        $this->assertSame(100.0, $items[2]['cumulative_share_percent']);

        $this->assertAllQueriesWereReadOnly();
    }

    /**
     * XYZ считается в ClickHouse по одной строке на позицию, а не по ряду «позиция × период»:
     * на реальном ассортименте ряд не помещался в предел ответа. Результат тот же, что у
     * прежнего расчёта по полному ряду: выборочное отклонение к среднему, периоды без продаж — нули.
     */
    public function test_xyz_from_sums_equals_variation_of_the_full_series(): void
    {
        $series = [100.0, 120.0, 80.0, 100.0];
        $squares = array_sum(array_map(static fn (float $value): float => $value * $value, $series));

        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'HAVING value > 0',
                'rows' => [
                    ['item' => 'Шампунь', 'value' => 800.0],
                    ['item' => 'Мыло', 'value' => 150.0],
                ],
            ],
            [
                'match' => 'sum(value * value)',
                'rows' => [
                    ['item' => 'Шампунь', 'total' => array_sum($series), 'squares' => $squares, 'observed' => 4],
                    ['item' => 'Мыло', 'total' => 150.0, 'squares' => 22500.0, 'observed' => 1],
                ],
            ],
        ]);

        $result = app(AbcXyzAnalysisTool::class)->execute([
            'dimension' => 'product_name',
            'measure' => 'revenue',
            'include_xyz' => true,
            'period' => 'last_month',
        ]);

        $this->assertTrue($result['success']);

        $items = $result['data']['items'];
        $periods = $items[0]['periods_total'];

        $this->assertGreaterThanOrEqual(3, $periods);
        $this->assertSame(4, $items[0]['periods_with_sales']);

        $padded = array_pad($series, $periods, 0.0);
        $this->assertSame(Metrics::coefficientOfVariation($padded), $items[0]['variation_percent']);

        $lonely = array_pad([150.0], $periods, 0.0);
        $this->assertSame(Metrics::coefficientOfVariation($lonely), $items[1]['variation_percent']);
        $this->assertSame('Z', $items[1]['xyz_group']);

        $this->assertAllQueriesWereReadOnly();
    }

    /**
     * Недели в витрине начинаются с понедельника: 90 дней, начатых в воскресенье, задевают 14 недель.
     * Раньше их считали 13, и у позиции с продажами во все недели «периодов с продажами» выходило больше, чем «всего».
     */
    public function test_xyz_counts_every_monday_week_the_period_touches(): void
    {
        Carbon::setTestNow('2026-12-04');

        $this->fakeClickHouse([
            ['match' => 'min(date) AS first_date', 'rows' => [['first_date' => '2026-09-06', 'last_date' => '2026-12-04', 'rows' => 1000]]],
            ['match' => 'max(updated_at) AS updated_at', 'rows' => [['updated_at' => '2026-12-04 03:00:00']]],
            ['match' => 'HAVING value > 0', 'rows' => [['item' => 'Шампунь', 'value' => 800.0]]],
            ['match' => 'sum(value * value)', 'rows' => [['item' => 'Шампунь', 'total' => 500.0, 'squares' => 50000.0, 'observed' => 5]]],
        ]);

        $result = app(AbcXyzAnalysisTool::class)->execute([
            'dimension' => 'product_name',
            'measure' => 'revenue',
            'include_xyz' => true,
            'period' => 'last_90_days',
        ]);

        Carbon::setTestNow();

        $this->assertTrue($result['success']);

        $item = $result['data']['items'][0];

        $this->assertSame(14, $item['periods_total']);
        $this->assertLessThanOrEqual($item['periods_total'], $item['periods_with_sales']);
    }

    /**
     * Ни разу не продававшийся товар не имеет цены в источнике, и его остаток получает стоимость 0,00.
     * Это «цена неизвестна», а не «неликвид на ноль рублей»: доля запаса не считается, остаток в штуках назван.
     */
    public function test_dead_stock_without_a_price_is_not_reported_as_zero_value(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'AS dead_positions',
                'rows' => [[
                    'positions' => 10, 'stock_value' => 50000.0,
                    'dead_positions' => 4, 'dead_value' => 0.0, 'dead_quantity' => 2500.0,
                    'stockout_positions' => 0,
                ]],
            ],
            [
                'match' => 'USING (sku)',
                'rows' => [[
                    'sku' => 'N-1', 'product_name' => 'Новинка без продаж', 'category' => 'Химия',
                    'quantity' => 2500.0, 'reserved' => 0.0, 'available' => 2500.0,
                    'stock_value' => 0.0, 'sold_quantity' => 0.0, 'revenue' => 0.0,
                ]],
            ],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute(['action' => 'dead_stock', 'period' => 'last_90_days']);

        $this->assertTrue($result['success']);

        $totals = $result['data']['totals'];

        $this->assertSame(4, $totals['dead_stock_positions']);
        $this->assertSame(2500.0, $totals['dead_stock_quantity']);
        $this->assertFalse($totals['dead_stock_value_known']);
        $this->assertNull($totals['dead_stock_share_percent']);
        $this->assertStringContainsString('себестоимость неизвестна', $result['data']['conclusion']);
        $this->assertStringNotContainsString('0% запаса', $result['data']['conclusion']);
    }

    /**
     * Товар на складе без продаж — неликвид. Дней запаса при нулевых
     * продажах не определено, а не «ноль».
     */
    public function test_inventory_analytics_identifies_dead_stock(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                // Итог по складу инструмент считает отдельным запросом по ВСЕМ
                // позициям: сумма показанных строк итогом склада не является.
                'match' => 'AS dead_positions',
                'rows' => [[
                    'positions' => 2, 'stock_value' => 35000.0,
                    'dead_positions' => 1, 'dead_value' => 25000.0,
                    'stockout_positions' => 0,
                ]],
            ],
            [
                'match' => 'USING (sku)',
                'rows' => [
                    [
                        'sku' => 'A-1', 'product_name' => 'Ходовой', 'category' => 'Химия',
                        'quantity' => 100.0, 'reserved' => 0.0, 'available' => 100.0,
                        'stock_value' => 10000.0, 'sold_quantity' => 900.0, 'revenue' => 90000.0,
                    ],
                    [
                        'sku' => 'A-2', 'product_name' => 'Залежавшийся', 'category' => 'Химия',
                        'quantity' => 50.0, 'reserved' => 0.0, 'available' => 50.0,
                        'stock_value' => 25000.0, 'sold_quantity' => 0.0, 'revenue' => 0.0,
                    ],
                ],
            ],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute([
            'action' => 'dead_stock',
            'period' => 'last_90_days',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['data']['totals']['dead_stock_positions']);
        $this->assertSame(25000.0, $result['data']['totals']['dead_stock_value']);
        $this->assertSame('Залежавшийся', $result['data']['items'][0]['product_name']);

        // Без продаж срок исчерпания запаса не определён.
        $this->assertNull($result['data']['items'][0]['days_of_supply']);

        // Ограничение метода обязано быть названо явно.
        $this->assertStringContainsString('истории остатков нет', $result['data']['method_note']);

        $this->assertAllQueriesWereReadOnly();
    }

    public function test_inventory_analytics_flags_stockout_risk(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'AS dead_positions',
                'rows' => [[
                    'positions' => 1, 'stock_value' => 1000.0,
                    'dead_positions' => 0, 'dead_value' => 0.0,
                    'stockout_positions' => 1,
                ]],
            ],
            // Риск нехватки считается по парам «товар × магазин»: итог идёт первым,
            // его текст тоже содержит USING.
            [
                'match' => 'AS stockout_stores',
                'rows' => [['stockout_positions' => 1, 'stockout_stores' => 1]],
            ],
            [
                'match' => 'USING (sku, warehouse)',
                'rows' => [[
                    'sku' => 'B-1', 'warehouse' => 'Магазин Север', 'product_name' => 'Заканчивается', 'category' => 'Химия',
                    'quantity' => 10.0, 'reserved' => 0.0, 'available' => 10.0,
                    'stock_value' => 1000.0, 'sold_quantity' => 90.0, 'revenue' => 9000.0,
                ]],
            ],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute([
            'action' => 'stockout_risk',
            'period_start' => '2026-05-12',
            'period_end' => '2026-08-09',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['data']['totals']['stockout_risk_positions']);
        $this->assertSame(1, $result['data']['totals']['stockout_risk_stores']);

        // 90 шт за 90 дней = 1 шт/день, остатка на 10 дней.
        $this->assertSame(10.0, $result['data']['items'][0]['days_of_supply']);
        $this->assertSame('Магазин Север', $result['data']['items'][0]['warehouse'], 'Позиция названа вместе с магазином, где она кончается.');
        $this->assertStringContainsString('в «Магазин Север»', $result['data']['conclusion']);
        $this->assertStringContainsString('затронуто магазинов: 1', $result['data']['conclusion']);
    }

    /**
     * «Какие товары залежались»: ответ говорит, где они лежат.
     *
     * Прежде в ответе и таблице были одни артикулы, а на каких магазинах товар лежит, узнать было негде.
     */
    public function test_a_dead_stock_question_says_where_the_goods_lie(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 2, 'stock_value' => 35000.0, 'dead_positions' => 1, 'dead_value' => 0.0, 'stockout_positions' => 0]]],
            ['match' => 'AS stockout_stores', 'rows' => [['stockout_positions' => 0, 'stockout_stores' => 0, 'sold_out_pairs' => 0]]],
            [
                'match' => 'AS pairs_count',
                'rows' => [
                    ['store_name' => 'Магазин Север', 'pairs_count' => 7, 'qty_sum' => 120.5, 'value_sum' => 0],
                    ['store_name' => 'Центральный склад', 'pairs_count' => 2, 'qty_sum' => 2500, 'value_sum' => 0],
                ],
            ],
            [
                'match' => 'USING (sku)',
                'rows' => [[
                    'sku' => 'A-2', 'product_name' => 'Залежавшийся', 'category' => 'Химия',
                    'quantity' => 50.0, 'reserved' => 0.0, 'available' => 50.0,
                    'stock_value' => 0.0, 'sold_quantity' => 0.0, 'revenue' => 0.0,
                ]],
            ],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute(['action' => 'dead_stock', 'period' => 'last_90_days']);

        $this->assertTrue($result['success']);
        $data = $result['data'];

        $this->assertSame('dead_by_store', $data['chart_rows']);
        $this->assertSame([
            ['warehouse' => 'Магазин Север', 'dead_stock_positions' => 7, 'dead_stock_quantity' => 120.5],
            ['warehouse' => 'Центральный склад', 'dead_stock_positions' => 2, 'dead_stock_quantity' => 2500.0],
        ], $data['dead_by_store'], 'цена неизвестна ни у одного склада — колонки стоимости нет, а не нули');
        $this->assertSame([], $data['by_warehouse']);
        $this->assertStringContainsString('всего 9 пар в 2 местах хранения', $data['conclusion']);
        $this->assertStringContainsString('«Магазин Север» — 7 поз., остаток 121 ед.', $data['conclusion']);
        $this->assertStringContainsString('по клику на строку магазина', $data['conclusion']);
        $this->assertSame('Залежавшийся', $data['items'][0]['product_name'], 'перечень артикулов остаётся для ответа');
    }

    /**
     * Условный остаток 1С по собственному производству (слой около 10 000 ед. в магазине) не лежит на полке: в залежавшееся
     * он не входит ни в итогах, ни в таблице по магазинам, ни в перечне, а ответ говорит, сколько исключено и по какому правилу.
     */
    public function test_dead_stock_leaves_out_the_virtual_1c_layer_everywhere_and_says_so(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 2, 'stock_value' => 35000.0, 'dead_positions' => 1, 'dead_value' => 0.0, 'dead_quantity' => 50.0, 'stockout_positions' => 0]]],
            ['match' => 'AS stockout_stores', 'rows' => [['stockout_positions' => 0, 'stockout_stores' => 0, 'sold_out_pairs' => 0]]],
            ['match' => 'AS pairs_count', 'rows' => [['store_name' => 'Магазин Север', 'pairs_count' => 1, 'qty_sum' => 50.0, 'value_sum' => 0]]],
            ['match' => 'AS virtual_pairs', 'rows' => [['virtual_pairs' => 134, 'virtual_articles' => 104, 'virtual_units' => 1425384.47]]],
            [
                'match' => 'USING (sku)',
                'rows' => [[
                    'sku' => 'A-2', 'product_name' => 'Залежавшийся', 'category' => 'Химия',
                    'quantity' => 50.0, 'reserved' => 0.0, 'available' => 50.0,
                    'stock_value' => 0.0, 'sold_quantity' => 0.0, 'revenue' => 0.0,
                ]],
            ],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute(['action' => 'dead_stock', 'period' => 'last_90_days']);

        $this->assertTrue($result['success']);
        $data = $result['data'];

        $this->assertSame(134, $data['virtual_stock_excluded']['positions']);
        $this->assertSame(104, $data['virtual_stock_excluded']['articles']);
        $this->assertSame(1425384.47, $data['virtual_stock_excluded']['quantity']);
        $this->assertStringContainsString('Не учтён условный остаток 1С по собственному производству', $data['conclusion']);
        $this->assertStringContainsString('134 пар артикул — склад, 1 425 384 ед.', $data['conclusion']);
        $this->assertStringContainsString('распределительные центры', $data['virtual_stock_excluded']['rule']);

        // Одно и то же условие стоит во всех запросах залежавшегося: итоги, таблица по магазинам и перечень сходятся.
        $condition = app(VirtualStockRule::class)->realRowCondition();
        $this->assertStringContainsString('NOT (quantity >= 9000 AND warehouse IN (SELECT DISTINCT warehouse FROM', $condition);

        $bodies = collect(Http::recorded())->map(static fn (array $pair): string => $pair[0]->body());
        $totalsSql = $bodies->first(static fn (string $sql): bool => str_contains($sql, 'AS dead_positions'));
        $byStoreSql = $bodies->first(static fn (string $sql): bool => str_contains($sql, 'AS pairs_count'));
        $listSql = $bodies->first(static fn (string $sql): bool => str_contains($sql, 'USING (sku)'));
        $storeLevelSql = $bodies->first(static fn (string $sql): bool => str_contains($sql, 'USING (sku, warehouse)') && str_contains($sql, 'AS state'));

        foreach ([$totalsSql, $byStoreSql, $listSql, $storeLevelSql] as $sql) {
            $this->assertIsString($sql);
            $this->assertStringContainsString($condition, $sql);
        }

        $this->assertStringContainsString('warehouse IN (SELECT DISTINCT warehouse FROM', $condition, 'условный слой бывает только в магазинах: у распределительных центров продаж нет, и их остатки настоящие');
    }

    public function test_dead_stock_says_nothing_about_the_virtual_layer_when_nothing_was_excluded(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 1, 'stock_value' => 1000.0, 'dead_positions' => 0, 'dead_value' => 0.0, 'stockout_positions' => 0]]],
            ['match' => 'AS virtual_pairs', 'rows' => [['virtual_pairs' => 0, 'virtual_articles' => 0, 'virtual_units' => 0]]],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute(['action' => 'dead_stock', 'warehouse' => 'Магазин Север', 'period' => 'last_90_days']);

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['data']['virtual_stock_excluded']['positions']);
        $this->assertStringNotContainsString('Не учтён условный остаток', $result['data']['conclusion']);
    }

    public function test_a_named_store_dead_stock_has_no_per_store_table(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 1, 'stock_value' => 1000.0, 'dead_positions' => 0, 'dead_value' => 0.0, 'stockout_positions' => 0]]],
            ['match' => 'USING (sku)', 'rows' => [['sku' => 'A-2', 'product_name' => 'Х', 'category' => 'К', 'quantity' => 1.0, 'reserved' => 0.0, 'available' => 1.0, 'stock_value' => 0.0, 'sold_quantity' => 0.0, 'revenue' => 0.0]]],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute(['action' => 'dead_stock', 'warehouse' => 'Магазин Север', 'period' => 'last_90_days']);

        $this->assertTrue($result['success']);
        $this->assertArrayNotHasKey('dead_by_store', $result['data']);
        $this->assertArrayNotHasKey('chart_rows', $result['data']);
    }

    /**
     * «Чего не хватает на складах»: таблица по магазинам считает нехватку, а не запас на рубль продаж.
     *
     * Прежде таблица под ответом показывала «стоимость запаса — продано — запас к продажам» по магазинам, и из неё
     * нельзя было узнать, где и чего не хватает; а «675 полностью отсутствуют» стояло рядом с «27 625 позиций»
     * как их часть, хотя это счёт по артикулам всей сети, а не по парам «товар — магазин».
     */
    public function test_a_shortage_question_gets_a_per_store_shortage_table_with_totals_that_add_up(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'AS dead_positions',
                'rows' => [[
                    'positions' => 3, 'stock_value' => 1000.0, 'dead_positions' => 0, 'dead_value' => 0.0,
                    'stockout_positions' => 1, 'out_of_stock_positions' => 675,
                ]],
            ],
            ['match' => 'AS stockout_stores', 'rows' => [['stockout_positions' => 5, 'stockout_stores' => 2, 'sold_out_pairs' => 3]]],
            [
                'match' => 'AS sold_out_count',
                'rows' => [
                    ['store_name' => 'Магазин Север', 'sold_out_count' => 2, 'risk_count' => 3],
                    ['store_name' => 'Магазин Юг', 'sold_out_count' => 1, 'risk_count' => 2],
                ],
            ],
            [
                'match' => 'USING (sku, warehouse)',
                'rows' => [[
                    'sku' => 'B-1', 'warehouse' => 'Магазин Север', 'product_name' => 'Заканчивается', 'category' => 'Химия',
                    'quantity' => 10.0, 'reserved' => 0.0, 'available' => 10.0,
                    'stock_value' => 1000.0, 'sold_quantity' => 90.0, 'revenue' => 9000.0,
                ]],
            ],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute([
            'action' => 'stockout_risk',
            'include_warehouses' => true,
            'period_start' => '2026-05-12',
            'period_end' => '2026-08-09',
        ]);

        $this->assertTrue($result['success']);
        $data = $result['data'];

        $this->assertSame('shortage_by_store', $data['chart_rows'], 'таблица берёт строки нехватки, а не запаса');
        $this->assertSame([
            ['warehouse' => 'Магазин Север', 'shortage_positions' => 5, 'sold_out_positions' => 2, 'stockout_risk_positions' => 3],
            ['warehouse' => 'Магазин Юг', 'shortage_positions' => 3, 'sold_out_positions' => 1, 'stockout_risk_positions' => 2],
        ], $data['shortage_by_store']);
        $this->assertSame([], $data['by_warehouse'], 'запас на рубль продаж по магазинам на вопрос о нехватке не отвечает');

        // Итог по сети — те же пары, из которых сложены строки магазинов.
        $this->assertSame(675, $data['totals']['zero_stock_articles'], 'сетевой счёт назван иначе и не выдаётся за «закончилось»');
        $this->assertArrayNotHasKey('out_of_stock_positions', $data['totals']);
        $this->assertSame(3, $data['totals']['sold_out_pairs']);
        $this->assertSame(3, array_sum(array_column($data['shortage_by_store'], 'sold_out_positions')));
        $this->assertSame(5, $data['totals']['stockout_risk_positions']);
        $this->assertSame(5, array_sum(array_column($data['shortage_by_store'], 'stockout_risk_positions')));

        $conclusion = $data['conclusion'];
        $this->assertStringContainsString('Уже закончилось в магазинах (товар в магазине продаётся, а доступного остатка нет): 3 пар', $conclusion);
        $this->assertStringContainsString('другой счёт, он не часть чисел выше', $conclusion, '675 артикулов — не часть пар «товар — магазин»');
        $this->assertStringContainsString('«Магазин Север» — закончилось 2, скоро закончится 3', $conclusion);
        $this->assertStringContainsString('по клику на строку магазина', $conclusion);
    }

    public function test_a_named_store_keeps_the_ordinary_item_list_without_the_per_store_table(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 1, 'stock_value' => 1000.0, 'dead_positions' => 0, 'dead_value' => 0.0, 'stockout_positions' => 1]]],
            [
                'match' => 'USING (sku)',
                'rows' => [[
                    'sku' => 'B-1', 'product_name' => 'Заканчивается', 'category' => 'Химия',
                    'quantity' => 10.0, 'reserved' => 0.0, 'available' => 10.0,
                    'stock_value' => 1000.0, 'sold_quantity' => 90.0, 'revenue' => 9000.0,
                ]],
            ],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute([
            'action' => 'stockout_risk',
            'warehouse' => 'Магазин Север',
            'include_warehouses' => true,
            'period_start' => '2026-05-12',
            'period_end' => '2026-08-09',
        ]);

        $this->assertTrue($result['success']);
        $this->assertArrayNotHasKey('shortage_by_store', $result['data']);
        $this->assertArrayNotHasKey('chart_rows', $result['data']);
        $this->assertNull($result['data']['totals']['sold_out_pairs']);
    }

    /**
     * Нехватка в магазинах не прячется за запасом распределительного центра.
     *
     * По сети запас складывается из центров (у них 37 из 49 миллионов единиц), и
     * ни один товар не «кончался» — «остатков не найдено» при тысяче позиций,
     * которых магазину хватает меньше чем на две недели. Запрос обязан идти по паре
     * «товар × склад», а не по товару.
     */
    public function test_stockout_risk_is_judged_per_store_not_per_network(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            ['match' => 'AS stockout_stores', 'rows' => [['stockout_positions' => 0, 'stockout_stores' => 0]]],
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 0]]],
        ]);

        app(InventoryAnalyticsTool::class)->execute(['action' => 'stockout_risk', 'period_start' => '2026-05-12', 'period_end' => '2026-08-09']);

        $queries = array_map(
            static fn ($request): string => (string) $request->body(),
            array_values(Http::recorded()->map(static fn (array $pair) => $pair[0])->all()),
        );

        $risk = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'USING (') && str_contains($sql, 'LIMIT')));

        $this->assertNotEmpty($risk, 'Запрос риска нехватки не выполнялся.');

        foreach ($risk as $sql) {
            $this->assertStringContainsString('USING (sku, warehouse)', $sql, 'Риск нехватки считается по товару на всю сеть.');
        }
    }

    /**
     * Итог склада — по всем позициям, а не по показанным.
     *
     * Перечень обрывается на трёхстах позициях, и прежде стоимость запаса
     * складывалась именно из них: на живой витрине приходило 202 млн вместо
     * 666. Число выглядело достоверным и происходило из данных, поэтому
     * рубеж проверки происхождения его пропускал — поймать такую ошибку
     * в ответе нечем, считать итог обязан сам инструмент.
     */
    public function test_inventory_totals_cover_the_whole_warehouse_not_the_shown_rows(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'AS dead_positions',
                'rows' => [[
                    'positions' => 10000, 'stock_value' => 666165738.27,
                    'dead_positions' => 686, 'dead_value' => 10385163.69,
                    'stockout_positions' => 10,
                ]],
            ],
            [
                // Показаны две позиции из десяти тысяч.
                'match' => 'USING (sku)',
                'rows' => [
                    [
                        'sku' => 'A-1', 'product_name' => 'Первая', 'category' => 'Химия',
                        'quantity' => 100.0, 'reserved' => 0.0, 'available' => 100.0,
                        'stock_value' => 10000.0, 'sold_quantity' => 900.0, 'revenue' => 90000.0,
                    ],
                    [
                        'sku' => 'A-2', 'product_name' => 'Вторая', 'category' => 'Химия',
                        'quantity' => 50.0, 'reserved' => 0.0, 'available' => 50.0,
                        'stock_value' => 25000.0, 'sold_quantity' => 10.0, 'revenue' => 5000.0,
                    ],
                ],
            ],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute([
            'action' => 'overview',
            'period' => 'last_90_days',
        ]);

        $this->assertTrue($result['success']);

        // Не 35 000 — сумма показанного, а итог всего склада.
        $this->assertSame(666165738.27, $result['data']['totals']['stock_value']);
        $this->assertSame(10000, $result['data']['totals']['positions']);
        $this->assertSame(686, $result['data']['totals']['dead_stock_positions']);
    }

    public function test_order_analytics_breaks_orders_down_by_status(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'GROUP BY status',
                'rows' => [
                    ['status' => 'Выполнен', 'orders' => 75, 'amount' => 750000.0],
                    ['status' => 'Отменён', 'orders' => 25, 'amount' => 250000.0],
                ],
            ],
        ]);

        $result = app(OrderAnalyticsTool::class)->execute([
            'action' => 'status_breakdown',
            'period' => 'last_30_days',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(100, $result['data']['totals']['orders']);
        $this->assertSame(75.0, $result['data']['statuses'][0]['orders_share_percent']);
        $this->assertSame(25.0, $result['data']['statuses'][1]['orders_share_percent']);

        $this->assertAllQueriesWereReadOnly();
    }

    /**
     * Точное совпадение считается однозначным и попадает в resolved.
     */
    public function test_entity_resolution_returns_a_confident_match(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'GROUP BY value, position, distance',
                'rows' => [
                    ['value' => 'Химия бытовая', 'label' => 'Химия бытовая', 'rows' => 500,
                        'position' => 1, 'distance' => 0.0],
                ],
            ],
        ]);

        $result = app(EntityResolutionTool::class)->execute([
            'query' => 'Химия бытовая',
            'entity_type' => 'category',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('Химия бытовая', $result['data']['resolved']);
        $this->assertSame(1.0, $result['data']['candidates'][0]['confidence']);
    }

    /**
     * При близких вариантах инструмент обязан отказаться выбирать:
     * молчаливая подмена одного товара другим — худший исход.
     */
    public function test_entity_resolution_refuses_to_guess_between_close_candidates(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'FROM analytics.nomenclature',
                'rows' => [
                    ['value' => 'НМ-001', 'label' => 'Шампунь Ромашка 400 мл', 'context' => 'Химия',
                        'price' => 300.0, 'position' => 1, 'distance' => 0.2],
                    ['value' => 'НМ-002', 'label' => 'Шампунь Ромашка 750 мл', 'context' => 'Химия',
                        'price' => 500.0, 'position' => 1, 'distance' => 0.2],
                ],
            ],
        ]);

        $result = app(EntityResolutionTool::class)->execute([
            'query' => 'Шампунь Ромашка',
            'entity_type' => 'product',
        ]);

        $this->assertTrue($result['success']);
        $this->assertNull($result['data']['resolved']);
        $this->assertCount(2, $result['data']['candidates']);
        $this->assertStringContainsString('уточнить', $result['data']['instruction']);
    }

    public function test_entity_resolution_reports_when_nothing_matches(): void
    {
        $this->fakeClickHouse($this->freshnessRoutes());

        $result = app(EntityResolutionTool::class)->execute([
            'query' => 'несуществующий товар',
            'entity_type' => 'product',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['data']['candidates']);
        $this->assertStringContainsString('Не подбирай замену', $result['data']['instruction']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\AnomalyDetectionTool;
use App\Services\Tools\AverageCheckTool;
use App\Services\Tools\InventoryAnalyticsTool;
use App\Services\Tools\PivotQueryTool;
use App\Services\Tools\UnderperformanceTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ответ верен на одном уровне и молчит о другом — класс дефектов, найденный вопросом
 * «какие товары залежались»: по сети такого товара нет, а в отдельных магазинах лежит
 * 8 290 пар «артикул — магазин». Пользователь делал вывод «нигде».
 *
 * Каждый инструмент обязан назвать оба уровня, а не подменять один другим.
 */
final class LevelsAreNeverHiddenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @param  list<array{match: string, rows: list<array<string, mixed>>}>  $routes
     */
    private function fakeClickHouse(array $routes): void
    {
        Http::fake(function (Request $request) use ($routes) {
            foreach ($routes as $route) {
                if (str_contains($request->body(), $route['match'])) {
                    return Http::response(implode("\n", array_map(
                        static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        $route['rows'],
                    )));
                }
            }

            return Http::response('');
        });
    }

    /** @return list<array{match: string, rows: list<array<string, mixed>>}> */
    private function freshness(): array
    {
        return [
            ['match' => 'min(date) AS first_date', 'rows' => [['first_date' => '2025-01-01', 'last_date' => '2026-09-28', 'rows' => 1000]]],
            ['match' => 'max(updated_at) AS updated_at', 'rows' => [['updated_at' => '2026-09-28 03:00:00']]],
        ];
    }

    private function assertReadOnly(): void
    {
        $guard = new ReadOnlyQueryGuard;

        Http::recorded(function (Request $request) use ($guard) {
            $sql = (string) preg_replace('/\s+FORMAT JSONEachRow$/', '', $request->body());

            $this->assertTrue($guard->isReadOnly($sql), 'Запрос не прошёл проверку read-only: '.$sql);

            return true;
        });
    }

    public function test_dead_stock_names_the_network_level_and_the_store_level(): void
    {
        $this->fakeClickHouse([
            ...$this->freshness(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 9000, 'stock_value' => 1000.0, 'dead_positions' => 0, 'dead_value' => 0.0, 'stockout_positions' => 0]]],
            ['match' => 'USING (sku)', 'rows' => []],
            ['match' => 'AS state', 'rows' => [
                ['state' => 'selling', 'pairs' => 297839, 'value' => 5_155_997_188.0, 'stores' => 40],
                ['state' => 'stopped', 'pairs' => 8290, 'value' => 112_139_820.88, 'stores' => 40],
            ]],
            ['match' => 'LIMIT 10', 'rows' => [
                ['warehouse' => 'Супермаркет Москва Заречный', 'product_name' => 'Вино красное', 'available' => 40.0, 'stock_value' => 741_375.6],
            ]],
            ['match' => 'AS first_day', 'rows' => [['first_day' => '2024-09-29']]],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute(['action' => 'dead_stock', 'period' => 'last_90_days']);

        $data = $result['data'];

        $this->assertSame([], $data['items']);
        $this->assertSame(8290, $data['store_level']['stopped_selling']['pairs']);
        $this->assertSame(0, $data['store_level']['never_sold_here']['pairs']);
        $this->assertSame('Вино красное', $data['store_level']['stopped_selling']['items'][0]['product_name']);

        // Не «залежавшегося нет», а оба уровня в одном выводе.
        $this->assertStringContainsString('ПО СЕТИ', $data['conclusion']);
        $this->assertStringContainsString('8290 пар', $data['conclusion']);
        $this->assertStringContainsString('не продававшихся в магазине никогда нет', $data['conclusion']);
        $this->assertStringContainsString('2024-09-29', $data['conclusion']);

        $this->assertReadOnly();
    }

    public function test_dead_stock_of_a_named_store_does_not_speak_of_the_network(): void
    {
        $this->fakeClickHouse([
            ...$this->freshness(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 100, 'stock_value' => 1000.0, 'dead_positions' => 1, 'dead_value' => 10.0, 'stockout_positions' => 0]]],
            ['match' => 'USING (sku)', 'rows' => [
                ['sku' => 'A', 'product_name' => 'Товар', 'category' => 'Химия', 'quantity' => 5.0, 'reserved' => 0.0, 'available' => 5.0, 'stock_value' => 10.0, 'sold_quantity' => 0.0, 'revenue' => 0.0],
            ]],
            ['match' => 'AS state', 'rows' => [['state' => 'stopped', 'pairs' => 1, 'value' => 10.0, 'stores' => 1]]],
            ['match' => 'AS first_day', 'rows' => [['first_day' => '2024-09-29']]],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute([
            'action' => 'dead_stock', 'period' => 'last_90_days', 'warehouse' => 'Гипермаркет Омск Северный',
        ]);

        $this->assertStringContainsString('В «Гипермаркет Омск Северный»', $result['data']['conclusion']);
        $this->assertStringNotContainsString('сетевой уровень', $result['data']['conclusion']);
    }

    public function test_stock_is_split_between_the_stores_and_the_distribution_centers(): void
    {
        $this->fakeClickHouse([
            ...$this->freshness(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 9000, 'stock_quantity' => 49_514_740.53, 'stock_available' => 49_514_740.53, 'stock_value' => 23_248_818_753.1, 'dead_positions' => 0, 'stockout_positions' => 0]]],
            ['match' => 'AS is_store', 'rows' => [
                ['is_store' => 1, 'units' => 12_352_727.93, 'value' => 5_268_137_008.58],
                ['is_store' => 0, 'units' => 37_162_012.6, 'value' => 17_980_681_744.52],
            ]],
            ['match' => 'AS days_median', 'rows' => [['pairs' => 297839, 'days_median' => 388.1, 'turnover_median' => 0.23]]],
            ['match' => 'USING (sku)', 'rows' => [
                ['sku' => 'A', 'product_name' => 'Товар', 'category' => 'Химия', 'quantity' => 5.0, 'reserved' => 0.0, 'available' => 5.0, 'stock_value' => 10.0, 'sold_quantity' => 3.0, 'revenue' => 30.0],
            ]],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute(['action' => 'turnover', 'period' => 'last_90_days']);

        $split = $result['data']['totals']['stock_split'];

        $this->assertSame(12_352_727.93, $split['stores']['units']);
        $this->assertSame(37_162_012.6, $split['distribution_centers']['units']);
        $this->assertSame(388.1, $split['shelf_days_of_supply_median']);

        $conclusion = (string) ($result['data']['conclusion'] ?? '');

        $this->assertStringContainsString('в распределительных центрах 37 162 013', $conclusion);
        $this->assertStringContainsString('медианный запас — 388.1 дн.', $conclusion);

        // Оборачиваемость сети — первой фразой и медианой, а не значением первой позиции перечня.
        $this->assertStringStartsWith('ОБОРАЧИВАЕМОСТЬ на полках магазинов', $conclusion);
        $this->assertStringContainsString('значения отдельных позиций ниже им не являются', $conclusion);

        // Быстрее всех оборачивающиеся ранжируются по всем позициям, а не по усечённому перечню самых дорогих.
        $this->assertSomeQueryContains(['ORDER BY ifNull(sl.sold_quantity, 0) / st.stock_available DESC']);
    }

    public function test_partial_weeks_are_not_anomalies(): void
    {
        $rows = [['bucket' => '2026-07-27', 'value' => 45_900_000.0]];

        foreach (range(0, 7) as $week) {
            $rows[] = [
                'bucket' => date('Y-m-d', strtotime('2026-08-03 +'.($week * 7).' days')),
                'value' => 135_600_000.0 + $week * 300_000.0,
            ];
        }

        $rows[] = ['bucket' => '2026-09-28', 'value' => 17_100_000.0];

        $this->fakeClickHouse([...$this->freshness(), ['match' => 'AS bucket', 'rows' => $rows]]);

        $result = app(AnomalyDetectionTool::class)->execute([
            'mode' => 'time_series', 'measure' => 'revenue', 'grain' => 'week',
            'period_start' => '2026-08-01', 'period_end' => '2026-09-28',
            'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Бакалея']],
        ]);

        $this->assertSame([], $result['data']['anomalies'], 'Обрезок недели назван аномалией.');
        $this->assertSame(['2026-07-27', '2026-09-28'], $result['data']['partial_periods']);
        $this->assertSame(8, $result['data']['points_analyzed']);
        $this->assertStringContainsString('не называй их аномалией', $result['data']['conclusion']);
    }

    public function test_too_few_complete_steps_still_name_the_partial_ones(): void
    {
        $this->fakeClickHouse([
            ...$this->freshness(),
            ['match' => 'AS bucket', 'rows' => [
                ['bucket' => '2026-07-27', 'value' => 45_900_000.0],
                ['bucket' => '2026-08-03', 'value' => 135_600_000.0],
                ['bucket' => '2026-08-10', 'value' => 136_400_000.0],
                ['bucket' => '2026-08-17', 'value' => 137_100_000.0],
                ['bucket' => '2026-08-24', 'value' => 136_800_000.0],
                ['bucket' => '2026-08-31', 'value' => 17_100_000.0],
            ]],
        ]);

        $result = app(AnomalyDetectionTool::class)->execute([
            'mode' => 'time_series', 'measure' => 'revenue', 'grain' => 'week',
            'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
            'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Бакалея']],
        ]);

        $this->assertSame([], $result['data']['anomalies']);
        $this->assertSame(['2026-07-27', '2026-08-31'], $result['data']['partial_periods']);
    }

    public function test_the_network_series_comes_with_the_store_level(): void
    {
        $days = [];

        foreach (range(1, 20) as $day) {
            $days[] = ['bucket' => sprintf('2026-09-%02d', $day), 'value' => 1_000_000.0 + $day];
        }

        $this->fakeClickHouse([
            ...$this->freshness(),
            ['match' => 'AS bucket', 'rows' => $days],
            ['match' => 'GROUP BY item', 'rows' => [
                ['item' => 'Магазин 1', 'value' => 100.0],
                ['item' => 'Магазин 2', 'value' => 100.0],
                ['item' => 'Магазин 3', 'value' => 100.0],
                ['item' => 'Магазин 4', 'value' => 100.0],
                ['item' => 'Магазин 5', 'value' => 100.0],
            ]],
        ]);

        $result = app(AnomalyDetectionTool::class)->execute([
            'mode' => 'time_series', 'measure' => 'revenue', 'period' => 'last_30_days',
        ]);

        $this->assertArrayHasKey('store_level', $result['data']);
        $this->assertStringContainsString('По магазинам', $result['data']['conclusion']);
        $this->assertStringContainsString('два уровня', $result['data']['conclusion']);
    }

    public function test_an_empty_selection_by_threshold_is_not_the_absence_of_data(): void
    {
        $this->fakeClickHouse([
            ...$this->freshness(),
            ['match' => 'GROUP BY product_name, warehouse HAVING v < 0', 'rows' => [['n' => 539, 'total' => -11921.22]]],
            ['match' => 'd_warehouse', 'rows' => [
                ['d_product_name' => 'Стики нагреваемые', 'd_warehouse' => 'Супермаркет Краснодар Заречный', 'm_margin' => -281.65, 'm_revenue' => 1000.0],
            ]],
            ['match' => 'HAVING sum(margin) < 0', 'rows' => []],
            ['match' => 'GROUP BY d_product_name ORDER BY', 'rows' => [
                ['d_product_name' => 'Хлеб пшеничный', 'm_margin' => 296.52, 'm_revenue' => 900.0],
            ]],
        ]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['margin', 'revenue'], 'period' => 'last_30_days', 'dimensions' => ['product_name'],
            'order_by' => 'margin', 'order_direction' => 'asc', 'limit' => 20,
            'materiality' => [['measure' => 'margin', 'max_value' => 0]],
        ]);

        $conclusion = $result['data']['conclusion'];

        $this->assertStringContainsString('а не отсутствие данных', $conclusion);
        $this->assertStringContainsString('Хлеб пшеничный', $conclusion);
        $this->assertStringContainsString('539', $conclusion);
        $this->assertStringContainsString('Супермаркет Краснодар Заречный', $conclusion);
        $this->assertStringContainsString('Скажи оба уровня', $conclusion);
    }

    /**
     * «Найдено 10 пар на 980 тысяч» было пределом выборки, а не итогом: настоящая
     * совокупность — 249 пар на 8,06 млн. Итог берётся отдельным запросом без предела.
     */
    public function test_the_shortfall_total_is_the_population_not_the_shown_rows(): void
    {
        // Перечень, итог и разбивка по магазинам приходят одним запросом (GROUPING SETS), уровень — в grouping_level:
        // 0 — пара, 2 — магазин, 3 — итог. Правило стоит первым: запрос содержит «AS stores», как и справка о свежести.
        $this->fakeClickHouse([
            ['match' => 'grouping_level', 'rows' => [
                [
                    'grouping_level' => 0, 'product_name' => 'Виски «Купаж» 0,5 л', 'warehouse' => 'Гипермаркет Север',
                    'fact_total' => 15000.0, 'expected_total' => 115000.0, 'shortfall' => 100000.0,
                    'quantity_total' => 90.0, 'weak_months' => 3, 'months_with_sales' => 3,
                ],
                ['grouping_level' => 2, 'warehouse' => 'Гипермаркет Север', 'pairs' => 12, 'shortfall' => 410_000.5],
                ['grouping_level' => 3, 'pairs' => 249, 'stores' => 39, 'shortfall' => 8_056_226.77],
            ]],
            ['match' => 'any(sku) AS sku', 'rows' => [[
                'product_name' => 'Виски «Купаж» 0,5 л', 'warehouse' => 'Гипермаркет Север',
                'sku' => 'ALCO-00001', 'category' => 'Алкогольная продукция',
            ]]],
            ...$this->freshness(),
        ]);

        $data = app(UnderperformanceTool::class)->execute(['period' => 'last_90_days', 'limit' => 1])['data'];

        $this->assertSame(249, $data['totals']['positions']);
        $this->assertSame(1, $data['totals']['shown_positions']);
        $this->assertSame(39, $data['totals']['stores_affected']);
        $this->assertSame(8_056_226.77, $data['totals']['shortfall_total']);

        $this->assertStringContainsString('в 249 парах', $data['conclusion']);
        $this->assertStringContainsString('затронуто магазинов: 39', $data['conclusion']);
        $this->assertStringContainsString('«Гипермаркет Север» — 410 000,50', $data['conclusion']);
        $this->assertStringContainsString('итог по всем таким парам', $data['conclusion']);
    }

    /**
     * @param  list<string>  $needles
     */
    private function assertSomeQueryContains(array $needles): void
    {
        $found = false;

        Http::recorded(function (Request $request) use ($needles, &$found) {
            foreach ($needles as $needle) {
                if (! str_contains($request->body(), $needle)) {
                    return false;
                }
            }

            $found = true;

            return true;
        });

        $this->assertTrue($found, 'Ни один запрос не содержит: '.implode(' | ', $needles));
    }

    public function test_the_stock_of_the_stores_is_taken_apart_from_the_distribution_centers(): void
    {
        $this->fakeClickHouse([...$this->freshness()]);

        app(InventoryAnalyticsTool::class)->execute(['action' => 'overview', 'period' => 'last_90_days', 'warehouse_kind' => 'stores']);
        $this->assertSomeQueryContains(['warehouse IN (SELECT DISTINCT warehouse FROM']);

        Http::fake(fn () => Http::response(''));
        Http::assertNothingSent();

        $this->fakeClickHouse([...$this->freshness()]);

        app(InventoryAnalyticsTool::class)->execute(['action' => 'overview', 'period' => 'last_90_days', 'warehouse_kind' => 'distribution_centers']);
        $this->assertSomeQueryContains(['warehouse NOT IN (SELECT DISTINCT warehouse FROM']);
    }

    public function test_a_list_of_stores_narrows_the_stock_and_the_conclusion_says_so(): void
    {
        $this->fakeClickHouse([
            ...$this->freshness(),
            ['match' => 'AS dead_positions', 'rows' => [['positions' => 100, 'stock_value' => 1000.0, 'dead_positions' => 0, 'dead_value' => 0.0, 'stockout_positions' => 0]]],
            ['match' => 'USING (sku)', 'rows' => []],
            ['match' => 'AS state', 'rows' => [['state' => 'stopped', 'pairs' => 212, 'value' => 4_284_611.48, 'stores' => 3]]],
            ['match' => 'AS first_day', 'rows' => [['first_day' => '2024-09-29']]],
        ]);

        $result = app(InventoryAnalyticsTool::class)->execute([
            'action' => 'dead_stock', 'period' => 'last_90_days',
            'warehouses' => ['Гипермаркет Москва Северный', 'Супермаркет Москва Заречный'],
        ]);

        $this->assertSomeQueryContains(["warehouse IN ('Гипермаркет Москва Северный', 'Супермаркет Москва Заречный')"]);

        $conclusion = $result['data']['conclusion'];

        $this->assertStringContainsString('Расчёт ограничен магазинами (всего 2)', $conclusion);
        $this->assertStringContainsString('выбранным магазинам', $conclusion);
        $this->assertStringNotContainsString('ПО СЕТИ', $conclusion);
    }

    public function test_the_average_check_of_a_city_is_taken_over_its_stores_only(): void
    {
        $this->fakeClickHouse([...$this->freshness()]);

        app(AverageCheckTool::class)->execute([
            'period' => 'last_90_days',
            'warehouses' => ['Гипермаркет Москва Северный', 'Экспресс Москва Парковый'],
        ]);

        $this->assertSomeQueryContains(["warehouse IN ('Гипермаркет Москва Северный', 'Экспресс Москва Парковый')"]);
    }
}

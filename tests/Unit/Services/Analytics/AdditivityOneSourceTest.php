<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\Provenance;
use App\Services\Analytics\QueryCompiler;
use App\Services\Analytics\SemanticLayer;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\PivotQueryTool;
use App\Support\Measures;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Один источник правды о сложении показателей (DATA-016).
 *
 * Число чеков по категориям в таблице графика складывалось в итог 5 684 535 при настоящих 1 104 709: чек с товарами
 * разных категорий входит в каждую из них. Правило «по имени» этого не знало, а ответ инструмента знал. Теперь
 * `Measures::isAdditive` (графики, таблицы) и итоги `PivotQueryTool` спрашивают один и тот же слой.
 */
final class AdditivityOneSourceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_a_distinct_count_is_summed_only_along_the_dimensions_that_cannot_share_it(): void
    {
        // «Число чеков» описано в двух таблицах (продажи и заказы); без таблицы итог допустим, только если допустим в каждой.
        foreach ([null, 'warehouse', 'date', 'category', 'product_name'] as $dimension) {
            $this->assertFalse(Measures::isAdditive('orders_count', $dimension), 'orders_count по '.($dimension ?? 'неизвестному разрезу'));
        }

        // Число документов: один документ — один день и один магазин, но несколько категорий и товаров.
        $this->assertTrue(Measures::isAdditive('documents_count', 'warehouse'));
        $this->assertTrue(Measures::isAdditive('documents_count', 'date'));
        $this->assertFalse(Measures::isAdditive('documents_count', 'category'));
        $this->assertFalse(Measures::isAdditive('documents_count', 'product_name'));
        $this->assertFalse(Measures::isAdditive('documents_count'), 'Разрез неизвестен: строгое правило.');

        $this->assertTrue(Measures::isAdditive('sku_count', 'category'));
        $this->assertFalse(Measures::isAdditive('sku_count', 'warehouse'));
    }

    public function test_money_and_quantities_stay_additive_and_ratios_stay_not(): void
    {
        foreach (['revenue', 'quantity', 'profit', 'stock_value', 'writeoff_amount'] as $measure) {
            $this->assertTrue(Measures::isAdditive($measure), $measure);
            $this->assertTrue(Measures::isAdditive($measure, 'category'), $measure);
        }

        foreach (['average_check', 'margin_percent', 'share_percent', 'avg_price', 'price', 'check_from'] as $measure) {
            $this->assertFalse(Measures::isAdditive($measure), $measure);
        }
    }

    public function test_an_unknown_field_is_decided_by_its_name_only(): void
    {
        $this->assertTrue(Measures::isAdditive('some_new_total'));
        $this->assertFalse(Measures::isAdditive('some_new_average'));
    }

    /**
     * Класс: для любого показателя схемы ответ «по имени» не мягче ответа слоя. Иначе новый счётчик уникальных
     * снова попадёт в итог графика суммой.
     */
    public function test_no_schema_measure_is_summable_by_name_when_the_layer_forbids_it(): void
    {
        $schema = new AnalyticsSchema;
        $layer = new SemanticLayer($schema);
        $checked = 0;

        foreach ($schema->tables() as $table) {
            foreach (array_keys($schema->measures($table)) as $measure) {
                foreach (['warehouse', 'category', 'product_name', 'date'] as $dimension) {
                    if (! $layer->isAdditiveByName($measure, [$dimension])) {
                        $this->assertFalse(Measures::isAdditive($measure, $dimension), "{$measure} по {$dimension}");
                        $checked++;
                    }
                }
            }
        }

        $this->assertGreaterThan(10, $checked, 'В схеме должны быть показатели, которые нельзя складывать.');
    }

    public function test_the_tool_recomputes_a_total_it_cannot_sum_and_names_the_additivity(): void
    {
        $result = $this->pivot(['category'], ['orders_count']);

        // Строки по категориям: 60 + 50 = 110, а чеков в выборке 70 — чек входит в несколько категорий.
        $this->assertSame(70.0, (float) $result['data']['totals']['orders_count']);
        $this->assertFalse($result['data']['measures']['orders_count']['additive']);

        $metric = $result['provenance']['metrics'][0];
        $this->assertSame('orders_count', $metric['id']);
        $this->assertFalse($metric['additive'], 'По категориям чеки не складываются.');
        $this->assertTrue($metric['additive_along']['store']);
        $this->assertFalse($metric['additive_along']['category']);
    }

    public function test_the_same_count_is_additive_in_a_store_breakdown(): void
    {
        $result = $this->pivot(['warehouse'], ['orders_count', 'revenue']);
        $byId = array_column($result['provenance']['metrics'], null, 'id');

        $this->assertTrue($byId['orders_count']['additive']);
        $this->assertTrue($byId['revenue']['additive']);
        $this->assertSame('defined', $byId['revenue']['status']);
    }

    public function test_provenance_metrics_are_empty_for_results_without_a_schema_table(): void
    {
        $this->assertSame([], Provenance::metrics([]));
        $this->assertSame([], Provenance::metrics(['table' => 'no_such_table', 'measures' => ['revenue' => []]]));
        $this->assertSame([], Provenance::metrics(['table' => 'sales', 'measures' => ['not_a_measure' => []]]));
    }

    public function test_a_partly_defined_measure_carries_its_caveats(): void
    {
        $metrics = Provenance::metrics(['table' => 'sales', 'dimensions' => ['category'], 'measures' => ['margin' => []]]);

        $this->assertSame('partial', $metrics[0]['status']);
        $this->assertContains('zero_cost', $metrics[0]['caveats']);
        $this->assertTrue($metrics[0]['additive']);
    }

    /**
     * @param  list<string>  $dimensions
     * @param  list<string>  $measures
     * @return array<string, mixed>
     */
    private function pivot(array $dimensions, array $measures): array
    {
        $schema = new AnalyticsSchema;
        $warehouse = new class extends ClickHouseService
        {
            public function __construct() {}

            public function readQuery(string $query): array
            {
                if (str_contains($query, 'min(date)')) {
                    return [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]];
                }

                if (str_contains($query, 'max(updated_at)')) {
                    return [['updated_at' => '2026-12-03 03:00:00']];
                }

                if (str_contains($query, 'AS day, count() AS lines')) {
                    return [];
                }

                if (! str_contains($query, 'GROUP BY')) {
                    return [['m_orders_count' => 70, 'm_revenue' => 900.0]];
                }

                return str_contains($query, 'd_category')
                    ? [['d_category' => 'А', 'm_orders_count' => 60, 'm_revenue' => 500.0], ['d_category' => 'Б', 'm_orders_count' => 50, 'm_revenue' => 400.0]]
                    : [['d_warehouse' => 'Один', 'm_orders_count' => 40, 'm_revenue' => 500.0], ['d_warehouse' => 'Два', 'm_orders_count' => 30, 'm_revenue' => 400.0]];
            }
        };

        $tool = new PivotQueryTool($schema, new QueryCompiler($schema), new PeriodResolver, $warehouse, new DataFreshnessProbe($warehouse, $schema));

        $result = $tool->execute([
            'table' => 'sales',
            'measures' => $measures,
            'dimensions' => $dimensions,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
        ], null);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result;
    }
}

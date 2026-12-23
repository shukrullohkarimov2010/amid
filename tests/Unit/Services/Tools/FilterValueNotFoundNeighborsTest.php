<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\AbcXyzAnalysisTool;
use App\Services\Tools\InventoryAnalyticsTool;
use App\Services\Tools\SalesAnalyticsTool;
use App\Services\Tools\TrendAnalysisTool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Правило пакета 1б для соседних инструментов: название категории или склада, которого нет в данных,
 * не превращается в «выручка 0» и «остатков нет».
 *
 * Покрыты get_sales_analytics (все показатели), inventory_analytics и общий путь buildFilters
 * (analyze_trend, abc_xyz_analysis и другие инструменты со списком filters).
 */
final class FilterValueNotFoundNeighborsTest extends TestCase
{
    private const CATEGORIES = [
        'Алкогольная продукция', 'Бакалея', 'Бытовая химия', 'Гигиена и красота', 'Детское питание',
        'Замороженные продукты', 'Кондитерские изделия', 'Корма для животных', 'Кулинария и готовая еда',
        'Молочные продукты', 'Мясо и птица', 'Напитки безалкогольные', 'Овощи и фрукты', 'Рыба и морепродукты',
        'Табачная продукция', 'Товары для дома', 'Хлеб и выпечка', 'Чай и кофе',
    ];

    private const WAREHOUSES = ['Гипермаркет Москва Северный', 'Супермаркет Казань Северный', 'Экспресс Москва Парковый'];

    /** @var list<string> SQL всех запросов к витрине */
    private array $queries = [];

    private ?float $totalMargin = 200.0;

    private ?float $revenueWithCost = 1000.0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-10-03');
        $this->queries = [];

        $test = $this;

        $this->app->instance(ClickHouseService::class, new class($test) extends ClickHouseService
        {
            public function __construct(private readonly FilterValueNotFoundNeighborsTest $test) {}

            public function readQuery(string $query): array
            {
                return $this->test->answer($query);
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Ответ подставной витрины: справочники значений, границы данных и продажи по отбору.
     *
     * @return list<array<string, mixed>>
     */
    public function answer(string $query): array
    {
        $this->queries[] = $query;

        if (preg_match('/SELECT DISTINCT (\w+) AS value FROM/', $query, $m) === 1) {
            $values = $m[1] === 'category' ? self::CATEGORIES : self::WAREHOUSES;

            return array_map(static fn (string $value): array => ['value' => $value], $values);
        }

        return match (true) {
            str_contains($query, 'min(date)') => [['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 100]],
            str_contains($query, 'max(updated_at)') => [['updated_at' => '2026-10-01 07:50:03']],
            str_contains($query, 'AS available_rows') => [['available_rows' => 100, 'period_rows' => 0]],
            str_contains($query, 'AS period_label') => [
                ['period_label' => 'current', 'source_row_count' => 10, 'revenue' => 1000.0, 'margin' => 200.0, 'revenue_with_cost' => 1000.0],
                ['period_label' => 'comparison', 'source_row_count' => 8, 'revenue' => 800.0, 'margin' => 160.0, 'revenue_with_cost' => 800.0],
            ],
            str_contains($query, 'AS is_summary') => [['is_summary' => 1, 'source_row_count' => 10, 'total_orders' => 10, 'revenue' => 1000.0, 'margin' => 200.0, 'revenue_with_cost' => 1000.0]],
            str_contains($query, 'GROUP BY name, sku') => [['name' => 'Молоко', 'sku' => 'ML', 'quantity' => 10, 'revenue' => 1000.0]],
            str_contains($query, 'AS group_key') => [['group_key' => '2026-09-01', 'total' => 1234.5]],
            str_contains($query, 'AS total_margin') => [['total_revenue' => 1000.0, 'total_cost' => 800.0, 'total_margin' => $this->totalMargin, 'revenue_with_cost' => $this->revenueWithCost]],
            str_contains($query, 'count(DISTINCT document_id)') => [['total_transactions' => 10, 'total_revenue' => 1000.0]],
            default => [],
        };
    }

    public function test_the_margin_percent_is_counted_over_the_revenue_that_has_a_cost(): void
    {
        $this->revenueWithCost = 800.0;
        $data = $this->salesData('margin', []);

        $this->assertSame(25.0, $data['margin_percent']);
        $this->assertSame(800.0, $data['revenue_with_cost']);
    }

    public function test_an_unknown_margin_is_not_reported_as_zero(): void
    {
        $this->totalMargin = null;
        $this->revenueWithCost = null;
        $data = $this->salesData('margin', []);

        $this->assertNull($data['total_margin']);
        $this->assertNull($data['margin_percent']);
    }

    private function sales(): SalesAnalyticsTool
    {
        $healthCheck = $this->createMock(ClickHouseHealthCheck::class);
        $healthCheck->method('isAvailable')->willReturn(true);

        return new SalesAnalyticsTool($healthCheck);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function salesData(string $metric, array $extra): array
    {
        $result = $this->sales()->execute(['metric' => $metric, 'period_start' => '2026-09-01', 'period_end' => '2026-09-28'] + $extra);
        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result['data'];
    }

    private function allQueries(): string
    {
        return implode("\n", $this->queries);
    }

    private function distinctQueries(): int
    {
        return count(array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, 'SELECT DISTINCT')));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function metrics(): array
    {
        return [
            'revenue' => ['revenue'], 'margin' => ['margin'], 'average_check' => ['average_check'],
            'top_products' => ['top_products'], 'comparison' => ['comparison'], 'summary' => ['summary'],
        ];
    }

    #[DataProvider('metrics')]
    public function test_sales_an_unknown_category_returns_no_figures_for_every_metric(string $metric): void
    {
        $data = $this->salesData($metric, ['category' => 'Космические корабли']);

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame('Космические корабли', $data['filters_not_found'][0]['requested']);
        $this->assertSame(self::CATEGORIES, $data['filters_not_found'][0]['available_values']);
        $this->assertStringContainsString('Не называй ноль', $data['answer_guidance']);

        foreach (['total', 'data', 'products', 'total_revenue', 'total_margin', 'margin_percent', 'revenue', 'average_check', 'current_period'] as $figure) {
            $this->assertArrayNotHasKey($figure, $data, "В ответе «не найдено» не должно быть «{$figure}».");
        }

        $this->assertStringNotContainsString('sum(revenue)', $this->allQueries());
    }

    #[DataProvider('metrics')]
    public function test_sales_an_unknown_warehouse_returns_no_figures_for_every_metric(string $metric): void
    {
        $data = $this->salesData($metric, ['warehouse' => 'Атлантида']);

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame('warehouse', $data['filters_not_found'][0]['column']);
        $this->assertArrayNotHasKey('total', $data);
        $this->assertStringNotContainsString('sum(revenue)', $this->allQueries());
    }

    #[DataProvider('metrics')]
    public function test_sales_a_colloquial_category_is_resolved_and_reported_for_every_metric(string $metric): void
    {
        $data = $this->salesData($metric, ['category' => 'молочка']);
        $value = match ($metric) {
            'summary' => $data['revenue'],
            'comparison' => $data['current']['revenue'],
            'top_products' => $data['products'][0]['revenue'],
            'revenue' => $data['total'],
            default => $data['total_revenue'],
        };
        $this->assertSame($metric === 'revenue' ? 1234.5 : 1000.0, $value);

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertSame([['column' => 'category', 'requested' => 'молочка', 'resolved' => 'Молочные продукты']], $data['filter_resolutions']);
        $this->assertStringContainsString('«молочка» → «Молочные продукты»', $data['answer_guidance']);
        $this->assertStringContainsString("category = 'Молочные продукты'", $this->allQueries());
        $this->assertStringNotContainsString("'молочка'", $this->allQueries());
    }

    public function test_sales_a_found_value_behaves_as_before_and_is_not_reported(): void
    {
        $data = $this->salesData('revenue', ['category' => 'молочные ПРОДУКТЫ', 'warehouse' => 'супермаркет казань северный']);

        $this->assertSame(1234.5, $data['total']);
        $this->assertArrayNotHasKey('filter_resolutions', $data);
        $this->assertArrayNotHasKey('filters_not_found', $data);
        $this->assertStringContainsString("category = 'Молочные продукты'", $this->allQueries());
        $this->assertStringContainsString("warehouse = 'Супермаркет Казань Северный'", $this->allQueries());
    }

    public function test_sales_without_a_filter_asks_nothing_extra(): void
    {
        $data = $this->salesData('revenue', []);

        $this->assertSame(1234.5, $data['total']);
        $this->assertSame(0, $this->distinctQueries());
        $this->assertArrayNotHasKey('filter_resolutions', $data);
    }

    public function test_sales_an_empty_filter_asks_nothing_extra(): void
    {
        $this->salesData('revenue', ['category' => '', 'warehouse' => null]);

        $this->assertSame(0, $this->distinctQueries());
    }

    public function test_sales_an_unknown_category_next_to_a_good_warehouse_still_blocks(): void
    {
        $data = $this->salesData('revenue', ['category' => 'Фантастика', 'warehouse' => 'Супермаркет Казань Северный']);

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertCount(1, $data['filters_not_found']);
    }

    public function test_sales_a_period_outside_the_data_keeps_its_own_answer_and_resolution_note(): void
    {
        $result = $this->sales()->execute(['metric' => 'revenue', 'period_start' => '2023-02-01', 'period_end' => '2023-02-28', 'category' => 'молочка']);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['no_data_for_period']);
        $this->assertSame('Молочные продукты', $result['data']['filter_resolutions'][0]['resolved']);
    }

    public function test_inventory_an_unknown_category_says_the_name_is_wrong_not_that_stock_is_empty(): void
    {
        $data = app(InventoryAnalyticsTool::class)->execute(['category' => 'Космические корабли'])['data'];

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame([], $data['items']);
        $this->assertSame('overview', $data['action']);
        $this->assertSame(self::CATEGORIES, $data['filters_not_found'][0]['available_values']);
        $this->assertStringNotContainsString('остатков не найдено', $data['conclusion']);
        $this->assertStringNotContainsString('об отсутствии данных', $data['conclusion']);
    }

    public function test_inventory_an_unknown_warehouse_is_not_found(): void
    {
        $data = app(InventoryAnalyticsTool::class)->execute(['warehouse' => 'Атлантида', 'action' => 'dead_stock'])['data'];

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame('dead_stock', $data['action']);
        $this->assertSame('warehouse', $data['filters_not_found'][0]['column']);
    }

    public function test_inventory_a_list_of_warehouses_runs_for_the_found_ones(): void
    {
        $data = app(InventoryAnalyticsTool::class)->execute(['warehouses' => ['Супермаркет Казань Северный', 'Атлантида']])['data'];

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertSame('Атлантида', $data['filters_not_found'][0]['requested']);
        $this->assertStringContainsString("warehouse IN ('Супермаркет Казань Северный')", $this->allQueries());
        $this->assertStringNotContainsString('Атлантида', $this->allQueries());
    }

    public function test_inventory_a_colloquial_category_is_resolved_and_the_query_uses_the_canonical_name(): void
    {
        $data = app(InventoryAnalyticsTool::class)->execute(['category' => 'молочка'])['data'];

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertSame('Молочные продукты', $data['filter_resolutions'][0]['resolved']);
        $this->assertStringContainsString("category = 'Молочные продукты'", $this->allQueries());
        $this->assertStringContainsString('«молочка» → «Молочные продукты»', $data['answer_guidance']);
    }

    public function test_inventory_a_found_category_and_no_filter_keep_the_old_answer(): void
    {
        $found = app(InventoryAnalyticsTool::class)->execute(['category' => 'Молочные продукты'])['data'];
        $none = app(InventoryAnalyticsTool::class)->execute([])['data'];

        foreach ([$found, $none] as $data) {
            $this->assertArrayNotHasKey('filter_value_not_found', $data);
            $this->assertArrayNotHasKey('filter_resolutions', $data);
            $this->assertStringContainsString('остатков не найдено', $data['conclusion']);
        }
    }

    public function test_inventory_without_a_filter_asks_nothing_extra(): void
    {
        app(InventoryAnalyticsTool::class)->execute([]);

        $this->assertSame(0, $this->distinctQueries());
    }

    public function test_the_shared_filter_path_blocks_an_unknown_category_for_trend_and_abc(): void
    {
        foreach ([TrendAnalysisTool::class => ['measure' => 'revenue'], AbcXyzAnalysisTool::class => []] as $tool => $base) {
            $data = app($tool)->execute($base + [
                'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
                'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Космические корабли']],
            ])['data'];

            $this->assertTrue($data['filter_value_not_found'], $tool);
            $this->assertArrayNotHasKey('points', $data);
            $this->assertArrayNotHasKey('items', $data);
            $this->assertStringContainsString('Не называй ноль', $data['answer_guidance']);
        }
    }

    public function test_the_shared_filter_path_resolves_a_colloquial_category(): void
    {
        $data = app(TrendAnalysisTool::class)->execute([
            'measure' => 'revenue', 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'молочка']],
        ])['data'];

        $this->assertSame('Молочные продукты', $data['filter_resolutions'][0]['resolved']);
        $this->assertStringContainsString("category = 'Молочные продукты'", $this->allQueries());
    }

    public function test_the_shared_filter_path_leaves_other_filters_and_the_old_answer_alone(): void
    {
        $data = app(TrendAnalysisTool::class)->execute([
            'measure' => 'revenue', 'period_start' => '2026-09-01', 'period_end' => '2026-09-28',
            'filters' => [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'молок']],
        ])['data'];

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertArrayNotHasKey('filter_resolutions', $data);
        $this->assertSame(0, $this->distinctQueries());

        $plain = app(TrendAnalysisTool::class)->execute(['measure' => 'revenue', 'period_start' => '2026-09-01', 'period_end' => '2026-09-28'])['data'];

        $this->assertArrayNotHasKey('filter_value_not_found', $plain);
        $this->assertSame(0, $this->distinctQueries());
    }

    public function test_notes_of_one_call_do_not_leak_into_the_next_call_of_the_same_tool(): void
    {
        $tool = app(TrendAnalysisTool::class);
        $arguments = ['measure' => 'revenue', 'period_start' => '2026-09-01', 'period_end' => '2026-09-28'];

        $first = $tool->execute($arguments + ['filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'молочка']]])['data'];
        $second = $tool->execute($arguments)['data'];

        $this->assertSame('no_rows_in_period', $first['diagnosis']);
        $this->assertSame('no_rows_in_period', $second['diagnosis']);
        $this->assertArrayHasKey('filter_resolutions', $first);
        $this->assertArrayNotHasKey('filter_resolutions', $second);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Tools\EntityResolutionTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Число строк продаж категории не называется числом товаров.
 *
 * Живой прогон: «сколько товаров в категории «Молочные продукты»» — модель взяла из выдачи rows_in_data = 31 458
 * (строки продаж) и назвала это количеством товаров. В справочнике их 150.
 */
class ToolsKeepDataEntityResolutionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * @param  list<array<string, mixed>>  $candidateRows  строки поиска значения
     * @param  list<array<string, mixed>>  $skuRows  строки справочника по категориям
     */
    private function fakeMart(array $candidateRows, array $skuRows = []): void
    {
        $encode = static fn (array $rows): string => implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        ));

        Http::fake(function (Request $request) use ($candidateRows, $skuRows, $encode) {
            $body = $request->body();

            if (str_contains($body, 'min(date) AS first_date')) {
                return Http::response($encode([['first_date' => '2026-09-17', 'last_date' => '2026-11-15', 'rows' => 100]]));
            }

            if (str_contains($body, 'max(updated_at) AS updated_at')) {
                return Http::response($encode([['updated_at' => '2026-11-15 03:00:00']]));
            }

            if (str_contains($body, 'AS sku_count')) {
                return Http::response($encode($skuRows));
            }

            if (str_contains($body, 'GROUP BY value, position, distance')) {
                return Http::response($encode($candidateRows));
            }

            return Http::response('');
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveCategory(string $query): array
    {
        return app(EntityResolutionTool::class)->execute(['query' => $query, 'entity_type' => 'category'])['data'];
    }

    public function test_the_sales_rows_are_named_as_sales_rows(): void
    {
        $this->fakeMart(
            [['value' => 'Молочные продукты', 'label' => 'Молочные продукты', 'rows' => 31458, 'position' => 1, 'distance' => 0.0]],
            [['category' => 'Молочные продукты', 'sku_count' => 150]],
        );

        $candidate = $this->resolveCategory('Молочные продукты')['candidates'][0];

        $this->assertSame(31458, $candidate['sales_rows_in_data']);
        $this->assertSame('число строк продаж, а не число товаров', $candidate['sales_rows_description']);
        $this->assertArrayNotHasKey('rows_in_data', $candidate);
    }

    public function test_a_category_candidate_carries_the_number_of_products_from_the_directory(): void
    {
        $this->fakeMart(
            [['value' => 'Чай и кофе', 'label' => 'Чай и кофе', 'rows' => 12651, 'position' => 1, 'distance' => 0.0]],
            [['category' => 'Чай и кофе', 'sku_count' => 60]],
        );

        $data = $this->resolveCategory('Чай и кофе');

        $this->assertSame(60, $data['candidates'][0]['sku_count']);
        $this->assertSame('Чай и кофе', $data['resolved']);
        $this->assertStringContainsString('sku_count', $data['sku_count_note']);
        $this->assertStringContainsString('не число товаров', $data['sku_count_note']);
    }

    public function test_every_candidate_gets_its_own_product_count(): void
    {
        $this->fakeMart(
            [
                ['value' => 'Молочные продукты', 'label' => 'Молочные продукты', 'rows' => 31458, 'position' => 1, 'distance' => 0.0],
                ['value' => 'Замороженные продукты', 'label' => 'Замороженные продукты', 'rows' => 15694, 'position' => 0, 'distance' => 0.5],
            ],
            [['category' => 'Молочные продукты', 'sku_count' => 150], ['category' => 'Замороженные продукты', 'sku_count' => 75]],
        );

        $candidates = $this->resolveCategory('Молочные продукты')['candidates'];

        $this->assertSame(150, $candidates[0]['sku_count']);
        $this->assertSame(75, $candidates[1]['sku_count']);
    }

    public function test_an_unknown_directory_count_is_null_not_zero(): void
    {
        $this->fakeMart(
            [['value' => 'Чай и кофе', 'label' => 'Чай и кофе', 'rows' => 12651, 'position' => 1, 'distance' => 0.0]],
            [],
        );

        $candidate = $this->resolveCategory('Чай и кофе')['candidates'][0];

        $this->assertArrayHasKey('sku_count', $candidate);
        $this->assertNull($candidate['sku_count']);
    }

    public function test_the_product_count_query_reads_only_active_nomenclature(): void
    {
        $this->fakeMart(
            [['value' => 'Чай и кофе', 'label' => 'Чай и кофе', 'rows' => 12651, 'position' => 1, 'distance' => 0.0]],
            [['category' => 'Чай и кофе', 'sku_count' => 60]],
        );

        $this->resolveCategory('Чай и кофе');

        $queries = [];
        Http::recorded(function (Request $request) use (&$queries): void {
            $queries[] = $request->body();
        });
        $skuQuery = array_values(array_filter($queries, static fn (string $q): bool => str_contains($q, 'AS sku_count')));

        $this->assertCount(1, $skuQuery);
        $this->assertStringContainsString('nomenclature', $skuQuery[0]);
        $this->assertStringContainsString('is_active = 1', $skuQuery[0]);
        $this->assertStringStartsWith('SELECT', $skuQuery[0]);
    }

    public function test_a_warehouse_candidate_does_not_get_a_product_count(): void
    {
        $this->fakeMart(
            [['value' => 'Гипермаркет Москва Северный', 'label' => 'Гипермаркет Москва Северный', 'rows' => 20675, 'position' => 1, 'distance' => 0.1]],
        );

        $data = app(EntityResolutionTool::class)->execute(['query' => 'Москва Северный', 'entity_type' => 'warehouse'])['data'];

        $this->assertArrayNotHasKey('sku_count', $data['candidates'][0]);
        $this->assertArrayNotHasKey('sku_count_note', $data);
        $this->assertSame(20675, $data['candidates'][0]['sales_rows_in_data']);
    }

    public function test_order_rows_are_named_as_order_rows(): void
    {
        $this->fakeMart(
            [['value' => 'Отгружен', 'label' => 'Отгружен', 'rows' => 900, 'position' => 1, 'distance' => 0.0]],
        );

        $candidate = app(EntityResolutionTool::class)->execute(['query' => 'Отгружен', 'entity_type' => 'order_status'])['data']['candidates'][0];

        $this->assertSame(900, $candidate['orders_rows_in_data']);
        $this->assertArrayNotHasKey('sales_rows_in_data', $candidate);
        $this->assertStringContainsString('не число товаров', $candidate['orders_rows_description']);
    }

    public function test_a_product_candidate_is_unchanged(): void
    {
        $this->fakeMart([]);

        $data = app(EntityResolutionTool::class)->execute(['query' => 'несуществующий', 'entity_type' => 'product'])['data'];

        $this->assertSame([], $data['candidates']);
        $this->assertArrayNotHasKey('sku_count_note', $data);
    }
}

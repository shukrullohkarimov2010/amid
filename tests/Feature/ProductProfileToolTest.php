<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Tools\ProductProfileTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Карточка товара на поддельной витрине.
 *
 * Инструмент собирает в один ответ то, что модель раньше склеивала из
 * четырёх вызовов, — поэтому проверяется именно связность: справочник,
 * остатки, продажи и доля относятся к одному и тому же артикулу, а
 * неоднозначное название не превращается в выбор наугад.
 */
class ProductProfileToolTest extends TestCase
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
            $sql = $request->body();

            foreach ($routes as $route) {
                if (str_contains($sql, $route['match'])) {
                    return Http::response(implode("\n", array_map(
                        static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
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
                'rows' => [['first_date' => '2025-01-01', 'last_date' => '2026-08-09', 'rows' => 120000]],
            ],
            [
                'match' => 'max(updated_at) AS updated_at',
                'rows' => [['updated_at' => '2026-08-09 03:15:00']],
            ],
        ];
    }

    private function tool(): ProductProfileTool
    {
        return app(ProductProfileTool::class);
    }

    public function test_it_collects_the_whole_card_for_one_sku(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'any(name) AS item_name',
                'rows' => [[
                    'sku' => 'CHEM001',
                    'item_name' => 'Шампунь детский 400 мл',
                    'item_category' => 'Бытовая химия',
                    'item_unit' => 'шт',
                    'item_price' => 199.9,
                    'item_active' => 1,
                ]],
            ],
            [
                'match' => 'AS s_available',
                'rows' => [
                    ['warehouse' => 'Гипермаркет Казань', 's_quantity' => 120, 's_reserved' => 20, 's_available' => 100, 's_stock_value' => 23988.0],
                    ['warehouse' => 'Гипермаркет Москва', 's_quantity' => 80, 's_reserved' => 0, 's_available' => 80, 's_stock_value' => 15992.0],
                ],
            ],
            [
                'match' => 'AS p_orders_count',
                'rows' => [[
                    'p_revenue' => 250000.0,
                    'p_quantity' => 1250.0,
                    'p_margin' => 75000.0,
                    'p_margin_percent' => 30.0,
                    'p_orders_count' => 940,
                    'p_average_price' => 200.0,
                ]],
            ],
            [
                'match' => 'toStartOfMonth(date) AS bucket',
                'rows' => [
                    ['bucket' => '2026-06-01', 'revenue' => 120000.0, 'quantity' => 600.0],
                    ['bucket' => '2026-07-01', 'revenue' => 130000.0, 'quantity' => 650.0],
                ],
            ],
            [
                'match' => 'AND category =',
                'rows' => [['revenue' => 1000000.0]],
            ],
        ]);

        $result = $this->tool()->execute(['sku' => 'CHEM001']);

        $this->assertTrue($result['success'], $result['error'] ?? '');

        $data = $result['data'];

        $this->assertSame('CHEM001', $data['product']['sku']);
        $this->assertSame(199.9, $data['product']['price']);
        $this->assertSame(2, $data['stock']['warehouses_count']);
        $this->assertSame(200.0, $data['stock']['total_quantity']);
        $this->assertSame(180.0, $data['stock']['total_available']);
        $this->assertSame(250000.0, $data['sales']['revenue']);
        $this->assertCount(2, $data['monthly_dynamics']);

        // Доля считается приложением, а не моделью: 250 000 из 1 000 000.
        $this->assertSame(25.0, $data['category_share']['share_percent']);
    }

    /**
     * Несколько подходящих товаров — это повод спросить, а не выбрать.
     */
    public function test_an_ambiguous_name_returns_candidates_instead_of_a_guess(): void
    {
        $this->fakeClickHouse([
            ...$this->freshnessRoutes(),
            [
                'match' => 'any(name) AS item_name',
                'rows' => [
                    ['sku' => 'CHEM001', 'item_name' => 'Шампунь детский', 'item_category' => 'Бытовая химия', 'item_unit' => 'шт', 'item_price' => 199.9, 'item_active' => 1],
                    ['sku' => 'CHEM002', 'item_name' => 'Шампунь для волос', 'item_category' => 'Бытовая химия', 'item_unit' => 'шт', 'item_price' => 249.9, 'item_active' => 1],
                ],
            ],
        ]);

        $result = $this->tool()->execute(['name' => 'шампунь']);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['data']['found']);
        $this->assertCount(2, $result['data']['candidates']);
        $this->assertArrayNotHasKey('sales', $result['data']);
    }

    /**
     * Отсутствие товара — достоверный ответ, а не сбой.
     */
    public function test_a_missing_product_is_reported_as_absent(): void
    {
        $this->fakeClickHouse($this->freshnessRoutes());

        $result = $this->tool()->execute(['sku' => 'НЕТ-ТАКОГО']);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['data']['found']);
        $this->assertStringContainsString('не найден', $result['data']['conclusion']);
    }

    public function test_it_requires_a_product_identifier(): void
    {
        $this->fakeClickHouse($this->freshnessRoutes());

        $result = $this->tool()->execute([]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
    }

    /**
     * Витрина недоступна — инструмент обязан сказать об этом явно,
     * иначе пустая карточка будет пересказана как «товара нет».
     */
    public function test_it_fails_loudly_when_the_data_mart_is_down(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $result = $this->tool()->execute(['sku' => 'CHEM001']);

        $this->assertFalse($result['success']);
        $this->assertSame('data_source_unavailable', $result['code']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Analytics\CostRule;
use App\Services\Data\ClickHouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Окно «по магазинам»: клик по строке товара в таблице показателей.
 *
 * Цифры считает витрина запросом по точному наименованию товара и периоду панели — без языковой модели.
 */
final class ProductStoresTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Cache::put('analytics:data-freshness', [
            'sales_first_date' => '2026-11-04',
            'sales_last_date' => '2026-12-03',
            'sales_rows' => 100,
            'stock_updated_at' => null,
            'stock_balance_date' => null,
            'lag_days' => 0,
            'checked_at' => '2026-12-03 10:00:00',
            'available' => true,
        ], 300);
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    /** @param  list<array<string, mixed>>  $stores */
    private function warehouse(array $stores, array $total): void
    {
        $warehouse = $this->createMock(ClickHouseService::class);
        $warehouse->method('readQuery')->willReturnCallback(function (string $sql) use ($stores, $total): array {
            $this->queries[] = $sql;

            return str_contains($sql, 'GROUP BY warehouse') ? $stores : [$total];
        });
        $this->app->instance(ClickHouseService::class, $warehouse);
    }

    /** @return array<string, string> */
    private function body(): array
    {
        return ['product' => 'Гель для стирки Рамис 3л Универсальный', 'start' => '2026-11-04', 'end' => '2026-12-03'];
    }

    public function test_it_returns_every_store_with_shares_totals_and_the_source_line(): void
    {
        $this->warehouse([
            ['store_name' => 'Магазин Амид- 4 (Шелкокомбинат)', 'revenue_sum' => '300.5', 'margin_sum' => '60.25', 'quantity_sum' => '6', 'orders_sum' => '5', 'uncosted_sum' => '0'],
            ['store_name' => 'Магазин Амид- 3 (13 мкр.)', 'revenue_sum' => '100.5', 'margin_sum' => '20', 'quantity_sum' => '2', 'orders_sum' => '2', 'uncosted_sum' => '100.5'],
        ], ['revenue_sum' => '401', 'margin_sum' => '80.25', 'quantity_sum' => '8', 'orders_sum' => '7', 'uncosted_sum' => '100.5']);

        $response = $this->actingAs($this->user())->postJson(route('chat.product-stores'), $this->body())->assertOk();

        $response->assertJsonPath('product', 'Гель для стирки Рамис 3л Универсальный')
            ->assertJsonPath('period.start', '2026-11-04')
            ->assertJsonPath('period.end', '2026-12-03')
            ->assertJsonPath('data_first', '2026-11-04')
            ->assertJsonPath('data_last', '2026-12-03')
            ->assertJsonPath('stores.0.store', 'Магазин Амид- 4 (Шелкокомбинат)')
            ->assertJsonPath('stores.0.revenue', 300.5)
            ->assertJsonPath('stores.0.margin', 60.25)
            ->assertJsonPath('stores.0.quantity', 6)
            ->assertJsonPath('stores.0.orders', 5)
            ->assertJsonPath('stores.0.share_percent', 74.94)
            ->assertJsonPath('stores.1.share_percent', 25.06)
            ->assertJsonPath('stores.0.cost_missing_percent', 0)
            ->assertJsonPath('stores.1.cost_missing_percent', 100)
            ->assertJsonPath('totals.cost_missing_percent', 25.06)
            ->assertJsonPath('totals.stores', 2)
            ->assertJsonPath('totals.revenue', 401)
            ->assertJsonPath('totals.orders', 7)
            ->assertJsonPath('totals.share_percent', 100);

        $this->assertStringContainsString('Как получено', (string) $response->json('method'));
    }

    public function test_the_query_selects_the_exact_name_and_the_period_and_escapes_the_name(): void
    {
        $this->warehouse([], ['revenue_sum' => '0', 'margin_sum' => '0', 'quantity_sum' => '0', 'orders_sum' => '0']);

        $this->actingAs($this->user())->postJson(route('chat.product-stores'), [
            'product' => "Мороженое О'Хара 100г",
            'start' => '2026-11-04',
            'end' => '2026-11-30',
        ])->assertOk();

        $this->assertNotEmpty($this->queries);

        foreach ($this->queries as $sql) {
            $this->assertStringContainsString("product_name = 'Мороженое О\\'Хара 100г'", $sql);
            $this->assertStringContainsString("date >= '2026-11-04' AND date <= '2026-11-30'", $sql);
        }
    }

    public function test_a_product_that_was_not_sold_gives_an_empty_list_not_an_error(): void
    {
        $this->warehouse([], ['revenue_sum' => null, 'margin_sum' => null, 'quantity_sum' => null, 'orders_sum' => '0']);

        $this->actingAs($this->user())->postJson(route('chat.product-stores'), $this->body())
            ->assertOk()
            ->assertJsonPath('stores', [])
            ->assertJsonPath('totals.stores', 0)
            ->assertJsonPath('totals.share_percent', null);
    }

    public function test_a_product_without_any_recorded_cost_has_no_margin_rather_than_zero(): void
    {
        $this->warehouse([
            ['store_name' => 'Магазин Амид- 3 (13 мкр.)', 'revenue_sum' => '100.5', 'margin_sum' => null, 'quantity_sum' => '2', 'orders_sum' => '2', 'uncosted_sum' => '100.5'],
        ], ['revenue_sum' => '100.5', 'margin_sum' => null, 'quantity_sum' => '2', 'orders_sum' => '2', 'uncosted_sum' => '100.5']);

        $this->actingAs($this->user())->postJson(route('chat.product-stores'), $this->body())
            ->assertOk()
            ->assertJsonPath('stores.0.margin', null)
            ->assertJsonPath('totals.margin', null)
            ->assertJsonPath('totals.cost_missing_percent', 100);

        foreach ($this->queries as $sql) {
            if (str_contains($sql, 'margin_sum')) {
                $this->assertStringContainsString(CostRule::MARGIN.' AS margin_sum', $sql);
            }
        }
    }

    public function test_the_input_is_validated(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson(route('chat.product-stores'), [])->assertStatus(422)->assertJsonValidationErrors(['product', 'start', 'end']);
        $this->actingAs($user)->postJson(route('chat.product-stores'), ['product' => 'Х', 'start' => '2026-12-03', 'end' => '2026-11-04'])
            ->assertStatus(422)->assertJsonValidationErrors(['end']);
        $this->actingAs($user)->postJson(route('chat.product-stores'), ['product' => 'Х', 'start' => '03.12.2026', 'end' => '2026-12-04'])
            ->assertStatus(422)->assertJsonValidationErrors(['start']);
    }

    public function test_a_guest_has_no_access(): void
    {
        $this->postJson(route('chat.product-stores'), $this->body())->assertUnauthorized();
    }

    public function test_an_unavailable_source_is_reported_plainly(): void
    {
        $warehouse = $this->createMock(ClickHouseService::class);
        $warehouse->method('readQuery')->willThrowException(DataSourceUnavailableException::clickHouse());
        $this->app->instance(ClickHouseService::class, $warehouse);

        $this->actingAs($this->user())->postJson(route('chat.product-stores'), $this->body())
            ->assertStatus(503)
            ->assertJsonPath('message', 'Источник данных временно недоступен. Повторите попытку позже.');
    }

    public function test_an_uploaded_file_is_not_answered_from_the_mart(): void
    {
        $user = $this->user();
        UploadedDataset::factory()->create(['user_id' => $user->id, 'is_active' => true, 'expires_at' => now()->addDay()]);

        $this->warehouse([], []);

        $this->actingAs($user)->postJson(route('chat.product-stores'), $this->body())->assertStatus(409);
        $this->assertSame([], $this->queries, 'Запрос к витрине не должен уходить, когда выбран файл.');
    }
}

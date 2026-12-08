<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\ClickHouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Окно «чего не хватает» в магазине: клик по строке магазина в таблице нехватки.
 *
 * Живой вопрос «Чего не хватает на складах» отвечался числами и тремя примерами, а какие товары и в каких магазинах,
 * узнать было негде. Теперь по клику на магазин витрина отдаёт его товары, которые продаются, а остатка нет или он на исходе.
 */
final class StoreShortagesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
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
    }

    private function user(string $role = 'admin'): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function mart(array $rows): void
    {
        $mart = $this->createMock(ClickHouseService::class);
        $mart->method('readQuery')->willReturnCallback(function (string $sql) use ($rows): array {
            $this->queries[] = $sql;

            return $rows;
        });
        $this->app->instance(ClickHouseService::class, $mart);
    }

    /** @return array<string, string> */
    private function body(): array
    {
        return ['store' => 'Магазин Амид- 4 (Шелкокомбинат)', 'start' => '2026-09-06', 'end' => '2026-12-04'];
    }

    public function test_it_lists_what_is_gone_first_and_then_what_is_about_to_run_out(): void
    {
        // 90 дней: 180 шт — 2 в день; 90 шт — 1 в день.
        $this->mart([
            ['sku' => 'A', 'product_name' => 'Огурцы кг', 'category' => 'огурец', 'available' => '4', 'sold_quantity' => '180', 'revenue' => '900'],
            ['sku' => 'B', 'product_name' => 'Мандарин кг', 'category' => 'Мандарин', 'available' => '-2.016', 'sold_quantity' => '90', 'revenue' => '1000'],
            ['sku' => 'C', 'product_name' => 'Лук кг', 'category' => 'лук', 'available' => '10', 'sold_quantity' => '90', 'revenue' => '500'],
            ['sku' => 'D', 'product_name' => 'Помидоры кг', 'category' => 'помидор', 'available' => '0', 'sold_quantity' => '90', 'revenue' => '2500'],
        ]);

        $response = $this->actingAs($this->user())->postJson(route('chat.store-shortages'), $this->body())->assertOk();

        $response->assertJsonPath('store', 'Магазин Амид- 4 (Шелкокомбинат)')
            ->assertJsonPath('period.days', 90)
            ->assertJsonPath('threshold_days', 14)
            ->assertJsonPath('data_first', '2026-09-06')
            ->assertJsonPath('data_last', '2026-12-04')
            // Закончилось — по выручке: сперва «Помидоры» (2500), затем «Мандарин» (1000).
            ->assertJsonPath('items.0.product', 'Помидоры кг')
            ->assertJsonPath('items.0.status', 'sold_out')
            ->assertJsonPath('items.0.days_of_supply', null)
            ->assertJsonPath('items.1.product', 'Мандарин кг')
            ->assertJsonPath('items.1.status', 'sold_out')
            // Скоро закончится — по сроку: «Огурцы» хватит на 2 дня, «Лук» — на 10.
            ->assertJsonPath('items.2.product', 'Огурцы кг')
            ->assertJsonPath('items.2.status', 'running_low')
            ->assertJsonPath('items.2.average_daily_sales', 2)
            ->assertJsonPath('items.2.days_of_supply', 2)
            ->assertJsonPath('items.3.product', 'Лук кг')
            ->assertJsonPath('items.3.days_of_supply', 10)
            ->assertJsonPath('totals.sold_out', 2)
            ->assertJsonPath('totals.running_low', 2)
            ->assertJsonPath('totals.total', 4)
            ->assertJsonPath('totals.shown', 4);

        $this->assertStringContainsString('Как получено', (string) $response->json('method'));
        $this->assertStringContainsString('не продаётся, нехваткой не считается', (string) $response->json('method'));
    }

    public function test_the_query_takes_the_exact_store_and_the_period_and_only_goods_that_sell_there(): void
    {
        $this->mart([]);

        $this->actingAs($this->user())->postJson(route('chat.store-shortages'), [
            'store' => "Магазин О'Хара",
            'start' => '2026-11-01',
            'end' => '2026-11-30',
        ])->assertOk()->assertJsonPath('period.days', 30)->assertJsonPath('items', []);

        $this->assertCount(1, $this->queries);
        $sql = $this->queries[0];
        $this->assertSame(2, substr_count($sql, "warehouse = 'Магазин О\\'Хара'"), 'и остатки, и продажи отбираются по магазину');
        $this->assertStringContainsString("date >= '2026-11-01' AND date <= '2026-11-30'", $sql);
        $this->assertStringContainsString('ifNull(sl.sold_quantity, 0) > 0', $sql);
        $this->assertStringContainsString('sold_quantity / 30)', $sql);
    }

    public function test_only_the_most_important_rows_are_sent_but_the_totals_count_all(): void
    {
        $rows = [];

        for ($i = 1; $i <= 350; $i++) {
            $rows[] = ['sku' => "S{$i}", 'product_name' => "Товар {$i}", 'category' => 'К', 'available' => '0', 'sold_quantity' => '10', 'revenue' => (string) $i];
        }

        $this->mart($rows);

        $response = $this->actingAs($this->user())->postJson(route('chat.store-shortages'), $this->body())->assertOk();

        $response->assertJsonCount(300, 'items')
            ->assertJsonPath('totals.total', 350)
            ->assertJsonPath('totals.shown', 300)
            ->assertJsonPath('items.0.product', 'Товар 350');
    }

    public function test_the_input_is_validated(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson(route('chat.store-shortages'), [])->assertStatus(422)->assertJsonValidationErrors(['store', 'start', 'end']);
        $this->actingAs($user)->postJson(route('chat.store-shortages'), ['store' => 'Х', 'start' => '2026-12-03', 'end' => '2026-11-04'])
            ->assertStatus(422)->assertJsonValidationErrors(['end']);
    }

    public function test_a_guest_has_no_access(): void
    {
        $this->postJson(route('chat.store-shortages'), $this->body())->assertUnauthorized();
    }

    public function test_a_user_without_the_warehouse_right_is_refused_and_nothing_is_read(): void
    {
        $this->mart([]);

        $this->actingAs($this->user('client'))->postJson(route('chat.store-shortages'), $this->body())->assertForbidden();
        $this->assertSame([], $this->queries);
    }

    public function test_an_unavailable_source_is_reported_plainly(): void
    {
        $mart = $this->createMock(ClickHouseService::class);
        $mart->method('readQuery')->willThrowException(DataSourceUnavailableException::clickHouse());
        $this->app->instance(ClickHouseService::class, $mart);

        $this->actingAs($this->user())->postJson(route('chat.store-shortages'), $this->body())
            ->assertStatus(503)
            ->assertJsonPath('message', 'Источник данных временно недоступен. Повторите попытку позже.');
    }

    /**
     * Витрина с товарами двух категорий: запрос без условия по категории получил бы обе. Проверка запроса — та же,
     * что у настоящего соединения.
     */
    private function martOfTwoCategories(): void
    {
        $mart = $this->createMock(ClickHouseService::class);
        $mart->method('readQuery')->willReturnCallback(function (string $sql): array {
            CategoryScope::assertScoped($sql);
            $this->queries[] = $sql;

            return array_values(array_filter(
                [
                    ['sku' => 'A', 'product_name' => 'Кукла', 'category' => 'Игрушки', 'available' => '0', 'sold_quantity' => '90', 'revenue' => '100'],
                    ['sku' => 'B', 'product_name' => 'Атлас', 'category' => 'Книга', 'available' => '0', 'sold_quantity' => '90', 'revenue' => '200'],
                ],
                static fn (array $row): bool => ! str_contains($sql, CategoryScope::marker()) || str_contains($sql, "'{$row['category']}'"),
            ));
        });
        $this->app->instance(ClickHouseService::class, $mart);
    }

    public function test_a_category_manager_sees_only_the_pinned_categories(): void
    {
        $this->martOfTwoCategories();
        $manager = $this->user('category-manager');
        UserCategory::factory()->create(['user_id' => $manager->id, 'category' => 'Игрушки']);

        $response = $this->actingAs($manager)->postJson(route('chat.store-shortages'), $this->body())->assertOk();

        $response->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.product', 'Кукла')
            ->assertJsonPath('totals.total', 1);

        $this->assertCount(1, $this->queries);
        $this->assertSame(2, substr_count($this->queries[0], "category IN ('Игрушки')"), 'и остатки, и продажи отбираются по категории');
        $this->assertSame(2, substr_count($this->queries[0], CategoryScope::marker()));
    }

    public function test_a_category_manager_without_categories_is_refused_and_nothing_is_read(): void
    {
        $this->martOfTwoCategories();

        $response = $this->actingAs($this->user('category-manager'))->postJson(route('chat.store-shortages'), $this->body())
            ->assertForbidden();

        $this->assertStringContainsString('За вами не закреплено ни одной категории', (string) $response->json('message'));
        $this->assertSame([], $this->queries);
    }

    public function test_an_administrator_is_not_limited_by_categories(): void
    {
        $this->martOfTwoCategories();

        $this->actingAs($this->user())->postJson(route('chat.store-shortages'), $this->body())->assertOk()->assertJsonCount(2, 'items');

        $this->assertStringNotContainsString(CategoryScope::marker(), $this->queries[0]);
    }

    public function test_an_uploaded_file_is_not_answered_from_the_mart(): void
    {
        $user = $this->user();
        UploadedDataset::factory()->create(['user_id' => $user->id, 'is_active' => true, 'expires_at' => now()->addDay()]);
        $this->mart([]);

        $this->actingAs($user)->postJson(route('chat.store-shortages'), $this->body())->assertStatus(409);
        $this->assertSame([], $this->queries, 'Запрос к витрине не должен уходить, когда выбран файл.');
    }
}

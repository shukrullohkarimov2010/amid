<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\KnowsTheStores;
use App\Contracts\ToolInterface;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Models\UserCategory;
use App\Models\UserStoreScope;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Charts\DrilldownAccess;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\ToolRegistry;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use ReflectionProperty;
use Tests\Support\FakeAllStores;
use Tests\TestCase;

/**
 * Права на окна детализации: клик по строке таблицы не открывает ни чужих магазинов, ни чужих категорий.
 *
 * Окна «по магазинам», «чего не хватает», «что залежалось» и страницы таблицы считает витрина. Область пользователя
 * (контракт C2) ставится на каждый запрос: у ограниченного по городу пользователя в запросе только магазины города,
 * чужой магазин, названный в теле запроса, получает отказ, а повтор того же запроса другим пользователем или после
 * запроса администратора не берёт чужое из кэша. Право `module.analytics` у окна «по магазинам» не проверяется
 * намеренно (D-012), поэтому здесь его нет.
 */
final class WidgetsDrilldownScopeTest extends TestCase
{
    use RefreshDatabase;

    private const NORTH_1 = 'Лавка Север- 1 (Ф1 Берёзовка1)';

    private const NORTH_2 = 'Лавка Север- 2 (Ф2 Берёзовка2)';

    private const SOUTH_3 = 'Лавка Юг- 3 (Ф3 Липовка1)';

    /** @var list<string> */
    public array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        Carbon::setTestNow('2026-12-04');
        Cache::put('analytics:data-freshness', [
            'sales_first_date' => '2026-09-06',
            'sales_last_date' => '2026-12-03',
            'sales_rows' => 100,
            'stock_updated_at' => null,
            'stock_balance_date' => null,
            'lag_days' => 0,
            'checked_at' => '2026-12-04 10:00:00',
            'available' => true,
        ], 300);

        $this->app->instance(KnowsTheStores::class, new FakeAllStores);
        $this->forgetKnownScopesTable();
        $this->app->instance(ClickHouseService::class, $this->warehouse());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->forgetKnownScopesTable();

        parent::tearDown();
    }

    private function forgetKnownScopesTable(): void
    {
        (new ReflectionProperty(AccessScope::class, 'storeScopesTableKnown'))->setValue(null, false);
    }

    /**
     * Витрина, которая, как настоящая, отказывает запросу без условия по любому из измерений области и записывает запросы.
     */
    private function warehouse(): ClickHouseService
    {
        $test = $this;

        return new class($test) extends ClickHouseService
        {
            public function __construct(private readonly WidgetsDrilldownScopeTest $test) {}

            public function readQuery(string $query): array
            {
                AccessScope::assertScoped($query);
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);
                $this->test->queries[] = $query;

                return [];
            }
        };
    }

    private function user(string $role = 'admin', string ...$categories): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        foreach ($categories as $category) {
            UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
        }

        return $user;
    }

    private function inCity(User $user, string $city): User
    {
        UserStoreScope::factory()->city($city)->create(['user_id' => $user->id]);

        return $user;
    }

    /** @return array<string, string> */
    private function body(string $key, string $value): array
    {
        return [$key => $value, 'start' => '2026-11-05', 'end' => '2026-12-03'];
    }

    /**
     * @return list<string>
     */
    private function salesQueries(): array
    {
        return array_values(array_filter($this->queries, static fn (string $query): bool => str_contains($query, 'warehouse')));
    }

    public function test_the_inventory_windows_stay_closed_to_a_store_limited_user_until_the_tool_proves_the_store_scope(): void
    {
        $user = $this->inCity($this->user('category-manager', 'Игрушки'), 'Берёзовка');
        $this->queries = [];

        foreach (['chat.store-shortages', 'chat.store-dead-stock'] as $route) {
            foreach ([self::NORTH_1, self::SOUTH_3] as $store) {
                $this->actingAs($user)->postJson(route($route), $this->body('store', $store))
                    ->assertForbidden()
                    ->assertJsonPath('message', 'Нет доступа к остаткам и складам.');
            }
        }

        $this->assertSame([], $this->queries, 'Отказ приходит до расчёта: ни свой, ни чужой магазин в витрину не запрашивается.');
    }

    public function test_a_named_store_outside_the_scope_is_not_allowed_and_an_unlimited_scope_allows_any(): void
    {
        $limited = new AccessScope(null, [self::NORTH_1, self::NORTH_2]);

        $this->assertTrue(DrilldownAccess::storeAllowed($limited, self::NORTH_1));
        $this->assertFalse(DrilldownAccess::storeAllowed($limited, self::SOUTH_3));
        $this->assertFalse(DrilldownAccess::storeAllowed($limited, self::NORTH_1.' '), 'Название сверяется точно, без «похожих».');
        $this->assertFalse(DrilldownAccess::storeAllowed(new AccessScope(null, []), self::NORTH_1), 'Область без магазинов закрыта целиком.');
        $this->assertTrue(DrilldownAccess::storeAllowed(AccessScope::unrestricted(), self::SOUTH_3));
        $this->assertSame(['limited' => true, 'stores_count' => 2, 'categories_count' => null], DrilldownAccess::describe($limited));
        $this->assertSame(['limited' => false, 'stores_count' => null, 'categories_count' => null], DrilldownAccess::describe(AccessScope::unrestricted()));
    }

    public function test_the_product_window_asks_only_for_the_users_stores(): void
    {
        $user = $this->inCity($this->user('marketer'), 'Берёзовка');
        $this->queries = [];

        $this->actingAs($user)->postJson(route('chat.product-stores'), $this->body('product', 'Товар'))
            ->assertOk()
            ->assertJsonPath('scope.limited', true)
            ->assertJsonPath('scope.stores_count', 2);

        $this->assertNotEmpty($this->salesQueries());

        foreach ($this->salesQueries() as $query) {
            $this->assertStringContainsString("warehouse IN ('".self::NORTH_1."', '".self::NORTH_2."')", $query);
        }
    }

    public function test_a_user_without_limits_is_not_limited_and_not_refused(): void
    {
        $this->queries = [];

        $this->actingAs($this->user())->postJson(route('chat.store-shortages'), $this->body('store', self::SOUTH_3))
            ->assertOk()
            ->assertJsonPath('scope.limited', false);
        $this->actingAs($this->user())->postJson(route('chat.product-stores'), $this->body('product', 'Товар'))
            ->assertOk()
            ->assertJsonPath('scope.limited', false);

        foreach ($this->salesQueries() as $query) {
            $this->assertStringNotContainsString('warehouse IN (', $query);
        }
    }

    public function test_a_repeat_and_another_user_never_take_the_foreign_stores_from_a_cache(): void
    {
        $admin = $this->user();
        $limited = $this->inCity($this->user('marketer'), 'Липовка');
        $body = $this->body('product', 'Товар');

        $this->actingAs($admin)->postJson(route('chat.product-stores'), $body)->assertOk();
        $this->actingAs($admin)->postJson(route('chat.product-stores'), $body)->assertOk();

        $this->queries = [];
        $this->actingAs($limited)->postJson(route('chat.product-stores'), $body)->assertOk();
        $afterAdmin = $this->salesQueries();

        $this->assertNotEmpty($afterAdmin, 'Запрос ограниченного пользователя идёт в витрину, а не берётся из кэша администратора.');

        foreach ($afterAdmin as $query) {
            $this->assertStringContainsString("warehouse IN ('".self::SOUTH_3."')", $query);
            $this->assertStringNotContainsString(self::NORTH_1, $query);
        }

        // И обратно: после ограниченного пользователя администратор снова видит без ограничения.
        $this->queries = [];
        $this->actingAs($admin)->postJson(route('chat.product-stores'), $body)->assertOk();

        foreach ($this->salesQueries() as $query) {
            $this->assertStringNotContainsString('warehouse IN (', $query);
        }
    }

    public function test_a_category_limited_manager_gets_the_category_condition_in_every_window(): void
    {
        $manager = $this->user('category-manager', 'Игрушки');
        $this->queries = [];

        $this->actingAs($manager)->postJson(route('chat.product-stores'), $this->body('product', 'Товар'))->assertOk();
        $this->actingAs($manager)->postJson(route('chat.store-shortages'), $this->body('store', self::NORTH_1))->assertOk();
        $this->actingAs($manager)->postJson(route('chat.store-dead-stock'), $this->body('store', self::NORTH_1))->assertOk();

        $this->assertNotEmpty($this->salesQueries());

        foreach ($this->salesQueries() as $query) {
            $this->assertStringContainsString('Игрушки', $query);
            $this->assertStringContainsString(CategoryScope::marker(), $query);
        }
    }

    public function test_a_table_key_replayed_by_a_narrower_user_reports_that_users_row_count(): void
    {
        $user = $this->user();
        $registry = new ToolRegistry;
        $registry->register(new class implements ToolInterface
        {
            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(name: 'run_pivot_query', description: 'тест', inputSchema: ['type' => 'object', 'properties' => []]);
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                // У листающего область уже: в рейтинге 12 строк, а не 23, как в ключе администратора.
                return ['success' => true, 'data' => ['rows' => [['product_name' => 'Товар 1', 'revenue' => 10.0]], 'rows_in_selection' => 12]];
            }

            public function authorized(?User $user): bool
            {
                return $user !== null;
            }

            public function isReadOnly(): bool
            {
                return true;
            }
        });
        $this->app->instance(ToolRegistry::class, $registry);

        $token = Crypt::encryptString(json_encode([
            'tool' => 'run_pivot_query',
            'arguments' => ['measures' => ['revenue'], 'dimensions' => ['product_name'], 'period' => 'last_30_days', 'limit' => 10],
            'columns' => ['product_name', 'revenue'],
            'label' => 'product_name',
            'size' => 10,
            'total' => 23,
        ], JSON_UNESCAPED_UNICODE));

        $this->actingAs($user)->postJson(route('chat.table-page'), ['token' => $token, 'page' => 2])
            ->assertOk()
            ->assertJsonPath('total', 12)
            ->assertJsonPath('pages', 2);

        // Третья страница есть у администратора (23 строки), у листающего её нет, и размер чужого рейтинга не раскрывается.
        $this->actingAs($user)->postJson(route('chat.table-page'), ['token' => $token, 'page' => 3])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'страниц — 2'));
    }
}

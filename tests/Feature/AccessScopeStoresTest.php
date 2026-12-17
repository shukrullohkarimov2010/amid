<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\KnowsTheStores;
use App\Exceptions\CategoryScopeViolationException;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationExport;
use App\Models\User;
use App\Models\UserCategory;
use App\Models\UserStoreScope;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\ClickHouseAssortment;
use App\Services\Analytics\ClickHouseStores;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\ProductStoreBreakdown;
use App\Services\Analytics\Provenance;
use App\Services\Analytics\QueryCompiler;
use App\Services\Analytics\StoreDeadStockBreakdown;
use App\Services\Analytics\StoreShortageBreakdown;
use App\Services\Analytics\VirtualStockRule;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\StoreScope;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\FilterValueResolver;
use App\Services\Tools\InventoryAnalyticsTool;
use App\Services\Tools\PivotQueryTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use ReflectionProperty;
use Tests\Support\FakeAllStores;
use Tests\TestCase;

/**
 * Права по магазинам (D-005, контракты C2 и C8).
 *
 * Пользователь со строкой в `user_store_scopes` читает витрину только по магазинам своего уровня иерархии (город,
 * регион, группа, магазин). Область — одна на все места: условие ставит компилятор, а перед отправкой запроса его
 * наличие проверяется по обоим измерениям (категории и магазины). Кэши и справочники несут отпечаток области.
 */
final class AccessScopeStoresTest extends TestCase
{
    use RefreshDatabase;

    public const NORTH_1 = 'Лавка Север- 1 (Ф1 Берёзовка1)';

    public const NORTH_2 = 'Лавка Север- 2 (Ф2 Берёзовка2)';

    public const SOUTH_3 = 'Лавка Юг- 3 (Ф3 Липовка1)';

    public const WEST_5 = 'Лавка Запад- 5';

    private FakeAllStores $directory;

    /** @var list<string> */
    public array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        Carbon::setTestNow('2026-12-04');

        $this->directory = new FakeAllStores;
        $this->app->instance(KnowsTheStores::class, $this->directory);
        $this->forgetKnownScopesTable();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->forgetKnownScopesTable();

        parent::tearDown();
    }

    /**
     * Область помнит, что таблица областей по магазинам есть; тест, который её убирает, сбрасывает это знание.
     */
    private function forgetKnownScopesTable(): void
    {
        (new ReflectionProperty(AccessScope::class, 'storeScopesTableKnown'))->setValue(null, false);
    }

    private function user(string $role = 'marketer', string ...$categories): User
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

    /**
     * Витрина, которая, как настоящая проверка, отказывает запросу без условия по любому из измерений области.
     */
    private function warehouse(): ClickHouseService
    {
        $test = $this;

        return new class($test) extends ClickHouseService
        {
            public function __construct(private readonly AccessScopeStoresTest $test) {}

            public function readQuery(string $query): array
            {
                AccessScope::assertScoped($query);
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);
                $this->test->queries[] = $query;

                if (str_contains($query, 'min(date)')) {
                    return [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]];
                }

                if (str_contains($query, 'AS available_rows')) {
                    return [['available_rows' => 1000, 'period_rows' => 0]];
                }

                // Справочник магазинов (не таблица витрины): отдаёт все названия, как настоящий.
                if (str_contains($query, '.stores WHERE name != ')) {
                    return array_map(
                        static fn (string $name): array => ['name' => $name],
                        [AccessScopeStoresTest::NORTH_1, AccessScopeStoresTest::NORTH_2, AccessScopeStoresTest::SOUTH_3, AccessScopeStoresTest::WEST_5],
                    );
                }

                if (str_contains($query, 'SELECT DISTINCT warehouse AS value')) {
                    $all = [AccessScopeStoresTest::NORTH_1, AccessScopeStoresTest::NORTH_2, AccessScopeStoresTest::SOUTH_3, AccessScopeStoresTest::WEST_5];

                    return array_map(
                        static fn (string $name): array => ['value' => $name],
                        array_values(array_filter($all, static fn (string $name): bool => ! str_contains($query, 'warehouse IN (') || str_contains($query, "'{$name}'"))),
                    );
                }

                return [];
            }
        };
    }

    private function isMartMetadata(string $query): bool
    {
        return str_contains($query, 'min(date)') || str_contains($query, 'max(updated_at)') || str_contains($query, 'max(period)')
            || str_contains($query, 'AS day, count() AS lines');
    }

    private function pivot(ClickHouseService $warehouse): PivotQueryTool
    {
        $schema = new AnalyticsSchema;

        return new PivotQueryTool(
            $schema,
            new QueryCompiler($schema),
            new PeriodResolver,
            $warehouse,
            new DataFreshnessProbe($warehouse, $schema),
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function ask(User $user, array $arguments = []): array
    {
        $this->queries = [];

        return $this->pivot($this->warehouse())->execute($arguments + [
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['product_name'],
            'period' => 'last_30_days',
        ], $user);
    }

    /**
     * @return list<string>
     */
    private function salesQueries(): array
    {
        return array_values(array_filter($this->queries, fn (string $q): bool => str_contains($q, 'analytics.sales') && ! $this->isMartMetadata($q)));
    }

    // -------------------------------------------------------------------------------------------------------------
    // Кто чем ограничен
    // -------------------------------------------------------------------------------------------------------------

    public function test_without_rows_the_user_is_not_limited_by_stores_as_before(): void
    {
        $access = AccessScope::forUser($this->user());

        $this->assertNull($access->stores);
        $this->assertNull($access->categories);
        $this->assertSame('all', $access->hash);
        $this->assertFalse($access->isRestricted());
        $this->assertNull(AccessScope::forUser(null)->stores);
        $this->assertSame('', AccessScope::andCondition('sales'));
    }

    public function test_without_the_table_nobody_is_limited_by_stores(): void
    {
        $user = $this->inCity($this->user(), 'Берёзовка');
        Schema::drop('user_store_scopes');
        $this->forgetKnownScopesTable();

        $this->assertNull(AccessScope::forUser($user)->stores);
    }

    public function test_a_city_scope_gives_exactly_the_stores_of_that_city(): void
    {
        $user = $this->inCity($this->user(), 'Берёзовка');

        $access = AccessScope::forUser($user);

        $this->assertSame([self::NORTH_1, self::NORTH_2], $access->stores);
        $this->assertNull($access->categories);
        $this->assertTrue($access->limitsStores());
        $this->assertNotSame('all', $access->hash);
    }

    public function test_a_new_store_in_the_city_widens_the_access_without_any_code_change(): void
    {
        $user = $this->inCity($this->user(), 'Липовка');
        $before = AccessScope::forUser($user);

        $this->directory->add('Лавка Юг- 6 (Ф6 Липовка2)');

        $after = AccessScope::forUser($user);

        $this->assertSame([self::SOUTH_3], $before->stores);
        $this->assertSame([self::SOUTH_3, 'Лавка Юг- 6 (Ф6 Липовка2)'], $after->stores);
        $this->assertNotSame($before->hash, $after->hash, 'Кэши прежней области не должны отдаваться по новой.');
    }

    public function test_a_store_of_another_city_does_not_enter_the_access(): void
    {
        $user = $this->inCity($this->user(), 'Липовка');

        $this->directory->add('Лавка Север- 7 (Ф7 Берёзовка3)');

        $this->assertSame([self::SOUTH_3], AccessScope::forUser($user)->stores);
    }

    public function test_several_rows_are_united_and_order_does_not_matter(): void
    {
        $first = $this->user();
        $this->inCity($first, 'Липовка');
        UserStoreScope::factory()->forStore(self::WEST_5)->create(['user_id' => $first->id]);

        $second = $this->user();
        UserStoreScope::factory()->forStore(self::WEST_5)->create(['user_id' => $second->id]);
        $this->inCity($second, 'Липовка');

        // Названия в области отсортированы: порядок строк в таблице значения не имеет.
        $this->assertSame([self::WEST_5, self::SOUTH_3], AccessScope::forUser($first)->stores);
        $this->assertTrue(AccessScope::forUser($first)->equals(AccessScope::forUser($second)));
    }

    public function test_a_network_row_lifts_the_limit_and_an_administrator_is_never_limited(): void
    {
        $user = $this->inCity($this->user(), 'Липовка');
        UserStoreScope::factory()->network()->create(['user_id' => $user->id]);

        $admin = $this->inCity($this->user('admin'), 'Липовка');

        $this->assertNull(AccessScope::forUser($user)->stores);
        $this->assertNull(AccessScope::forUser($admin)->stores);
    }

    public function test_a_region_and_a_group_scope_expand_through_the_hierarchy(): void
    {
        config()->set('semantic-layer.dimensions.store.regions', ['Северный округ' => ['Берёзовка', 'Осиновка']]);
        config()->set('semantic-layer.dimensions.store.groups', ['Малые' => [self::SOUTH_3]]);

        $regional = $this->user();
        UserStoreScope::factory()->region('Северный округ')->create(['user_id' => $regional->id]);
        $grouped = $this->user();
        UserStoreScope::factory()->group('Малые')->create(['user_id' => $grouped->id]);

        $this->assertSame([self::WEST_5, self::NORTH_1, self::NORTH_2], AccessScope::forUser($regional)->stores);
        $this->assertSame([self::SOUTH_3], AccessScope::forUser($grouped)->stores);
    }

    public function test_both_dimensions_are_kept_together(): void
    {
        $manager = $this->inCity($this->user('category-manager', 'Игрушки'), 'Берёзовка');

        $access = AccessScope::forUser($manager);

        $this->assertSame(['Игрушки'], $access->categories);
        $this->assertSame([self::NORTH_1, self::NORTH_2], $access->stores);
        $this->assertFalse($access->equals(new AccessScope(['Игрушки'], null)));
        $this->assertFalse($access->equals(new AccessScope(null, [self::NORTH_1, self::NORTH_2])));
        $this->assertTrue($access->equals(new AccessScope(['Игрушки'], [self::NORTH_2, self::NORTH_1])));
    }

    public function test_an_unknown_city_is_closed_not_opened(): void
    {
        $user = $this->inCity($this->user(), 'Город, которого нет');

        $this->assertSame([], AccessScope::forUser($user)->stores);

        $result = $this->ask($user);

        $this->assertFalse($result['success'] ?? true);
        $this->assertSame('category_scope', $result['code'] ?? null);
        $this->assertSame([], $this->queries, 'Запрос к витрине при пустой области не отправляется.');
    }

    // -------------------------------------------------------------------------------------------------------------
    // Одно место применения и проверка перед отправкой
    // -------------------------------------------------------------------------------------------------------------

    public function test_every_query_carries_the_user_stores_and_never_a_foreign_one(): void
    {
        $user = $this->inCity($this->user(), 'Берёзовка');

        $result = $this->ask($user);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([self::NORTH_1, self::NORTH_2], $result['data']['store_scope']);

        $this->assertNotEmpty($this->salesQueries());
        $this->assertCount(1, array_filter($this->salesQueries(), static fn (string $sql): bool => str_contains($sql, 'AS available_rows')));

        foreach ($this->salesQueries() as $query) {
            $this->assertStringContainsString("warehouse IN ('".self::NORTH_1."', '".self::NORTH_2."')", $query);
            $this->assertStringContainsString(StoreScope::marker(), $query);
            $this->assertStringNotContainsString(self::SOUTH_3, $query);
            $this->assertStringNotContainsString(self::WEST_5, $query);
        }
    }

    public function test_a_repeated_question_and_another_user_never_get_the_foreign_stores(): void
    {
        $north = $this->inCity($this->user(), 'Берёзовка');
        $south = $this->inCity($this->user(), 'Липовка');

        foreach ([$north, $south, $north, $south] as $user) {
            $own = AccessScope::forUser($user)->stores;
            $foreign = array_diff([self::NORTH_1, self::NORTH_2, self::SOUTH_3, self::WEST_5], $own);
            $this->ask($user);

            $this->assertNotEmpty($this->salesQueries());

            foreach ($this->salesQueries() as $query) {
                $this->assertStringContainsString('warehouse IN ('.implode(', ', array_map(static fn (string $name): string => "'".$name."'", $own)).')', $query);

                foreach ($foreign as $name) {
                    $this->assertStringNotContainsString($name, $query, 'Чужой магазин не должен попасть в запрос.');
                }
            }
        }
    }

    public function test_the_category_and_store_limits_are_both_in_the_same_query(): void
    {
        $manager = $this->inCity($this->user('category-manager', 'Игрушки'), 'Липовка');

        $this->assertTrue($this->ask($manager)['success'] ?? false);

        foreach ($this->salesQueries() as $query) {
            $this->assertStringContainsString("category IN ('Игрушки')", $query);
            $this->assertStringContainsString("warehouse IN ('".self::SOUTH_3."')", $query);
        }
    }

    public function test_derived_filters_and_their_subqueries_stay_inside_the_store_scope(): void
    {
        $user = $this->inCity($this->user(), 'Берёзовка');

        $result = $this->ask($user, [
            'measures' => ['quantity'],
            'filters' => [['column' => 'piece_goods', 'operator' => 'eq', 'value' => 1]],
        ]);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        $this->queries = [];
        $unsold = $this->pivot($this->warehouse())->execute(
            ['table' => 'nomenclature', 'measures' => ['sku_count'], 'filters' => [['column' => 'unsold_in_period', 'operator' => 'between', 'value' => ['2026-09-10', '2026-09-30']]]],
            $user,
        );

        $this->assertTrue($unsold['success'] ?? false, json_encode($unsold, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($this->queries);
    }

    public function test_the_share_of_the_whole_is_named_as_a_share_of_the_allowed_stores(): void
    {
        $user = $this->inCity($this->user(), 'Берёзовка');

        $result = $this->ask($user);

        $this->assertStringContainsString('доступным вам магазинам', json_encode($result['data'] ?? [], JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function test_a_query_that_bypasses_the_compiler_is_stopped(): void
    {
        $this->expectException(CategoryScopeViolationException::class);

        AccessScope::run(new AccessScope(null, [self::NORTH_1]), static fn () => AccessScope::assertScoped('SELECT sum(revenue) FROM analytics.sales WHERE date >= today()'));
    }

    public function test_a_query_with_the_compiler_condition_passes(): void
    {
        AccessScope::run(new AccessScope(null, [self::NORTH_1]), function (): void {
            AccessScope::assertScoped('SELECT sum(revenue) FROM analytics.sales WHERE date >= today()'.AccessScope::andCondition('sales'));
        });

        $this->addToAssertionCount(1);
    }

    public function test_a_marker_typed_by_the_user_does_not_pass_for_the_real_one(): void
    {
        $this->expectException(CategoryScopeViolationException::class);

        AccessScope::run(new AccessScope(null, [self::NORTH_1]), static fn () => AccessScope::assertScoped(
            "SELECT 1 FROM analytics.sales WHERE product_name = 'store-scope:0000000000000000'",
        ));
    }

    public function test_every_table_reference_needs_its_own_store_condition(): void
    {
        $this->expectException(CategoryScopeViolationException::class);

        AccessScope::run(new AccessScope(null, [self::NORTH_1]), function (): void {
            // Условие стоит у продаж, а подзапрос к остаткам его не получил.
            AccessScope::assertScoped(
                'SELECT 1 FROM analytics.sales WHERE sku IN (SELECT sku FROM analytics.stock WHERE quantity > 0)'.AccessScope::andCondition('sales'),
            );
        });
    }

    public function test_the_real_connection_refuses_before_sending(): void
    {
        $this->expectException(CategoryScopeViolationException::class);

        AccessScope::run(new AccessScope(null, [self::NORTH_1]), static fn () => app(ClickHouseService::class)->readQuery('SELECT count() FROM analytics.sales'));
    }

    public function test_tables_without_a_store_column_are_closed_unless_they_are_network_level_references(): void
    {
        foreach (['ledger', 'contracts', 'supplier_payments'] as $table) {
            try {
                AccessScope::run(new AccessScope(null, [self::NORTH_1]), static fn () => AccessScope::assertScoped('SELECT count() FROM analytics.'.$table));
                $this->fail('Таблица «'.$table.'» без столбца магазина обязана быть закрыта.');
            } catch (CategoryScopeViolationException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['nomenclature', 'price_history', 'current_prices'] as $table) {
            AccessScope::run(new AccessScope(null, [self::NORTH_1]), static fn () => AccessScope::assertScoped('SELECT count() FROM analytics.'.$table));
            $this->addToAssertionCount(1);
        }
    }

    public function test_the_same_tables_are_open_without_a_store_limit(): void
    {
        AccessScope::assertScoped('SELECT count() FROM analytics.ledger');
        AccessScope::run(new AccessScope(null, null), static fn () => AccessScope::assertScoped('SELECT 1 FROM analytics.contracts'));

        $this->addToAssertionCount(2);
    }

    public function test_a_transfer_needs_both_of_its_stores_to_be_allowed(): void
    {
        AccessScope::run(new AccessScope(null, [self::NORTH_1, self::NORTH_2]), function (): void {
            $condition = AccessScope::condition('transfers');

            $this->assertStringContainsString('from_warehouse IN (', $condition);
            $this->assertStringContainsString('to_warehouse IN (', $condition);
            $this->assertSame(1, substr_count($condition, StoreScope::marker()));
        });
    }

    public function test_a_new_table_with_a_store_column_is_scoped_by_default(): void
    {
        $this->assertSame(['warehouse'], AccessScope::storeColumns('sales'));
        $this->assertSame(['warehouse'], AccessScope::storeColumns('stock'));
        $this->assertSame(['from_warehouse', 'to_warehouse'], AccessScope::storeColumns('transfers'));
        $this->assertSame([], AccessScope::storeColumns('ledger'));
        $this->assertFalse(AccessScope::isNetworkLevel('ledger'));
        $this->assertTrue(AccessScope::isNetworkLevel('nomenclature'));
    }

    public function test_nested_scopes_only_narrow(): void
    {
        $inner = AccessScope::run(
            new AccessScope(null, [self::NORTH_1, self::SOUTH_3]),
            fn (): ?array => AccessScope::run(new AccessScope(null, [self::SOUTH_3, self::WEST_5]), static fn (): ?array => StoreScope::active()),
        );

        $this->assertSame([self::SOUTH_3], $inner);

        $kept = AccessScope::run(new AccessScope(null, [self::NORTH_1]), fn (): ?array => AccessScope::run(new AccessScope(null, null), static fn (): ?array => StoreScope::active()));
        $this->assertSame([self::NORTH_1], $kept);

        $this->assertNull(StoreScope::active());
    }

    public function test_the_scope_is_released_after_an_error(): void
    {
        try {
            AccessScope::run(new AccessScope(['Игрушки'], [self::NORTH_1]), static function (): void {
                throw new \RuntimeException('сбой');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNull(StoreScope::active());
        $this->assertNull(CategoryScope::active());
    }

    public function test_information_about_the_mart_itself_is_read_outside_the_scope(): void
    {
        $seen = AccessScope::run(new AccessScope(['Игрушки'], [self::NORTH_1]), static fn (): array => CategoryScope::withoutScope(
            static fn (): array => [CategoryScope::active(), StoreScope::active()],
        ));

        $this->assertSame([null, null], $seen);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Справочники и кэши
    // -------------------------------------------------------------------------------------------------------------

    public function test_the_store_directory_shows_only_the_stores_of_the_scope(): void
    {
        Http::fake(fn (Request $request) => Http::response(implode("\n", array_map(
            static fn (string $name): string => json_encode(['name' => $name, 'city' => '', 'format' => '', 'is_distribution_center' => 0], JSON_UNESCAPED_UNICODE),
            [self::NORTH_1, self::SOUTH_3, self::WEST_5],
        ))));

        $stores = app(ClickHouseStores::class);

        $own = AccessScope::run(new AccessScope(null, [self::SOUTH_3]), static fn (): array => array_column($stores->stores(), 'name'));
        $all = array_column($stores->stores(), 'name');

        $this->assertSame([self::SOUTH_3], $own);
        $this->assertSame([self::NORTH_1, self::SOUTH_3, self::WEST_5], $all);
        $this->assertSame([self::NORTH_1, self::SOUTH_3, self::WEST_5], array_column($stores->allStores(), 'name'));
    }

    public function test_the_warehouse_list_of_the_assortment_is_per_scope_for_cold_and_warm_cache(): void
    {
        $this->actingAs($this->inCity($this->user(), 'Берёзовка'));
        $assortment = new ClickHouseAssortment($this->warehouse(), new AnalyticsSchema);

        $this->assertSame([self::NORTH_1, self::NORTH_2], $assortment->warehouses());

        // Кэш тёплый, область другая: список берётся свой, а не соседний.
        $this->actingAs($this->inCity($this->user(), 'Липовка'));
        $this->assertSame([self::SOUTH_3], $assortment->warehouses());

        $this->actingAs($this->user());
        $this->assertSame([self::NORTH_1, self::NORTH_2, self::SOUTH_3, self::WEST_5], $assortment->warehouses());

        $this->actingAs($this->inCity($this->user(), 'Берёзовка'));
        $this->assertSame([self::NORTH_1, self::NORTH_2], $assortment->warehouses());
    }

    public function test_the_known_values_of_a_filter_are_read_and_cached_inside_the_scope(): void
    {
        $resolver = new FilterValueResolver($this->warehouse(), new AnalyticsSchema);
        $scope = new AccessScope(null, [self::NORTH_1, self::NORTH_2]);

        $outcome = AccessScope::run($scope, fn (): array => $resolver->check('sales', [
            'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => self::SOUTH_3]],
        ]));

        // Чужой магазин для пользователя не существует: ни как значение, ни как подсказка.
        $this->assertNotEmpty($outcome['not_found']);
        $this->assertNotContains(self::SOUTH_3, $outcome['not_found'][0]['suggestions']);
        $this->assertNotContains(self::WEST_5, $outcome['not_found'][0]['suggestions']);

        $this->assertTrue(Cache::has('analytics:filter-values:sales:warehouse:scope:'.$scope->hash));
        $this->assertFalse(Cache::has('analytics:filter-values:sales:warehouse'), 'Список области не попадает в общий кэш.');

        // Запросы к самим таблицам витрины несут условие; справочник магазинов (analytics.stores) таблицей витрины не является.
        $onMart = array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'analytics.sales')));
        $this->assertNotEmpty($onMart);

        foreach ($onMart as $query) {
            $this->assertStringContainsString(StoreScope::marker(), $query);
        }
    }

    public function test_a_store_outside_the_scope_does_not_exist_for_the_user_even_in_the_store_directory(): void
    {
        $resolver = new FilterValueResolver($this->warehouse(), new AnalyticsSchema);
        $arguments = ['filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => self::SOUTH_3]]];

        $own = AccessScope::run(new AccessScope(null, [self::NORTH_1]), fn (): array => $resolver->check('sales', $arguments));
        $network = $resolver->check('sales', $arguments);

        $this->assertSame([], $own['without_rows'], 'Чужой магазин не раскрывается как «есть, но без строк».');
        $this->assertNotEmpty($own['not_found']);

        // Для сети тот же магазин существует.
        $this->assertSame([], $network['not_found']);

        // «requested» повторяет слова самого пользователя; из данных о других магазинах в ответе нет ничего.
        $this->assertNotContains(self::SOUTH_3, $own['not_found'][0]['suggestions']);
        $this->assertNotContains(self::SOUTH_3, $own['not_found'][0]['available_values'] ?? []);
        $this->assertNotEmpty($network['arguments']);
    }

    public function test_the_provenance_names_the_store_limit(): void
    {
        $limited = AccessScope::run(new AccessScope(['Игрушки'], [self::NORTH_1, self::NORTH_2]), static fn (): array => Provenance::scope());
        $stores = AccessScope::run(new AccessScope(null, [self::NORTH_1]), static fn (): array => Provenance::scope());
        $none = Provenance::scope();

        $this->assertTrue($limited['limited']);
        $this->assertSame(1, $limited['categories_count']);
        $this->assertSame(2, $limited['stores_count']);
        $this->assertStringContainsString('магазинам (2)', (string) $limited['note']);
        $this->assertStringContainsString('категориям (1)', (string) $limited['note']);

        $this->assertTrue($stores['limited']);
        $this->assertSame(0, $stores['categories_count']);
        $this->assertSame(1, $stores['stores_count']);

        $this->assertFalse($none['limited']);
        $this->assertNull($none['stores_count']);
        $this->assertNull($none['note']);
        $this->assertSame('all', Provenance::scopeHash());
    }

    // -------------------------------------------------------------------------------------------------------------
    // Окна детализации
    // -------------------------------------------------------------------------------------------------------------

    public function test_the_drill_down_windows_stay_inside_the_scope_whoever_calls_them(): void
    {
        $this->actingAs($this->inCity($this->user(), 'Берёзовка'));
        $warehouse = $this->warehouse();
        $schema = new AnalyticsSchema;
        $this->queries = [];

        (new ProductStoreBreakdown($warehouse, $schema))->for('Товар', '2026-11-05', '2026-12-04');
        (new StoreShortageBreakdown($warehouse, $schema))->for(self::NORTH_1, '2026-11-05', '2026-12-04');
        // Чужой магазин, названный в запросе, не раскрывается: условие по доступным магазинам стоит рядом.
        (new StoreShortageBreakdown($warehouse, $schema))->for(self::SOUTH_3, '2026-11-05', '2026-12-04');
        (new StoreDeadStockBreakdown($warehouse, $schema, app(VirtualStockRule::class)))->for(self::NORTH_2, '2026-11-05', '2026-12-04');

        $this->assertNotEmpty($this->queries);

        foreach ($this->queries as $query) {
            $this->assertStringContainsString("warehouse IN ('".self::NORTH_1."', '".self::NORTH_2."')", $query);
            $this->assertStringContainsString(StoreScope::marker(), $query);
        }
    }

    public function test_the_drill_down_of_an_unrestricted_user_is_unchanged(): void
    {
        $this->actingAs($this->user());
        $warehouse = $this->warehouse();
        $this->queries = [];

        (new ProductStoreBreakdown($warehouse, new AnalyticsSchema))->for('Товар', '2026-11-05', '2026-12-04');

        $this->assertNotEmpty($this->queries);

        foreach ($this->queries as $query) {
            $this->assertStringNotContainsString('warehouse IN (', $query);
            $this->assertStringNotContainsString('store-scope:', $query);
        }
    }

    // -------------------------------------------------------------------------------------------------------------
    // Инструменты, которые область по магазинам не учитывают
    // -------------------------------------------------------------------------------------------------------------

    public function test_a_tool_that_does_not_enforce_the_store_scope_is_closed_to_a_store_restricted_user(): void
    {
        $free = $this->user('category-manager', 'Игрушки');
        $limited = $this->inCity($this->user('category-manager', 'Игрушки'), 'Берёзовка');

        $inventory = app(InventoryAnalyticsTool::class);

        // Без записей по магазинам ничего не меняется; с записью инструмент, не умеющий условия по магазину, закрыт.
        $this->assertTrue($inventory->authorized($free));
        $this->assertFalse($inventory->authorized($limited));
        $this->assertTrue(app(PivotQueryTool::class)->authorized($limited));
        $this->assertTrue($inventory->authorized($this->user('admin')));
    }

    // -------------------------------------------------------------------------------------------------------------
    // Передача диалога (DATA-006)
    // -------------------------------------------------------------------------------------------------------------

    /**
     * @return array{0: User, 1: Conversation}
     */
    private function conversationOf(User $sender): array
    {
        $thread = Conversation::factory()->for($sender)->create(['title' => 'Выручка по магазинам']);

        ChatMessage::query()->create(['conversation_id' => $thread->getKey(), 'user_id' => $sender->getKey(), 'role' => 'user', 'content' => 'какая выручка']);
        ChatMessage::query()->create([
            'conversation_id' => $thread->getKey(),
            'user_id' => $sender->getKey(),
            'role' => 'assistant',
            'content' => 'Выручка составила 100 ₽.',
            'meta' => ['tool_calls' => [['name' => 'run_pivot_query']]],
        ]);

        return [$sender, $thread];
    }

    private function shareTo(User $sender, Conversation $thread, User $recipient): TestResponse
    {
        return $this->actingAs($sender)->postJson("/chat/conversations/{$thread->getKey()}/share", ['recipient_id' => $recipient->getKey()]);
    }

    public function test_figures_of_the_whole_network_are_not_handed_to_a_store_restricted_user(): void
    {
        [$sender, $thread] = $this->conversationOf($this->user());

        $response = $this->shareTo($sender, $thread, $this->inCity($this->user(), 'Берёзовка'))->assertStatus(422);

        $this->assertStringContainsString('отдельные магазины', (string) $response->json('errors.recipient_id.0'));
        $this->assertSame(0, ConversationExport::query()->count());
    }

    public function test_a_store_restricted_sender_hands_figures_only_to_someone_who_sees_all_of_their_stores(): void
    {
        [$sender, $thread] = $this->conversationOf($this->inCity($this->user(), 'Берёзовка'));

        $this->shareTo($sender, $thread, $this->inCity($this->user(), 'Липовка'))->assertStatus(422);

        $narrower = $this->user();
        UserStoreScope::factory()->forStore(self::NORTH_1)->create(['user_id' => $narrower->id]);
        $this->shareTo($sender, $thread, $narrower)->assertStatus(422);
        $this->assertSame(0, ConversationExport::query()->count());

        // Равная, более широкая и неограниченная области — можно.
        $this->shareTo($sender, $thread, $this->inCity($this->user(), 'Берёзовка'))->assertCreated();

        $wider = $this->inCity($this->user(), 'Берёзовка');
        UserStoreScope::factory()->city('Липовка')->create(['user_id' => $wider->id]);
        $this->shareTo($sender, $thread, $wider)->assertCreated();

        $this->shareTo($sender, $thread, $this->user())->assertCreated();
        $this->shareTo($sender, $thread, $this->user('admin'))->assertCreated();
        $this->assertSame(4, ConversationExport::query()->count());
    }

    public function test_a_new_store_in_the_senders_city_is_compared_by_the_same_rule(): void
    {
        [$sender, $thread] = $this->conversationOf($this->inCity($this->user(), 'Липовка'));
        $recipient = $this->user();
        UserStoreScope::factory()->forStore(self::SOUTH_3)->create(['user_id' => $recipient->id]);

        $this->shareTo($sender, $thread, $recipient)->assertCreated();

        // Город отправителя вырос, а получатель по-прежнему видит один магазин: теперь передача закрыта.
        $this->directory->add('Лавка Юг- 6 (Ф6 Липовка2)');

        $this->shareTo($sender, $thread, $recipient)->assertStatus(422);
    }
}

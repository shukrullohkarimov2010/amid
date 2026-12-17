<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\CategoryScopeViolationException;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\ClosestProducts;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\ProductStoreBreakdown;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\RoleCategoryAccess;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\AverageCheckTool;
use App\Services\Tools\PivotQueryTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Пользователь без права «видеть все категории» читает витрину только в закреплённых за ним категориях.
 */
final class CategoryScopeTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    public array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        Carbon::setTestNow('2026-12-04');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function userWithRole(string $role, string ...$categories): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        foreach ($categories as $category) {
            UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
        }

        return $user;
    }

    /**
     * Витрина, которая, как настоящая проверка, отказывает запросу без условия по категории.
     */
    private function warehouse(): ClickHouseService
    {
        $test = $this;

        return new class($test) extends ClickHouseService
        {
            public function __construct(private readonly CategoryScopeTest $test) {}

            public function readQuery(string $query): array
            {
                CategoryScope::assertScoped($query);
                // Как на настоящем соединении: запрос обязан пройти и защиту «только чтение» (в ней нельзя комментарии).
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);
                $this->test->queries[] = $query;

                if (str_contains($query, 'min(date)')) {
                    return [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]];
                }

                if (str_contains($query, 'AS available_rows')) {
                    return [['available_rows' => 1000, 'period_rows' => 0]];
                }

                if (str_contains($query, 'AS m_sku_count')) {
                    return [['m_sku_count' => 1, 'source_row_count' => 1]];
                }

                if (str_contains($query, 'SELECT DISTINCT category AS value')) {
                    $all = ['Игрушки', 'Книга', 'Молочка'];

                    return array_map(
                        static fn (string $name): array => ['value' => $name],
                        array_values(array_filter($all, static fn (string $name): bool => ! str_contains($query, 'category IN (') || str_contains($query, "'{$name}'"))),
                    );
                }

                return [];
            }
        };
    }

    /**
     * Сведения о самой витрине (границы дат), которые читаются вне ограничения.
     */
    private function isMartMetadata(string $query): bool
    {
        return str_contains($query, 'min(date)') || str_contains($query, 'max(updated_at)') || str_contains($query, 'max(period)')
            // Полнота последних дней (DATA-010): число строк и магазинов по датам, без категорий и товаров — сведения о самой витрине.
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
     * @return array<string, mixed>
     */
    private function ask(User $user, array $arguments): array
    {
        $this->queries = [];

        return $this->pivot($this->warehouse())->execute($arguments + ['table' => 'sales', 'period' => 'last_30_days'], $user);
    }

    public function test_who_is_restricted(): void
    {
        $this->assertNull(CategoryScope::forUser(null));
        $this->assertNull(CategoryScope::forUser($this->userWithRole('admin')));
        $this->assertNull(CategoryScope::forUser($this->userWithRole('marketer')));
        $this->assertNull(CategoryScope::forUser($this->userWithRole('financial-analyst')));
        $this->assertSame([], CategoryScope::forUser($this->userWithRole('category-manager')));
        $this->assertSame(['Игрушки', 'Книга'], CategoryScope::forUser($this->userWithRole('category-manager', 'Книга', 'Игрушки')));
    }

    public function test_the_right_lifts_the_restriction(): void
    {
        $manager = $this->userWithRole('category-manager', 'Книга');
        $manager->givePermissionTo('view_all_categories');

        $this->assertNull(CategoryScope::forUser($manager));
    }

    public function test_every_query_carries_the_assigned_categories(): void
    {
        $manager = $this->userWithRole('category-manager', 'Игрушки', 'Книга');

        $result = $this->ask($manager, ['measures' => ['revenue'], 'dimensions' => ['product_name']]);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        $onSales = array_values(array_filter($this->queries, fn (string $q): bool => str_contains($q, 'analytics.sales') && ! $this->isMartMetadata($q)));
        $this->assertNotEmpty($onSales);

        foreach ($onSales as $query) {
            $this->assertStringContainsString("category IN ('Игрушки', 'Книга')", $query);
        }
    }

    /**
     * DATA-004: производные отборы («штучные», «не продавались в периоде») и пояснение «из них на складе» ходят
     * в другие таблицы подзапросами. Витрина-проверка отказывает любому запросу, где обращений к таблицам больше,
     * чем условий по категориям, поэтому каждый запрос здесь проходит её целиком.
     */
    public function test_derived_filters_and_their_follow_up_queries_stay_inside_the_scope(): void
    {
        $manager = $this->userWithRole('category-manager', 'Игрушки', 'Книга');

        $piece = $this->ask($manager, ['measures' => ['quantity'], 'dimensions' => ['product_name'], 'filters' => [['column' => 'piece_goods', 'operator' => 'eq', 'value' => 1]]]);
        $this->assertTrue($piece['success'] ?? false, json_encode($piece, JSON_UNESCAPED_UNICODE));

        $this->queries = [];
        $unsold = $this->pivot($this->warehouse())->execute(
            ['table' => 'nomenclature', 'measures' => ['sku_count'], 'filters' => [['column' => 'unsold_in_period', 'operator' => 'between', 'value' => ['2026-09-10', '2026-09-30']]]],
            $manager,
        );
        $this->assertTrue($unsold['success'] ?? false, json_encode($unsold, JSON_UNESCAPED_UNICODE));

        $stocked = array_values(array_filter($this->queries, static fn (string $q): bool => str_contains($q, 'AS stocked')));
        $this->assertCount(1, $stocked, 'Пояснение «из них на складе» должно выполняться.');
        $this->assertSame(3, substr_count($stocked[0], CategoryScope::marker()), 'Справочник, продажи и остатки — по условию на каждое обращение.');
    }

    public function test_the_role_limit_reaches_every_query_of_a_role_that_sees_all_categories(): void
    {
        RoleCategoryAccess::sync('marketer', 'module.analytics', ['Книга']);

        $result = $this->ask($this->userWithRole('marketer'), ['measures' => ['revenue'], 'dimensions' => ['product_name']]);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        $onSales = array_values(array_filter($this->queries, fn (string $q): bool => str_contains($q, 'analytics.sales') && ! $this->isMartMetadata($q)));
        $this->assertNotEmpty($onSales);

        foreach ($onSales as $query) {
            $this->assertStringContainsString("category IN ('Книга')", $query);
            $this->assertStringNotContainsString('Игрушки', $query);
        }
    }

    public function test_pinned_categories_outside_the_role_limit_give_a_refusal_not_a_zero(): void
    {
        RoleCategoryAccess::sync('category-manager', 'module.analytics', ['Книга']);

        $result = $this->ask($this->userWithRole('category-manager', 'Игрушки'), ['measures' => ['revenue'], 'dimensions' => ['product_name']]);

        $this->assertFalse($result['success']);
        $this->assertSame('no_categories', $result['code']);
        $this->assertSame([], $this->queries);
    }

    public function test_a_manager_without_categories_gets_a_refusal_not_a_zero(): void
    {
        $result = $this->ask($this->userWithRole('category-manager'), ['measures' => ['revenue'], 'dimensions' => ['product_name']]);

        $this->assertFalse($result['success']);
        $this->assertSame('no_categories', $result['code']);
        $this->assertStringContainsString('Это не отсутствие продаж', $result['error']);
        $this->assertSame([], $this->queries, 'Без закреплённых категорий запрос к витрине не отправляется.');
    }

    public function test_a_scoped_answer_states_its_limits(): void
    {
        $result = $this->ask($this->userWithRole('category-manager', 'Игрушки', 'Книга'), ['measures' => ['revenue'], 'dimensions' => ['product_name']]);

        $this->assertTrue($result['success']);
        $this->assertSame('no_rows_in_period', $result['data']['diagnosis']);
        $this->assertSame(['Игрушки', 'Книга'], $result['data']['category_scope']);
        $this->assertStringContainsString('«Игрушки», «Книга»', $result['data']['answer_guidance']);
        $this->assertStringContainsString('Не называй это нулевыми продажами', $result['data']['answer_guidance']);
    }

    public function test_an_unrestricted_answer_carries_no_scope_notice(): void
    {
        $result = $this->ask($this->userWithRole('admin'), ['measures' => ['revenue'], 'dimensions' => ['product_name']]);

        $this->assertTrue($result['success']);
        $this->assertArrayNotHasKey('category_scope', $result['data']);
    }

    public function test_the_administrator_and_the_analyst_are_not_restricted(): void
    {
        foreach (['admin', 'marketer'] as $role) {
            $this->ask($this->userWithRole($role), ['measures' => ['revenue'], 'dimensions' => ['product_name']]);

            $this->assertNotEmpty($this->queries);

            foreach ($this->queries as $query) {
                $this->assertStringNotContainsString('category IN', $query);
                $this->assertStringNotContainsString('category-scope', $query);
            }
        }
    }

    public function test_a_category_the_manager_does_not_hold_is_not_found(): void
    {
        $manager = $this->userWithRole('category-manager', 'Игрушки');

        $result = $this->ask($manager, ['measures' => ['revenue'], 'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Молочка']]]);

        $encoded = json_encode($result, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Книга', (string) $encoded);

        $conclusion = (string) ($result['data']['conclusion'] ?? '');
        $this->assertStringContainsString('нет среди закреплённых', $conclusion);
        $this->assertStringContainsString('Игрушки', $conclusion);
        $this->assertStringNotContainsString('в данных нет', $conclusion);

        foreach ($this->queries as $query) {
            $this->assertStringNotContainsString("'Книга'", $query);
        }

        $this->assertFalse(collect($this->queries)->contains(
            static fn (string $q): bool => str_contains($q, 'sum(revenue)') && str_contains($q, "'Молочка'") && ! str_contains($q, "category IN ('Игрушки')"),
        ));
    }

    public function test_a_table_without_categories_is_closed_to_a_restricted_user(): void
    {
        $manager = $this->userWithRole('category-manager', 'Игрушки');

        $result = $this->ask($manager, ['table' => 'orders', 'measures' => ['count'], 'period' => 'last_30_days']);

        $this->assertNotTrue($result['success'] ?? false);
    }

    public function test_only_the_tool_that_proved_it_stays_open_to_a_manager(): void
    {
        $schema = new AnalyticsSchema;
        $warehouse = $this->warehouse();
        $manager = $this->userWithRole('category-manager', 'Игрушки');
        $analyst = $this->userWithRole('marketer');

        $average = new AverageCheckTool($schema, new QueryCompiler($schema), new PeriodResolver, $warehouse, new DataFreshnessProbe($warehouse, $schema));
        $pivot = $this->pivot($warehouse);

        $this->assertTrue($pivot->authorized($manager));
        $this->assertFalse($average->authorized($manager));
        $this->assertTrue($average->authorized($analyst));
        $this->assertTrue($average->authorized($this->userWithRole('admin')));
    }

    public function test_a_query_that_bypasses_the_compiler_is_stopped(): void
    {
        $this->expectException(CategoryScopeViolationException::class);

        CategoryScope::run(['Игрушки'], static fn () => CategoryScope::assertScoped('SELECT sum(revenue) FROM analytics.sales WHERE date >= today()'));
    }

    public function test_a_marker_typed_by_the_user_does_not_pass_for_the_real_one(): void
    {
        $this->expectException(CategoryScopeViolationException::class);

        CategoryScope::run(['Игрушки'], static fn () => CategoryScope::assertScoped(
            "SELECT 1 FROM analytics.sales WHERE product_name = 'category-scope:0000000000000000'",
        ));
    }

    public function test_the_real_connection_refuses_before_sending(): void
    {
        $this->expectException(CategoryScopeViolationException::class);

        CategoryScope::run([], static fn () => app(ClickHouseService::class)->readQuery('SELECT count() FROM analytics.stock'));
    }

    public function test_the_store_window_and_closest_products_carry_the_scope_and_pass_the_read_only_guard(): void
    {
        $warehouse = $this->warehouse();
        $schema = new AnalyticsSchema;

        CategoryScope::run(['Игрушки'], function () use ($warehouse, $schema): void {
            (new ProductStoreBreakdown($warehouse, $schema))->for('Товар', '2026-11-05', '2026-12-04');
            (new ClosestProducts($warehouse, $schema))->for(['кола']);
        });

        $this->assertNotEmpty($this->queries);

        foreach ($this->queries as $query) {
            $this->assertStringContainsString("category IN ('Игрушки')", $query);
        }
    }

    public function test_a_nested_call_can_only_narrow_the_scope(): void
    {
        $inner = CategoryScope::run(['Игрушки', 'Книга'], fn () => CategoryScope::run(['Книга', 'Молочка'], static fn () => CategoryScope::active()));
        $this->assertSame(['Книга'], $inner);

        $kept = CategoryScope::run(['Игрушки'], fn () => CategoryScope::run(null, static fn () => CategoryScope::active()));
        $this->assertSame(['Игрушки'], $kept);

        $this->assertNull(CategoryScope::active());
    }

    public function test_the_scope_is_released_after_an_error(): void
    {
        try {
            CategoryScope::run(['Игрушки'], static function (): void {
                throw new \RuntimeException('сбой');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNull(CategoryScope::active());
    }

    public function test_the_manager_role_defaults(): void
    {
        $manager = $this->userWithRole('category-manager');

        $this->assertTrue($manager->can('module.analytics'));
        $this->assertFalse($manager->can('view_all_categories'));
        $this->assertFalse($manager->can('view_all_sales'));
        $this->assertTrue($this->userWithRole('marketer')->can('view_all_categories'));
        $this->assertTrue($this->userWithRole('admin')->can('view_all_categories'));
    }

    public function test_reseeding_keeps_what_the_administrator_changed(): void
    {
        Role::findByName('category-manager')->givePermissionTo('view_all_categories');
        Role::findByName('client')->revokePermissionTo('module.knowledge_base');

        $this->seed(RoleAndPermissionSeeder::class);

        $manager = Role::findByName('category-manager');
        $this->assertTrue($manager->hasPermissionTo('view_all_categories'));
        $this->assertFalse(Role::findByName('client')->hasPermissionTo('module.knowledge_base'));
        $this->assertTrue(Role::findByName('admin')->hasPermissionTo('view_all_categories'));
    }
}

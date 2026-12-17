<?php

declare(strict_types=1);

use App\Contracts\KnowsTheDepartments;
use App\Contracts\ProvidesStockRows;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\RoleCategoryAccess;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\InventoryAnalyticsTool;
use App\Services\Tools\InventoryTool;
use App\Services\Tools\LiveProductSearchTool;
use App\Services\Tools\NomenclatureTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * Остатки, номенклатура и окна нехватки показывают менеджеру категорий только закреплённые за ним категории.
 *
 * Подменная витрина проверяет запросы тем же CategoryScope::assertScoped, что и настоящая, и отдаёт строки обеих
 * категорий всякому запросу без условия: чужая строка в ответе означала бы, что условия в запросе нет.
 */

beforeEach(function (): void {
    $this->seed(RoleAndPermissionSeeder::class);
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

    $this->mart = stockScopeMart();
    $this->app->instance(ClickHouseService::class, $this->mart);
    $this->app->instance(KnowsTheDepartments::class, stockScopeDepartments());
    $this->app->forgetInstance(ProvidesStockRows::class);
});

function stockScopeMart(): ClickHouseService
{
    return new class extends ClickHouseService
    {
        /** @var list<string> */
        public array $queries = [];

        public function __construct() {}

        public function readQuery(string $query): array
        {
            CategoryScope::assertScoped($query);
            app(ReadOnlyQueryGuard::class)->assertReadOnly($query);

            // Полнота последних дней (DATA-010) — сведения о самой витрине, читаются вне ограничения и не данные ответа.
            if (str_contains($query, 'AS day, count() AS lines')) {
                return [];
            }

            $this->queries[] = $query;

            // Запрос с условием по категориям получает только названные в нём; без условия — всё.
            $allowed = static fn (string $category): bool => ! str_contains($query, CategoryScope::marker())
                || str_contains($query, "'{$category}'");

            $products = [
                ['sku' => 'TOY-1', 'product_name' => 'Кукла', 'category' => 'Игрушки', 'quantity' => 5, 'price' => 100],
                ['sku' => 'BOOK-1', 'product_name' => 'Атлас', 'category' => 'Книга', 'quantity' => 7, 'price' => 200],
            ];
            $products = array_values(array_filter($products, static fn (array $row): bool => $allowed($row['category'])));

            if (str_contains($query, 'FROM analytics.nomenclature')) {
                return array_map(static fn (array $row): array => ['sku' => $row['sku']], $products);
            }

            if (str_starts_with($query, 'SELECT sku, product_name, category, warehouse, quantity, reserved, price')) {
                return array_map(static fn (array $row): array => $row + ['warehouse' => 'Магазин 1', 'reserved' => 0], $products);
            }

            if (str_starts_with($query, 'SELECT st.sku AS sku')) {
                // Перечень залежавшегося (по себестоимости) — товары без продаж, остальные перечни — с продажами.
                $sold = str_contains($query, 'unit_cost') ? 0 : 90;

                return array_map(static fn (array $row): array => $row + [
                    'warehouse' => 'Магазин 1', 'reserved' => 0, 'available' => $row['quantity'],
                    'stock_value' => $row['quantity'] * $row['price'], 'sold_quantity' => $sold, 'revenue' => 1000,
                ], $products);
            }

            return [];
        }
    };
}

function stockScopeDepartments(): KnowsTheDepartments
{
    return new class implements KnowsTheDepartments
    {
        public function names(): array
        {
            return ['Детский', 'Печать'];
        }

        public function categoriesOf(string $name): ?array
        {
            $map = ['Детский' => ['Игрушки'], 'Печать' => ['Книга']];

            return isset($map[$name]) ? ['department' => $name, 'categories' => $map[$name]] : null;
        }

        public function departmentOfCategory(string $category): ?string
        {
            return ['Игрушки' => 'Детский', 'Книга' => 'Печать'][$category] ?? null;
        }
    };
}

function stockScopeUser(string $role, string ...$categories): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    foreach ($categories as $category) {
        UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
    }

    return $user;
}

function stockScopeNomenclatureSource(): void
{
    Http::fake([
        '*' => Http::response([
            'success' => true,
            'data' => ['products' => [
                ['sku' => 'TOY-1', 'name' => 'Подарок кукла', 'total_stock' => 5],
                ['sku' => 'BOOK-1', 'name' => 'Подарок атлас', 'total_stock' => 7],
            ]],
        ]),
    ]);
}

/**
 * @param  array<string, mixed>  $result
 */
function stockScopeText(array $result): string
{
    return (string) json_encode($result, JSON_UNESCAPED_UNICODE);
}

test('a pinned manager is allowed to use the stock and nomenclature tools but not the unscopable live search', function (): void {
    $manager = stockScopeUser('category-manager', 'Игрушки');

    expect(app(InventoryTool::class)->authorized($manager))->toBeTrue()
        ->and(app(InventoryAnalyticsTool::class)->authorized($manager))->toBeTrue()
        ->and(app(NomenclatureTool::class)->authorized($manager))->toBeTrue()
        ->and(app(LiveProductSearchTool::class)->authorized($manager))->toBeFalse()
        ->and(app(LiveProductSearchTool::class)->authorized(stockScopeUser('admin')))->toBeTrue();
});

test('stock by warehouse for a pinned manager holds only the pinned category', function (): void {
    $result = app(InventoryTool::class)->execute(
        ['action' => 'stock_by_warehouse', 'warehouse' => 'Магазин 1'],
        stockScopeUser('category-manager', 'Игрушки'),
    );

    expect($result['success'])->toBeTrue()
        ->and($result['data']['category_scope'])->toBe(['Игрушки'])
        ->and(stockScopeText($result))->toContain('Кукла')
        ->and(stockScopeText($result))->not->toContain('Атлас')
        ->and(stockScopeText($result))->not->toContain('BOOK-1');

    $stockQueries = array_values(array_filter(
        $this->mart->queries,
        static fn (string $query): bool => str_contains($query, 'FROM analytics.stock'),
    ));

    expect($stockQueries)->not->toBeEmpty()
        ->and($stockQueries[0])->toContain("category IN ('Игрушки')")
        ->and($stockQueries[0])->toContain(CategoryScope::marker());
});

test('departments and all products are counted over the pinned categories only', function (): void {
    $manager = stockScopeUser('category-manager', 'Игрушки');

    $departments = app(InventoryTool::class)->execute(['action' => 'all_departments'], $manager);
    $products = app(InventoryTool::class)->execute(['action' => 'all_products'], $manager);

    expect($departments['success'])->toBeTrue()
        ->and(stockScopeText($departments))->toContain('Детский')
        ->and(stockScopeText($departments))->not->toContain('Печать')
        ->and($products['success'])->toBeTrue()
        ->and(stockScopeText($products))->toContain('TOY-1')
        ->and(stockScopeText($products))->not->toContain('BOOK-1');
});

test('an article of a foreign category is reported as not available, not as zero stock', function (): void {
    $result = app(InventoryTool::class)->execute(
        ['action' => 'stock_by_sku', 'sku' => 'BOOK-1'],
        stockScopeUser('category-manager', 'Игрушки'),
    );

    expect($result['success'])->toBeTrue()
        ->and($result['data']['found'])->toBeFalse()
        ->and($result['data']['total_quantity'])->toBeNull()
        ->and(stockScopeText($result))->not->toContain('Атлас');
});

test('the department of a product is looked up among the pinned categories only', function (): void {
    $manager = stockScopeUser('category-manager', 'Игрушки');

    $own = app(InventoryTool::class)->execute(['action' => 'department_of', 'product' => 'кукла'], $manager);
    $foreign = app(InventoryTool::class)->execute(['action' => 'department_of', 'product' => 'атлас'], $manager);
    $foreignCategory = app(InventoryTool::class)->execute(['action' => 'department_of', 'category' => 'Книга'], $manager);

    expect($own['data']['department'])->toBe('Детский')
        ->and($foreign['data']['department'])->toBeNull()
        ->and($foreign['data']['category'])->toBeNull()
        ->and($foreignCategory['data']['department'])->toBeNull();
});

test('a client order is closed to a pinned manager because it has no category', function (): void {
    $result = app(InventoryTool::class)->execute(
        ['action' => 'order_status', 'order_id' => '1'],
        stockScopeUser('category-manager', 'Игрушки'),
    );

    expect($result['success'])->toBeFalse()
        ->and($result['code'])->toBe('category_scope');
});

test('rows remembered for the whole stock are not handed to a restricted reader and back', function (): void {
    $rows = app(ProvidesStockRows::class);

    $all = array_column($rows->rows(), 'category');
    $restricted = CategoryScope::run(['Игрушки'], fn (): array => array_column($rows->rows(), 'category'));
    $again = array_column($rows->rows(), 'category');

    expect($all)->toBe(['Игрушки', 'Книга'])
        ->and($restricted)->toBe(['Игрушки'])
        ->and($again)->toBe(['Игрушки', 'Книга']);
});

test('inventory analytics reads every table under the category condition', function (string $action): void {
    $result = app(InventoryAnalyticsTool::class)->execute(
        ['action' => $action, 'include_warehouses' => true, 'warehouse_kind' => 'stores'],
        stockScopeUser('category-manager', 'Игрушки'),
    );

    $dataQueries = array_values(array_filter(
        $this->mart->queries,
        static fn (string $query): bool => ! str_contains($query, 'min(date)'),
    ));

    expect($result['success'])->toBeTrue()
        ->and(stockScopeText($result))->toContain('Кукла')
        ->and(stockScopeText($result))->not->toContain('Атлас')
        ->and($result['data']['category_scope'])->toBe(['Игрушки'])
        ->and($dataQueries)->not->toBeEmpty();

    foreach ($dataQueries as $query) {
        expect($query)->toContain(CategoryScope::marker())->not->toContain('Книга');
    }
})->with(['overview', 'dead_stock', 'stockout_risk', 'turnover']);

test('the stock value split into virtual and real stock is read under the category condition too', function (): void {
    $mart = new class extends ClickHouseService
    {
        /** @var list<string> */
        public array $queries = [];

        public function __construct() {}

        public function readQuery(string $query): array
        {
            CategoryScope::assertScoped($query);
            app(ReadOnlyQueryGuard::class)->assertReadOnly($query);

            // Полнота последних дней (DATA-010) — сведения о самой витрине, читаются вне ограничения и не данные ответа.
            if (str_contains($query, 'AS day, count() AS lines')) {
                return [];
            }

            $this->queries[] = $query;

            if (str_contains($query, 'AS stock_virtual_value')) {
                return [['positions' => 1, 'stock_value' => 500, 'stock_virtual_value' => 400, 'stock_real_cost' => 60]];
            }

            if (str_contains($query, 'AS conditional')) {
                return [['place' => 'Магазин 1', 'shown' => 500, 'conditional' => 400, 'at_cost' => 60]];
            }

            if (str_starts_with($query, 'SELECT st.sku AS sku')) {
                return [[
                    'sku' => 'TOY-1', 'product_name' => 'Кукла', 'category' => 'Игрушки', 'quantity' => 5, 'reserved' => 0,
                    'available' => 5, 'stock_value' => 500, 'sold_quantity' => 90, 'revenue' => 1000,
                ]];
            }

            return [];
        }
    };
    $this->app->instance(ClickHouseService::class, $mart);

    $result = app(InventoryAnalyticsTool::class)->execute(
        ['action' => 'overview', 'include_warehouses' => true, 'warehouse_kind' => 'stores'],
        stockScopeUser('category-manager', 'Игрушки'),
    );

    $split = array_values(array_filter($mart->queries, static fn (string $query): bool => str_contains($query, 'AS conditional')));

    expect($result['success'])->toBeTrue()
        ->and($split)->toHaveCount(1)
        ->and(stockScopeText($result))->toContain('Стоимость запаса без условного остатка');

    foreach ($mart->queries as $query) {
        expect($query)->toContain(CategoryScope::marker());
    }
});

test('a manager without pinned categories gets a refusal and nothing is read', function (string $tool, array $arguments): void {
    Http::fake();

    $result = app($tool)->execute($arguments, stockScopeUser('category-manager'));

    expect($result['success'])->toBeFalse()
        ->and($result['code'])->toBe('no_categories')
        ->and($result)->not->toHaveKey('data')
        ->and($this->mart->queries)->toBe([]);

    Http::assertNothingSent();
})->with([
    'stock' => [InventoryTool::class, ['action' => 'all_products']],
    'inventory analytics' => [InventoryAnalyticsTool::class, ['action' => 'overview']],
    'nomenclature' => [NomenclatureTool::class, ['query' => 'подарок']],
]);

test('nomenclature search shows a pinned manager only goods of the pinned categories and totals them alone', function (): void {
    stockScopeNomenclatureSource();

    $result = app(NomenclatureTool::class)->execute(['query' => 'подарок'], stockScopeUser('category-manager', 'Игрушки'));

    expect($result['success'])->toBeTrue()
        ->and(array_column($result['data']['products'], 'sku'))->toBe(['TOY-1'])
        ->and($result['data']['total_found'])->toBe(1)
        ->and($result['data']['totals']['sums']['total_stock'])->toBe(5.0)
        ->and($this->mart->queries)->toHaveCount(1)
        ->and($this->mart->queries[0])->toContain("category IN ('Игрушки')")
        ->and($this->mart->queries[0])->toContain(CategoryScope::marker());
});

test('a role limit on the nomenclature right narrows the pinned categories further', function (): void {
    stockScopeNomenclatureSource();
    RoleCategoryAccess::sync('category-manager', 'module.nomenclature', ['Книга']);

    $result = app(NomenclatureTool::class)->execute(['query' => 'подарок'], stockScopeUser('category-manager', 'Игрушки', 'Книга'));

    expect(array_column($result['data']['products'], 'sku'))->toBe(['BOOK-1'])
        ->and($result['data']['category_scope'])->toBe(['Книга']);
});

test('an administrator and a user who sees all categories are not restricted', function (string $role): void {
    stockScopeNomenclatureSource();
    $user = stockScopeUser($role);

    $stock = app(InventoryTool::class)->execute(['action' => 'all_products'], $user);
    $search = app(NomenclatureTool::class)->execute(['query' => 'подарок'], $user);

    expect(stockScopeText($stock))->toContain('TOY-1')->toContain('BOOK-1')
        ->and($stock['data'])->not->toHaveKey('category_scope')
        ->and(array_column($search['data']['products'], 'sku'))->toBe(['TOY-1', 'BOOK-1'])
        ->and($search['data'])->not->toHaveKey('category_scope');

    foreach ($this->mart->queries as $query) {
        expect($query)->not->toContain(CategoryScope::marker());
    }
})->with(['admin', 'marketer']);

test('the stock value by category lists categories with the virtual stock apart, under the category condition', function (): void {
    $mart = new class extends ClickHouseService
    {
        /** @var list<string> */
        public array $queries = [];

        public function __construct() {}

        public function readQuery(string $query): array
        {
            CategoryScope::assertScoped($query);
            app(ReadOnlyQueryGuard::class)->assertReadOnly($query);

            // Полнота последних дней (DATA-010) — сведения о самой витрине, читаются вне ограничения и не данные ответа.
            if (str_contains($query, 'AS day, count() AS lines')) {
                return [];
            }

            $this->queries[] = $query;

            if (str_contains($query, 'AS stock_virtual_value')) {
                return [['positions' => 1, 'stock_value' => 500, 'stock_virtual_value' => 400, 'stock_real_cost' => 60]];
            }

            if (str_contains($query, 'AS conditional')) {
                return [['place' => 'Игрушки', 'shown' => 500, 'conditional' => 400, 'at_cost' => 60]];
            }

            if (str_starts_with($query, 'SELECT st.sku AS sku')) {
                return [[
                    'sku' => 'TOY-1', 'product_name' => 'Кукла', 'category' => 'Игрушки', 'quantity' => 5, 'reserved' => 0,
                    'available' => 5, 'stock_value' => 500, 'sold_quantity' => 90, 'revenue' => 1000,
                ]];
            }

            return [];
        }
    };
    $this->app->instance(ClickHouseService::class, $mart);

    $data = app(InventoryAnalyticsTool::class)->execute(
        ['action' => 'overview', 'include_categories' => true, 'limit' => 5],
        stockScopeUser('category-manager', 'Игрушки'),
    )['data'];

    $split = array_values(array_filter($mart->queries, static fn (string $query): bool => str_contains($query, 'AS conditional')));

    expect($split)->toHaveCount(1)
        ->and($split[0])->toContain('category AS place')->and($split[0])->toContain(CategoryScope::marker())
        ->and($data['appendix_title'])->toBe('Стоимость запаса')
        ->and($data['answer_appendix'])->toContain('• Игрушки — 100,00 по цене продажи, 60,00 по себестоимости (ещё 400,00 условного остатка)')
        ->and($data['answer_appendix'])->toContain('Показаны 1 категорий из 1')
        ->and($data['answer_guidance'])->toContain('категориям');
});

test('the stock value by category sums unrounded row values so the total matches the mart to the kopeck', function (): void {
    $mart = new class extends ClickHouseService
    {
        public function __construct() {}

        public function readQuery(string $query): array
        {
            if (str_contains($query, 'AS stock_virtual_value')) {
                return [['positions' => 400, 'stock_value' => 1.6, 'stock_virtual_value' => 0, 'stock_real_cost' => 0.8]];
            }

            if (str_contains($query, 'AS conditional')) {
                return array_map(static fn (int $index): array => [
                    'place' => 'Игрушки '.$index, 'shown' => 0.004, 'conditional' => 0, 'at_cost' => 0.002,
                ], range(1, 400));
            }

            if (str_starts_with($query, 'SELECT st.sku AS sku')) {
                return [[
                    'sku' => 'TOY-1', 'product_name' => 'Кукла', 'category' => 'Игрушки', 'quantity' => 5, 'reserved' => 0,
                    'available' => 5, 'stock_value' => 500, 'sold_quantity' => 90, 'revenue' => 1000,
                ]];
            }

            return [];
        }
    };
    $this->app->instance(ClickHouseService::class, $mart);

    $data = app(InventoryAnalyticsTool::class)->execute(
        ['action' => 'overview', 'include_categories' => true, 'limit' => 5],
        stockScopeUser('category-manager', 'Игрушки'),
    )['data'];

    expect($data['answer_appendix'])->toContain('1,60 по цене последней продажи, 0,80 по себестоимости');
});

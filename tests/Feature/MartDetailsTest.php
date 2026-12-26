<?php

declare(strict_types=1);

use App\Exceptions\CategoryScopeViolationException;
use App\Models\User;
use App\Services\Analytics\MartDetails;
use App\Services\Analytics\SqlServerSupplyLoader;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\StoreScope;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Catalog\AmidSemanticCatalog;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\Views\MartDetailView;
use App\Services\SqlChat\Catalog\Views\OperationsView;
use App\Services\SqlChat\Catalog\Views\SalesHistoryView;
use App\Services\SqlChat\Catalog\ViewSpec;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\ViewAccess;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Cache;

/**
 * Витрина, в которой загружены только эти таблицы: ответ на список таблиц и на один запрос об их строках и датах.
 *
 * @param  array<string, array{0: int, 1: string|null, 2: string|null}>  $tables  строк, первый день, последний день
 */
function documentsWarehouse(array $tables): ClickHouseService
{
    $warehouse = Mockery::mock(ClickHouseService::class);
    $warehouse->shouldReceive('readQuery')->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'SHOW TABLES')))->once()
        ->andReturn(array_map(fn (string $name): array => ['name' => $name], array_keys($tables)));
    $warehouse->shouldReceive('readQuery')->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'AS source')))->atMost()->once()
        ->andReturn(array_map(fn (string $name, array $row): array => ['source' => $name, 'total' => $row[0], 'first_date' => $row[1], 'last_date' => $row[2]], array_keys($tables), $tables));
    $warehouse->shouldReceive('readQuery')->andReturn([['first_date' => '2026-09-01', 'last_date' => '2026-12-22', 'last_day_complete' => 1]]);

    return $warehouse;
}

/** Все дополнительные таблицы загружены: проверяется сам каталог, а не то, что лежит в витрине этого компьютера. */
function publishAllDocuments(): void
{
    $window = ['first_date' => '2025-01-01', 'last_date' => '2026-12-22'];
    $names = array_map(fn (ViewSpec $view): string => $view->name(), [new SalesHistoryView, new SalesHistoryView(byProduct: true), ...MartDetailView::all(), ...OperationsView::all()]);

    Cache::put('sqlchat.documents.'.Fragments::db(), ['views' => array_fill_keys($names, $window), 'unitemized' => true], 60);
    app()->forgetScopedInstances();
}

it('counts documents without items only in unrestricted categories and never as products', function (): void {
    $catalog = new AmidSemanticCatalog(documentsWarehouse(['sales_unitemized' => [12, '2026-11-01', '2026-12-20']]));
    $checks = $catalog->withClause(['checks'], new AccessScope(stores: ['Магазин 1']));
    expect($checks)->toContain('sales_unitemized', 'toUInt64(0) AS lines')
        ->and(substr_count($checks, "t.warehouse IN ('Магазин 1')"))->toBe(2)
        ->and($catalog->withClause(['sales_history'], null))->toContain('sales_unitemized')
        ->and($catalog->withClause(['checks'], new AccessScope(['Хлеб'])))->not->toContain('sales_unitemized')
        ->and($catalog->withClause(['product_sales_history'], null))->not->toContain('sales_unitemized');
});

it('keeps history separated from check KPIs and applies access restrictions to both sources', function (): void {
    publishAllDocuments();
    $catalog = app(SemanticCatalog::class);
    $scope = new AccessScope(['Хлеб'], ['Магазин 2']);
    $sql = $catalog->withClause(['product_sales_history'], $scope);
    expect(substr_count($sql, "t.category IN ('Хлеб')"))->toBe(2)
        ->and(substr_count($sql, "t.warehouse IN ('Магазин 2')"))->toBe(2)
        ->and(fn () => $catalog->withClause(['sales_history'], $scope))->toThrow(SqlAccessDeniedException::class)
        ->and($catalog->columnsOf('sales_history'))->not->toContain('document_id', 'hour', 'margin')
        ->and($catalog->caveatsFor(['sales_history' => ['revenue']])[0])->toContain('средний чек');
    app(SqlValidator::class)->validate('SELECT sales_source, sum(revenue) AS total_revenue FROM sales_history GROUP BY sales_source');
});

it('takes only reports before the first network check and never double counts the changeover', function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
    $view = new SalesHistoryView;
    $query = strtr($view->definition(null), [
        Fragments::table('retail_sales_reports') => "(SELECT toDate('2025-01-01') AS date, 'Магазин 1' AS warehouse, 50.0 AS amount UNION ALL SELECT toDate('2025-04-30'), 'Магазин 1', 200.0)",
        Fragments::table('sales') => "(SELECT toDate('2025-04-30') AS date, 'Магазин 1' AS warehouse, 70.0 AS revenue)",
    ]);
    $row = app(ClickHouseService::class)->readQuery("WITH {$query} SELECT min(date) AS first_sale, sum(revenue) AS total, uniqExact(sales_source) AS sources FROM sales_history")[0];
    expect($row['first_sale'])->toBe('2025-01-01')->and((int) $row['total'])->toBe(120)->and((int) $row['sources'])->toBe(2);
});

it('matches the published detail schema to scoped chat views', function (): void {
    publishAllDocuments();
    $definitions = app(SqlServerSupplyLoader::class)->definitions();
    $views = MartDetailView::all();
    expect(array_map(fn (MartDetailView $v): string => $v->name(), $views))->toBe(MartDetails::ENTITIES);
    foreach ($views as $view) {
        $name = $view->name();
        $definition = $definitions[$name];
        $sql = $view->definition(null);
        $raw = array_map(fn (string $column): string => explode(' ', $column)[0], explode(', ', $definition['columns']));
        preg_match_all('/\bt\.(\w+)/', $sql, $used);
        expect(array_diff($used[1], $raw))->toBe([])
            ->and(array_diff($raw, $used[1]))->toBe([])
            ->and($view->categoryColumn())->toBe(in_array('category', $raw, true) ? 'category' : null)
            ->and($view->storeColumns())->toBe(in_array('warehouse', $raw, true) ? ['warehouse'] : []);
        app(SqlValidator::class)->validate('SELECT '.implode(', ', $view->columnNames())." FROM {$name} LIMIT 3");
    }
});

it('keeps payment details free of card data and applies the check status and return rules', function (): void {
    $date = new DateTimeImmutable('2026-02-01');
    $sql = app(SqlServerSupplyLoader::class)->definitions()['check_payments']['query']($date, $date);
    expect($sql)->toContain('_Document445_VT10317', '_Reference86', '_Fld10274RRef', '-t._Fld10321', 'd._Posted = 0x01', 'd._Marked = 0x00', 'LOWER(')
        ->not->toContain('_Fld10326', '_Fld10324', '_Fld10334');
    foreach (config('one-c-exchange.sqlserver_retail.checks.valid_statuses') as $status) {
        expect($sql)->toContain($status);
    }
});

it('separates registers, accounting products and planned payments from cash sales', function (): void {
    $definitions = app(SqlServerSupplyLoader::class)->definitions();
    $from = new DateTimeImmutable('2026-11-01');
    $to = new DateTimeImmutable('2026-11-30');
    foreach (MartDetails::REGISTERS as $name) {
        expect($definitions[$name]['query']($from, $to))->toContain('d._Active = 0x01', 'd._Period >=', '4026-12-01')->not->toContain('d._Posted', 'd._Date_Time');
    }
    foreach (MartDetails::EXPANSION as $name) {
        expect($definitions[$name]['query']($from, $to))->toContain('d._Posted = 0x01', 'd._Marked = 0x00', 'd._Date_Time >=');
    }
    expect($definitions['accounting_report_goods']['query']($from, $to))->toContain('_Reference345', 'accounting_code', 'd._Fld2324=0')->not->toContain('AS nom_ref')
        ->and($definitions['order_payment_schedule']['query']($from, $to))->toContain('due_date', '_Fld6502')
        ->and($definitions['sales_register']['query']($from, $to))->toContain('before_discounts')->not->toContain('_Fld17979');
});

it('denies unscoped reads and filters orders before aggregation', function (): void {
    $catalog = app(SemanticCatalog::class);
    $scope = new AccessScope(['Хлеб'], ['Магазин 2']);
    expect($catalog->withClause(['order_lines', 'retail_receipt_lines'], $scope))->toContain("t.category IN ('Хлеб')", "t.warehouse IN ('Магазин 2')")
        ->and(fn () => $catalog->withClause(['cash_in_documents'], new AccessScope(stores: ['Магазин 2'])))->toThrow(SqlAccessDeniedException::class)
        ->and(fn () => $catalog->withClause(['check_payments'], $scope))->toThrow(SqlAccessDeniedException::class)
        ->and(fn () => CategoryScope::run(['Хлеб'], fn () => AccessScope::assertScoped('SELECT amount FROM analytics.check_payments')))->toThrow(CategoryScopeViolationException::class)
        ->and(fn () => StoreScope::run(['Магазин 2'], fn () => AccessScope::assertScoped('SELECT amount FROM analytics.cash_out_documents')))->toThrow(CategoryScopeViolationException::class);
});

it('shows the model only the documents that are loaded and hold rows', function (): void {
    $catalog = new AmidSemanticCatalog(documentsWarehouse([
        'cash_in_documents' => [40, '2026-09-01', '2026-12-20'],
        // Пустую таблицу оставляет прерванная первая загрузка: «0 документов» по ней было бы неправдой.
        'check_payments' => [0, null, null],
        'job_price_documents_new' => [5, null, null],
    ]));

    expect($catalog->promptText())->toContain('cash_in_documents —', 'складывать НЕЛЬЗЯ')->not->toContain('check_payments —', 'price_documents —', 'sales_history —')
        ->and($catalog->viewNames())->toContain('cash_in_documents', 'sales', 'ledger')->not->toContain('check_payments')
        ->and($catalog->hasView('check_payments'))->toBeFalse()
        ->and($catalog->dataWindow('cash_in_documents'))->toMatchArray(['first_date' => '2026-09-01', 'last_date' => '2026-12-20'])
        ->and($catalog->dataWindow('check_payments'))->toMatchArray(['loaded' => false, 'last_date' => null]);
});

it('answers about the main views without asking the mart which documents are loaded', function (): void {
    $warehouse = Mockery::mock(ClickHouseService::class);
    $warehouse->shouldNotReceive('readQuery');
    $catalog = new AmidSemanticCatalog($warehouse);

    expect($catalog->hasView('sales'))->toBeTrue()->and($catalog->hasView('etl_runs'))->toBeFalse();
});

it('keeps answering about sales when the list of loaded documents cannot be read', function (): void {
    $warehouse = Mockery::mock(ClickHouseService::class);
    $warehouse->shouldReceive('readQuery')->andThrow(new RuntimeException('нет связи'));
    $catalog = new AmidSemanticCatalog($warehouse);

    expect($catalog->viewNames())->toContain('sales', 'stock')->not->toContain('cash_in_documents')
        ->and(Cache::has('sqlchat.documents.'.Fragments::db()))->toBeFalse('Сбой не запоминается: через минуту таблицы снова видны.');
});

it('offers sales reports only when they start before the first check', function (string $firstReport, bool $offered): void {
    $catalog = new AmidSemanticCatalog(documentsWarehouse(['retail_sales_reports' => [900, $firstReport, '2026-12-20']]));

    expect(in_array('sales_history', $catalog->viewNames(), true))->toBe($offered);

    if ($offered) {
        expect($catalog->promptText())->toContain('чеки (sales, checks) есть с 2026-09-01')
            ->and($catalog->dataWindow('sales_history'))->toMatchArray(['first_date' => $firstReport, 'last_date' => '2026-12-22']);
    }
})->with(['раньше чеков' => ['2025-01-01', true], 'не раньше чеков' => ['2026-09-01', false]]);

it('explains every column of every view and keeps the full catalog inside the model budget', function (): void {
    publishAllDocuments();
    $catalog = app(SemanticCatalog::class);
    $text = $catalog->promptText();
    $views = (new ReflectionProperty(AmidSemanticCatalog::class, 'views'))->getValue($catalog);
    $unexplained = [];

    foreach ($views as $name => $view) {
        expect($text)->toContain($name.' — '.$view->title(), $view->description());

        foreach ($view->columns() as $column) {
            if (! str_contains($text, $column->description)) {
                $unexplained[] = $name.'.'.$column->name;
            }
        }
    }

    expect($unexplained)->toBe([])
        ->and($views)->toHaveCount(count($catalog->viewNames()))
        ->and($text)->not->toContain('ledger_entries', 'etl_runs')
        ->and(mb_strlen($text))->toBeLessThan(41000)
        // Подсказка одинакова для всех вопросов, иначе её кэш у модели не работает и каждый вопрос оплачивается целиком.
        ->and($catalog->promptText())->toBe($text);
});

it('matches operational fields to the loader and restricts them by store and category', function (): void {
    publishAllDocuments();
    $definitions = app(SqlServerSupplyLoader::class)->definitions();

    foreach (OperationsView::all() as $view) {
        $name = $view->name();
        if ($name === 'accounting_returns') {
            expect($view->column('movement')?->description)->toContain('Возврат от покупателя')->not->toContain('Расход');
        }
        $raw = array_map(fn (string $field): string => explode(' ', $field)[0], explode(', ', $definitions[$name]['columns']));
        preg_match_all('/\bt\.(\w+)/', $view->definition(null), $used);

        expect(array_values(array_diff($used[1], $raw)))->toBe([], $name)
            ->and($view->categoryColumn())->toBe(in_array('category', $raw, true) ? 'category' : null, $name)
            ->and($view->storeColumns())->toBe(AccessScope::storeColumns($name), $name);
        app(SqlValidator::class)->validate('SELECT '.implode(', ', $view->columnNames())." FROM {$name} LIMIT 2");
    }

    expect(app(SemanticCatalog::class)->withClause(['warehouse_orders'], new AccessScope(['Хлеб'], ['Склад'])))
        ->toContain('t.warehouse IN', 't.from_warehouse IN', 't.to_warehouse IN', 't.category IN');
});

it('opens the ledger, cash desk, bank and tax documents to the administrator only', function (): void {
    $this->seed(RoleAndPermissionSeeder::class);
    $analyst = User::factory()->create();
    $analyst->givePermissionTo(ViewAccess::ANALYTICS, ViewAccess::WAREHOUSE, ViewAccess::NOMENCLATURE);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    foreach (ViewAccess::ADMIN_VIEWS as $view) {
        expect(ViewAccess::allows($analyst, [$view]))->toBeFalse($view)
            ->and(fn () => ViewAccess::assert($analyst, ['sales', $view], true))->toThrow(SqlAccessDeniedException::class, 'только администратору')
            ->and(ViewAccess::allows($admin, [$view]))->toBeTrue($view);
    }

    expect(ViewAccess::permissionsFor(['recounts', 'barcodes', 'purchases']))->toEqualCanonicalizing([ViewAccess::WAREHOUSE, ViewAccess::NOMENCLATURE, ViewAccess::ANALYTICS])
        ->and(ViewAccess::allows($analyst, ['transfer_orders', 'barcodes', 'bonus_points']))->toBeTrue();
});

it('accepts aggregated order and receipt reconciliation on order and product', function (): void {
    publishAllDocuments();
    $sql = "SELECT a.order_id AS order_key, a.sku AS product_key, a.requested AS requested, b.received AS received FROM (SELECT order_id, sku, sum(amount) AS requested FROM order_lines GROUP BY order_id, sku) AS a LEFT JOIN (SELECT order_id, sku, sum(amount) AS received FROM retail_receipt_lines WHERE order_id != '' GROUP BY order_id, sku) AS b ON a.order_id = b.order_id AND a.sku = b.sku";
    expect(app(SqlValidator::class)->validate($sql)->views)->toContain('order_lines', 'retail_receipt_lines');
});

it('compiles every document view in ClickHouse with one synthetic source row', function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
    $db = Fragments::db();
    $warehouse = app(ClickHouseService::class);
    $tables = array_column($warehouse->readQuery("SHOW TABLES FROM {$db}"), 'name');
    expect($tables)->toContain('nomenclature', 'stores');
    $definitions = app(SqlServerSupplyLoader::class)->definitions();
    $dictionaries = [];

    foreach ((new ReflectionClassConstant(SqlServerSupplyLoader::class, 'DICTIONARIES'))->getValue() as $table => $columns) {
        $dictionaries["{$db}.{$table}"] = '(SELECT '.implode(', ', array_map(fn (string $column): string => "'sample' AS {$column}", $columns)).')';
    }

    foreach ([...MartDetailView::all(), ...OperationsView::all()] as $view) {
        $name = $view->name();
        $definition = $definitions[$name];
        $row = [];
        foreach (explode(', ', $definition['stage']) as $declaration) {
            [$column,$type] = explode(' ', $declaration);
            $value = match ($type) {
                'Date' => "toDate('2026-01-01')",
                'String' => "'sample'",
                'UInt8' => 'toUInt8(0)',
                'UInt32' => 'toUInt32(3)',
                'Float64' => 'toFloat64(12.5)',
            };
            $row[] = "{$value} AS {$column}";
        }
        // Справочники имён живут только во время загрузки: вместо каждого — одна строка с теми же столбцами.
        $definition['build'] = str_replace(array_keys($dictionaries), array_values($dictionaries), $definition['build']);
        $build = (string) preg_replace('/^\s*INSERT INTO \S+_new(?: \([^)]*\))?/', '', $definition['build']);
        $build = str_replace("{$db}.xsrc_{$name}", '(SELECT '.implode(', ', $row).')', $build);
        $projection = [];
        foreach (explode(', ', $definition['columns']) as $index => $declaration) {
            $projection[] = 'source.'.($index + 1).' AS '.explode(' ', $declaration)[0];
        }
        $raw = '(SELECT '.implode(', ', $projection)." FROM (SELECT tuple(*) AS source FROM ({$build})))";
        $with = str_replace("{$db}.{$name} AS t", $raw.' AS t', $view->definition(null));
        $result = $warehouse->readQuery("WITH {$with} SELECT * FROM {$name} LIMIT 1");
        expect(array_keys($result[0]))->toBe($view->columnNames(), $name);
    }
});

it('reconciles the published cash orders through the chat executor', function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
    $catalog = app(SemanticCatalog::class);
    if (! str_contains($catalog->promptText(), 'cash_in_documents —')) {
        $this->markTestSkipped('Приходные ордера ещё не опубликованы.');
    }
    $query = 'SELECT count() AS documents, round(sum(amount),2) AS total_amount FROM cash_in_documents';
    $actual = app(SqlExecutor::class)->run(app(SqlValidator::class)->validate($query), null)->rows[0];
    $raw = app(ClickHouseService::class)->readQuery('SELECT count() AS documents, round(sum(amount),2) AS total_amount FROM '.Fragments::table('cash_in_documents'))[0];
    expect((int) $actual['documents'])->toBe((int) $raw['documents'])->and((float) $actual['total_amount'])->toBe((float) $raw['total_amount']);
});

<?php

declare(strict_types=1);

use App\Exceptions\CategoryScopeViolationException;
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
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\ViewAccess;
use Illuminate\Support\Facades\Cache;

it('counts documents without items only in unrestricted categories and never as products', function (): void {
    Cache::forget('sqlchat.tables.'.Fragments::db());
    $warehouse = Mockery::mock(ClickHouseService::class);
    $warehouse->shouldReceive('readQuery')->once()->andReturn([['name' => 'sales_unitemized']]);
    $catalog = new AmidSemanticCatalog($warehouse);
    $checks = $catalog->withClause(['checks'], new AccessScope(stores: ['Магазин 1']));
    expect($checks)->toContain('sales_unitemized', 'toUInt64(0) AS lines')
        ->and(substr_count($checks, "t.warehouse IN ('Магазин 1')"))->toBe(2)
        ->and($catalog->withClause(['sales_history'], null))->toContain('sales_unitemized')
        ->and($catalog->withClause(['checks'], new AccessScope(['Хлеб'])))->not->toContain('sales_unitemized')
        ->and($catalog->withClause(['product_sales_history'], null))->not->toContain('sales_unitemized');
    Cache::forget('sqlchat.tables.'.Fragments::db());
});

it('keeps history separated from check KPIs and applies access restrictions to both sources', function (): void {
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

it('exposes published documents only after the shadow table has gone', function (): void {
    Cache::forget('sqlchat.tables.'.config('services.clickhouse.database'));
    $warehouse = Mockery::mock(ClickHouseService::class);
    $warehouse->shouldReceive('readQuery')->once()->andReturn([['name' => 'cash_in_documents'], ['name' => 'check_payments'], ['name' => 'job_check_payments_new']]);
    $catalog = new AmidSemanticCatalog($warehouse);
    expect($catalog->promptText())->toContain('cash_in_documents —')->not->toContain('check_payments —', 'price_documents —');
    Cache::forget('sqlchat.tables.'.config('services.clickhouse.database'));
});

it('keeps the full document catalog inside the model budget', function (): void {
    Cache::forget('sqlchat.tables.'.config('services.clickhouse.database'));
    $warehouse = Mockery::mock(ClickHouseService::class);
    $names = [...MartDetails::ENTITIES, ...array_map(fn (OperationsView $view): string => $view->name(), OperationsView::all())];
    $warehouse->shouldReceive('readQuery')->once()->andReturn(array_map(fn (string $name): array => ['name' => $name], $names));
    $text = (new AmidSemanticCatalog($warehouse))->promptText('Бухгалтерские проводки по счетам');
    Cache::forget('sqlchat.tables.'.config('services.clickhouse.database'));
    expect($text)->toContain(...$names)->toContain('sum(entries)', 'accounting_code')->not->toContain('ledger_entries');
    expect(mb_strlen($text))->toBeLessThan(29000);
});

it('matches operational fields to the loader and restricts multi-store and financial data', function (): void {
    $definitions = app(SqlServerSupplyLoader::class)->definitions();
    foreach (OperationsView::all() as $view) {
        $name = $view->name();
        if ($name !== 'stock_movements') {
            $fields = explode(', ', $definitions[$name]['columns']);
            foreach ($fields as $field) {
                [$key,$type] = explode(' ', $field);
                expect($view->definition(null))->toContain('t.'.$key);
                if ($key !== 'warehouse') {
                    expect($view->column($key)?->type)->toBe($type);
                }
            }
        }
        expect($view->storeColumns())->toBe(AccessScope::storeColumns($name));
        app(SqlValidator::class)->validate('SELECT '.implode(', ', $view->columnNames())." FROM {$name} LIMIT 2");
    }
    $catalog = app(SemanticCatalog::class);
    $scope = new AccessScope(['Хлеб'], ['Склад']);
    expect($catalog->withClause(['warehouse_orders'], $scope))->toContain('t.warehouse IN', 't.from_warehouse IN', 't.to_warehouse IN', 't.category IN')
        ->and(fn () => $catalog->withClause(['ledger'], $scope))->toThrow(SqlAccessDeniedException::class)
        ->and(fn () => $catalog->withClause(['bank_receipts'], $scope))->toThrow(SqlAccessDeniedException::class)
        ->and(ViewAccess::permissionsFor(['recounts', 'barcodes', 'ledger']))->toBe([ViewAccess::WAREHOUSE, ViewAccess::NOMENCLATURE, ViewAccess::ANALYTICS]);
});

it('keeps unpublished windows out of live SQL reads', function (): void {
    Cache::forget('sqlchat.tables.'.Fragments::db());
    $warehouse = Mockery::mock(ClickHouseService::class);
    $warehouse->shouldReceive('readQuery')->once()->andReturn([['name' => 'stock_movements'], ['name' => 'job_stock_movements_new']]);
    $catalog = new AmidSemanticCatalog($warehouse);
    expect($catalog->dataWindow('stock_movements')['last_date'])->toBeNull()
        ->and($catalog->dataWindow('accounting_report_goods')['first_date'])->toBeNull();
    Cache::forget('sqlchat.tables.'.Fragments::db());
});

it('accepts aggregated order and receipt reconciliation on order and product', function (): void {
    $sql = "SELECT a.order_id AS order_key, a.sku AS product_key, a.requested AS requested, b.received AS received FROM (SELECT order_id, sku, sum(amount) AS requested FROM order_lines GROUP BY order_id, sku) AS a LEFT JOIN (SELECT order_id, sku, sum(amount) AS received FROM retail_receipt_lines WHERE order_id != '' GROUP BY order_id, sku) AS b ON a.order_id = b.order_id AND a.sku = b.sku";
    expect(app(SqlValidator::class)->validate($sql)->views)->toContain('order_lines', 'retail_receipt_lines');
});

it('compiles all detail projections in ClickHouse with one synthetic source row', function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
    $db = Fragments::db();
    $warehouse = app(ClickHouseService::class);
    $tables = array_column($warehouse->readQuery("SHOW TABLES FROM {$db}"), 'name');
    expect($tables)->toContain('nomenclature', 'stores');
    $definitions = app(SqlServerSupplyLoader::class)->definitions();
    foreach (MartDetailView::all() as $view) {
        $name = $view->name();
        $definition = $definitions[$name];
        $row = [];
        foreach (explode(', ', $definition['stage']) as $declaration) {
            [$column,$type] = explode(' ', $declaration);
            $value = match ($type) {
                'Date' => "toDate('2026-01-01')",
                'String' => "'sample'",
                'UInt8' => 'toUInt8(0)',
                'Float64' => 'toFloat64(12.5)',
            };
            $row[] = "{$value} AS {$column}";
        }
        $build = str_replace(["INSERT INTO {$db}.{$name}_new ", "{$db}.xsrc_{$name}"], ['', '(SELECT '.implode(', ', $row).')'], $definition['build']);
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

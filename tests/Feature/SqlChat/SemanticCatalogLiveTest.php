<?php

declare(strict_types=1);

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Catalog\Views\StockMovementsView;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\DiagnosesEmptyResults;
use Illuminate\Support\Facades\Cache;

/**
 * Представления каталога работают по живой витрине: каждое компилируется, возвращает строки, а суммы сходятся с сырыми
 * таблицами. Как и ToolsWorkAgainstLiveWarehouseTest, тест пропускается, когда витрина не поднята.
 */
beforeEach(function (): void {
    Cache::flush();

    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина не поднята — проверять представления не по чему.');
    }
});

/**
 * @return array<string, scalar|null>
 */
function sqlChatRow(string $sql, ?AccessScope $scope = null): array
{
    $result = app(SqlExecutor::class)->run(app(SqlValidator::class)->validate($sql), $scope);

    return $result->rows[0] ?? [];
}

function sqlChatResult(string $sql, ?AccessScope $scope = null): SqlResult
{
    return app(SqlExecutor::class)->run(app(SqlValidator::class)->validate($sql), $scope);
}

it('compiles every view and returns its columns', function (string $view): void {
    $catalog = app(SemanticCatalog::class);
    $columns = $catalog->columnsOf($view);
    expect($columns)->not->toBeEmpty();

    $result = sqlChatResult('SELECT '.implode(', ', $columns).' FROM '.$view.' LIMIT 3');

    expect($result->columns)->toBe($columns)
        ->and($result->rows)->not->toBeEmpty();
})->with([
    'sales', 'checks', 'stock', 'stock_coverage', 'products', 'stores', 'purchases', 'supplier_receipts', 'supplier_settlements',
    'supplier_payments', 'supplier_returns', 'suppliers', 'supplier_contracts', 'customer_returns', 'writeoffs', 'transfers',
    'price_history', 'cost_history', 'discount_card_sales', 'card_payments', 'supplier_orders', 'supplier_items', 'store_supplies', 'recounts',
    'inventory_counts', 'stock_surpluses', 'pending_differences', 'stock_movements', 'cash_shifts', 'customer_settlements', 'ledger',
]);

it('never calls the money roubles', function (): void {
    $text = app(SemanticCatalog::class)->promptText();

    expect($text)->not->toContain('₽')->and($text)->toContain('сомони');
});

/**
 * Запись числа в файл сверок (если задан SQLCHAT_RECON_OUT): по ней в notes.md попадают реальные числа прогона.
 */
function sqlChatRecord(string $key, mixed $view, mixed $raw): void
{
    $path = getenv('SQLCHAT_RECON_OUT');

    if (is_string($path) && $path !== '') {
        file_put_contents($path, json_encode([$key => ['view' => $view, 'raw' => $raw]], JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);
    }
}

/**
 * Число по сырой таблице витрины — независимый от представлений эталон.
 */
function sqlChatRaw(string $sql): float
{
    $row = app(ClickHouseService::class)->readQuery($sql)[0] ?? [];

    return (float) array_values($row)[0];
}

const SQLCHAT_NOVEMBER = "date >= '2026-11-01' AND date < '2026-12-01'";

it('matches the raw sales table for revenue, cost and lines in November', function (): void {
    $view = sqlChatRow('SELECT round(sum(revenue), 2) AS revenue_total, count() AS lines, round(sum(margin), 2) AS margin_total, '
        .'countIf(cost_known = 0) AS uncosted, round(sum(revenue_with_cost), 2) AS costed_revenue FROM sales WHERE '.SQLCHAT_NOVEMBER);
    $raw = fn (string $expression): float => sqlChatRaw("SELECT {$expression} FROM analytics.sales WHERE ".SQLCHAT_NOVEMBER);

    expect((float) $view['revenue_total'])->toEqualWithDelta($raw('round(sum(revenue), 2)'), 0.01)
        ->and((float) $view['lines'])->toBe($raw('count()'))
        ->and((float) $view['margin_total'])->toEqualWithDelta($raw('round(sum(margin), 2)'), 0.01)
        ->and((float) $view['uncosted'])->toBe($raw('countIf(abs(cost) <= abs(revenue) * 0.01)'))
        ->and((float) $view['costed_revenue'])->toEqualWithDelta($raw('round(sumIf(revenue, abs(cost) > abs(revenue) * 0.01), 2)'), 0.01);

    sqlChatRecord('sales_november', $view, ['revenue' => $raw('round(sum(revenue), 2)'), 'lines' => $raw('count()')]);
});

it('keeps margin as booked and gives margin_known only where the cost is entered', function (): void {
    $row = sqlChatRow('SELECT countIf(cost_known = 0 AND margin_known IS NOT NULL) AS leaked, countIf(cost_known = 0) AS uncosted, '
        .'countIf(cost_known = 1 AND margin_known IS NULL) AS lost, countIf(margin IS NULL) AS no_margin FROM sales WHERE '.SQLCHAT_NOVEMBER);

    expect((int) $row['leaked'])->toBe(0)->and((int) $row['uncosted'])->toBeGreaterThan(0)->and((int) $row['lost'])->toBe(0)->and((int) $row['no_margin'])->toBe(0);
});

it('splits the quantity by unit without losing any', function (): void {
    $row = sqlChatRow('SELECT round(sum(quantity_pcs) + sum(quantity_kg), 3) AS total, countIf(unit IS NULL) AS no_unit FROM sales WHERE '.SQLCHAT_NOVEMBER);
    $units = sqlChatResult('SELECT unit, round(sum(quantity), 3) AS total FROM sales WHERE '.SQLCHAT_NOVEMBER.' GROUP BY unit ORDER BY unit');

    expect((float) $row['total'])->toEqualWithDelta(sqlChatRaw('SELECT round(sum(quantity), 3) FROM analytics.sales WHERE '.SQLCHAT_NOVEMBER), 0.01)
        ->and((int) $row['no_unit'])->toBe(0)
        ->and(array_column($units->rows, 'unit'))->toBe(['кг', 'шт']);
});

it('counts each receipt once including receipts without sales lines', function (): void {
    $row = sqlChatRow('SELECT count() AS checks_total, countIf(lines > 0) AS itemized, round(sum(revenue), 2) AS revenue_total FROM checks WHERE '.SQLCHAT_NOVEMBER);
    $warehouse = app(ClickHouseService::class);
    $receipts = 'SELECT document_id, revenue FROM analytics.sales WHERE '.SQLCHAT_NOVEMBER;
    if (in_array('sales_unitemized', array_column($warehouse->readQuery('SHOW TABLES FROM analytics'), 'name'), true)) {
        $receipts .= ' UNION ALL SELECT doc AS document_id, revenue FROM analytics.sales_unitemized WHERE '.str_replace('date', 'sale_day', SQLCHAT_NOVEMBER);
    }
    $raw = $warehouse->readQuery("SELECT uniqExact(document_id) AS docs, round(sum(revenue), 2) AS total FROM ({$receipts})")[0];

    expect((float) $row['itemized'])->toBe(sqlChatRaw('SELECT uniqExact(document_id) FROM analytics.sales WHERE '.SQLCHAT_NOVEMBER))
        ->and((int) $row['checks_total'])->toBe((int) $raw['docs'])
        ->and((float) $row['revenue_total'])->toEqualWithDelta((float) $raw['total'], 0.01);
});

it('marks the unfinished last day of the data and only it', function (): void {
    $window = app(SemanticCatalog::class)->dataWindow('sales');
    $last = (string) $window['last_date'];
    $days = sqlChatResult("SELECT date, min(day_complete) AS complete FROM sales WHERE date >= '".date('Y-m-d', strtotime($last.' -12 days'))."' GROUP BY date ORDER BY date");
    $byDate = array_column($days->rows, 'complete', 'date');

    expect($byDate[$last] === 1)->toBe($window['last_day_complete'])
        ->and($byDate[date('Y-m-d', strtotime($last.' -11 days'))])->toBe(1);
});

it('keeps real stock apart from the one-C virtual layers', function (): void {
    $rows = sqlChatResult('SELECT unit, round(sum(quantity), 1) AS total, round(sum(quantity_real), 1) AS real_total, '
        .'round(sumIf(quantity, is_virtual_layer = 1), 1) AS virtual_total, countIf(is_virtual_layer = 1) AS virtual_rows FROM stock GROUP BY unit')->rows;
    $row = ['total' => array_sum(array_column($rows, 'total')), 'real_total' => array_sum(array_column($rows, 'real_total')),
        'virtual_total' => array_sum(array_column($rows, 'virtual_total')), 'virtual_rows' => array_sum(array_column($rows, 'virtual_rows'))];
    $virtualRaw = sqlChatRaw("SELECT round(sumIf(quantity, quantity >= 9000 AND warehouse IN (SELECT DISTINCT warehouse FROM analytics.sales) AND category NOT IN ('Хозяйственные товары для расхода Магазинов', 'Драже')), 1) FROM analytics.stock");

    expect((float) $row['total'])->toEqualWithDelta(sqlChatRaw('SELECT round(sum(quantity), 1) FROM analytics.stock'), 0.1)
        ->and((float) $row['virtual_total'])->toEqualWithDelta($virtualRaw, 0.1)
        ->and((float) $row['real_total'])->toEqualWithDelta((float) $row['total'] - (float) $row['virtual_total'], 0.5)
        ->and((int) $row['virtual_rows'])->toBeGreaterThan(0);

    sqlChatRecord('stock_virtual', $row, $virtualRaw);
});

it('finds the supplier debt movements for a supplier family', function (): void {
    $row = sqlChatRow("SELECT round(sum(accrued), 2) AS accrued_total, round(sum(repaid), 2) AS repaid_total, round(sum(debt_delta), 2) AS debt_total, count() AS movements, uniqExact(supplier) AS supplier_count FROM supplier_settlements WHERE supplier_family = 'Таджеро'");
    $rawWhere = "FROM analytics.supplier_settlements WHERE startsWith(trimBoth(replaceRegexpAll(supplier, ' +', ' ')), 'Таджеро ')";

    expect((int) $row['movements'])->toBeGreaterThan(0)
        ->and((int) $row['supplier_count'])->toBeGreaterThan(1)
        ->and((float) $row['accrued_total'])->toEqualWithDelta(sqlChatRaw("SELECT round(sumIf(amount, movement = 'Расход'), 2) {$rawWhere}"), 0.01)
        ->and((float) $row['repaid_total'])->toEqualWithDelta(sqlChatRaw("SELECT round(sumIf(amount, movement = 'Приход'), 2) {$rawWhere}"), 0.01)
        ->and((float) $row['debt_total'])->toEqualWithDelta((float) $row['accrued_total'] - (float) $row['repaid_total'], 0.01);

    sqlChatRecord('settlements_tajero', $row, sqlChatRaw("SELECT round(sumIf(amount, movement = 'Расход') - sumIf(amount, movement = 'Приход'), 2) {$rawWhere}"));
});

it('finds a supplier by any spelling of its name', function (): void {
    $byPart = sqlChatRow("SELECT count() AS movements FROM supplier_settlements WHERE positionCaseInsensitiveUTF8(supplier, 'таджеро нестле') > 0");
    $raw = sqlChatRaw("SELECT count() FROM analytics.supplier_settlements WHERE trimBoth(replaceRegexpAll(supplier, ' +', ' ')) = 'Таджеро Нестле'");

    expect((float) $byPart['movements'])->toBe($raw)->and($raw)->toBeGreaterThan(0.0);
});

it('matches purchases, receipts, returns and payments with the raw tables', function (): void {
    $pairs = [
        'purchases' => ['SELECT round(sum(amount), 2) AS total FROM purchases WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.purchases WHERE '.SQLCHAT_NOVEMBER],
        'supplier_receipts' => ['SELECT round(sum(amount), 2) AS total FROM supplier_receipts WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.receipts WHERE '.SQLCHAT_NOVEMBER],
        'supplier_returns' => ['SELECT round(sum(amount), 2) AS total FROM supplier_returns WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.supplier_returns WHERE '.SQLCHAT_NOVEMBER],
        'customer_returns' => ['SELECT round(sum(amount), 2) AS total FROM customer_returns WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.customer_returns WHERE '.SQLCHAT_NOVEMBER],
        'supplier_payments' => ['SELECT round(sum(payment_amount), 2) AS total FROM supplier_payments WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(payment_amount), 2) FROM analytics.supplier_payments WHERE '.SQLCHAT_NOVEMBER],
        'card_payments' => ['SELECT round(sum(sales_amount), 2) AS total FROM card_payments WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(sales_amount), 2) FROM analytics.card_payments WHERE '.SQLCHAT_NOVEMBER],
        'discount_card_sales' => ['SELECT round(sum(amount), 2) AS total FROM discount_card_sales WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.discount_card_sales WHERE '.SQLCHAT_NOVEMBER],
        'transfers' => ['SELECT round(sum(amount), 2) AS total FROM transfers WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.transfers WHERE '.SQLCHAT_NOVEMBER],
        'writeoffs' => ['SELECT round(sum(amount), 2) AS total FROM writeoffs WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.writeoffs WHERE '.SQLCHAT_NOVEMBER],
        'stock_surpluses' => ['SELECT round(sum(amount), 2) AS total FROM stock_surpluses WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.stock_surpluses WHERE '.SQLCHAT_NOVEMBER],
        'store_supplies' => ['SELECT round(sum(amount), 2) AS total FROM store_supplies WHERE is_from_supplier = 1 AND '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.delivery_cost WHERE '.SQLCHAT_NOVEMBER],
        'recounts' => ['SELECT round(sum(shortage_amount) - sum(surplus_amount), 2) AS total FROM recounts WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount_book) - sum(amount_fact), 2) FROM analytics.recounts WHERE '.SQLCHAT_NOVEMBER],
        'inventory_counts' => ['SELECT round(sum(amount_diff), 2) AS total FROM inventory_counts WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount_fact) - sum(amount_book), 2) FROM analytics.inventory_counts WHERE '.SQLCHAT_NOVEMBER],
        'customer_settlements' => ['SELECT round(sum(charged) + sum(paid), 2) AS total FROM customer_settlements WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.customer_settlements WHERE '.SQLCHAT_NOVEMBER],
        'supplier_orders' => ['SELECT round(sum(ordered_pcs) + sum(ordered_kg), 2) AS total FROM supplier_orders WHERE '.SQLCHAT_NOVEMBER, "SELECT round(sumIf(quantity, movement = 'Приход'), 2) FROM analytics.supplier_orders WHERE ".SQLCHAT_NOVEMBER],
        'supplier_items' => ['SELECT round(sum(last_price), 2) AS total FROM supplier_items', 'SELECT round(sum(price), 2) FROM analytics.supplier_items'],
        'stock_movements' => ['SELECT round(sum(issued_pcs) + sum(issued_kg), 1) AS total FROM stock_movements WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(issued), 1) FROM analytics.stock_movements WHERE '.SQLCHAT_NOVEMBER],
        'pending_differences' => ['SELECT round(sum(quantity_pcs) + sum(quantity_kg), 1) AS total FROM pending_differences', "SELECT round(sum(if(movement = 'Приход', to_acts, -to_acts)), 1) FROM analytics.pending_surplus_shortage"],
        'ledger' => ['SELECT round(sum(amount), 2) AS total FROM ledger WHERE '.SQLCHAT_NOVEMBER, 'SELECT round(sum(amount), 2) FROM analytics.ledger WHERE '.SQLCHAT_NOVEMBER],
    ];

    foreach ($pairs as $name => [$viewSql, $rawSql]) {
        $view = (float) sqlChatRow($viewSql)['total'];
        $raw = sqlChatRaw($rawSql);
        sqlChatRecord($name.'_november', $view, $raw);

        expect($view)->toEqualWithDelta($raw, 0.01, $name)->and($raw)->not->toBe(0.0, $name);
    }
});

it('keeps the transfers direction and the write-off reasons', function (): void {
    $pairs = sqlChatResult('SELECT from_store, to_store, round(sum(amount), 2) AS total FROM transfers WHERE from_store_number = 5 GROUP BY from_store, to_store ORDER BY total DESC');
    $raw = sqlChatRaw("SELECT round(sum(amount), 2) FROM analytics.transfers WHERE from_warehouse LIKE 'Магазин Амид- 5 %'");
    $reasons = sqlChatResult('SELECT operation, round(sum(amount), 2) AS total FROM writeoffs GROUP BY operation ORDER BY operation');
    $rawReasons = app(ClickHouseService::class)->readQuery('SELECT operation, round(sum(amount), 2) AS total FROM analytics.writeoffs GROUP BY operation ORDER BY operation');

    expect(array_sum(array_column($pairs->rows, 'total')))->toEqualWithDelta($raw, 0.01)
        ->and(array_column($reasons->rows, 'total', 'operation'))->toEqualWithDelta(array_column($rawReasons, 'total', 'operation'), 0.01);
});

it('counts a cash shift once although the source keeps a twin with number zero', function (): void {
    $row = sqlChatRow('SELECT count() AS shifts, countIf(shift_number = 0) AS twins, countIf(shift_hours IS NULL) AS unknown_hours, '
        ."countIf(shift_time_status = 'совпадает' AND shift_hours = 0) AS zero_hours, "
        ."countIf(shift_time_status = 'закрытие раньше открытия' AND shift_hours IS NULL) AS reversed_times, "
        .'sum(shift_hours) AS hours_total FROM cash_shifts');
    $source = ' FROM analytics.cash_shifts WHERE shift_number > 0';

    expect((float) $row['shifts'])->toBe(sqlChatRaw('SELECT countIf(shift_number > 0) FROM analytics.cash_shifts'))
        ->and((int) $row['twins'])->toBe(0)
        ->and((float) $row['zero_hours'])->toBe(sqlChatRaw('SELECT countIf(closed_at = opened_at)'.$source))
        ->and((float) $row['reversed_times'])->toBe(sqlChatRaw('SELECT countIf(closed_at < opened_at)'.$source))
        ->and((float) $row['unknown_hours'])->toBe(sqlChatRaw('SELECT countIf(closed_at < opened_at OR opened_at IS NULL OR closed_at IS NULL)'.$source))
        ->and((float) $row['hours_total'])->toEqualWithDelta(sqlChatRaw('SELECT sumIf(toInt64(closed_at) - toInt64(opened_at), closed_at > opened_at) / 3600'.$source), 0.00001);
});

it('names the movement kinds as the known tables confirm them', function (): void {
    // Закупки сверяются по магазинам: склады принимают товар другими документами.
    $kinds = sqlChatResult('SELECT document_kind, round(sumIf(received_pcs + received_kg, store_number IS NOT NULL), 1) AS came, round(sum(issued_pcs) + sum(issued_kg), 1) AS went FROM stock_movements WHERE '.SQLCHAT_NOVEMBER.' GROUP BY document_kind')->rows;
    $went = array_column($kinds, 'went', 'document_kind');
    $came = array_column($kinds, 'came', 'document_kind');

    expect((float) $went['продажа'])->toEqualWithDelta(sqlChatRaw('SELECT sum(quantity) FROM analytics.sales WHERE '.SQLCHAT_NOVEMBER), 0.03 * (float) $went['продажа'])
        ->and((float) $came['поступление от поставщика'])->toEqualWithDelta(sqlChatRaw("SELECT sum(quantity) FROM analytics.purchases WHERE startsWith(warehouse, 'Магазин') AND ".SQLCHAT_NOVEMBER), 0.03 * (float) $came['поступление от поставщика'])
        ->and((float) $went['списание'])->toEqualWithDelta(sqlChatRaw('SELECT sum(quantity) FROM analytics.writeoffs WHERE '.SQLCHAT_NOVEMBER), 0.03 * (float) $went['списание'])
        ->and((float) $came['внутри магазина'])->toBeGreaterThan(0.0)->toBeLessThanOrEqual((float) $went['внутри магазина'] + 0.5)
        ->and(array_diff(array_column($kinds, 'document_kind'), StockMovementsView::kinds()))->toBe([]);
});

it('takes the ledger expenses once and joins an account written in two ways', function (): void {
    $row = sqlChatRow('SELECT round(sum(expense_net), 2) AS spent, round(sum(revenue_net), 2) AS sold FROM ledger');
    $names = sqlChatResult('SELECT debit_account, uniqExact(debit_name) AS names_total FROM ledger GROUP BY debit_account HAVING names_total > 1');
    // Независимый счёт: весь дебет расходных счетов минус то, что ушло с них не на закрытие месяца (счёт 90).
    $spent = sqlChatRaw("SELECT round(sumIf(amount, match(debit_account, '^(44|26)')) - sumIf(amount, match(credit_account, '^(44|26)') AND NOT match(debit_account, '^90')), 2) FROM analytics.ledger");

    expect((float) $row['spent'])->toEqualWithDelta($spent, 0.01)->and($spent)->toBeGreaterThan(0.0)
        ->and((float) $row['sold'])->toEqualWithDelta(sqlChatRaw("SELECT round(sumIf(amount, startsWith(credit_account, '90.01')) - sumIf(amount, startsWith(debit_account, '90.01')), 2) FROM analytics.ledger"), 0.01)
        ->and($names->rows)->toBe([]);
});

it('reconciles expenses for each month including transfers and reversals', function (): void {
    $expected = app(ClickHouseService::class)->readQuery('SELECT toStartOfMonth(date) AS period_start, '
        ."round(sumIf(amount, match(debit_account, '^(44|26)')) - sumIf(amount, match(credit_account, '^(44|26)') AND NOT match(debit_account, '^90')), 2) AS spent "
        .'FROM analytics.ledger GROUP BY period_start ORDER BY period_start');
    $actual = sqlChatResult('SELECT toStartOfMonth(date) AS period_start, round(sum(expense_net), 2) AS spent FROM ledger GROUP BY period_start ORDER BY period_start')->rows;

    expect(array_column($actual, 'period_start'))->toBe(array_column($expected, 'period_start'));
    foreach ($expected as $index => $month) {
        expect((float) $actual[$index]['spent'])->toEqualWithDelta((float) $month['spent'], 0.005);
    }
});

it('drops price placeholders and flags the price lists shops sell by', function (): void {
    $row = sqlChatRow('SELECT count() AS records, countIf(price <= 0.01) AS placeholders, uniqExact(price_type) AS types, '
        .'uniqExactIf(price_type, is_sale_price_list = 1) AS sale_types FROM price_history');

    expect((int) $row['placeholders'])->toBe(0)
        ->and((float) $row['records'])->toBe(sqlChatRaw('SELECT count() FROM analytics.price_history WHERE price > 0.01'))
        ->and((int) $row['sale_types'])->toBeGreaterThan(5)->and((int) $row['sale_types'])->toBeLessThan((int) $row['types']);
});

it('narrows every restricted role to the allowed stores and categories', function (): void {
    $store = (string) (sqlChatRow('SELECT store FROM sales WHERE '.SQLCHAT_NOVEMBER.' GROUP BY store ORDER BY sum(revenue) DESC LIMIT 1')['store']);
    $rawStore = (string) app(ClickHouseService::class)->readQuery(
        'SELECT warehouse FROM analytics.sales WHERE '.SQLCHAT_NOVEMBER.' GROUP BY warehouse ORDER BY sum(revenue) DESC LIMIT 1',
    )[0]['warehouse'];
    $category = (string) app(ClickHouseService::class)->readQuery(
        'SELECT category FROM analytics.sales WHERE '.SQLCHAT_NOVEMBER.' GROUP BY category ORDER BY sum(revenue) DESC LIMIT 1',
    )[0]['category'];
    $sql = 'SELECT round(sum(revenue), 2) AS total, uniqExact(store) AS store_count, uniqExact(category) AS category_count FROM sales WHERE '.SQLCHAT_NOVEMBER;

    $byStore = sqlChatRow($sql, new AccessScope(stores: [$rawStore]));
    $byCategory = sqlChatRow($sql, new AccessScope(categories: [$category]));
    $none = sqlChatRow($sql, new AccessScope(categories: []));

    expect($store)->not->toBe('')
        ->and((int) $byStore['store_count'])->toBe(1)
        ->and((float) $byStore['total'])->toEqualWithDelta(sqlChatRaw("SELECT round(sum(revenue), 2) FROM analytics.sales WHERE warehouse = '{$rawStore}' AND ".SQLCHAT_NOVEMBER), 0.01)
        ->and((int) $byCategory['category_count'])->toBe(1)
        ->and((float) $byCategory['total'])->toEqualWithDelta(sqlChatRaw("SELECT round(sum(revenue), 2) FROM analytics.sales WHERE category = '{$category}' AND ".SQLCHAT_NOVEMBER), 0.01)
        ->and((float) $none['total'])->toBe(0.0);
});

it('applies the role limits to the derived views, not only to the plain ones', function (): void {
    $store = (string) app(ClickHouseService::class)->readQuery(
        'SELECT warehouse FROM analytics.sales WHERE '.SQLCHAT_NOVEMBER.' GROUP BY warehouse ORDER BY sum(revenue) DESC LIMIT 1',
    )[0]['warehouse'];
    $scope = new AccessScope(stores: [$store]);

    foreach (['checks' => 'SELECT uniqExact(store) AS n FROM checks', 'stock' => 'SELECT uniqExact(store) AS n FROM stock', 'stock_coverage' => 'SELECT uniqExact(store) AS n FROM stock_coverage',
        'stores' => 'SELECT count() AS n FROM stores', 'purchases' => 'SELECT uniqExact(store) AS n FROM purchases', 'cost_history' => 'SELECT uniqExact(store) AS n FROM cost_history'] as $view => $sql) {
        expect((int) sqlChatRow($sql, $scope)['n'])->toBe(1, $view);
    }

    $pairs = sqlChatResult('SELECT uniqExact(from_store) AS senders, uniqExact(to_store) AS receivers FROM transfers', $scope)->rows[0];
    expect((int) $pairs['senders'])->toBeLessThanOrEqual(1)->and((int) $pairs['receivers'])->toBeLessThanOrEqual(1);
});

it('runs every example from the prompt against the warehouse', function (): void {
    $examples = array_filter(
        explode("\n", app(SemanticCatalog::class)->promptText()),
        static fn (string $line): bool => str_starts_with($line, 'SELECT '),
    );

    expect($examples)->not->toBeEmpty();

    foreach ($examples as $example) {
        $result = sqlChatResult($example);

        expect($result->columns)->not->toBeEmpty($example);
    }
});

it('explains an empty result with what the warehouse actually holds', function (): void {
    $diagnostics = app(DiagnosesEmptyResults::class);
    $empty = static fn (): SqlResult => new SqlResult(['total'], ['Float64'], [['total' => 0]], 0.0, false);
    $diagnose = fn (string $sql): array => $diagnostics->diagnose(app(SqlValidator::class)->validate($sql), $empty(), null);

    $store = $diagnose("SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND store_number = 25");
    $period = $diagnose("SELECT sum(revenue) AS total FROM sales WHERE store_number = 5 AND date >= '2027-03-01' AND date < '2027-04-01'");
    $word = $diagnose("SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND product_name ILIKE '%кофэ растворимый%'");

    expect($store[0])->toContain('store_number = 25')
        ->and(implode(' ', $store))->toContain('от 1 до 21')
        ->and(implode(' ', $period))->toContain('по '.date('d.m.Y', strtotime((string) app(SemanticCatalog::class)->dataWindow('sales')['last_date'])))
        ->and($word[0])->toContain('product_name');
});

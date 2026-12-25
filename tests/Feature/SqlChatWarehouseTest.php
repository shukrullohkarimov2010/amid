<?php

declare(strict_types=1);

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\CostProbe;
use App\Services\SqlChat\EntityHints;
use App\Services\SqlChat\FilterProbes;
use App\Services\SqlChat\SalesConsultation;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlQuestion;
use App\Services\SqlChat\SupplierOverview;
use App\Services\Verification\NumericProvenanceChecker;
use App\Support\NumberFormat;

beforeEach(function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
});

function runWarehouseChat(string $query, ?AccessScope $scope = null): SqlResult
{
    return app(SqlExecutor::class)->run(app(SqlValidator::class)->validate($query), $scope);
}

it('reconciles advice, stock and companion items with store and category permissions', function (): void {
    $scope = new AccessScope(['Мандарин']);
    $window = app(SemanticCatalog::class)->dataWindow('sales');
    $request = new SqlPlanRequest('Как увеличить чек в магазине 7?', '2026-12-20', '', ['sales' => $window]);
    $plan = SqlPlanner::parse(json_encode([
        'consultation' => ['goal' => 'basket', 'scope' => 'filtered'],
        'filters' => [['column' => 'store_number', 'value' => 7, 'op' => '=']],
        'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'],
    ], JSON_THROW_ON_ERROR));
    $answer = app(SalesConsultation::class)->answer($request, $plan, $scope);
    expect($answer->isAnswer())->toBeTrue($answer->content);
    $facts = $answer->toolCalls[0]->result['data']['consultation'];
    $expected = runWarehouseChat("SELECT round(sum(revenue), 2) AS total FROM sales WHERE store_number = 7 AND date BETWEEN '2026-11-01' AND '2026-11-30'", $scope)->rows[0]['total'];
    expect((float) $facts['current']['turnover'])->toBe((float) $expected)
        ->and($facts['previous'])->not->toBeNull()
        ->and($facts['stock'])->toBeArray()
        ->and($facts['spot']['store'])->toContain('7')
        ->and(app(NumericProvenanceChecker::class)->findUnsourced($answer->content, $answer->toolCalls))->toBe([], $answer->content);
    foreach ($facts['stock'] as $row) {
        expect($row['store'])->toBe($facts['spot']['store']);
    }
});

it('reconciles the supplier directory and exactly five ranked purchases independently', function (): void {
    $question = new SqlQuestion('сколько поставшиков есть в базе и какие топ 5 крупных поставшиков', null, periodOverride: ['start' => '2026-11-10', 'end' => '2026-12-09']);
    $overview = app(SupplierOverview::class);
    $answer = $overview->answer($question, $overview->requestedLimit($question), AccessScope::unrestricted());
    $data = $answer->toolCalls[0]->result['data'];
    $directory = app(ClickHouseService::class)->readQuery("SELECT uniqExactIf(trimBoth(replaceRegexpAll(name, ' +', ' ')), trimBoth(name) != '') AS total FROM analytics.suppliers")[0];
    $where = "date BETWEEN '2026-11-10' AND '2026-12-09' AND supplier != ''";
    $named = runWarehouseChat("SELECT uniqExact(supplier) AS total FROM purchases WHERE {$where}")->rows[0];
    $expected = runWarehouseChat("SELECT supplier, round(sum(amount), 2) AS bought FROM purchases WHERE {$where} GROUP BY supplier ORDER BY sum(amount) DESC, supplier ASC LIMIT 5")->rows;
    expect($answer->content)->toContain(NumberFormat::number((int) $directory['total'], 0, 'ru', "\u{00A0}"))
        ->and($answer->widgets[0]['value'])->toBe((int) $directory['total'])
        ->and($answer->widgets[3]['value'])->toBe((int) $named['total'])
        ->and($data['rows'])->toHaveCount(5)
        ->and(array_column($data['rows'], 'supplier'))->toBe(array_column($expected, 'supplier'))
        ->and(array_column($data['rows'], 'bought'))->toBe(array_column($expected, 'bought'))
        ->and(app(NumericProvenanceChecker::class)->findUnsourced($answer->content, $answer->toolCalls, $question->text))->toBe([], $answer->content);
})->skip(fn (): bool => (app(SemanticCatalog::class)->dataWindow('purchases')['last_date'] ?? '') < '2026-12-09', 'Период отсутствует в тестовой витрине.');

it('keeps unnamed purchase amounts separate from the number of named suppliers', function (): void {
    $where = "date >= '2026-11-01' AND date < '2026-12-01'";
    $expected = app(ClickHouseService::class)->readQuery("SELECT uniqExactIf(name, name != '') AS named, round(sum(amount), 2) AS total FROM (SELECT trimBoth(replaceRegexpAll(supplier, ' +', ' ')) AS name, amount FROM analytics.purchases WHERE {$where})")[0];
    $rows = runWarehouseChat("SELECT supplier, sum(amount) AS bought, countIf(supplier != '') OVER () AS named FROM purchases WHERE {$where} GROUP BY supplier")->rows;
    expect((int) $rows[0]['named'])->toBe((int) $expected['named'])
        ->and(round(array_sum(array_column($rows, 'bought')), 2))->toBe((float) $expected['total']);
});

it('reports both units without expanding the category scope', function (string $view, string $field): void {
    $scope = new AccessScope(['Мандарин']);
    $sql = "SELECT round(sum({$field}_kg), 3) AS weight FROM {$view}";
    $plan = SqlPlanner::parse(json_encode(['sql' => $sql, 'interpretation' => 'Вес'], JSON_THROW_ON_ERROR));
    $validated = app(SqlValidator::class)->validate($sql);
    $result = app(SqlExecutor::class)->run($validated, $scope);
    $pieces = runWarehouseChat("SELECT sum({$field}_pcs) AS pieces FROM {$view}", $scope)->rows[0]['pieces'];
    $notes = app(FilterProbes::class)->notes($plan, $validated, $result, $scope, 'ru');
    if ((float) $pieces !== 0.0) {
        expect(implode(' ', $notes))->toContain(NumberFormat::number((float) $pieces, 0, 'ru', "\u{00A0}").' шт');
    } else {
        expect($notes)->toBeEmpty();
    }
})->with([['sales', 'quantity'], ['stock', 'quantity_real']]);

it('computes the full category count before limiting the list of category names', function (): void {
    $where = "positionCaseInsensitiveUTF8(product_name, 'а') > 0";
    $sql = "SELECT count() AS matches_total FROM products WHERE {$where}";
    $plan = SqlPlanner::parse(json_encode(['sql' => $sql, 'interpretation' => 'Товары'], JSON_THROW_ON_ERROR));
    $query = app(SqlValidator::class)->validate($sql);
    $categories = runWarehouseChat("SELECT uniqExact(category) AS n FROM products WHERE {$where}")->rows[0]['n'];
    $notes = app(FilterProbes::class)->notes($plan, $query, runWarehouseChat($sql), null, 'ru');
    expect(implode(' ', $notes))->toContain("категорий: {$categories} — ");
});

it('keeps the cost caveat scoped to the period and store', function (): void {
    $where = "store_number = 7 AND date >= '2026-10-01' AND date < '2026-11-01'";
    $sql = "SELECT sum(margin) AS total_margin FROM sales WHERE {$where}";
    $plan = SqlPlanner::parse(json_encode(['sql' => $sql, 'interpretation' => 'Маржа'], JSON_THROW_ON_ERROR));
    $query = app(SqlValidator::class)->validate($sql);
    $expected = runWarehouseChat("SELECT sum(margin_known) AS known FROM sales WHERE {$where}")->rows[0]['known'];
    $notes = app(CostProbe::class)->probe($plan, $query, null, 'ru');
    expect(implode(' ', $notes))->toContain(NumberFormat::number((float) $expected, 2, 'ru', "\u{00A0}"));
});

it('reads all declared columns of each chat view', function (string $view): void {
    $catalog = app(SemanticCatalog::class);
    $result = runWarehouseChat("SELECT * FROM {$view} LIMIT 1");
    expect($result->columns)->toEqualCanonicalizing($catalog->columnsOf($view));
    expect($catalog->dataWindow($view))->toHaveKeys(['last_date', 'last_day_complete']);
})->with([
    'sales', 'checks', 'stock', 'stock_coverage', 'purchases', 'supplier_receipts', 'supplier_settlements',
    'supplier_payments', 'supplier_returns', 'suppliers', 'supplier_contracts', 'customer_returns',
    'writeoffs', 'transfers', 'price_history', 'cost_history', 'products', 'stores', 'discount_card_sales', 'card_payments',
    'supplier_orders', 'supplier_items', 'store_supplies', 'recounts',
    'inventory_counts', 'stock_surpluses', 'pending_differences', 'stock_movements', 'cash_shifts', 'customer_settlements', 'ledger',
]);

it('reconciles amounts with the original source without multiplying rows', function (string $view, string $field, string $raw): void {
    $period = "date >= '2026-11-01' AND date < '2026-12-01'";
    $expected = app(ClickHouseService::class)->readQuery("SELECT round({$raw}, 2) AS total FROM analytics.{$view} WHERE {$period}")[0];
    $actual = runWarehouseChat("SELECT round(sum({$field}), 2) AS total FROM {$view} WHERE {$period}");
    expect((float) $actual->rows[0]['total'])->toBe((float) $expected['total']);
})->with([
    ['sales', 'revenue', 'sum(revenue)'],
    ['transfers', 'amount', 'sum(amount)'],
    ['writeoffs', 'amount', 'sum(amount)'],
    ['supplier_settlements', 'debt_delta', "sumIf(amount, movement = 'Расход') - sumIf(amount, movement = 'Приход')"],
]);

it('calculates coverage within the same store and category for both data sources', function (): void {
    $sample = app(ClickHouseService::class)->readQuery('SELECT warehouse, category FROM analytics.stock WHERE quantity > 0 AND quantity < 100 LIMIT 1')[0];
    $scope = new AccessScope([$sample['category']], [$sample['warehouse']]);
    $row = runWarehouseChat('SELECT uniqExact(store) AS locations, uniqExact(category) AS categories, countIf(daily_sales > 0 AND abs(days_of_supply * daily_sales - available_real) > 0.001) AS errors FROM stock_coverage', $scope)->rows[0];
    expect($row)->toEqual(['locations' => 1, 'categories' => 1, 'errors' => 0]);
});

it('uses the actual product spelling in hints for a transliterated brand', function (): void {
    $hints = app(EntityHints::class)->for('а майонез Кальве?', null);
    expect(mb_strtolower($hints))->toContain('calve');
    $forecast = app(EntityHints::class)->for('По продажам за ноябрь сделай прогноз выручки от майонеза Кальве на февраль и март 2027 года', null);
    expect(mb_strtolower($forecast))->toContain('calve');
});

it('prefers the complete supplier name over other companies mentioning the brand', function (): void {
    $hints = app(EntityHints::class)->for('Итог закупок у Молочной радости за сентябрь', null);
    expect($hints)->toContain("supplier = 'Молочная радость'")->not->toContain('supplier IN');
});

it('includes cheese categories determined by the product names in a full dairy group', function (): void {
    $hints = app(EntityHints::class)->for('Выручка без молочки', null);
    expect($hints)->toContain('Полный список', 'Брынза', 'Сырки глазированные');
    $cheeses = runWarehouseChat("SELECT category FROM products GROUP BY category HAVING countIf(match(lowerUTF8(product_name), '^сыр ')) >= 0.9 * count() LIMIT 5");
    foreach ($cheeses->rows as $row) {
        expect($hints)->toContain('«'.$row['category'].'»');
    }
});

it('restricts sales inside the view and keeps known margin only where the cost is entered', function (): void {
    $sample = app(ClickHouseService::class)->readQuery('SELECT warehouse, category FROM analytics.sales LIMIT 1')[0];
    $scope = new AccessScope([$sample['category']], [$sample['warehouse']]);
    $row = runWarehouseChat('SELECT uniqExact(store) AS stores_total, uniqExact(category) AS categories_total, countIf(cost_known = 0 AND margin_known IS NOT NULL) AS wrong FROM sales', $scope)->rows[0];
    expect($row)->toEqual(['stores_total' => 1, 'categories_total' => 1, 'wrong' => 0]);
    expect(runWarehouseChat('SELECT count() AS n FROM sales', new AccessScope(stores: []))->rows[0]['n'])->toBe(0);
});

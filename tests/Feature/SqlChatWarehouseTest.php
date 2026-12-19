<?php

declare(strict_types=1);

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\EntityHints;

beforeEach(function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
});

function runWarehouseChat(string $query, ?AccessScope $scope = null): SqlResult
{
    return app(SqlExecutor::class)->run(app(SqlValidator::class)->validate($query), $scope);
}

it('reads all declared columns of each chat view', function (string $view): void {
    $catalog = app(SemanticCatalog::class);
    $result = runWarehouseChat("SELECT * FROM {$view} LIMIT 1");
    expect($result->columns)->toEqualCanonicalizing($catalog->columnsOf($view));
    expect($catalog->dataWindow($view))->toHaveKeys(['last_date', 'last_day_complete']);
})->with([
    'sales', 'checks', 'stock', 'stock_coverage', 'purchases', 'supplier_receipts', 'supplier_settlements',
    'supplier_payments', 'supplier_returns', 'suppliers', 'supplier_contracts', 'customer_returns',
    'writeoffs', 'transfers', 'price_history', 'cost_history', 'products', 'stores', 'discount_card_sales', 'card_payments',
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

it('includes cheese categories determined by the product names in a full dairy group', function (): void {
    $hints = app(EntityHints::class)->for('Выручка без молочки', null);
    expect($hints)->toContain('Полный список', 'Брынза', 'Сырки глазированные');
    $cheeses = runWarehouseChat("SELECT category FROM products GROUP BY category HAVING countIf(match(lowerUTF8(product_name), '^сыр ')) >= 0.9 * count() LIMIT 5");
    foreach ($cheeses->rows as $row) {
        expect($hints)->toContain('«'.$row['category'].'»');
    }
});

it('restricts sales inside the view and leaves unknown margin null', function (): void {
    $sample = app(ClickHouseService::class)->readQuery('SELECT warehouse, category FROM analytics.sales LIMIT 1')[0];
    $scope = new AccessScope([$sample['category']], [$sample['warehouse']]);
    $row = runWarehouseChat('SELECT uniqExact(store) AS stores_total, uniqExact(category) AS categories_total, countIf(cost_known = 0 AND margin IS NOT NULL) AS wrong FROM sales', $scope)->rows[0];
    expect($row)->toEqual(['stores_total' => 1, 'categories_total' => 1, 'wrong' => 0]);
    expect(runWarehouseChat('SELECT count() AS n FROM sales', new AccessScope(stores: []))->rows[0]['n'])->toBe(0);
});

<?php

declare(strict_types=1);

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\DiagnosesEmptyResults;
use App\Services\SqlChat\JoinCheck;

/**
 * Соединения между представлениями на живой витрине: каждое число сверено запросом к сырым таблицам analytics.*,
 * а не к представлениям. Без витрины тесты пропускаются.
 */
beforeEach(function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
});

function joinChat(string $query, ?AccessScope $scope = null): SqlResult
{
    return app(SqlExecutor::class)->run(app(SqlValidator::class)->validate($query), $scope);
}

/**
 * @return list<array<string, mixed>>
 */
function rawRows(string $query): array
{
    return app(ClickHouseService::class)->readQuery($query);
}

it('joins returns to purchases by month and matches the raw tables', function (): void {
    $result = joinChat("SELECT a.month AS month, a.purchase_amount AS purchase_amount, coalesce(b.return_amount, 0) AS return_amount, round(100 * coalesce(b.return_amount, 0) / nullIf(a.purchase_amount, 0), 2) AS return_percent FROM (SELECT toStartOfMonth(date) AS month, sum(amount) AS purchase_amount FROM purchases WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY month) AS a LEFT JOIN (SELECT toStartOfMonth(date) AS month, sum(amount) AS return_amount FROM supplier_returns WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY month) AS b ON a.month = b.month ORDER BY month");

    $purchases = array_column(rawRows("SELECT toString(toStartOfMonth(date)) AS m, sum(amount) AS total FROM analytics.purchases WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY m"), 'total', 'm');
    $returns = array_column(rawRows("SELECT toString(toStartOfMonth(date)) AS m, sum(amount) AS total FROM analytics.supplier_returns WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY m"), 'total', 'm');

    expect($result->rows)->toHaveCount(3);
    foreach ($result->rows as $row) {
        $month = (string) $row['month'];
        expect((float) $row['purchase_amount'])->toEqualWithDelta((float) $purchases[$month], 0.01)
            ->and((float) $row['return_amount'])->toEqualWithDelta((float) ($returns[$month] ?? 0), 0.01)
            ->and((float) $row['return_percent'])->toEqualWithDelta(round(100 * (float) ($returns[$month] ?? 0) / (float) $purchases[$month], 2), 0.01);
    }
});

it('joins the sale price to the purchase price per product and matches the raw tables', function (): void {
    $result = joinChat("SELECT s.sku AS sku, s.sale_price AS sale_price, p.purchase_price AS purchase_price FROM (SELECT sku, sum(revenue) / sum(quantity_pcs) AS sale_price FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND unit = 'шт' GROUP BY sku HAVING sum(quantity_pcs) > 0) AS s INNER JOIN (SELECT sku, sum(amount) / sum(quantity_pcs) AS purchase_price FROM purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND unit = 'шт' GROUP BY sku HAVING sum(quantity_pcs) > 0 AND sum(amount) > 0) AS p ON s.sku = p.sku ORDER BY s.sku LIMIT 15");

    expect($result->rows)->not->toBeEmpty();

    $skus = implode(',', array_map(static fn (array $row): string => "'".str_replace("'", "''", (string) $row['sku'])."'", $result->rows));
    $pieces = "sku IN (SELECT sku FROM analytics.nomenclature WHERE unit = 'шт') AND sku NOT IN (SELECT sku FROM analytics.nomenclature WHERE unit = 'кг')";
    $sold = array_column(rawRows("SELECT sku, sum(revenue) / sum(quantity) AS price FROM analytics.sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND {$pieces} AND sku IN ({$skus}) GROUP BY sku"), 'price', 'sku');
    $bought = array_column(rawRows("SELECT sku, sum(amount) / sum(quantity) AS price FROM analytics.purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND {$pieces} AND sku IN ({$skus}) GROUP BY sku"), 'price', 'sku');

    foreach ($result->rows as $row) {
        expect((float) $row['sale_price'])->toEqualWithDelta((float) $sold[$row['sku']], 0.0001)
            ->and((float) $row['purchase_price'])->toEqualWithDelta((float) $bought[$row['sku']], 0.0001);
    }

    $count = joinChat("SELECT count() AS products_count FROM (SELECT s.sku AS sku FROM (SELECT sku, sum(quantity_pcs) AS pcs FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND unit = 'шт' GROUP BY sku HAVING sum(quantity_pcs) > 0) AS s INNER JOIN (SELECT sku, sum(quantity_pcs) AS pcs FROM purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND unit = 'шт' GROUP BY sku HAVING sum(quantity_pcs) > 0 AND sum(amount) > 0) AS p ON s.sku = p.sku)");
    $rawCount = rawRows("SELECT count() AS n FROM (SELECT sku FROM analytics.sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND {$pieces} GROUP BY sku HAVING sum(quantity) > 0) AS s INNER JOIN (SELECT sku FROM analytics.purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND {$pieces} GROUP BY sku HAVING sum(quantity) > 0 AND sum(amount) > 0) AS p ON s.sku = p.sku")[0]['n'];

    expect((int) $count->rows[0]['products_count'])->toBe((int) $rawCount);
});

it('joins purchases to the products directory by sku and matches the raw tables', function (): void {
    $result = joinChat("SELECT p.supplier AS supplier, pr.category AS product_category, round(sum(p.amount), 2) AS amount_total FROM purchases AS p INNER JOIN products AS pr ON p.sku = pr.sku WHERE p.date >= '2026-11-01' AND p.date < '2026-12-01' GROUP BY supplier, product_category ORDER BY amount_total DESC LIMIT 12");

    $raw = rawRows("SELECT supplier, category, round(sum(amount), 2) AS total FROM (SELECT trimBoth(replaceRegexpAll(supplier, ' +', ' ')) AS supplier, sku, amount FROM analytics.purchases WHERE date >= '2026-11-01' AND date < '2026-12-01') AS p INNER JOIN (SELECT sku, argMax(category, updated_at) AS category FROM analytics.nomenclature WHERE is_folder = 0 GROUP BY sku) AS pr ON p.sku = pr.sku GROUP BY supplier, category ORDER BY total DESC LIMIT 12");

    expect($result->rows)->toHaveCount(12);
    foreach ($result->rows as $index => $row) {
        expect($row['supplier'])->toBe($raw[$index]['supplier'])
            ->and($row['product_category'])->toBe($raw[$index]['category'])
            ->and((float) $row['amount_total'])->toEqualWithDelta((float) $raw[$index]['total'], 0.01);
    }
});

it('detects real row multiplication when a directory has two rows for one supplier', function (): void {
    $duplicate = rawRows("SELECT supplier, count() AS purchase_rows FROM (SELECT trimBoth(replaceRegexpAll(supplier, ' +', ' ')) AS supplier FROM analytics.purchases) WHERE supplier IN (SELECT n FROM (SELECT trimBoth(replaceRegexpAll(name, ' +', ' ')) AS n FROM analytics.suppliers) GROUP BY n HAVING count() > 1) GROUP BY supplier ORDER BY purchase_rows DESC LIMIT 1")[0] ?? null;

    if ($duplicate === null) {
        $this->markTestSkipped('В справочнике нет поставщика с двумя строками и закупками.');
    }

    $name = str_replace("'", "''", (string) $duplicate['supplier']);
    $validated = app(SqlValidator::class)->validate("SELECT sum(p.amount) AS purchase_amount FROM purchases AS p INNER JOIN suppliers AS s ON p.supplier = s.supplier WHERE p.supplier = '{$name}'");
    $found = app(JoinCheck::class)->multiplication($validated, null);

    expect($found)->not->toBeNull()
        ->and($found['base'])->toBe((int) $duplicate['purchase_rows'])
        ->and($found['joined'])->toBeGreaterThan($found['base'])
        ->and($found['source'])->toBe('p');

    $collapsed = app(SqlValidator::class)->validate("SELECT sum(p.amount) AS purchase_amount FROM purchases AS p INNER JOIN (SELECT supplier, max(is_deleted) AS is_deleted FROM suppliers GROUP BY supplier) AS s ON p.supplier = s.supplier WHERE p.supplier = '{$name}'");
    $rawTotal = rawRows("SELECT round(sum(amount), 2) AS total FROM analytics.purchases WHERE trimBoth(replaceRegexpAll(supplier, ' +', ' ')) = '{$name}'")[0]['total'];

    expect(app(JoinCheck::class)->multiplication($collapsed, null))->toBeNull()
        ->and(round((float) app(SqlExecutor::class)->run($collapsed, null)->rows[0]['purchase_amount'], 2))->toBe(round((float) $rawTotal, 2));
});

it('explains an empty join of two suppliers by showing that both sides have rows', function (): void {
    $bought = rawRows("SELECT trimBoth(replaceRegexpAll(supplier, ' +', ' ')) AS supplier FROM analytics.purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY supplier ORDER BY sum(amount) DESC LIMIT 1")[0]['supplier'];
    $returned = rawRows("SELECT trimBoth(replaceRegexpAll(supplier, ' +', ' ')) AS supplier FROM analytics.supplier_returns WHERE date >= '2026-11-01' AND date < '2026-12-01' AND trimBoth(replaceRegexpAll(supplier, ' +', ' ')) != '".str_replace("'", "''", (string) $bought)."' GROUP BY supplier ORDER BY sum(amount) DESC LIMIT 1")[0]['supplier'];
    $sql = "SELECT a.supplier AS supplier, a.purchase_amount AS purchase_amount, b.return_amount AS return_amount FROM (SELECT supplier, sum(amount) AS purchase_amount FROM purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND supplier = '".str_replace("'", "''", (string) $bought)."' GROUP BY supplier) AS a INNER JOIN (SELECT supplier, sum(amount) AS return_amount FROM supplier_returns WHERE date >= '2026-11-01' AND date < '2026-12-01' AND supplier = '".str_replace("'", "''", (string) $returned)."' GROUP BY supplier) AS b ON a.supplier = b.supplier";
    $validated = app(SqlValidator::class)->validate($sql);
    $result = app(SqlExecutor::class)->run($validated, null);

    $facts = app(DiagnosesEmptyResults::class)->diagnose($validated, $result, null);

    expect($result->isEmpty())->toBeTrue()
        ->and($facts[0])->toContain('Каждая сторона соединения даёт строки по отдельности', 'подзапрос a: 1', 'подзапрос b: 1')
        ->and(implode(' ', $facts))->toContain('«'.$bought.'»', '«'.$returned.'»');
});

it('keeps the category and store limits of the role inside a join on the live warehouse', function (): void {
    $store = rawRows("SELECT warehouse FROM analytics.purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY warehouse ORDER BY sum(amount) DESC LIMIT 1")[0]['warehouse'];
    $category = rawRows("SELECT category FROM analytics.purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND warehouse = '".str_replace("'", "''", (string) $store)."' GROUP BY category ORDER BY sum(amount) DESC LIMIT 1")[0]['category'];
    $scope = new AccessScope([(string) $category], [(string) $store]);
    $sql = "SELECT p.category AS category, p.store AS store, round(sum(p.amount), 2) AS amount_total FROM purchases AS p INNER JOIN products AS pr ON p.sku = pr.sku WHERE p.date >= '2026-11-01' AND p.date < '2026-12-01' GROUP BY category, store";

    $limited = joinChat($sql, $scope);
    $raw = rawRows("SELECT round(sum(amount), 2) AS total FROM analytics.purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND warehouse = '".str_replace("'", "''", (string) $store)."' AND category = '".str_replace("'", "''", (string) $category)."' AND sku IN (SELECT sku FROM analytics.nomenclature WHERE is_folder = 0)")[0]['total'];

    expect($limited->rows)->toHaveCount(1)
        ->and($limited->rows[0]['category'])->toBe($category)
        ->and((float) $limited->rows[0]['amount_total'])->toEqualWithDelta((float) $raw, 0.01);
});

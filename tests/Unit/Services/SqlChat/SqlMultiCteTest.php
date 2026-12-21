<?php

declare(strict_types=1);

use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\UnsafeSqlException;
use Tests\TestCase;

uses(TestCase::class);

const MULTI_CTE_BASE = "WITH buy AS (SELECT supplier, sum(amount) AS bought FROM purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND is_internal_supplier = 0 AND supplier != '' GROUP BY supplier), "
    ."ret AS (SELECT supplier, sum(amount) AS returned FROM supplier_returns WHERE date >= '2026-11-01' AND date < '2026-12-01' AND is_internal_supplier = 0 GROUP BY supplier), "
    .'tot AS (SELECT sum(bought) AS all_bought FROM buy) ';

it('accepts several comma-separated CTEs where a later one reads an earlier one', function (): void {
    $sql = MULTI_CTE_BASE.'SELECT b.supplier AS supplier, round(b.bought, 2) AS bought, round(ifNull(r.returned, 0), 2) AS returned, '
        .'round(100 * b.bought / nullIf(sum(b.bought) OVER (), 0), 2) AS share_percent '
        .'FROM buy AS b LEFT JOIN ret AS r ON b.supplier = r.supplier ORDER BY b.bought DESC LIMIT 10';

    $validated = app(SqlValidator::class)->validate($sql);

    expect($validated->views)->toContain('purchases', 'supplier_returns')
        ->and($validated->sql)->toStartWith('WITH buy AS (')
        ->and($validated->sql)->toContain(', ret AS (', ', tot AS (');
});

it('lets the final SELECT read a one-row CTE through a scalar subquery', function (): void {
    $sql = MULTI_CTE_BASE.'SELECT b.supplier AS supplier, round(100 * b.bought / (SELECT all_bought FROM tot), 2) AS share_percent '
        .'FROM buy AS b ORDER BY b.bought DESC LIMIT 10';

    expect(app(SqlValidator::class)->validate($sql)->views)->toContain('purchases');
});

it('still refuses a CTE that reads something outside the catalog', function (string $sql): void {
    expect(fn () => app(SqlValidator::class)->validate($sql))->toThrow(UnsafeSqlException::class);
})->with([
    'second CTE reads a system table' => ['WITH a AS (SELECT supplier FROM purchases), b AS (SELECT name FROM system.tables) SELECT supplier FROM a'],
    'recursive CTE' => ['WITH RECURSIVE a AS (SELECT supplier FROM purchases) SELECT supplier FROM a'],
    'CTE name collides with a view' => ['WITH purchases AS (SELECT supplier FROM supplier_returns), b AS (SELECT supplier FROM purchases) SELECT supplier FROM b'],
    'duplicate CTE name' => ['WITH a AS (SELECT supplier FROM purchases), a AS (SELECT supplier FROM supplier_returns) SELECT supplier FROM a'],
    'CTE without a body' => ['WITH a AS (SELECT supplier FROM purchases), b SELECT supplier FROM a'],
    'a scalar WITH expression' => ['WITH 5 AS limit_value SELECT supplier FROM purchases LIMIT 5'],
    'CTE reads one that is defined later' => ['WITH a AS (SELECT supplier FROM b), b AS (SELECT supplier FROM purchases) SELECT supplier FROM a'],
]);

it('limits the number of CTEs', function (): void {
    $names = ['a', 'b', 'c', 'd', 'e', 'f', 'g'];
    $parts = [];
    foreach ($names as $index => $name) {
        $parts[] = $name.' AS (SELECT supplier FROM '.($index === 0 ? 'purchases' : $names[$index - 1]).')';
    }
    $sql = 'WITH '.implode(', ', $parts).' SELECT supplier FROM g';

    expect(fn () => app(SqlValidator::class)->validate($sql))->toThrow(UnsafeSqlException::class);
});

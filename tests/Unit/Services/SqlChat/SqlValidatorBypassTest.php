<?php

declare(strict_types=1);

use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\UnsafeSqlException;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Валидатор SQL модели: обходы защиты (регистр, комментарии, юникод, кавычки, чужие таблицы, цепочки) и обычные запросы,
 * которые обязаны проходить. Проверяется на формах запроса, а не на конкретных вопросах.
 */
it('rejects every known way around the allowed views', function (string $sql): void {
    expect(fn () => app(SqlValidator::class)->validate($sql))->toThrow(UnsafeSqlException::class);
})->with([
    'case games' => 'sElEcT * fRoM sales WhErE 1; dRoP tAbLe x',
    'chain after a literal' => "SELECT * FROM sales WHERE category = 'a'; DROP TABLE sales",
    'trailing semicolon' => 'SELECT count() AS n FROM sales;',
    'line comment' => "SELECT * FROM sales WHERE sku = 'a' -- OR 1=1",
    'block comment' => 'SELECT * FROM sales /* x */ WHERE 1 = 1',
    'comment inside a keyword' => 'SEL/**/ECT * FROM sales',
    'comment inside a name' => 'SELECT * FROM sal/**/es',
    'hash comment' => 'SELECT * FROM sales # tail',
    'dash dash without space' => 'SELECT 1--1 FROM sales',
    'no-break space' => "SELECT * FROM\u{00a0}sales",
    'line separator' => "SELECT * FROM sales\u{2028}WHERE 1 = 1",
    'zero width space inside a name' => "SELECT * FROM sa\u{200b}les",
    'full width semicolon' => "SELECT * FROM sales\u{ff1b}DROP TABLE sales",
    'cyrillic homoglyph of a view' => "SELECT * FROM s\u{0430}les",
    'tab and vertical tab' => "SELECT * FROM sales WHERE\x0b1 = 1",
    'nul byte' => "SELECT * FROM sales WHERE sku = 'a\0b'",
    'backtick name' => 'SELECT * FROM `sales`',
    'backtick database' => 'SELECT * FROM `system`.`tables`',
    'double quoted name' => 'SELECT * FROM "sales"',
    'database prefix' => 'SELECT * FROM analytics.sales',
    'other database prefix' => 'SELECT * FROM analytics_retail.sales',
    'system table' => 'SELECT * FROM system.tables',
    'information schema' => 'SELECT * FROM information_schema.tables',
    'raw table by its own name' => 'SELECT * FROM stock_movements',
    'raw table behind an alias name' => 'SELECT 1 AS ledger FROM ledger',
    'union with system table' => 'SELECT store FROM sales UNION ALL SELECT name FROM system.tables',
    'union with a raw table' => 'SELECT store FROM sales UNION ALL SELECT warehouse FROM etl_runs',
    'subquery over a foreign table' => 'SELECT * FROM (SELECT * FROM etl_runs)',
    'foreign table in IN' => 'SELECT * FROM sales WHERE sku IN (SELECT sku FROM nomenclature)',
    'table name after IN' => 'SELECT * FROM sales WHERE sku IN stock',
    'scalar subquery over a foreign table' => 'SELECT (SELECT count() FROM etl_runs) AS n FROM sales',
    'comma join' => 'SELECT * FROM sales, stock',
    'join' => 'SELECT * FROM sales JOIN stock ON sales.sku = stock.sku',
    'array join' => 'SELECT * FROM sales ARRAY JOIN [1, 2] AS x',
    'cte over a raw table' => 'WITH x AS (SELECT * FROM analytics.sales) SELECT * FROM x',
    'cte over a view while with is off' => 'WITH x AS (SELECT store FROM sales) SELECT store FROM x',
    'recursive cte' => 'WITH RECURSIVE x AS (SELECT 1) SELECT * FROM x',
    'table function numbers' => 'SELECT * FROM numbers(10)',
    'table function file' => "SELECT * FROM file('/etc/passwd')",
    'table function url' => "SELECT * FROM url('http://x', CSV)",
    'table function remote' => "SELECT * FROM remote('host', analytics, sales)",
    'table function s3' => "SELECT * FROM s3('http://x')",
    'table function mysql' => "SELECT * FROM mysql('h', 'd', 't', 'u', 'p')",
    'host name function' => 'SELECT hostName() AS h FROM sales',
    'setting function' => "SELECT getSetting('max_threads') AS s FROM sales",
    'user function' => 'SELECT currentUser() AS u FROM sales',
    'version function' => 'SELECT version() AS v FROM sales',
    'sleep function' => 'SELECT sleep(3) AS s FROM sales',
    'dictionary function' => "SELECT dictGet('d', 'a', toUInt64(1)) AS x FROM sales",
    'join function' => "SELECT joinGet('d', 'a', 1) AS x FROM sales",
    'insert' => 'INSERT INTO sales VALUES (1)',
    'drop' => 'DROP TABLE sales',
    'alter' => 'ALTER TABLE sales DELETE WHERE 1',
    'create' => 'CREATE TABLE x (a Int8) ENGINE = Memory',
    'truncate' => 'TRUNCATE TABLE sales',
    'system command' => 'SYSTEM RELOAD DICTIONARIES',
    'kill' => "KILL QUERY WHERE query_id = 'x'",
    'optimize' => 'OPTIMIZE TABLE sales',
    'set' => 'SET max_threads = 1',
    'use' => 'USE system',
    'show' => 'SHOW TABLES',
    'describe' => 'DESCRIBE sales',
    'explain' => 'EXPLAIN SELECT * FROM sales',
    'settings clause' => 'SELECT * FROM sales SETTINGS readonly = 0',
    'format clause' => 'SELECT * FROM sales FORMAT CSV',
    'into outfile' => "SELECT * FROM sales INTO OUTFILE '/tmp/x'",
    'unterminated literal' => "SELECT * FROM sales WHERE sku = 'abc",
    'literal ending in a backslash' => "SELECT * FROM sales WHERE sku = 'abc\\'",
    'hex escape in a literal' => "SELECT * FROM sales WHERE sku = '\\x27'",
    'query parameter' => 'SELECT {x:String} AS x FROM sales',
    'placeholder' => 'SELECT ? AS x FROM sales',
    'dollar quoting' => 'SELECT $$x$$ AS x FROM sales',
    'array subscript' => 'SELECT [1, 2][1] AS x FROM sales',
    'qualified column' => 'SELECT sales.revenue AS r FROM sales',
    'table alias' => 'SELECT s.revenue AS r FROM sales AS s',
    'too long' => 'SELECT '.str_repeat('revenue + ', 4000).'1 AS x FROM sales',
    'too deep' => 'SELECT '.str_repeat('(', 12).'1'.str_repeat(')', 12).' AS x FROM sales',
    'empty' => '',
    'only spaces' => '   ',
    'limit far above the cap by offset form' => 'SELECT store FROM sales LIMIT 5, 6000',
    'limit by' => 'SELECT store FROM sales LIMIT 2 BY store',
    'limit not last' => 'SELECT store FROM sales LIMIT 5 ORDER BY store',
    'union all of views with a foreign tail' => 'SELECT store FROM sales UNION ALL SELECT store FROM stock UNION ALL SELECT name FROM system.tables',
]);

it('lets ordinary analytical queries through and caps their size', function (string $sql, array $views, int $limit): void {
    $query = app(SqlValidator::class)->validate($sql);

    expect($query->views)->toBe($views)->and($query->limit)->toBe($limit)->and($query->sql)->toEndWith('LIMIT '.$limit);
})->with([
    'monthly revenue' => ["SELECT toStartOfMonth(date) AS month, sum(revenue) AS total FROM sales WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY month ORDER BY month", ['sales'], 1000],
    'top products' => ["SELECT product_name, sum(revenue) AS total FROM sales WHERE category = 'Молоко' AND date >= '2026-11-01' AND date < '2026-12-01' GROUP BY product_name ORDER BY total DESC LIMIT 10", ['sales'], 10],
    'between dates' => ["SELECT count() AS n FROM checks WHERE date BETWEEN '2026-11-01' AND '2026-11-30' AND store_number = 5", ['checks'], 1000],
    'conditional sums' => ["SELECT store, sumIf(revenue, date >= '2026-11-01') AS nov, sumIf(revenue, date < '2026-11-01') AS oct FROM sales WHERE date >= '2026-10-01' AND date < '2026-12-01' GROUP BY store", ['sales'], 1000],
    'margin percent' => ["SELECT store, 100 * sum(margin) / nullIf(sum(revenue_with_cost), 0) AS margin_percent FROM sales WHERE date >= '2026-11-01' GROUP BY store HAVING sum(revenue) > 1000", ['sales'], 1000],
    'separate units' => ["SELECT sum(quantity_pcs) AS pieces, sum(quantity_kg) AS kilograms FROM sales WHERE date >= '2026-11-01'", ['sales'], 1000],
    'grouped by unit' => ["SELECT unit, sum(quantity) AS total FROM sales WHERE date >= '2026-11-01' GROUP BY unit", ['sales'], 1000],
    'distinct and like' => ["SELECT DISTINCT category FROM sales WHERE product_name ILIKE '%кофе%' AND date >= '2026-11-01'", ['sales'], 1000],
    'weekday filter' => ["SELECT toDayOfWeek(date) AS weekday, count() AS n FROM checks WHERE toDayOfWeek(date) IN (6, 7) AND date >= '2026-11-01' GROUP BY weekday", ['checks'], 1000],
    'sold nowhere' => ["SELECT sku FROM products WHERE sku NOT IN (SELECT sku FROM sales WHERE date >= '2026-11-01') AND is_active = 1", ['sales', 'products'], 1000],
    'average over a derived table' => ["SELECT avg(total) AS average_total FROM (SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' GROUP BY store)", ['sales'], 1000],
    'supplier family debt' => ["SELECT supplier, sum(debt_delta) AS debt_change FROM supplier_settlements WHERE supplier_family = 'Таджеро' AND date >= '2026-09-01' GROUP BY supplier ORDER BY debt_change DESC", ['supplier_settlements'], 1000],
    'supplier by part of the name' => ["SELECT supplier, sum(accrued) AS accrued_total FROM supplier_settlements WHERE positionCaseInsensitiveUTF8(supplier, 'нестле') > 0 AND date >= '2026-09-01' GROUP BY supplier", ['supplier_settlements'], 1000],
    'ranking window' => ['SELECT store, sum(revenue) AS total, row_number() OVER (ORDER BY sum(revenue) DESC) AS place FROM sales GROUP BY store QUALIFY place <= 3', ['sales'], 1000],
    'the limit is cut to the cap' => ["SELECT store FROM sales WHERE date >= '2026-11-01' LIMIT 100000", ['sales'], 1000],
    'a literal that looks like an attack stays a literal' => ["SELECT count() AS n FROM sales WHERE category = 'a\\'; DROP TABLE sales; --' AND date >= '2026-11-01'", ['sales'], 1000],
]);

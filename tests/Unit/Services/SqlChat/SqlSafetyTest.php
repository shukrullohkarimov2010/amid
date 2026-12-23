<?php

declare(strict_types=1);

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\DiagnosesEmptyResults;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\SqlExecutionException;
use App\Services\SqlChat\SqlWidgetBuilder;
use App\Services\SqlChat\UnsafeSqlException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

it('uses exact statistics and preserves the weekly calendar and literal text', function (): void {
    $query = app(SqlValidator::class)->validate("SELECT toStartOfWeek(date, 1) AS week_start, median(revenue) AS mid, quantile(0.9)(revenue) AS high FROM sales WHERE store = 'median(revenue)' GROUP BY week_start");
    expect($query->sql)->toContain('medianExact ( revenue )', 'quantileExact ( 0.9 ) ( revenue )', "'median(revenue)'");
});

it('rejects requests outside the chat SQL subset', function (string $sql): void {
    expect(fn () => app(SqlValidator::class)->validate($sql))->toThrow(UnsafeSqlException::class);
})->with([
    'DELETE FROM sales', 'SELECT 1', 'SELECT imaginary FROM sales', 'SELECT * FROM analytics.sales',
    'SELECT * FROM sales; SELECT * FROM stores', 'SeLeCT * FROM SySTem.tables',
    'SELECT * FROM sales UNION ALL SELECT * FROM system.tables', 'SELECT * FROM sales, stores',
    'SELECT * FROM sales /* display */', 'SELECT * FROM sa/**/les', 'SELECT * FROM sales -- end',
    'SELECT * FROM sales SETTINGS readonly=0', "SELECT * FROM sales INTO OUTFILE 'x'",
    'SELECT * FROM sales FORMAT CSV', 'SELECT * FROM sales LIMIT 5, 6000', 'SELECT * FROM sales LIMIT 2 BY store',
    'SELECT * FROM sales WHERE sku IN products', 'SELECT (SELECT count() FROM other) AS n FROM sales',
    'WITH a AS (SELECT * FROM analytics.sales) SELECT * FROM a', 'SELECT * FROM (SELECT * FROM other)',
    'SELECT * FROM file(1)', "SELECT * FROM url('x')", "SELECT dictGet('a','b',1) FROM sales",
    'SELECT sum(quantity) FROM sales', 'SELECT sum(quantity_real) FROM stock ORDER BY unit',
    'SELECT sum(quantity) FROM sales GROUP BY store ORDER BY unit',
    'SELECT product_name, sum(quantity) FROM sales GROUP BY product_name', 'SELECT store, any(unit), sum(quantity) FROM sales GROUP BY store',
    "SELECT * FROM\u{00a0}sales", 'SELECT * FROM `sales`',
    'SELECT * FROM sales WHERE store = '.chr(39).'unclosed', 'SELECT count() FROM sales WHERE store IN (SELECT name FROM system.tables)',
]);

it('accepts a quantity summed per product together with its unit', function (string $sql): void {
    expect(app(SqlValidator::class)->validate($sql)->sql)->toContain('quantity');
})->with([
    'SELECT product_name, any(unit) AS item_unit, sum(quantity) AS qty FROM sales GROUP BY product_name',
    'SELECT c.name AS product, c.u AS unit_name, c.qty AS qty FROM (SELECT product_name AS name, any(unit) AS u, sum(quantity) AS qty FROM sales GROUP BY product_name) AS c ORDER BY qty DESC',
    'SELECT store, product_name, any(unit) AS u, sum(quantity) AS qty FROM sales GROUP BY store, product_name ORDER BY qty DESC',
]);

it('keeps quoted literals intact and limits only the outer result', function (): void {
    $query = app(SqlValidator::class)->validate("SELECT unit, sum(quantity) AS total FROM sales WHERE category = 'мясо; DROP -- ''сыр''' GROUP BY unit LIMIT 9000");
    expect($query->sql)->toContain("'мясо; DROP -- ''сыр'''")->toEndWith('LIMIT 1000')
        ->and($query->views)->toBe(['sales'])
        ->and($query->columns['sales'])->toEqualCanonicalizing(['unit', 'quantity', 'category']);
});

it('accepts the model WITH block unless it is switched off', function (): void {
    $sql = 'WITH x AS (SELECT store FROM sales LIMIT 3) SELECT store FROM x';
    config(['sqlchat.allow_with' => false]);
    expect(fn () => app(SqlValidator::class)->validate($sql))->toThrow(UnsafeSqlException::class);

    config(['sqlchat.allow_with' => true]);
    $query = app(SqlValidator::class)->validate($sql);
    expect($query->sql)->toEndWith('LIMIT 1000')->and($query->views)->toBe(['sales']);
});

it('refreshes the last available date with each new request', function (): void {
    Http::fakeSequence()->push('{"last_date":"2026-12-10","complete":0}')->push('{"last_date":"2026-12-11","complete":1}');
    $catalog = app(SemanticCatalog::class);
    expect($catalog->dataWindow('sales')['last_date'])->toBe('2026-12-10')
        ->and($catalog->dataWindow('checks')['last_day_complete'])->toBeFalse();
    app()->forgetScopedInstances();
    expect(app(SemanticCatalog::class)->dataWindow('sales')['last_date'])->toBe('2026-12-11');
    Http::assertSentCount(2);
});

it('accepts a ranking over grouped values', function (): void {
    $query = app(SqlValidator::class)->validate('SELECT store, sum(revenue) AS total, row_number() OVER (ORDER BY sum(revenue) DESC) AS rn FROM sales GROUP BY store QUALIFY rn <= 3');
    expect($query->views)->toBe(['sales']);
});

it('restricts both endpoints of transfers and denies unscopable sources', function (): void {
    $catalog = app(SemanticCatalog::class);
    $scope = new AccessScope(['Товар'], ["O'Reilly"]);
    $sql = $catalog->withClause(['transfers'], $scope);
    expect($sql)->toContain("t.from_warehouse IN ('O\\'Reilly')", "t.to_warehouse IN ('O\\'Reilly')", "t.category IN ('Товар')");
    expect(fn () => $catalog->withClause(['supplier_settlements'], $scope))->toThrow(SqlAccessDeniedException::class);
    expect(fn () => $catalog->withClause(['supplier_payments'], new AccessScope(stores: [])))->toThrow(SqlAccessDeniedException::class);
});

it('runs the same SQL again when the data changes with read-only limits on each request', function (): void {
    $response = fn (int $total): array => ['meta' => [['name' => 'total', 'type' => 'Float64']], 'data' => [['total' => $total]]];
    Http::fakeSequence()->push($response(123))->push($response(456));
    $query = app(SqlValidator::class)->validate('SELECT sum(revenue) AS total FROM sales');
    $executor = app(SqlExecutor::class);
    expect($executor->run($query, null)->rows[0]['total'])->toBe(123)
        ->and($executor->run($query, null)->rows[0]['total'])->toBe(456);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'readonly=1')
        && str_contains($request->url(), 'max_result_rows=1000') && str_contains($request->url(), 'max_execution_time=30')
        && str_starts_with($request->body(), 'WITH sales AS (') && str_ends_with($request->body(), 'LIMIT 1000 FORMAT JSON'));
});

it('does not trust a hand-built SQL value or forward database details', function (): void {
    Http::fake(['*' => Http::response('Code: 62. /private/path', 400, ['X-ClickHouse-Exception-Code' => '62'])]);
    $executor = app(SqlExecutor::class);
    expect(fn () => $executor->run(new ValidatedSql('SELECT * FROM raw', ['sales'], [], 5), null))->toThrow(UnsafeSqlException::class);
    Http::assertNothingSent();
    $query = app(SqlValidator::class)->validate('SELECT count() AS n FROM sales');
    expect(fn () => $executor->run($query, null))->toThrow(SqlExecutionException::class, 'ClickHouse отклонил запрос');
});

it('diagnoses a zero result using the actual filters and the same store restriction', function (): void {
    $counts = ['base_count' => 12, 'matched_1' => 8, 'matched_2' => 0];
    Http::fake(['*' => Http::response(['meta' => array_map(fn (string $name): array => ['name' => $name, 'type' => 'UInt64'], array_keys($counts)), 'data' => [$counts]])]);
    $query = app(SqlValidator::class)->validate("SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND store_number = 25");
    $facts = app(DiagnosesEmptyResults::class)->diagnose($query, new SqlResult(['total'], ['Float64'], [['total' => 0]], 0, false), new AccessScope(stores: ['Амид']));
    expect($facts[0])->toContain('store_number = 25');
    Http::assertSent(fn (Request $request): bool => str_contains($request->body(), "t.warehouse IN ('Амид')"));
});

it('preserves compound and date predicates during diagnostics', function (): void {
    $counts = ['base_count' => 8, 'matched_1' => 6, 'matched_2' => 0];
    Http::fake(['*' => Http::response(['meta' => array_map(fn (string $name): array => ['name' => $name, 'type' => 'UInt64'], array_keys($counts)), 'data' => [$counts]])]);
    $query = app(SqlValidator::class)->validate("SELECT sku FROM sales WHERE date BETWEEN '2026-10-01' AND '2026-10-31' AND (product_name ILIKE '%Кофе%' OR sku IN ('10','15')) ORDER BY sku");
    $facts = app(DiagnosesEmptyResults::class)->diagnose($query, new SqlResult(['sku'], ['String'], [], 0, false), null);
    expect($facts[0])->toContain('Кофе', 'sku IN');
    Http::assertSentCount(1);
});

it('does not turn an unknown result into a zero on a chart', function (): void {
    $result = new SqlResult(['store', 'margin'], ['String', 'Nullable(Float64)'], [
        ['store' => 'А', 'margin' => 100], ['store' => 'Б', 'margin' => null],
    ], 0, false);
    $meanings = [
        'store' => new ColumnMeaning('store', 'Магазин', 'label', null, null),
        'margin' => new ColumnMeaning('margin', 'Маржа', 'money', 'сомони', null),
    ];
    $widgets = app(SqlWidgetBuilder::class)->build($result, $meanings, null, null);
    expect($widgets[0]['datasets'][0]['data'])->toBe([100.0, null]);
});

it('builds charts and a table with the chosen period', function (string $kind, array $types): void {
    $values = $kind === 'date' ? ['2026-10-01', '2026-10-02', '2026-10-03'] : ['А', 'Б', 'В'];
    $meanings = [
        'key' => new ColumnMeaning('key', 'Группа', $kind, null, null),
        'total' => new ColumnMeaning('total', 'Сумма', 'money', 'сомони', null),
    ];
    $rows = array_map(fn (string $key, int $value): array => compact('key') + ['total' => $value], $values, [10, 20, 30]);
    $period = ['start' => '2026-10-01', 'end' => '2026-10-03', 'named' => null];
    $widgets = app(SqlWidgetBuilder::class)->build(new SqlResult(['key', 'total'], ['String', 'Float64'], $rows, 0, false), $meanings, $period, null);
    expect(array_column($widgets, 'type'))->toBe($types)->and($widgets[0]['period']['start'])->toBe($period['start']);
})->with([
    ['label', ['bar', 'stat-summary', 'top-list', 'share-bar', 'treemap', 'table']],
    ['date', ['trend-badge', 'line', 'stat-summary', 'table']],
]);

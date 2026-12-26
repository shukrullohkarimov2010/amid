<?php

declare(strict_types=1);

use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\SqlExecutionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Исполнитель без живой витрины: права роли, настройки запроса, обрезка результата и отказы источника.
 */
function sqlChatFakeAnswer(array $rows = [['total' => 5]], array $extra = []): void
{
    Http::fake(['*' => Http::response(['meta' => [['name' => 'total', 'type' => 'Float64']], 'data' => $rows] + $extra)]);
}

it('refuses a role without the analytics right and sends nothing', function (): void {
    sqlChatFakeAnswer();
    $this->actingAs(User::factory()->create());
    $query = app(SqlValidator::class)->validate('SELECT sum(revenue) AS total FROM sales');

    expect(fn () => app(SqlExecutor::class)->run($query, null))->toThrow(SqlAccessDeniedException::class, 'нет права на аналитику');
    Http::assertNothingSent();
});

it('lets an administrator and an analytics role through', function (): void {
    sqlChatFakeAnswer();
    $query = app(SqlValidator::class)->validate('SELECT sum(revenue) AS total FROM sales');

    $admin = User::factory()->create();
    Role::findOrCreate('admin', 'web');
    $admin->assignRole('admin');
    $this->actingAs($admin);
    expect(app(SqlExecutor::class)->run($query, null)->rows)->toBe([['total' => 5]]);

    $analyst = User::factory()->create();
    Permission::findOrCreate('module.analytics', 'web');
    $analyst->givePermissionTo('module.analytics');
    $this->actingAs($analyst);
    expect(app(SqlExecutor::class)->run($query, null)->rows)->toBe([['total' => 5]]);
});

it('sends the role limits inside the query and the read-only settings in the address', function (): void {
    sqlChatFakeAnswer();
    $query = app(SqlValidator::class)->validate('SELECT sum(revenue) AS total FROM sales');

    app(SqlExecutor::class)->run($query, new AccessScope(['Молоко'], ['Магазин Амид-1']));

    Http::assertSent(fn (Request $request): bool => str_contains($request->body(), "t.category IN ('Молоко')")
        && str_contains($request->body(), "t.warehouse IN ('Магазин Амид-1')")
        && str_contains($request->url(), 'readonly=1')
        && str_contains($request->url(), 'database=default')
        && str_contains($request->url(), 'prefer_column_name_to_alias=1')
        && str_contains($request->url(), 'result_overflow_mode=throw')
        && str_contains($request->url(), 'max_execution_time=30')
        && str_contains($request->url(), 'max_memory_usage='));
});

it('does not send a query for a view the limited role may not see', function (): void {
    sqlChatFakeAnswer();
    $query = app(SqlValidator::class)->validate('SELECT sum(payment_amount) AS total FROM supplier_payments');

    expect(fn () => app(SqlExecutor::class)->run($query, new AccessScope(stores: ['Магазин Амид-1'])))->toThrow(SqlAccessDeniedException::class, 'не делятся по магазинам');
    Http::assertNothingSent();
});

it('tells the model when the answer was cut off', function (): void {
    sqlChatFakeAnswer([['total' => 1], ['total' => 2]], ['rows_before_limit_at_least' => 40, 'statistics' => ['elapsed' => 0.25]]);
    $result = app(SqlExecutor::class)->run(app(SqlValidator::class)->validate('SELECT revenue AS total FROM sales LIMIT 2'), null);

    expect($result->truncated)->toBeTrue()->and($result->seconds)->toBe(0.25)->and($result->columns)->toBe(['total'])->and($result->types)->toBe(['Float64']);
});

it('keeps an unreachable warehouse apart from a rejected query', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to 127.0.0.1 port 8123'));
    $query = app(SqlValidator::class)->validate('SELECT sum(revenue) AS total FROM sales');

    expect(fn () => app(SqlExecutor::class)->run($query, null))->toThrow(DataSourceUnavailableException::class);
});

it('gives the model a repairable hint without paths or passwords', function (string $body, string $code, string $hint): void {
    Http::fake(['*' => Http::response($body, 400, ['X-ClickHouse-Exception-Code' => $code])]);
    $query = app(SqlValidator::class)->validate('SELECT sum(revenue) AS total FROM sales');

    try {
        app(SqlExecutor::class)->run($query, null);
        $this->fail('Ожидалась ошибка исполнения.');
    } catch (SqlExecutionException $error) {
        expect($error->getMessage())->toContain($hint)->not->toContain('/var/')->not->toContain('password');
    }
})->with([
    'syntax' => ['Code: 62. DB::Exception: Syntax error at /var/lib/clickhouse password=x (SYNTAX_ERROR)', '62', 'GROUP BY'],
    'unknown column' => ['Code: 47. DB::Exception: Unknown identifier x in /var/lib (UNKNOWN_IDENTIFIER)', '47', 'не нашёл колонку'],
    'timeout' => ['Code: 159. DB::Exception: Timeout exceeded (TIMEOUT_EXCEEDED)', '159', 'лимит ресурсов'],
    'memory' => ['Code: 241. DB::Exception: Memory limit (MEMORY_LIMIT_EXCEEDED)', '241', 'лимит ресурсов'],
]);

it('retries only an explicitly fixed readonly profile with the same SQL and resource limits', function (): void {
    Http::fakeSequence()
        ->push("Code: 164. DB::Exception: Cannot modify 'readonly' setting in readonly mode", 500)
        ->push(['meta' => [['name' => 'total', 'type' => 'UInt64']], 'data' => [['total' => 8]]]);
    $sql = app(SqlValidator::class)->validate('SELECT count() AS total FROM cash_in_documents');
    expect(app(SqlExecutor::class)->run($sql, null)->rows[0]['total'])->toBe(8);
    Http::assertSentCount(2);
    $first = Http::recorded()[0][0];
    $second = Http::recorded()[1][0];
    expect($first->url())->toContain('readonly=1', 'max_rows_to_read=')
        ->and($second->url())->toBe(str_replace('readonly=1', 'readonly=2', $first->url()))
        ->and($second->body())->toBe($first->body());
});

it('keeps unrelated read permission failures closed', function (): void {
    Http::fakeSequence()->push('Code: 164. Read denied', 500);
    $sql = app(SqlValidator::class)->validate('SELECT count() AS total FROM cash_in_documents');
    expect(fn () => app(SqlExecutor::class)->run($sql, null))->toThrow(SqlExecutionException::class);
    Http::assertSentCount(1);
});

<?php

declare(strict_types=1);

use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Diagnostics\EmptyResultDiagnostics;
use App\Services\SqlChat\SqlExecutionException;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Пустой отбор по итогам (HAVING): диагностика называет число групп до отбора и пределы величины, а не просто «ничего нет».
 */
function havingProbeResult(int $groups, ?string $lowest, ?string $highest): SqlResult
{
    return FakeSqlExecutor::result(['group_count', 'lowest', 'highest'], ['UInt64', 'Nullable(Float64)', 'Nullable(Float64)'], [['group_count' => (string) $groups, 'lowest' => $lowest, 'highest' => $highest]]);
}

function emptyQueryResult(): SqlResult
{
    return new SqlResult(['store', 'total'], ['String', 'Float64'], [], 0.01, false);
}

function diagnoseWith(string $sql, array $scripted): array
{
    $executor = new FakeSqlExecutor($scripted);
    $validator = app(SqlValidator::class);

    return [(new EmptyResultDiagnostics($validator, $executor, app(SemanticCatalog::class)))->diagnose($validator->validate($sql), emptyQueryResult(), null), $executor];
}

it('says how many groups the totals threshold removed and where the value lies', function (string $sql): void {
    [$facts, $executor] = diagnoseWith($sql, [FakeSqlExecutor::result(['base_count', 'matched_1'], ['UInt64', 'UInt64'], [['base_count' => 900, 'matched_1' => 900]]), havingProbeResult(20, '1500.5', '2884133.12')]);

    expect($facts)->toHaveCount(1)
        ->and($facts[0])->toContain('групп 20', '0 из 20', 'от 1 500,50 до 2 884 133,12');
})->with([
    'alias threshold' => "SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store HAVING total > 3000000",
    'expression threshold' => "SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store HAVING sum(revenue) >= 3000000",
]);

it('explains a threshold on a query that has no where at all', function (): void {
    [$facts] = diagnoseWith('SELECT store, count() AS checks_count FROM sales GROUP BY store HAVING checks_count > 99999999', [havingProbeResult(21, '10', '4000000')]);

    expect($facts[0])->toContain('0 из 21', 'от 10 до 4 000 000');
});

it('reports that there were no groups before the threshold and falls back when the probe cannot run', function (): void {
    $sql = "SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' GROUP BY store HAVING total > 5";

    [$none] = diagnoseWith($sql, [FakeSqlExecutor::result(['base_count', 'matched_1'], ['UInt64', 'UInt64'], [['base_count' => 9, 'matched_1' => 9]]), havingProbeResult(0, null, null)]);
    [$broken] = diagnoseWith($sql, [FakeSqlExecutor::result(['base_count', 'matched_1'], ['UInt64', 'UInt64'], [['base_count' => 9, 'matched_1' => 9]]), new SqlExecutionException('лимит')]);

    expect($none[0])->toContain('не нашлось ни одной группы')
        ->and($broken[0])->toContain('после отбора по итогам не осталось ни одной группы');
});

it('writes the failed condition the way a person would, without token spacing', function (): void {
    [$facts] = diagnoseWith("SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store HAVING sum(revenue) >= 3000000", [FakeSqlExecutor::result(['base_count', 'matched_1'], ['UInt64', 'UInt64'], [['base_count' => 900, 'matched_1' => 900]]), havingProbeResult(20, '1', '2')]);

    expect($facts[0])->toContain('«sum(revenue) >= 3000000»')->not->toContain('sum (');
});

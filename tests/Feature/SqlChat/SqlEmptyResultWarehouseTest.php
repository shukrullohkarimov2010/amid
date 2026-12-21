<?php

declare(strict_types=1);

use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\DiagnosesEmptyResults;

/**
 * Пустой отбор по итогам на живой витрине: число групп и крайние значения сверены с сырой таблицей. Без витрины пропускается.
 */
beforeEach(function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
});

it('names the groups that existed before an impossible threshold and the range of the value', function (): void {
    $validated = app(SqlValidator::class)->validate("SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store HAVING total > 1000000000");
    $result = app(SqlExecutor::class)->run($validated, null);

    $facts = app(DiagnosesEmptyResults::class)->diagnose($validated, $result, null);

    $raw = app(ClickHouseService::class)->readQuery("SELECT count() AS groups, round(min(total), 2) AS lowest, round(max(total), 2) AS highest FROM (SELECT replaceRegexpOne(warehouse, 'Амид- +', 'Амид-') AS store, sum(revenue) AS total FROM analytics.sales WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store)")[0];
    $plain = static fn (float $value): string => number_format($value, floor($value) === $value ? 0 : 2, ',', ' ');

    expect($result->isEmpty())->toBeTrue()
        ->and($facts[0])->toContain('групп '.$raw['groups'], '0 из '.$raw['groups'], 'от '.$plain((float) $raw['lowest']).' до '.$plain((float) $raw['highest']));
});

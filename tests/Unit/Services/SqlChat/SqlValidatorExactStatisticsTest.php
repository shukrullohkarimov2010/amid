<?php

declare(strict_types=1);

use App\Services\SqlChat\Contracts\SqlValidator;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Медиана и процентили — только точные: приблизительные версии ClickHouse дали 42,45 вместо 41,45.
 */
it('replaces every approximate statistic with its exact version', function (string $written, string $exact): void {
    $query = app(SqlValidator::class)->validate("SELECT {$written} AS value FROM checks WHERE date >= '2026-11-01' AND date < '2026-12-01'");

    expect($query->sql)->toContain($exact)->not->toContain(' '.$written);
})->with([
    'median' => ['median(revenue)', 'medianExact ( revenue )'],
    'median in upper case' => ['MEDIAN(revenue)', 'medianExact ( revenue )'],
    'quantile with a level' => ['quantile(0.9)(revenue)', 'quantileExact ( 0.9 ) ( revenue )'],
    't-digest median' => ['medianTDigest(revenue)', 'medianExact ( revenue )'],
    't-digest quantile' => ['quantileTDigest(0.95)(revenue)', 'quantileExact ( 0.95 ) ( revenue )'],
    'timing quantile' => ['quantileTiming(0.5)(revenue)', 'quantileExact ( 0.5 ) ( revenue )'],
]);

it('keeps the exact versions as they are', function (string $sql): void {
    expect(app(SqlValidator::class)->validate("SELECT {$sql} AS value FROM checks WHERE date >= '2026-11-01'")->sql)->toContain($sql === 'medianExact(revenue)' ? 'medianExact ( revenue )' : 'quantileExact ( 0.5 ) ( revenue )');
})->with(['medianExact(revenue)', 'quantileExact(0.5)(revenue)']);

it('does not touch a column that merely contains the word median', function (): void {
    $query = app(SqlValidator::class)->validate("SELECT avg(revenue) AS median_value FROM checks WHERE date >= '2026-11-01'");

    expect($query->sql)->toContain('median_value')->not->toContain('medianExact');
});

<?php

declare(strict_types=1);

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * «Какая выручка в ноябре и как это изменилось по сравнению с октябрём»: «это» — ноябрь из первой части.
 * Вторая часть брала периодом сам октябрь и сравнивала его с сентябрём: ответ называл выручку октября и не сравнивал месяцы.
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

/**
 * @return list<QueryPlan>
 */
function carriedMonthPlans(string $question): array
{
    $assortment = new FakeAssortment;

    return (new QueryPlanner(
        new IntentClassifier,
        new SubjectResolver($assortment),
        new AnalyticsSchema,
        new PeriodResolver,
        new FakeDepartments,
        warehouses: new WarehouseResolver($assortment, new FakeStores),
        martIsTheSource: static fn (): bool => true,
    ))->planAll($question);
}

it('compares the month of the first part with the month named in the change part', function (): void {
    $plans = carriedMonthPlans('какая выручка, маржа и число чеков в ноябре по сети и как это изменилось по сравнению с октябрём');
    $tools = array_map(static fn (QueryPlan $plan): string => $plan->tool, $plans);

    expect($tools)->toBe(['run_pivot_query', 'get_sales_analytics']);

    $comparison = $plans[1]->arguments;

    expect($comparison['metric'])->toBe('comparison')
        ->and(substr($comparison['period_start'], 0, 7))->toBe(substr($plans[0]->arguments['period_start'], 0, 7))
        ->and(substr($comparison['compare_start'], 0, 7))->not->toBe(substr($comparison['period_start'], 0, 7))
        ->and($comparison)->not->toHaveKey('compare_period');
});

it('leaves a change part alone when the previous part names no month or the same month', function (string $question): void {
    $plans = carriedMonthPlans($question);

    expect($plans)->toHaveCount(2)
        ->and($plans[1]->arguments['compare_period'])->toBe('previous_period')
        ->and($plans[1]->arguments['period_start'])->toBe('2026-10-01');
})->with([
    'без месяца в первой части' => ['какая выручка по сети и как это изменилось по сравнению с октябрём'],
    'тот же месяц' => ['какая выручка в октябре и как это изменилось по сравнению с октябрём'],
]);

it('reads a named day without a year as the same year when the day is already past, even if the data ends earlier', function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-12-09 22:00:00');

    $warehouse = new class extends ClickHouseService
    {
        public function __construct() {}

        public function readQuery(string $query): array
        {
            return [['first_date' => '2026-09-06', 'last_date' => '2026-12-04', 'rows' => 1]];
        }
    };

    $schema = new AnalyticsSchema;
    $assortment = new FakeAssortment;
    $planner = new QueryPlanner(
        new IntentClassifier,
        new SubjectResolver($assortment),
        $schema,
        new PeriodResolver(new DataFreshnessProbe($warehouse, $schema)),
        new FakeDepartments,
        warehouses: new WarehouseResolver($assortment, new FakeStores),
        martIsTheSource: static fn (): bool => true,
    );

    $past = $planner->planAll('какая выручка была 8 декабря')[0]->arguments;
    $future = $planner->planAll('какая выручка была 15 декабря')[0]->arguments;

    Carbon::setTestNow();

    expect($past['period_start'])->toBe('2026-12-08')
        ->and($future['period_start'])->toBe('2025-12-15');
});

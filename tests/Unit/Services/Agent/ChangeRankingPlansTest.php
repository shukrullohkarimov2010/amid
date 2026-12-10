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
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Вопросы «кто вырос сильнее всего», «что тянет вниз», «что растёт быстрее всего» — рейтинги изменений.
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

/**
 * @return list<QueryPlan>
 */
function changeRankingPlans(string $question): array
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

it('does not take the word «сильнее» for a product and keeps the named count as the length of the ranking', function (): void {
    $plans = changeRankingPlans('какие 5 товаров сильнее всего выросли по выручке в ноябре по сравнению с октябрём');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('explain_change')
        ->and($plans[0]->arguments)->not->toHaveKey('filters')
        ->and($plans[0]->arguments['dimension'])->toBe('product_name')
        ->and($plans[0]->arguments['limit'])->toBe(5)
        ->and($plans[0]->arguments['list_changes'])->toBe('top_up')
        ->and($plans[0]->arguments['baseline_start'])->toEndWith('-10-01');
});

it('reads «тянут маржу вниз» as the categories whose margin fell the most against the previous month', function (): void {
    $plans = changeRankingPlans('какие 5 категорий тянут маржу вниз в ноябре');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('explain_change')
        ->and($plans[0]->arguments['measure'])->toBe('margin')
        ->and($plans[0]->arguments['dimension'])->toBe('category')
        ->and($plans[0]->arguments['limit'])->toBe(5)
        ->and($plans[0]->arguments['list_changes'])->toBe('top_down')
        ->and($plans[0]->arguments['period_start'])->toEndWith('-11-01');
});

it('compares a full named month with the whole previous month when the data covers it, and with the previous window when it does not', function (string $firstLoadedDay, ?string $baselineStart): void {
    Cache::flush();

    $warehouse = new class($firstLoadedDay) extends ClickHouseService
    {
        public function __construct(private readonly string $first) {}

        public function readQuery(string $query): array
        {
            return [['first_date' => $this->first, 'last_date' => '2026-12-04', 'rows' => 1]];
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

    $arguments = $planner->planAll('какие 5 категорий тянут маржу вниз в ноябре')[0]->arguments;

    expect($arguments['baseline_start'] ?? null)->toBe($baselineStart)
        ->and($arguments['compare_to'] ?? null)->toBe($baselineStart === null ? 'previous_period' : null);
})->with([
    'октябрь загружен целиком' => ['2026-09-06', '2026-10-01'],
    'октябрь загружен не весь' => ['2026-10-15', null],
]);

it('asks for all five components when the cause of the revenue change is asked', function (): void {
    $plans = changeRankingPlans('почему выручка в ноябре изменилась по сравнению с октябрём');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('explain_change')
        ->and($plans[0]->focus)->toContain('decomposition.breakdown_text');
});

it('points the answer to the percent ranking when the question is about how fast something grows', function (): void {
    $plans = changeRankingPlans('какие категории растут быстрее всего в ноябре к октябрю');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('explain_change')
        ->and($plans[0]->arguments['list_changes'])->toBe('top_rate_up')
        ->and($plans[0]->focus)->toContain('top_growth_rates')
        ->and($plans[0]->focus)->toContain('rate_floor');
});

it('does not take «пятёрку» for a product and reads it as the length of the ranking', function (): void {
    $plans = changeRankingPlans('покажи десятку лучших магазинов по выручке за ноябрь');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments)->not->toHaveKey('filters')
        ->and($plans[0]->arguments['limit'])->toBe(10)
        ->and($plans[0]->arguments['order_direction'])->toBe('desc');
});

it('asks for both ends of a ranking with one plan per end', function (): void {
    $plans = changeRankingPlans('какой средний чек по магазинам в ноябре, покажи пятёрку лучших и самый слабый');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['order_direction'])->toBe('desc')
        ->and($plans[0]->arguments['limit'])->toBe(5)
        ->and($plans[1]->arguments['order_direction'])->toBe('asc')
        ->and($plans[1]->arguments['limit'])->toBe(1)
        ->and($plans[1]->arguments)->toHaveKey('materiality')
        ->and($plans[0]->arguments)->not->toHaveKey('filters');
});

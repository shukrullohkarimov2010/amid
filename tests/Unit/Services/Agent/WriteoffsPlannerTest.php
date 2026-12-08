<?php

declare(strict_types=1);

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Вопросы про списания, брак и просрочку идут в таблицу списаний, а не в продажи и не в отказ.
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

/**
 * @return list<QueryPlan>
 */
function writeoffPlans(string $question): array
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

it('reads write-offs from their own table', function (string $question): void {
    $plans = writeoffPlans($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_WRITEOFFS)
        ->and($plans[0]->arguments['measures'])->toContain('writeoff_amount');
})->with([
    'сколько списали' => 'сколько списали',
    'списания' => 'покажи списания',
    'брак' => 'сколько брака',
    'просрочка' => 'сколько списано просрочки',
    'по магазинам' => 'списания по магазинам',
]);

it('splits an unqualified question by write-off kind, so that a shortage is not taken for a defect', function (): void {
    $plan = writeoffPlans('сколько списали')[0];

    expect($plan->arguments['dimensions'])->toBe(['operation'])
        ->and($plan->arguments['period'])->toBe('all_time')
        ->and($plan->focus)->toContain('недостача');
});

it('filters by the named kind of write-off', function (string $question, string $kind): void {
    $plan = writeoffPlans($question)[0];

    expect($plan->arguments['filters'])->toContain(['column' => 'operation', 'operator' => 'contains', 'value' => $kind]);
})->with([
    'брак' => ['сколько списали по браку', 'БРАК'],
    'просрочка' => ['сколько списали просрочки', 'ПРОСРОК'],
    'утилизация' => ['сколько утилизации', 'Утилизация'],
    'недостача' => ['какая недостача', 'недостача'],
]);

it('does not take the word "вид" for a product when the kind of write-off is named', function (string $question, string $kind): void {
    $plan = writeoffPlans($question)[0];

    expect($plan->arguments['filters'])->toBe([['column' => 'operation', 'operator' => 'contains', 'value' => $kind]]);
})->with([
    'по виду недостача' => ['сколько списали по виду недостача', 'недостача'],
    'по виду утилизация' => ['списания по виду утилизация', 'Утилизация'],
]);

it('takes the requested slice', function (string $question, string $dimension): void {
    $plan = writeoffPlans($question)[0];

    expect($plan->arguments['dimensions'])->toBe([$dimension]);
})->with([
    'магазины' => ['брак по магазинам', 'warehouse'],
    'категории' => ['списания по категориям', 'category'],
    'товары' => ['топ 10 списанных товаров', 'product_name'],
    'виды' => ['списания по видам', 'operation'],
]);

it('says that there is no separate kind for spoilage', function (): void {
    $plan = writeoffPlans('сколько порчи по магазинам')[0];

    expect($plan->focus)->toContain('Вида «порча» в базе нет');
});

it('does not say anything about reasons it does not have', function (): void {
    $plan = writeoffPlans('почему списывают товар')[0];

    expect($plan->focus)->toContain('не выдумывай');
});

it('does not take a how-to question for data', function (string $question): void {
    $tables = array_map(static fn (QueryPlan $plan): mixed => $plan->arguments['table'] ?? null, writeoffPlans($question));

    expect($tables)->not->toContain(AnalyticsSchema::TABLE_WRITEOFFS);
})->with([
    'как списать' => 'как списать товар',
    'регламент' => 'какой регламент списания просрочки',
    'что делать' => 'что делать если товар бракованный',
]);

it('no longer refuses defect questions while the write-off table exists', function (): void {
    $advisor = new DataGapAdvisor;

    foreach (['сколько списали по браку', 'какая доля брака', 'сколько просрочки'] as $question) {
        expect($advisor->find($question))->toBeNull();
    }
});

it('keeps write-off words out of the product search', function (): void {
    $plan = writeoffPlans('сколько списали в ноябре')[0];

    expect(json_encode($plan->arguments))->not->toContain('product_name')
        ->and($plan->arguments)->not->toHaveKey('filters');
});

it('does not take a verb after "on the warehouse" for the name of a warehouse', function (string $question): void {
    $plans = writeoffPlans($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['action'])->toBe('dead_stock');
})->with([
    'на складе залежались' => 'что на складе залежались',
    'в магазинах залежались' => 'что в магазинах залежались',
    'залежалось на складе' => 'что залежалось на складе',
    'опечатка: залежолось' => 'что на складе залежолось',
]);

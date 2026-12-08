<?php

declare(strict_types=1);

use App\DTO\Agent\QueryPlan;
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
 * Активные и неактивные товары справочника: самостоятельные фразы и продолжение «а сколько из них неактивных».
 *
 * Живой диалог «Сколько товаров в номенклатуре?» → «А сколько из них неактивных?» отвечал «1 505 артикулов»
 * вместо 0: в реплике нет существительного, плана не строилось, а у модели признака активности нет.
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

function plannerForInactiveFollowUp(): QueryPlanner
{
    $assortment = new FakeAssortment;

    return new QueryPlanner(
        new IntentClassifier,
        new SubjectResolver($assortment),
        new AnalyticsSchema,
        new PeriodResolver,
        new FakeDepartments,
        warehouses: new WarehouseResolver($assortment, new FakeStores),
        martIsTheSource: static fn (): bool => true,
    );
}

/**
 * @param  list<string>  $earlier  вопросы ещё раньше, от ближних к дальним
 * @return list<QueryPlan>
 */
function plansForInactiveFollowUp(string $question, ?string $previous = null, array $earlier = []): array
{
    return plannerForInactiveFollowUp()->planAll($question, null, $previous, $earlier);
}

/**
 * Значения признака активности в отборе плана.
 *
 * @return list<mixed>
 */
function activityValuesOf(QueryPlan $plan): array
{
    $values = [];

    foreach ($plan->arguments['filters'] ?? [] as $filter) {
        if (($filter['column'] ?? null) === 'is_active') {
            $values[] = $filter['value'];
        }
    }

    return $values;
}

function isNomenclatureCount(QueryPlan $plan): bool
{
    return $plan->tool === 'run_pivot_query'
        && ($plan->arguments['table'] ?? null) === 'nomenclature'
        && ($plan->arguments['measures'] ?? null) === ['sku_count'];
}

// Продолжение «из них + состояние» после вопроса о числе товаров.

it('counts the inactive products when asked "of them" after the size of the nomenclature', function (string $question): void {
    $plans = plansForInactiveFollowUp($question, 'Сколько товаров в номенклатуре?');

    expect($plans)->toHaveCount(1)
        ->and(isNomenclatureCount($plans[0]))->toBeTrue()
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'is_active', 'operator' => 'eq', 'value' => 0]])
        ->and($plans[0]->arguments['dimensions'])->toBe([])
        ->and($plans[0]->focus)->toContain('неактивных: N');
})->with([
    'а сколько из них неактивных' => 'А сколько из них неактивных?',
    'из них неактивных сколько' => 'из них неактивных сколько',
    'а неактивных сколько' => 'а неактивных сколько?',
    'среди них' => 'а сколько среди них неактивных?',
    'из этих' => 'из этих сколько неактивных?',
    'из них неактивных' => 'Из них неактивных?',
    'заглавными' => 'А СКОЛЬКО ИЗ НИХ НЕАКТИВНЫХ?',
    'не активных раздельно' => 'а сколько из них не активных?',
    'в архиве' => 'а сколько из них в архиве?',
    'снято с продаж' => 'а сколько из них снято с продаж?',
    'с существительным' => 'а сколько из них неактивных товаров?',
    'в том числе' => 'а сколько в том числе неактивных?',
]);

it('counts the active products when asked "of them" and does not take them for inactive', function (string $question): void {
    $plans = plansForInactiveFollowUp($question, 'Сколько товаров в номенклатуре?');

    expect($plans)->toHaveCount(1)
        ->and(isNomenclatureCount($plans[0]))->toBeTrue()
        ->and(activityValuesOf($plans[0]))->toBe([1])
        ->and($plans[0]->focus)->toContain('активных: N');
})->with([
    'а сколько из них активных' => 'а сколько из них активных?',
    'а из них активных' => 'а из них активных?',
    'из них активных сколько' => 'из них активных сколько',
    'из этих активных' => 'из этих сколько активных?',
]);

it('keeps the category of the previous question and adds the activity to it', function (): void {
    $plans = plansForInactiveFollowUp('а из них неактивных?', 'Сколько товаров в категории Молочные продукты?');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['filters'])->toBe([
            ['column' => 'category', 'operator' => 'eq', 'value' => 'Молочные продукты'],
            ['column' => 'is_active', 'operator' => 'eq', 'value' => 0],
        ])
        ->and($plans[0]->focus)->toContain('в категории «Молочные продукты»');
});

it('replaces the activity of the previous question and keeps its category', function (): void {
    $plans = plansForInactiveFollowUp('а из них активных?', 'Сколько неактивных товаров в категории Молочные продукты?');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['filters'])->toBe([
            ['column' => 'category', 'operator' => 'eq', 'value' => 'Молочные продукты'],
            ['column' => 'is_active', 'operator' => 'eq', 'value' => 1],
        ]);
});

it('takes the newly named category instead of the inherited one', function (): void {
    $plans = plansForInactiveFollowUp('а сколько из них неактивных в категории Бакалея?', 'Сколько товаров в категории Молочные продукты?');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['filters'])->toBe([
            ['column' => 'category', 'operator' => 'eq', 'value' => 'Бакалея'],
            ['column' => 'is_active', 'operator' => 'eq', 'value' => 0],
        ]);
});

it('follows the chain over a remark that has no plan', function (): void {
    $plans = plansForInactiveFollowUp('а сколько из них неактивных?', 'спасибо', ['Сколько товаров в номенклатуре?']);

    expect($plans)->toHaveCount(1)
        ->and(activityValuesOf($plans[0]))->toBe([0]);
});

it('continues its own continuation: inactive, then active, with one activity filter', function (): void {
    $plans = plansForInactiveFollowUp('а активных?', 'а сколько из них неактивных?', ['Сколько товаров в номенклатуре?']);

    expect($plans)->toHaveCount(1)
        ->and(activityValuesOf($plans[0]))->toBe([1]);
});

it('does not turn "of them inactive" into products after a question about another subject', function (string $previous): void {
    expect(plansForInactiveFollowUp('а сколько из них неактивных?', $previous))->toBe([]);
})->with([
    'выручка по магазинам' => 'Выручка по магазинам за месяц',
    'сколько магазинов' => 'Сколько магазинов?',
    'самый дорогой товар' => 'Самый дорогой товар в номенклатуре',
    'топ товаров' => 'Топ 5 товаров по выручке за 2025 год',
]);

it('invents nothing without a previous question', function (string $question): void {
    expect(plansForInactiveFollowUp($question))->toBe([]);
})->with([
    'сколько из них неактивных' => 'а сколько из них неактивных?',
    'из них активных' => 'а из них активных?',
]);

it('does not take a period or another entity for a continuation about the nomenclature', function (string $question): void {
    expect(plansForInactiveFollowUp($question, 'Сколько товаров в номенклатуре?'))->toBe([]);
})->with([
    'период' => 'а сколько из них неактивных за прошлый месяц?',
    'магазины' => 'а сколько из них неактивных магазинов?',
    'клиенты' => 'а сколько из них неактивных клиентов?',
]);

// Самостоятельные фразы.

it('counts the inactive products from a standalone phrase', function (string $question): void {
    $plans = plansForInactiveFollowUp($question);

    expect($plans)->toHaveCount(1)
        ->and(isNomenclatureCount($plans[0]))->toBeTrue()
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'is_active', 'operator' => 'eq', 'value' => 0]]);
})->with([
    'неактивных товаров' => 'Сколько неактивных товаров?',
    'неактивных позиций' => 'Сколько неактивных позиций?',
    'у нас артикулов' => 'сколько у нас неактивных артикулов',
    'у нас sku' => 'сколько у нас неактивных sku',
    'неактивных в начале' => 'неактивных товаров сколько',
    'не активно' => 'Сколько товаров не активно',
    'не активны' => 'Сколько товаров не активны',
    'раздельно' => 'Сколько товаров не активных в справочнике',
    'выведено из ассортимента' => 'Сколько товаров выведено из ассортимента',
    'снято с продажи' => 'Сколько товаров снято с продажи',
    'снято с продаж' => 'Сколько товаров снято с продаж?',
    'в архиве' => 'Сколько товаров в архиве',
    'есть ли' => 'Есть ли неактивные товары?',
    'в номенклатуре' => 'Сколько в номенклатуре неактивных?',
]);

it('counts the active products from a standalone phrase', function (string $question): void {
    $plans = plansForInactiveFollowUp($question);

    expect($plans)->toHaveCount(1)
        ->and(isNomenclatureCount($plans[0]))->toBeTrue()
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'is_active', 'operator' => 'eq', 'value' => 1]]);
})->with([
    'активных товаров' => 'Сколько активных товаров',
    'товаров активно' => 'Сколько товаров активно',
    'активных sku' => 'Сколько активных SKU',
    'действующих' => 'Сколько действующих товаров?',
]);

it('asks for yes or no when the existence of inactive products is asked', function (): void {
    $plans = plansForInactiveFollowUp('Есть ли неактивные товары?');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->focus)->toContain('«да»');
});

it('limits the inactive count to the named category', function (): void {
    $plans = plansForInactiveFollowUp('Сколько неактивных товаров в категории Молочные продукты?');

    expect($plans)->toHaveCount(1)
        ->and(isNomenclatureCount($plans[0]))->toBeTrue()
        ->and($plans[0]->arguments['filters'])->toBe([
            ['column' => 'category', 'operator' => 'eq', 'value' => 'Молочные продукты'],
            ['column' => 'is_active', 'operator' => 'eq', 'value' => 0],
        ]);
});

it('limits the active count to the named product', function (): void {
    $plans = plansForInactiveFollowUp('Сколько активных товаров молока?');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['filters'])->toBe([
            ['column' => 'name', 'operator' => 'word_starts', 'value' => 'молок'],
            ['column' => 'is_active', 'operator' => 'eq', 'value' => 1],
        ]);
});

it('does not take the word "неактивных" for "активных" and does not search it as a product name', function (): void {
    $inactive = plansForInactiveFollowUp('Сколько неактивных товаров?');
    $active = plansForInactiveFollowUp('Сколько активных товаров?');

    expect(activityValuesOf($inactive[0]))->toBe([0])
        ->and(activityValuesOf($active[0]))->toBe([1])
        ->and(json_encode($inactive[0]->arguments))->not->toContain('word_starts')
        ->and(json_encode($active[0]->arguments))->not->toContain('word_starts');
});

it('asks both counts when active and inactive are named together', function (): void {
    $plans = plansForInactiveFollowUp('Сколько всего товаров активных и неактивных');

    expect($plans)->toHaveCount(2)
        ->and(activityValuesOf($plans[0]))->toBe([0])
        ->and(activityValuesOf($plans[1]))->toBe([1]);
});

it('asks the numerator and the whole when the share of inactive products is asked', function (string $question): void {
    $plans = plansForInactiveFollowUp($question);

    expect($plans)->toHaveCount(2)
        ->and(activityValuesOf($plans[0]))->toBe([0])
        ->and($plans[1]->arguments)->not->toHaveKey('filters')
        ->and($plans[0]->focus)->toContain('N из M');
})->with([
    'доля' => 'Доля неактивных товаров',
    'какая доля' => 'Какая доля товаров неактивна?',
    'процент' => 'Какой процент товаров неактивен?',
]);

it('lists the inactive products with a price and treats an empty list as an answer', function (string $question, int $value): void {
    $plans = plansForInactiveFollowUp($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe('nomenclature')
        ->and($plans[0]->arguments['dimensions'])->toBe(['sku', 'name'])
        ->and(activityValuesOf($plans[0]))->toBe([$value])
        ->and($plans[0]->focus)->toContain('это ответ, а не ошибка');
})->with([
    'покажи неактивные' => ['Покажи неактивные товары', 0],
    'какие неактивные' => ['Какие товары неактивные?', 0],
    'покажи активные' => ['Покажи активные товары', 1],
]);

// Прежние маршруты не сломаны.

it('keeps the plain size of the nomenclature without any activity filter', function (string $question): void {
    $plans = plansForInactiveFollowUp($question);

    expect($plans)->toHaveCount(1)
        ->and(isNomenclatureCount($plans[0]))->toBeTrue()
        ->and($plans[0]->arguments)->not->toHaveKey('filters');
})->with([
    'в номенклатуре' => 'Сколько товаров в номенклатуре?',
    'всего' => 'Сколько всего товаров?',
    'в каталоге' => 'Сколько всего товаров в каталоге?',
]);

it('counts the products of a named category from the nomenclature and refuses an unknown one', function (): void {
    $plans = plansForInactiveFollowUp('Сколько товаров в категории Молочные продукты?');

    expect($plans)->toHaveCount(1)
        ->and(isNomenclatureCount($plans[0]))->toBeTrue()
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'category', 'operator' => 'eq', 'value' => 'Молочные продукты']])
        ->and(plansForInactiveFollowUp('Сколько товаров в категории Несуществующая?'))->toBe([]);
});

it('keeps the split by unit of measurement and the most expensive product', function (): void {
    $units = plansForInactiveFollowUp('Сколько товаров в кг и в штуках?');
    $expensive = plansForInactiveFollowUp('Самый дорогой товар в номенклатуре');

    expect($units[0]->arguments['dimensions'])->toBe(['unit'])
        ->and($units[0]->arguments['limit'])->toBe(10)
        ->and($expensive[0]->arguments['measures'])->toBe(['average_price'])
        ->and($expensive[0]->arguments['limit'])->toBe(1);
});

it('does not take sales questions for a count of the nomenclature', function (string $question): void {
    $plans = plansForInactiveFollowUp($question);

    expect(array_filter($plans, static fn (QueryPlan $plan): bool => isNomenclatureCount($plan)))->toBe([]);
})->with([
    'продали штук' => 'Сколько штук товара продали за месяц?',
    'продали неактивных' => 'Сколько продали неактивных товаров?',
    'активные клиенты' => 'Сколько активных клиентов?',
]);

it('inherits the unit split nowhere: the follow-up after a split gives one number', function (): void {
    $plans = plansForInactiveFollowUp('а из них неактивных?', 'Сколько товаров в кг и в штуках?');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['dimensions'])->toBe([])
        ->and($plans[0]->arguments['limit'])->toBe(1)
        ->and(activityValuesOf($plans[0]))->toBe([0]);
});

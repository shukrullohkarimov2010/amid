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
 * Вопросы из прогона «40 сложных вопросов»: каждый раньше получал план не про то, что спрошено.
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

/**
 * @param  list<string>  $earlier
 * @return list<QueryPlan>
 */
function fortyQuestionPlans(string $question, ?string $previous = null, array $earlier = []): array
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
    ))->planAll($question, null, $previous, $earlier);
}

it('breaks revenue down by weekday for «в какие дни недели выручка выше всего», not into a monthly trend', function (): void {
    $plan = fortyQuestionPlans('в какие дни недели выручка в ноябре была выше всего')[0];

    expect($plan->tool)->toBe('run_pivot_query')
        ->and($plan->arguments['dimensions'])->toBe(['weekday'])
        ->and($plan->arguments['order_by'])->toBe('revenue')
        ->and($plan->arguments['order_direction'])->toBe('desc');
});

it('reads «сколько процентов выручки сети дал магазин» as a share of the whole, not as growth against the previous period', function (): void {
    $plan = fortyQuestionPlans('сколько процентов выручки сети дал магазин Гипермаркет Москва Северный в ноябре')[0];

    expect($plan->tool)->toBe('run_pivot_query')
        ->and($plan->arguments['share_of_whole'])->toBeTrue()
        ->and($plan->arguments['filters'])->toHaveCount(1)
        ->and($plan->arguments['filters'][0]['column'])->toBe('warehouse');
});

it('keeps both thresholds of «маржинальность выше 40 процентов при выручке больше миллиона» on their own measures', function (): void {
    $plan = fortyQuestionPlans('в каких категориях маржинальность выше 40 процентов при выручке больше миллиона за ноябрь')[0];

    expect($plan->arguments['measures'])->toBe(['margin_percent', 'revenue'])
        ->and($plan->arguments['dimensions'])->toBe(['category'])
        ->and($plan->arguments['materiality'])->toBe([
            ['measure' => 'margin_percent', 'min_value' => 40.0],
            ['measure' => 'revenue', 'min_value' => 1000000.0],
        ]);
});

it('lists every store that sold less than in the previous month, not the top five', function (): void {
    $plan = fortyQuestionPlans('какие магазины в ноябре продали меньше, чем в октябре, и на сколько')[0];

    expect($plan->tool)->toBe('explain_change')
        ->and($plan->arguments['dimension'])->toBe('warehouse')
        ->and($plan->arguments['list_changes'])->toBe('top_down')
        ->and($plan->arguments['limit'])->toBe(100)
        ->and($plan->arguments['baseline_start'])->toEndWith('-10-01');
});

it('breaks supplier returns down by supplier for «какие 5 поставщиков» and keeps five as the length', function (): void {
    $plan = fortyQuestionPlans('какие 5 поставщиков чаще всего получали возвраты в ноябре')[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_SUPPLIER_RETURNS)
        ->and($plan->arguments['dimensions'])->toBe(['supplier'])
        ->and($plan->arguments['order_by'])->toBe('documents_count')
        ->and($plan->arguments['limit'])->toBe(5);
});

it('does not take «одного» or «самая большая доля» for a product or a supplier name', function (string $question): void {
    $plan = fortyQuestionPlans($question)[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_PURCHASES)
        ->and($plan->arguments['dimensions'])->toBe(['supplier'])
        ->and($plan->arguments)->not->toHaveKey('filters');
})->with([
    'самая крупная закупка у одного поставщика' => ['какая самая крупная закупка у одного поставщика за три месяца'],
    'у какого поставщика самая большая доля' => ['у какого поставщика самая большая доля в закупках за ноябрь и какая'],
]);

it('passes the percentage of a price question to the tool as a threshold', function (): void {
    $plan = fortyQuestionPlans('сколько товаров подорожало больше чем на 20 процентов в ноябре')[0];

    expect($plan->tool)->toBe('analyze_price_change')
        ->and($plan->arguments['direction'])->toBe('up')
        ->and($plan->arguments['min_change_percent'])->toBe(20.0);
});

it('answers «сколько позиций в одном чеке» with the check-size analysis, not with basket partners', function (string $question): void {
    $plan = fortyQuestionPlans($question)[0];

    expect($plan->tool)->toBe('analyze_average_check');
})->with([
    'в одном чеке' => ['сколько в среднем позиций в одном чеке в ноябре'],
    'товаров в одном чеке' => ['сколько товаров в среднем в одном чеке за ноябрь'],
]);

it('plans a count of products with a negative stock as a threshold on the stock table', function (string $question): void {
    $plan = fortyQuestionPlans($question)[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_STOCK)
        ->and($plan->arguments['dimensions'])->toBe(['sku', 'product_name'])
        ->and($plan->arguments['order_direction'])->toBe('asc')
        ->and($plan->arguments['materiality'])->toBe([['measure' => 'quantity', 'max_value' => 0.0]]);
})->with([
    'назови товары с отрицательным остатком' => ['назови товары с отрицательным остатком'],
    'сколько товаров с минусовым остатком' => ['сколько товаров с минусовым остатком'],
    'остаток меньше нуля' => ['какие товары с остатком меньше нуля'],
]);

it('counts categories that sold in the month and, separately, those over a threshold', function (): void {
    $plans = fortyQuestionPlans('сколько разных категорий продавалось в ноябре и сколько из них дали выручку больше миллиона');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['dimensions'])->toBe(['category'])
        ->and($plans[0]->arguments)->not->toHaveKey('materiality')
        ->and($plans[1]->arguments['materiality'])->toBe([['measure' => 'revenue', 'min_value' => 1000000.0]]);
});

it('keeps the listed stores and changes only the month for «а какая у них маржа в ноябре»', function (): void {
    $plan = fortyQuestionPlans('а какая у них маржа в ноябре?', 'топ 5 магазинов по выручке за октябрь')[0];

    expect($plan->arguments['measures'])->toContain('margin')
        ->and($plan->arguments['period_start'])->toEndWith('-11-01')
        ->and($plan->arguments['within_top']['limit'])->toBe(5)
        ->and($plan->arguments['within_top']['period_start'])->toEndWith('-10-01');
});

it('does not read a verb, a numeral or a unit as the name of a product', function (): void {
    $words = QueryPlanner::structuralWords();

    expect($words)->toContain('дал')
        ->and($words)->toContain('запас')
        ->and($words)->toContain('литр')
        ->and($words)->toContain('одного')
        ->and($words)->toContain('товара');
});

it('does not take «было» after «товара» for a missing product', function (): void {
    $plan = fortyQuestionPlans('сколько перемещений товара было в ноябре')[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_TRANSFERS);
});

it('reads «какой процент возвратов» as the share of returns in revenue, with both sources planned', function (): void {
    $plans = fortyQuestionPlans('какой процент возвратов в ноябре');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_CUSTOMER_RETURNS)
        ->and($plans[1]->arguments['table'])->toBe(AnalyticsSchema::TABLE_SALES)
        ->and($plans[1]->arguments['measures'])->toBe(['revenue'])
        ->and($plans[1]->focus)->toContain('не названо, от чего считать процент');
});

it('keeps the plain count of returns and the customers-with-returns question out of the share rule', function (string $question): void {
    $plans = fortyQuestionPlans($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_CUSTOMER_RETURNS);
})->with([
    'сколько возвратов было в ноябре',
    'какой процент покупателей оформил возврат в ноябре',
]);

it('does not take the assessment word «мало» for the start of a product name, but keeps «малосольные»', function (): void {
    $words = (new SubjectResolver(new FakeAssortment))->questionWords('магазин мало принес малосольные огурцы', QueryPlanner::structuralWords());

    expect($words)->not->toContain('мало')
        ->and($words)->toContain('малосольные')
        ->and(QueryPlanner::structuralWords())->toContain('мало$')
        ->and(QueryPlanner::structuralWords())->not->toContain('мало');
});

it('counts «мало продаётся» both by units and by revenue and tells the model to say how it was understood', function (string $question): void {
    $plans = fortyQuestionPlans($question);

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['order_by'])->toBe('quantity')
        ->and($plans[0]->arguments['order_direction'])->toBe('asc')
        ->and($plans[1]->arguments['order_by'])->toBe('revenue')
        ->and($plans[1]->arguments['order_direction'])->toBe('asc')
        ->and($plans[0]->focus)->toContain('посчитано двумя способами')
        ->and($plans[0]->focus)->toContain('Предложи уточнить');
})->with([
    'какие продукты мало продаются',
    'какие товары плохо продаются в ноябре',
]);

it('keeps one list when the question names the measure, and does not read «почему мало продаётся» as a list request', function (): void {
    $byRevenue = fortyQuestionPlans('какие товары мало продаются по выручке за ноябрь');
    $why = fortyQuestionPlans('почему мало продаётся молоко');

    expect($byRevenue)->toHaveCount(1)
        ->and($byRevenue[0]->arguments['order_by'])->toBe('revenue')
        ->and(array_filter($why, static fn (QueryPlan $plan): bool => ($plan->arguments['dimensions'] ?? null) === ['product_name'] && ($plan->arguments['order_direction'] ?? null) === 'asc'))->toBe([]);
});

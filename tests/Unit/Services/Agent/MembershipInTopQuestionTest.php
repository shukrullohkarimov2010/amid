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
 * «Эти поставщики входят в топ 50?» отвечалось «значения поставщика «входят» нет»: слово о вхождении принималось за название,
 * а названные в кавычках поставщики терялись. Вопрос о вхождении в рейтинг — два факта: рейтинг и данные по названным;
 * строится пара планов по одному разрезу, для поставщиков, товаров, магазинов и категорий одинаково.
 */
uses(TestCase::class);

/**
 * @return list<QueryPlan>
 */
function membershipPlans(string $question): array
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

const SUPPLIERS_QUESTION = 'Туркуаз Арнест», «Туркуаз Кимберли (Хаггис)» и «Туркуаз Колгейт-Палмалив». эти поставшики входят топ 50 крупных поставшиков';

it('builds the named suppliers and the top 50 ranking side by side, even when the first quote was lost in copying', function (): void {
    $plans = membershipPlans(SUPPLIERS_QUESTION);

    expect($plans)->toHaveCount(2);

    [$named, $ranking] = $plans;

    expect($named->arguments['table'])->toBe(AnalyticsSchema::TABLE_PURCHASES)
        ->and($named->arguments['dimensions'])->toBe(['supplier'])
        ->and($named->arguments['filters'])->toBe([[
            'column' => 'supplier', 'operator' => 'in',
            'value' => ['Туркуаз Арнест', 'Туркуаз Кимберли (Хаггис)', 'Туркуаз Колгейт-Палмалив'],
        ]])
        ->and($ranking->arguments['table'])->toBe(AnalyticsSchema::TABLE_PURCHASES)
        ->and($ranking->arguments['dimensions'])->toBe(['supplier'])
        ->and($ranking->arguments['limit'])->toBe(50)
        ->and($ranking->arguments)->not->toHaveKey('filters')
        ->and($named->arguments['rank_among'])->toBeTrue()
        ->and($ranking->arguments)->not->toHaveKey('rank_among')
        ->and($ranking->arguments['measures'])->toBe($named->arguments['measures'])
        ->and($named->focus)->toContain('Спрошено вхождение в топ-50')->toContain('его rank не больше 50')
        ->and($ranking->focus)->toContain('по этому рейтингу его не определяй');
});

it('never takes the word «входят» for a supplier name', function (): void {
    foreach ([SUPPLIERS_QUESTION, 'эти поставщики входят в топ 10 крупных поставщиков'] as $question) {
        foreach (membershipPlans($question) as $plan) {
            expect(json_encode($plan->arguments, JSON_UNESCAPED_UNICODE))->not->toContain('входят');
        }
    }
});

it('works the same way for products, with the period of the question on both plans', function (): void {
    $plans = membershipPlans('входят ли «Молоко Простоквашино 1л» и «Кефир» в топ 10 товаров по выручке за ноябрь');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['dimensions'])->toBe(['product_name'])
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'product_name', 'operator' => 'in', 'value' => ['Молоко Простоквашино 1л', 'Кефир']]])
        ->and($plans[1]->arguments['dimensions'])->toBe(['product_name'])
        ->and($plans[1]->arguments['limit'])->toBe(10)
        ->and($plans[0]->arguments['period_start'])->toBe($plans[1]->arguments['period_start'])
        ->and($plans[0]->arguments['period_end'])->toBe($plans[1]->arguments['period_end']);
});

it('works for a single named store', function (): void {
    $plans = membershipPlans('входит ли магазин «Амид-4» в топ 5 магазинов по выручке');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Амид-4']])
        ->and($plans[1]->arguments['dimensions'])->toBe(['warehouse'])
        ->and($plans[1]->arguments['limit'])->toBe(5);
});

it('says so when the ranking is shorter than the asked top', function (): void {
    $plans = membershipPlans('входят ли «Азизи» и «Восход» в топ 100 поставщиков');

    expect($plans)->toHaveCount(2)
        ->and($plans[1]->arguments['limit'])->toBe(50)
        ->and($plans[1]->focus)->toContain('только первые 50');
});

it('does not touch a question without a top, without names or without the word about being in it', function (string $question): void {
    $plans = membershipPlans($question);

    foreach ($plans as $plan) {
        expect($plan->rationale)->not->toContain('названные в вопросе');
    }
})->with([
    'топ без названных' => ['топ 10 товаров по выручке за ноябрь'],
    'названные без топа' => ['сколько продали «Молоко Простоквашино 1л» за ноябрь'],
    'вхождение без названных' => ['входят ли поставщики в топ 10 крупных поставщиков'],
    'топ и названные без вхождения' => ['покажи топ 10 товаров, кроме «Кефир»'],
]);

it('asks for the place of a supplier named before «на каком месте» and resolves it among all suppliers', function (): void {
    $plans = membershipPlans('Туркуаз Колгейт-Палмалив на каком месте по крупным поставшикам');

    expect($plans)->toHaveCount(2);

    [$named, $ranking] = $plans;

    expect($named->arguments['table'])->toBe(AnalyticsSchema::TABLE_PURCHASES)
        ->and($named->arguments['dimensions'])->toBe(['supplier'])
        ->and($named->arguments['filters'])->toBe([['column' => 'supplier', 'operator' => 'eq', 'value' => 'Туркуаз Колгейт-Палмалив']])
        ->and($named->arguments['rank_among'])->toBeTrue()
        ->and($named->focus)->toContain('Спрошено МЕСТО')
        ->and($ranking->arguments['dimensions'])->toBe(['supplier'])
        ->and($ranking->arguments)->not->toHaveKey('filters')
        ->and($ranking->arguments['limit'])->toBe(10);
});

it('finds the supplier named after the verb and keeps the period', function (): void {
    $plans = membershipPlans('на каком месте находится поставщик Азизи по закупкам за ноябрь');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'supplier', 'operator' => 'eq', 'value' => 'Азизи']])
        ->and($plans[0]->arguments['period_start'])->toBe($plans[1]->arguments['period_start'])
        ->and($plans[0]->arguments['period_end'])->toBe($plans[1]->arguments['period_end'])
        ->and($plans[0]->arguments['rank_among'])->toBeTrue();
});

it('takes the dimension from the word before the name when the ranking itself names none', function (): void {
    $plans = membershipPlans('магазин Амид-4 на каком месте по выручке');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['dimensions'])->toBe(['warehouse'])
        ->and($plans[0]->arguments['rank_among'])->toBeTrue()
        ->and($plans[1]->arguments['dimensions'])->toBe(['warehouse']);
});

it('does not invent a place when the name or the ranking cannot be found', function (string $question): void {
    foreach (membershipPlans($question) as $plan) {
        expect($plan->arguments)->not->toHaveKey('rank_among');
    }
})->with([
    'без названного' => ['на каком месте по выручке'],
    'без слов о месте' => ['сколько закупили у Азизи'],
]);

it('asks for the place of a supplier written after the word «поставщик»', function (): void {
    $plans = membershipPlans('на каком месте поставщик Туркуаз за ноябрь');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_PURCHASES)
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'supplier', 'operator' => 'eq', 'value' => 'Туркуаз']])
        ->and($plans[0]->arguments['rank_among'])->toBeTrue()
        ->and($plans[0]->arguments['period_start'])->toBe($plans[1]->arguments['period_start']);
});

it('reads a place question after a talk about suppliers as a question about a supplier', function (): void {
    $assortment = new FakeAssortment;
    $planner = new QueryPlanner(
        new IntentClassifier,
        new SubjectResolver($assortment),
        new AnalyticsSchema,
        new PeriodResolver,
        new FakeDepartments,
        warehouses: new WarehouseResolver($assortment, new FakeStores),
        martIsTheSource: static fn (): bool => true,
    );

    $plans = $planner->planAll('на каком месте Туркуаз', null, 'топ 10 крупных поставщиков');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['dimensions'])->toBe(['supplier'])
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'supplier', 'operator' => 'eq', 'value' => 'Туркуаз']]);
});

it('filters the count of suppliers by the name given as «по названию»', function (): void {
    $plan = membershipPlans('сколько поставщиков по названию Туркуаз')[0];

    expect($plan->arguments['measures'])->toBe(['suppliers_count'])
        ->and($plan->arguments['filters'])->toBe([['column' => 'supplier', 'operator' => 'eq', 'value' => 'туркуаз']]);
});

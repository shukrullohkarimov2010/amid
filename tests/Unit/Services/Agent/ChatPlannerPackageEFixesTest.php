<?php

declare(strict_types=1);

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlan;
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
 * Точечные правки планировщика по протоколу чата: ABC, «номенклатуре»,
 * лучший и худший отрезок, неактивные и единицы измерения, справочник магазинов.
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

function plannerForPackageE(): QueryPlanner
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
 * @return list<QueryPlan>
 */
function plansForPackageE(string $question): array
{
    return plannerForPackageE()->planAll($question);
}

function measureTypoForPackageE(string $question): ?string
{
    $method = new ReflectionMethod(QueryPlanner::class, 'measureDespiteATypo');
    $method->setAccessible(true);

    return $method->invoke(plannerForPackageE(), $question);
}

// P7. ABC без XYZ.

it('does not split the abc groups by xyz when only the abc counts are asked', function (): void {
    $plans = plansForPackageE('Сделай ABC-анализ товаров по выручке за весь период: сколько товаров в группах A, B и C?');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe('abc_xyz_analysis')
        ->and($plans[0]->arguments['include_xyz'])->toBeFalse()
        ->and($plans[0]->focus)->toContain('group_summary');
});

it('keeps xyz in the abc analysis when rhythm, xyz or purchasing is mentioned', function (string $question): void {
    $plans = plansForPackageE($question);

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe('abc_xyz_analysis')
        ->and($plans[0]->arguments['include_xyz'])->toBeTrue();
})->with([
    'ритм' => 'Сделай ABC-анализ и скажи, какой ритм спроса у позиций группы A',
    'xyz' => 'Сделай ABC и XYZ анализ товаров',
    'закупать' => 'По ABC-анализу что закупать в первую очередь?',
    'без abc' => 'Что закупать, а что вывести из ассортимента?',
]);

// P3. «Номенклатура» не показатель.

it('reads the word nomenclature as a dimension word and not as a typo of a measure', function (): void {
    expect(measureTypoForPackageE('какой самый дорогой товар в номенклатуре?'))->toBeNull();
});

it('plans the most expensive product in the nomenclature as the price ranking', function (): void {
    $plans = plansForPackageE('какой самый дорогой товар в номенклатуре');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['table'] ?? null)->toBe('nomenclature')
        ->and($plans[0]->arguments['measures'] ?? null)->toBe(['average_price'])
        ->and($plans[0]->arguments['order_direction'] ?? null)->toBe('desc')
        ->and($plans[0]->arguments['limit'] ?? null)->toBe(1);
});

it('plans the most expensive product the same way without the word nomenclature', function (): void {
    $withWord = plansForPackageE('какой самый дорогой товар в номенклатуре');
    $without = plansForPackageE('какой самый дорогой товар');

    expect($without)->not->toBeEmpty()
        ->and($without[0]->arguments['table'] ?? null)->toBe('nomenclature')
        ->and($without[0]->arguments['measures'] ?? null)->toBe($withWord[0]->arguments['measures'] ?? null)
        ->and($without[0]->arguments['order_direction'] ?? null)->toBe('desc');
});

it('still reads a mistyped measure as that measure', function (string $question, string $measure): void {
    expect(measureTypoForPackageE($question))->toBe($measure);
})->with([
    'прябили' => ['сколько прябили принесли напитки', 'margin'],
    'вырутка' => ['какая вырутка за месяц', 'revenue'],
]);

it('does not turn ordinary words into a measure', function (string $question): void {
    expect(measureTypoForPackageE($question))->toBeNull();
})->with([
    'покупатели' => 'на что смотрят покупатели вувузел — на вкус или на объём',
    'продукты' => 'сколько товаров в отделе свежие продукты',
    'номенклатура вне цены' => 'покажи номенклатуру поставщика',
]);

// P1. Лучший и худший отрезок.

it('plans both ends of the day ranking when best and worst are asked together', function (string $question): void {
    $plans = plansForPackageE($question);

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[1]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['dimensions'])->toBe(['day'])
        ->and($plans[1]->arguments['dimensions'])->toBe(['day'])
        ->and([$plans[0]->arguments['order_direction'], $plans[1]->arguments['order_direction']])->toEqualCanonicalizing(['asc', 'desc'])
        ->and($plans[0]->arguments['measures'])->toBe(['revenue'])
        ->and($plans[0]->arguments['limit'])->toBe(3)
        ->and($plans[1]->arguments['limit'])->toBe(3);
})->with([
    'лучший и худший' => 'Лучший и худший день по выручке',
    'худший и лучший' => 'Худший и лучший день по выручке',
    'двумя клаузами' => 'Какой день был лучшим по выручке за весь период и какой худшим?',
]);

it('keeps a single direction when only the best day is asked', function (): void {
    $plans = plansForPackageE('Какой день был лучшим по выручке');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['order_direction'])->toBe('desc')
        ->and($plans[0]->arguments['limit'])->toBe(12);
});

it('keeps a single direction when only the worst day is asked', function (): void {
    $plans = plansForPackageE('Какой день был худшим по выручке');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['order_direction'])->toBe('asc');
});

// P4. Неактивные и единицы измерения.

it('counts the inactive products of the nomenclature without a scope word', function (string $question): void {
    $plans = plansForPackageE($question);

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['table'] ?? null)->toBe('nomenclature')
        ->and($plans[0]->arguments['measures'] ?? null)->toBe(['sku_count'])
        ->and($plans[0]->arguments['filters'] ?? [])->toContain(['column' => 'is_active', 'operator' => 'eq', 'value' => 0]);
})->with([
    'неактивных' => 'Сколько неактивных товаров?',
    'не активных' => 'Сколько товаров не активно в справочнике',
    'снято с продаж' => 'Сколько товаров снято с продаж?',
]);

it('counts the products by unit of measurement', function (string $question): void {
    $plans = plansForPackageE($question);

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['table'] ?? null)->toBe('nomenclature')
        ->and($plans[0]->arguments['measures'] ?? null)->toBe(['sku_count'])
        ->and($plans[0]->arguments['dimensions'] ?? null)->toBe(['unit'])
        ->and($plans[0]->arguments['limit'] ?? null)->toBe(10)
        ->and($plans[0]->focus)->toContain('по каждой');
})->with([
    'в кг и в штуках' => 'Сколько товаров в кг и в штуках?',
    'по единицам' => 'Сколько товаров по единицам измерения?',
    'в штуках и килограммах' => 'Сколько товаров в штуках и килограммах?',
]);

it('keeps the plain catalogue size without inactive filter or unit split', function (): void {
    $plans = plansForPackageE('Сколько всего товаров в каталоге?');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['dimensions'])->toBe([])
        ->and($plans[0]->arguments)->not->toHaveKey('filters');
});

it('does not take a sales question about pieces for a catalogue count', function (): void {
    $plans = plansForPackageE('Сколько штук товара продали за месяц?');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['table'] ?? null)->not->toBe('nomenclature');
});

// P2. Справочник магазинов.

it('does not take "из них" for a link to the previous answer inside a self-contained question', function (): void {
    expect(plansForPackageE('Сколько у нас всего магазинов и сколько из них распределительных центров?'))->not->toBeEmpty();
});

it('still refuses a bare reference to the previous answer', function (): void {
    expect(plansForPackageE('а какой из них самый дорогой'))->toBe([]);
});

it('does not take the abbreviation of the distribution center for an unknown store', function (): void {
    $plans = plansForPackageE('Какие магазины РЦ?');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe('store_directory');
});

it('still treats an unknown capitalised word after "магазин" as an unknown store', function (): void {
    expect(plansForPackageE('Какая выручка у магазина Walmart?'))->toBe([]);
});

it('passes the opening year of a store question as opened_from and not as a sales period', function (): void {
    $plans = plansForPackageE('Сколько магазинов открыто с 2020 года?');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe('store_directory')
        ->and($plans[0]->arguments['opened_from'])->toBe('2020-01-01')
        ->and($plans[0]->arguments)->not->toHaveKey('opened_to')
        ->and($plans[0]->arguments)->not->toHaveKey('period_start')
        ->and($plans[0]->arguments)->not->toHaveKey('period_end')
        ->and($plans[0]->arguments)->not->toHaveKey('period');
});

it('passes "after" and "before" a year as the opening bounds', function (): void {
    $after = plansForPackageE('Сколько магазинов открыто после 2020 года?');
    $before = plansForPackageE('Сколько магазинов открыто до 2020 года?');

    expect($after[0]->arguments['opened_from'])->toBe('2021-01-01')
        ->and($before[0]->arguments['opened_to'])->toBe('2019-12-31')
        ->and($before[0]->arguments)->not->toHaveKey('opened_from');
});

it('leaves a store question without a year as it was', function (): void {
    $plans = plansForPackageE('Сколько у нас магазинов?');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe('store_directory')
        ->and($plans[0]->arguments)->not->toHaveKey('opened_from')
        ->and($plans[0]->arguments)->not->toHaveKey('opened_to');
});

it('keeps the sales period of the store performance question', function (): void {
    $plans = plansForPackageE('Выручка на квадратный метр по магазинам за 2024 год');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe('store_directory')
        ->and($plans[0]->arguments['action'])->toBe('performance')
        ->and($plans[0]->arguments['period_start'])->toBe('2024-01-01');
});

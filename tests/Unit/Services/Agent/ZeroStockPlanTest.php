<?php

declare(strict_types=1);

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

/*
 * Вопросы о счёте: товары без остатка, но с продажами; товары с убытком; доля возвратов в выручке.
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

function countQuestionPlans(string $question): array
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

it('counts the sold articles without stock instead of giving the stock overview', function (): void {
    $plans = countQuestionPlans('сколько товаров с нулевым остатком, но с продажами в ноябре');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['zero_stock_with_sales'])->toBeTrue()
        ->and($plans[0]->arguments['period_start'])->toEndWith('-11-01')
        ->and($plans[0]->arguments['period_end'])->toEndWith('-11-30');
});

it('keeps a plain stock question in the stock overview', function (): void {
    $plans = countQuestionPlans('сколько всего остатков на складе');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments)->not->toHaveKey('zero_stock_with_sales');
});

it('counts the loss-making products by a filter on negative margin, in article terms', function (): void {
    $plans = countQuestionPlans('сколько товаров с отрицательной маржой в ноябре');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['dimensions'])->toBe(['sku', 'product_name'])
        ->and($plans[0]->arguments['materiality'])->toBe([['measure' => 'margin', 'max_value' => 0]])
        ->and($plans[0]->arguments['order_direction'])->toBe('asc')
        ->and($plans[0]->focus)->toContain('rows_matching_threshold');
});

it('answers both halves of «сколько товаров продавалось и сколько из них принесли убыток»', function (): void {
    $plans = countQuestionPlans('сколько разных товаров продавалось в ноябре и сколько из них принесли убыток');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['measures'])->toBe(['sku_count'])
        ->and($plans[1]->arguments['materiality'])->toBe([['measure' => 'margin', 'max_value' => 0]])
        ->and($plans[1]->arguments['period_start'])->toBe($plans[0]->arguments['period_start']);
});

it('puts the revenue beside the returns when the share of returns in revenue is asked', function (): void {
    $plans = countQuestionPlans('какая доля возвратов в выручке за ноябрь');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_CUSTOMER_RETURNS)
        ->and($plans[1]->arguments['table'])->toBe(AnalyticsSchema::TABLE_SALES)
        ->and($plans[1]->arguments['measures'])->toBe(['revenue'])
        ->and($plans[1]->arguments['period_start'])->toBe($plans[0]->arguments['period_start']);
});

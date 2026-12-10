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
 * Главная книга, оплаты с расчётного счёта, договоры и кассовые смены — свои таблицы бухгалтерской базы.
 * Раньше «по главной книге» искало товар «главная книга» среди детских энциклопедий, а «с расчётного счёта» уходило в продажи.
 * Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

/**
 * @return list<QueryPlan>
 */
function bookkeepingPlans(string $question): array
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

it('routes a bookkeeping question to its own table with the right measures', function (string $question, string $table, array $measures): void {
    $plans = bookkeepingPlans($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['table'])->toBe($table)
        ->and($plans[0]->arguments['measures'])->toBe($measures)
        ->and($plans[0]->periodIsDeliberate)->toBeTrue();
})->with([
    'сумма проводок' => ['какая сумма проводок по главной книге в ноябре', AnalyticsSchema::TABLE_LEDGER, ['ledger_amount', 'ledger_entries']],
    'число проводок' => ['сколько проводок в главной книге за ноябрь', AnalyticsSchema::TABLE_LEDGER, ['ledger_entries', 'ledger_amount']],
    'выручка по книге' => ['Какая выручка по главной книге за ноябрь?', AnalyticsSchema::TABLE_LEDGER, ['ledger_revenue']],
    'себестоимость и прибыль по бухгалтерии' => ['себестоимость продаж по бухгалтерии в ноябре и валовая прибыль', AnalyticsSchema::TABLE_LEDGER, ['ledger_gross_profit', 'ledger_revenue', 'ledger_cost_of_sales']],
    'оплата с расчётного счёта' => ['Сколько мы заплатили контрагентам с расчётного счёта в октябре?', AnalyticsSchema::TABLE_SUPPLIER_PAYMENTS, ['paid_amount', 'documents_count']],
    'число контрагентов' => ['сколько контрагентов мы оплатили с расчётного счёта в октябре', AnalyticsSchema::TABLE_SUPPLIER_PAYMENTS, ['suppliers_count']],
    'средний срок оплаты' => ['Какой средний срок оплаты по договорам с поставщиками?', AnalyticsSchema::TABLE_CONTRACTS, ['avg_payment_term_days', 'terms_set_count', 'contracts_count']],
    'число договоров' => ['сколько у нас договоров с контрагентами', AnalyticsSchema::TABLE_CONTRACTS, ['contracts_count']],
    'число кассовых смен' => ['Сколько кассовых смен было в ноябре по магазинам?', AnalyticsSchema::TABLE_CASH_SHIFTS, ['shifts_count']],
    'длительность смены' => ['Какая средняя длительность кассовой смены в ноябре?', AnalyticsSchema::TABLE_CASH_SHIFTS, ['avg_shift_hours', 'shifts_count']],
]);

it('breaks the ledger down by account pair, organization or store only when asked', function (string $question, array $dimensions): void {
    $plan = bookkeepingPlans($question)[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_LEDGER)
        ->and($plan->arguments['dimensions'] ?? [])->toBe($dimensions);
})->with([
    'крупные обороты по счетам' => ['Какие самые крупные обороты по счетам в главной книге за ноябрь?', ['debit_account_name', 'credit_account_name']],
    'по организациям' => ['сумма проводок по главной книге по организациям за ноябрь', ['organization']],
    'без разреза' => ['какая сумма проводок по главной книге в ноябре', []],
    'выручка — без разреза по счетам' => ['какая выручка по главной книге по счетам в ноябре', []],
]);

it('asks for both sides of an account when the side is not named, and for one side when it is', function (): void {
    $both = bookkeepingPlans('какой оборот по счету 62 за ноябрь в главной книге');

    expect($both)->toHaveCount(2)
        ->and($both[0]->arguments['filters'])->toBe([['column' => 'debit_account', 'operator' => 'starts_with', 'value' => '62']])
        ->and($both[1]->arguments['filters'])->toBe([['column' => 'credit_account', 'operator' => 'starts_with', 'value' => '62']])
        ->and($both[0]->focus)->toContain('ДЕБЕТУ')
        ->and($both[1]->focus)->toContain('КРЕДИТУ');

    $debit = bookkeepingPlans('какой оборот по дебету счета 60 за ноябрь в главной книге');

    expect($debit)->toHaveCount(1)
        ->and($debit[0]->arguments['filters'])->toBe([['column' => 'debit_account', 'operator' => 'starts_with', 'value' => '60']]);
});

it('puts the revenue by checks beside the ledger revenue when the difference is asked', function (): void {
    $plans = bookkeepingPlans('какая выручка по главной книге за ноябрь и чем она отличается от выручки по чекам');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_LEDGER)
        ->and($plans[0]->arguments['measures'])->toBe(['ledger_revenue'])
        ->and($plans[1]->arguments['table'])->toBe(AnalyticsSchema::TABLE_SALES)
        ->and($plans[1]->arguments['measures'])->toBe(['revenue'])
        ->and($plans[1]->arguments['period_start'] ?? $plans[1]->arguments['period'])
        ->toBe($plans[0]->arguments['period_start'] ?? $plans[0]->arguments['period']);
});

it('ranks contractors by payment term only among contracts where the term is set, and gives contracts no period', function (): void {
    $plan = bookkeepingPlans('у каких контрагентов самый длинный срок оплаты по договору')[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_CONTRACTS)
        ->and($plan->arguments['dimensions'])->toBe(['supplier'])
        ->and($plan->arguments['order_by'])->toBe('avg_payment_term_days')
        ->and($plan->arguments['filters'])->toContain(['column' => 'payment_term_set', 'operator' => 'eq', 'value' => 1])
        ->and($plan->arguments)->not->toHaveKeys(['period', 'period_start', 'period_end']);
});

it('ranks contractors by the sum paid from the settlement account', function (): void {
    $plan = bookkeepingPlans('топ 5 контрагентов по оплатам с расчётного счёта за октябрь')[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_SUPPLIER_PAYMENTS)
        ->and($plan->arguments['dimensions'])->toBe(['supplier'])
        ->and($plan->arguments['order_by'])->toBe('paid_amount')
        ->and($plan->arguments['limit'])->toBe(5);
});

it('does not take the words after "контрагентов" for the contractor name', function (): void {
    $plan = bookkeepingPlans('у каких контрагентов самый длинный срок оплаты по договору')[0];

    expect($plan->arguments['filters'])->not->toContain(['column' => 'supplier', 'operator' => 'eq', 'value' => 'самый длинный срок оплаты']);

    $named = bookkeepingPlans('сколько мы заплатили контрагенту Туркуаз с расчётного счёта в октябре')[0];

    expect($named->arguments['filters'])->toContain(['column' => 'supplier', 'operator' => 'eq', 'value' => 'туркуаз']);
});

it('says so instead of filtering when a store is named for data that has no store', function (): void {
    $plan = bookkeepingPlans('какая сумма проводок по главной книге в магазине Гипермаркет Москва Северный за ноябрь')[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_LEDGER)
        ->and(json_encode($plan->arguments['filters'] ?? []))->not->toContain('warehouse')
        ->and($plan->focus)->toContain('магазина нет');
});

it('keeps settlement-with-suppliers, receipts by accounting and purchases where they were', function (string $question, string $table): void {
    expect(bookkeepingPlans($question)[0]->arguments['table'])->toBe($table);
})->with([
    'расчёты с поставщиками' => ['сколько погасили поставщикам за ноябрь', AnalyticsSchema::TABLE_SUPPLIER_SETTLEMENTS],
    'поступления по накладным бухгалтерии' => ['на какую сумму поступило товара по накладным в бухгалтерии за ноябрь', AnalyticsSchema::TABLE_RECEIPTS],
    'закупки' => ['сколько закупили у поставщика Азизи за ноябрь', AnalyticsSchema::TABLE_PURCHASES],
]);

it('counts contractors beside contracts when both are asked in one question', function (): void {
    $plans = bookkeepingPlans('сколько у нас договоров с контрагентами и сколько разных контрагентов');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_CONTRACTS)
        ->and($plans[0]->arguments['measures'])->toBe(['contracts_count', 'suppliers_count']);
});

it('answers the largest single payment with the document, its recipient and its date', function (): void {
    $plans = bookkeepingPlans('какой самый крупный платёж контрагенту с расчётного счёта в октябре и кому');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_SUPPLIER_PAYMENTS)
        ->and($plans[0]->arguments['measures'])->toBe(['paid_amount'])
        ->and($plans[0]->arguments['dimensions'])->toBe(['document_id', 'supplier', 'date'])
        ->and($plans[0]->arguments['order_direction'])->toBe('desc')
        ->and($plans[0]->arguments['period_start'])->toEndWith('-10-01');
});

it('puts the purchases of the same period beside the payments when the share of purchases is asked', function (): void {
    $plans = bookkeepingPlans('сколько мы заплатили контрагентам с расчётного счёта в ноябре и сколько это от закупок за ноябрь');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_SUPPLIER_PAYMENTS)
        ->and($plans[1]->arguments['table'])->toBe(AnalyticsSchema::TABLE_PURCHASES)
        ->and($plans[1]->arguments['measures'])->toBe(['purchase_amount'])
        ->and($plans[1]->arguments['period_start'])->toBe($plans[0]->arguments['period_start'])
        ->and($plans[1]->arguments['period_end'])->toBe($plans[0]->arguments['period_end']);
});

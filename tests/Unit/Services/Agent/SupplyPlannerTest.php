<?php

declare(strict_types=1);

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SchemaVocabulary;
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
 * Вопросы о закупках, поставщиках, возвратах, перемещениях, пересчётах и инвентаризациях идут в свои таблицы:
 * не в продажи, не в заказы и не в «что показать». Без языковой модели: проверяется только разбор вопроса.
 */
uses(TestCase::class);

/**
 * @return list<QueryPlan>
 */
function supplyPlans(string $question): array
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

it('routes a supply question to its own table', function (string $question, string $table, array $measures): void {
    $plans = supplyPlans($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['table'])->toBe($table)
        ->and($plans[0]->arguments['measures'])->toBe($measures);
})->with([
    'закупки у поставщика' => ['Сколько мы закупили у поставщика Азизи за ноябрь?', AnalyticsSchema::TABLE_PURCHASES, ['purchase_amount']],
    'число поставщиков' => ['Сколько разных поставщиков у нас было в ноябре?', AnalyticsSchema::TABLE_PURCHASES, ['suppliers_count']],
    'опечатка в слове поставщик' => ['сколько поставшиков есть', AnalyticsSchema::TABLE_PURCHASES, ['suppliers_count']],
    'число товаров поставщика' => ['Сколько разных товаров мы закупили у поставщика Азизи за три месяца?', AnalyticsSchema::TABLE_PURCHASES, ['sku_count']],
    'поступления по накладным' => ['На какую сумму поступило товара по накладным за ноябрь?', AnalyticsSchema::TABLE_RECEIPTS, ['receipt_amount']],
    'число накладных' => ['Сколько накладных поступления оформлено в октябре?', AnalyticsSchema::TABLE_RECEIPTS, ['documents_count']],
    'возврат поставщикам' => ['Сколько товара мы вернули поставщикам в ноябре по сумме?', AnalyticsSchema::TABLE_SUPPLIER_RETURNS, ['supplier_return_amount', 'documents_count']],
    'возврат от покупателей' => ['Сколько возвратов от покупателей было в ноябре?', AnalyticsSchema::TABLE_CUSTOMER_RETURNS, ['customer_return_amount', 'documents_count']],
    'возвраты без уточнения — от покупателей' => ['сколько было возвратов', AnalyticsSchema::TABLE_CUSTOMER_RETURNS, ['customer_return_amount', 'documents_count']],
    'число перемещений' => ['Сколько документов перемещения оформлено в ноябре?', AnalyticsSchema::TABLE_TRANSFERS, ['documents_count']],
    'число инвентаризаций' => ['Сколько инвентаризаций проведено в ноябре?', AnalyticsSchema::TABLE_INVENTORY_COUNTS, ['documents_count']],
    'оприходование' => ['На какую сумму оприходовано излишков в октябре?', AnalyticsSchema::TABLE_STOCK_SURPLUSES, ['surplus_amount']],
    'недостача по пересчёту — не списание' => ['Какая недостача по пересчётам товаров за ноябрь?', AnalyticsSchema::TABLE_RECOUNTS, ['shortage_amount', 'amount_difference']],
]);

it('asks for both accrued and repaid when both are named, and only the named one otherwise', function (string $question, array $measures): void {
    $plans = supplyPlans($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_SUPPLIER_SETTLEMENTS)
        ->and($plans[0]->arguments['measures'])->toBe($measures);
})->with([
    'оба' => ['Сколько начислено поставщикам и сколько погашено в ноябре?', ['accrued_amount', 'repaid_amount']],
    'только погашено' => ['Каким поставщикам больше всего погасили за три месяца?', ['repaid_amount']],
    'только начислено' => ['сколько начислено поставщикам за октябрь', ['accrued_amount']],
    'расчёты вообще' => ['покажи расчёты с поставщиками за ноябрь', ['accrued_amount', 'repaid_amount', 'debt_change']],
]);

it('does not take the verb after "сколько" for a count of suppliers', function (): void {
    $plan = supplyPlans('сколько начислено поставщикам за ноябрь')[0];

    expect($plan->arguments['measures'])->not->toContain('suppliers_count');
});

it('splits by the dimension the question names', function (string $question, string $dimension): void {
    $plan = supplyPlans($question)[0];

    expect($plan->arguments['dimensions'])->toBe([$dimension])
        ->and($plan->arguments['order_direction'])->toBe('desc');
})->with([
    'крупнейший поставщик' => ['Кто крупнейший поставщик по закупкам за ноябрь?', 'supplier'],
    'топ поставщиков' => ['Топ 5 поставщиков по сумме закупок за октябрь', 'supplier'],
    'товары поставщика' => ['Какие товары мы закупаем у поставщика Молочная радость больше всего?', 'product_name'],
    'категория' => ['Какая категория закупается на самую большую сумму за ноябрь?', 'category'],
    'магазин с возвратами' => ['В каком магазине больше всего возвратов от покупателей за три месяца?', 'warehouse'],
    'товар с недостачей' => ['У какого товара самая большая недостача при пересчёте за ноябрь?', 'product_name'],
    'получатель перемещений' => ['Какой склад получил больше всего перемещений по сумме за три месяца?', 'to_warehouse'],
]);

it('takes the explicit top size from the question', function (): void {
    expect(supplyPlans('Топ 5 поставщиков по сумме закупок за октябрь')[0]->arguments['limit'])->toBe(5);
});

it('filters by the supplier named in the question and does not take months or verbs for part of the name', function (string $question, string $name): void {
    $filters = supplyPlans($question)[0]->arguments['filters'];

    expect($filters)->toBe([['column' => 'supplier', 'operator' => 'eq', 'value' => $name]]);
})->with([
    'за ноябрь' => ['Сколько мы закупили у поставщика Азизи за ноябрь?', 'азизи'],
    'из двух слов, дальше слова вопроса' => ['Какие товары мы закупаем у поставщика Молочная радость больше всего?', 'молочная радость'],
    'в кавычках' => ['сколько закупили у поставщика «Оби Зулол» в октябре', 'оби зулол'],
]);

it('names no supplier when none is named', function (): void {
    expect(supplyPlans('Топ 5 поставщиков по сумме закупок за октябрь')[0]->arguments)->not->toHaveKey('filters');
});

it('filters the transfer by the sending warehouse, not by the common "warehouse" column that transfers do not have', function (): void {
    $plan = supplyPlans('Сколько товара отправлено с Центрального склада в ноябре по сумме?')[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_TRANSFERS)
        ->and($plan->arguments['filters'])->toBe([['column' => 'from_warehouse', 'operator' => 'eq', 'value' => 'Центральный склад']]);
});

it('counts returns by frequency when asked how often', function (): void {
    $plan = supplyPlans('Какие товары чаще всего возвращают покупатели?')[0];

    expect($plan->arguments['order_by'])->toBe('documents_count')
        ->and($plan->arguments['dimensions'])->toBe(['product_name']);
});

it('asks about all the loaded window when the period is not named, and about the named month otherwise', function (): void {
    expect(supplyPlans('Какие товары мы закупаем у поставщика Азизи больше всего?')[0]->arguments['period'])->toBe('all_time');

    $named = supplyPlans('Сколько мы закупили у поставщика Азизи за ноябрь?')[0]->arguments;

    expect($named)->not->toHaveKey('period')
        ->and($named['period_start'])->toBe('2026-11-01')
        ->and($named['period_end'])->toBe('2026-11-30');
});

it('reads purchases and receipts side by side when they are compared', function (): void {
    $plans = supplyPlans('Сравни закупки и поступления по накладным за ноябрь');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_PURCHASES)
        ->and($plans[1]->arguments['table'])->toBe(AnalyticsSchema::TABLE_RECEIPTS)
        ->and($plans[1]->focus)->toContain('различаются');
});

it('tells the answer that a settlement has no balance, and that two sources of purchases differ', function (): void {
    expect(supplyPlans('сколько погашено поставщикам в ноябре')[0]->focus)->toContain('Остатка долга на дату в данных нет')
        ->and(supplyPlans('Сколько закупили у поставщика Азизи за ноябрь')[0]->focus)->toContain('Амид РЦ');
});

it('asks the answer to give both the shortage and the net difference for recounts and inventories', function (): void {
    foreach (['Какая недостача по пересчётам товаров за ноябрь?', 'Какая недостача по инвентаризации за ноябрь?'] as $question) {
        $plan = supplyPlans($question)[0];

        expect($plan->arguments['measures'])->toContain('shortage_amount')->toContain('amount_difference')
            ->and($plan->focus)->toContain('назови ОБЕ величины')->toContain('итог с учётом излишков');
    }
});

it('asks the answer to use the ready share when a share is asked', function (): void {
    $plan = supplyPlans('Какая доля закупок за ноябрь приходится на крупнейшего поставщика?')[0];

    expect($plan->arguments['dimensions'])->toBe(['supplier'])
        ->and($plan->focus)->toContain('share_percent');
});

it('leaves procedures, supplier articles and ordinary sales questions to their own branches', function (string $question): void {
    $tables = array_map(static fn (QueryPlan $plan): mixed => $plan->arguments['table'] ?? 'sales', supplyPlans($question));

    expect(array_intersect($tables, [
        AnalyticsSchema::TABLE_PURCHASES, AnalyticsSchema::TABLE_RECEIPTS, AnalyticsSchema::TABLE_SUPPLIER_RETURNS,
        AnalyticsSchema::TABLE_CUSTOMER_RETURNS, AnalyticsSchema::TABLE_TRANSFERS, AnalyticsSchema::TABLE_RECOUNTS,
        AnalyticsSchema::TABLE_INVENTORY_COUNTS, AnalyticsSchema::TABLE_STOCK_SURPLUSES, AnalyticsSchema::TABLE_SUPPLIER_SETTLEMENTS,
    ]))->toBeEmpty();
})->with([
    'как оформить возврат' => 'как оформить возврат товара поставщику',
    'регламент возврата' => 'какой регламент возврата товара',
    'артикул поставщика' => 'найди товар по артикулу поставщика 4600',
    'выручка' => 'какая была выручка за прошлый месяц',
    'остаток' => 'сколько молока на складе',
    'списания' => 'сколько списали в ноябре',
    'брак' => 'сколько брака по магазинам',
    'совет, что закупать' => 'дай рекомендации какие товары закупать а какие вывести из ассортимента',
    'удержание клиентов, не возврат товара' => 'возвращаются ли к нам клиенты',
    'анализ ассортимента' => 'сделай анализ ассортимента',
]);

it('takes the table\'s own first and last date for the whole loaded window, not the sales window', function (): void {
    Cache::flush();

    $warehouse = new class extends ClickHouseService
    {
        public function __construct() {}

        public function readQuery(string $query): array
        {
            // Окно продаж: 6 сентября — 4 декабря; закупки загружены на день шире с обеих сторон.
            if (str_contains($query, 'analytics.purchases')) {
                return [['first_date' => '2026-09-05', 'last_date' => '2026-12-05']];
            }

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

    $plan = $planner->planAll('Топ 5 поставщиков по сумме закупок за три месяца')[0];

    expect($plan->arguments)->not->toHaveKey('period')
        ->and($plan->arguments['period_start'])->toBe('2026-09-05')
        ->and($plan->arguments['period_end'])->toBe('2026-12-05')
        ->and($plan->periodIsDeliberate)->toBeTrue();
});

it('marks the plan\'s period as chosen by the method, so that an audience default cannot replace it', function (): void {
    expect(supplyPlans('Какие товары чаще всего возвращают покупатели?')[0]->periodIsDeliberate)->toBeTrue();
});

it('keeps the sum when a count of documents is asked together with it', function (): void {
    $plan = supplyPlans('сколько перемещений с центрального склада в магазины было в ноябре и на какую сумму')[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_TRANSFERS)
        ->and($plan->arguments['measures'])->toBe(['documents_count', 'transfer_amount']);
});

it('breaks inventory shortage down by store when asked in which stores it is the biggest', function (): void {
    $plan = supplyPlans('в каких магазинах самая большая недостача по инвентаризациям за ноябрь, топ 3')[0];

    expect($plan->arguments['table'])->toBe(AnalyticsSchema::TABLE_INVENTORY_COUNTS)
        ->and($plan->arguments['dimensions'])->toBe(['warehouse'])
        ->and($plan->arguments['limit'])->toBe(3);
});

it('keeps the central warehouse out of a question about stores but not out of a question about warehouses', function (): void {
    $stores = supplyPlans('в каких магазинах самая большая недостача по инвентаризациям за ноябрь, топ 3')[0];
    $warehouses = supplyPlans('на каких складах самая большая недостача по инвентаризациям за ноябрь, топ 3')[0];

    expect($stores->arguments['filters'])->toContain(['column' => 'warehouse', 'operator' => 'starts_with', 'value' => 'Магазин'])
        ->and($warehouses->arguments['filters'] ?? [])->not->toContain(['column' => 'warehouse', 'operator' => 'starts_with', 'value' => 'Магазин']);
});

it('gives the second part of a returns question its own breakdown by product', function (): void {
    $plans = supplyPlans('сколько товара вернули поставщикам в ноябре и какие позиции чаще всего');

    expect($plans)->toHaveCount(2)
        ->and($plans[0]->arguments)->not->toHaveKey('dimensions')
        ->and($plans[1]->arguments['table'])->toBe(AnalyticsSchema::TABLE_SUPPLIER_RETURNS)
        ->and($plans[1]->arguments['dimensions'])->toBe(['product_name'])
        ->and($plans[1]->arguments['measures'])->toBe(['documents_count', 'quantity', 'supplier_return_amount'])
        ->and($plans[1]->arguments['order_by'])->toBe('documents_count');
});

it('reads a number of days after "без продаж больше" as the length of the period, not as a revenue threshold', function (): void {
    $plan = supplyPlans('какие товары лежат без продаж больше 60 дней и на какую сумму')[0];

    expect($plan->tool)->toBe('inventory_analytics')
        ->and($plan->arguments['action'])->toBe('dead_stock')
        ->and($plan->arguments)->not->toHaveKey('materiality');
});

it('routes "сколько закупок" to the purchases table, not to sales', function (string $question): void {
    $plans = supplyPlans($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['table'])->toBe(AnalyticsSchema::TABLE_PURCHASES)
        ->and($plans[0]->arguments['measures'])->toContain('purchase_amount')
        ->and($plans[0]->arguments['measures'])->not->toContain('revenue');
})->with([
    'сколько закупок было в ноябре',
    'сколько закупок молока было в ноябре и на какую сумму',
]);

it('keeps all inventory measures on a single fact and ranks named categories', function (): void {
    $plans = supplyPlans('Излишки и недостачи по инвентаризациям за октябрь 2025');
    expect($plans[0]->arguments['measures'])->toBe(['shortage_amount', 'surplus_amount']);
    $args = supplyPlans('Топ-7 категорий по сумме возвратов от покупателей за март 2025')[0]->arguments;
    expect($args['dimensions'])->toBe(['category'])->and($args['limit'])->toBe(7);
});

it('plans category receipt sets before resolving individual products', function (): void {
    $args = supplyPlans('Сколько чеков с категорией «Бакалея» без категории «Молочные продукты» за сентябрь 2025?')[0]->arguments;
    expect($args)->toMatchArray(['mode' => 'difference', 'category' => 'Бакалея', 'other_category' => 'Молочные продукты', 'period_end' => '2025-09-30']);
    expect((new WarehouseResolver(new FakeAssortment))->coversWord(['Магазин 1'], '15'))->toBeFalse();
});

it('validates register aliases against the allowed schema and refuses tied measures', function (): void {
    $schema = new AnalyticsSchema;
    foreach (config('semantic-layer.registers') as $table => $register) {
        foreach (array_keys($register['measures']) as $measure) {
            expect($schema->hasMeasure($table, $measure))->toBeTrue();
        }
    }
    $vocabulary = new SchemaVocabulary($schema);
    expect($vocabulary->registerNamedIn('продажи и возвраты по банковским картам'))->toBeNull()
        ->and($vocabulary->registerNamedIn('сумма по картам'))->toBeNull();
});

it('uses register intent before generic retail terms', function (string $question, string $table, string $measure): void {
    $args = supplyPlans($question.' за март 2025')[0]->arguments;
    expect($args)->toMatchArray(['table' => $table, 'measures' => [$measure], 'period_start' => '2025-03-01', 'period_end' => '2025-03-31']);
})->with([
    ['Возвраты по банковской карте', 'card_payments', 'returns_amount'],
    ['Выручка по картам лояльности', 'discount_card_sales', 'discount_sales'],
    ['Расход в заказах поставщику', 'supplier_orders', 'outgoing_quantity'],
    ['НДС с оплат поставщикам', 'supplier_payments', 'paid_vat'],
    ['Артикулы в истории цен', 'price_history', 'sku_count'],
]);

it('distinguishes the missing discount amount from registered sales by loyalty card', function (): void {
    $q = 'продажи по дисконтным картам за октябрь';
    expect(DataGapAdvisor::absentIn($q))->toBeNull()
        ->and(supplyPlans($q)[0]->arguments)->toMatchArray(['table' => 'discount_card_sales', 'measures' => ['discount_sales']])
        ->and(DataGapAdvisor::absentIn('Сумма скидок по дисконтным картам и продажи')['id'])->toBe('discounts');
});

it('keeps complete quoted category names together and distinguishes cost from revenue', function (): void {
    $plan = supplyPlans('Сопоставь категории «Молочные продукты» и «Гигиена и красота» по выручке за апрель 2025')[0];
    expect($plan->arguments['filters'])->toBe([['column' => 'category', 'operator' => 'in', 'value' => ['Молочные продукты', 'Гигиена и красота']]])
        ->and($plan->arguments['period_end'])->toBe('2025-04-30')
        ->and(supplyPlans('Себестоимость продаж в марте 2025')[0]->arguments['measures'][0])->toBe('cost');
});

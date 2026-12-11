<?php

declare(strict_types=1);

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlan;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Support\Currency;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;

/**
 * «Магазин 11, на какую сумму есть товары на полках»: вопрос об остатке без слова «остаток».
 *
 * Планировщик такой фразы не узнавал: плана не было, инструменты выбирала небольшая модель и отвечала продажами, числом
 * позиций справочника или отказом. Здесь проверено, что вопрос узнаётся и ведёт в обзор запасов нужного магазина, а вопросы
 * о продажах, закупках и цене по-прежнему идут своими дорогами.
 */
const SHELF_STORE = 'Магазин Амид- 11 (13 мкр.)';

function shelfPlanner(): QueryPlanner
{
    Cache::flush();
    Carbon::setTestNow('2026-12-10');
    Http::fake(fn () => Http::response(json_encode(['first_date' => '2026-09-06', 'last_date' => '2026-12-08', 'rows' => 1000])));

    $names = ['Магазин Амид- 1 (5 мкр.)', SHELF_STORE, 'Магазин Амид- 12 (8 мкр.)', 'РЦ Центральный'];
    $assortment = new FakeAssortment(warehouses: $names);
    $stores = new FakeStores(array_map(
        static fn (string $name): array => ['name' => $name, 'city' => 'Душанбе', 'format' => 'Экспресс', 'is_distribution_center' => str_starts_with($name, 'РЦ')],
        $names,
    ));

    return new QueryPlanner(
        new IntentClassifier,
        new SubjectResolver($assortment),
        new AnalyticsSchema,
        new PeriodResolver,
        new FakeDepartments,
        warehouses: new WarehouseResolver($assortment, $stores),
        martIsTheSource: static fn (): bool => true,
    );
}

/**
 * @return list<QueryPlan>
 */
function shelfPlans(string $question): array
{
    return shelfPlanner()->planAll($question);
}

afterEach(fn () => Carbon::setTestNow());

test('the question from the chat is planned as the stock value of that store', function (): void {
    $plans = shelfPlans('магазин 11 на какую сумму есть товары на полках');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['action'])->toBe('overview')
        ->and($plans[0]->arguments['warehouse'])->toBe(SHELF_STORE)
        ->and($plans[0]->focus)->toContain('СУММА')
        ->and($plans[0]->focus)->toContain('вместо стоимости запаса их называть нельзя');
});

test('the same question in other words reaches the stock value of that store', function (string $question): void {
    $plans = shelfPlans($question);

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['action'])->toBe('overview')
        ->and($plans[0]->arguments['warehouse'])->toBe(SHELF_STORE);
})->with([
    'shelves last' => ['на какую сумму товаров на полках в магазине 11'],
    'no shelf word' => ['магазин 11 на какую сумму есть товары'],
    'goods on a sum' => ['сколько товара на сумму в магазине 11'],
    'how much money lies' => ['магазин 11 сколько денег лежит на полках'],
    'value of the balance' => ['какая стоимость остатков в магазине 11'],
    'whole stock costs' => ['сколько стоит весь товар в магазине 11'],
    'how many goods on the shelves' => ['магазин 11 сколько товаров на полках'],
    'total sum of balances' => ['общая сумма остатков в магазине 11'],
    'sum of the balance' => ['сумма остатка по магазину 11'],
]);

test('what is left in a store is read from the stock and not from the size of the catalogue', function (string $question): void {
    $plans = shelfPlans($question);

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['table'] ?? 'stock')->toBe('stock')
        ->and($plans[0]->arguments['measures'] ?? [])->not->toBe(['sku_count']);
})->with([
    'left' => ['сколько товара осталось в магазине 11'],
    'lies on the shelves' => ['какой товар лежит на полках магазина 11'],
]);

test('a question about what is on the shelves gets a plan and is not left to the guesses of the model', function (): void {
    $plans = shelfPlans('что есть на полках в магазине 11');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['warehouse'])->toBe(SHELF_STORE);
});

test('what is missing on the shelves is a stock-out question for that store', function (): void {
    $plans = shelfPlans('чего нет на полках в магазине 11');

    expect($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['action'])->toBe('stockout_risk')
        ->and($plans[0]->arguments['warehouse'])->toBe(SHELF_STORE);
});

test('money frozen in goods is dead stock and not revenue', function (string $question): void {
    $plans = shelfPlans($question);

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['action'])->toBe('dead_stock');
})->with([
    'money' => ['сколько денег заморожено в товаре'],
    'frozen money' => ['сколько заморожено денег в товаре'],
]);

test('the store with the most goods on the shelves is found by the stock table split by store', function (): void {
    $plans = shelfPlans('у какого магазина больше всего товара на полках');

    expect($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['table'])->toBe('stock')
        ->and($plans[0]->arguments['dimensions'])->toBe(['warehouse']);
});

test('the store with the most goods on a sum keeps the split by store in the stock value', function (): void {
    $plans = shelfPlans('в каком магазине больше всего товара на сумму');

    expect($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['include_warehouses'])->toBeTrue();
});

test('the stock value is not taken from a table that adds the virtual stock of 1C to the shelf', function (): void {
    // Сводная таблица остатков считала «количество × цена» и с условным остатком 1С: сумма магазина выходила завышенной в разы.
    $plans = shelfPlans('какая стоимость остатков в магазине 11');

    expect($plans[0]->tool)->not->toBe('run_pivot_query');
});

test('without a store the shelf question covers the stores of the network and not the distribution centers', function (): void {
    $plans = shelfPlans('на какую сумму товара на полках');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['warehouse_kind'])->toBe('stores')
        ->and($plans[0]->arguments)->not->toHaveKey('warehouse');
});

test('asking by store on the shelf keeps the split by store', function (): void {
    $plans = shelfPlans('на какую сумму товара на полках по магазинам');

    expect($plans[0]->tool)->toBe('inventory_analytics')
        ->and($plans[0]->arguments['include_warehouses'])->toBeTrue();
});

test('the stock value of a distribution center keeps its own branch', function (): void {
    $plans = shelfPlans('какая стоимость остатков на РЦ Центральный');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['table'])->toBe('stock');
});

test('questions about sales, purchases and price are not taken for the shelf', function (string $question, string $tool): void {
    $plans = shelfPlans($question);

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->tool)->toBe($tool)
        ->and($plans[0]->arguments['table'] ?? 'sales')->not->toBe('stock');
})->with([
    'sold for a sum' => ['на какую сумму продали в магазине 11', 'run_pivot_query'],
    'revenue' => ['какая выручка магазина 11', 'run_pivot_query'],
    'goods sold in a week' => ['сколько товаров продали в магазине 11 за неделю', 'run_pivot_query'],
    'purchased' => ['на какую сумму закупили товара в магазине 11', 'run_pivot_query'],
    'price of a product' => ['сколько стоит молоко в магазине 11', 'run_pivot_query'],
]);

test('the first purchase of a store is the purchase of the earliest day and not the top of the whole month', function (): void {
    $plans = shelfPlans('Какие товары вошли в первую закупку магазина 11 за прошлый месяц?');

    expect($plans)->toHaveCount(1)
        ->and($plans[0]->tool)->toBe('run_pivot_query')
        ->and($plans[0]->arguments['table'])->toBe('purchases')
        ->and($plans[0]->arguments['period'])->toBe('last_month')
        ->and($plans[0]->arguments['dimensions'])->toBe(['day', 'product_name'])
        ->and($plans[0]->arguments['order_by'])->toBe('day')
        ->and($plans[0]->arguments['order_direction'])->toBe('asc')
        ->and($plans[0]->arguments['filters'])->toBe([['column' => 'warehouse', 'operator' => 'eq', 'value' => SHELF_STORE]])
        ->and($plans[0]->focus)->toContain('ПЕРВАЯ закупка');
});

test('a purchase question without the word first keeps the top of products', function (): void {
    $plans = shelfPlans('какие товары закупили в магазин 11 за прошлый месяц');

    expect($plans[0]->arguments['dimensions'])->toBe(['product_name'])
        ->and($plans[0]->focus)->not->toContain('ПЕРВАЯ закупка');
});

test('goods that came to a store are read from the purchases', function (): void {
    $plans = shelfPlans('какие товары пришли в магазин 11 за прошлый месяц');

    expect($plans)->not->toBeEmpty()
        ->and($plans[0]->arguments['table'])->toBe('purchases');
});

test('a purchase question still reads the purchases table', function (): void {
    expect(shelfPlans('на какую сумму закупили товара в магазине 11')[0]->arguments['table'])->toBe('purchases');
});

/**
 * @param  array<string, mixed>  $arguments
 * @param  array<string, mixed>  $data
 */
function stockValueAnswerOf(string $question, array $arguments, array $data): ?string
{
    $method = (new ReflectionClass(AgentService::class))->getMethod('stockValueAnswer');
    $agent = (new ReflectionClass(AgentService::class))->newInstanceWithoutConstructor();
    $calls = [new ToolCall('c1', 'inventory_analytics', $arguments, ['success' => true, 'data' => $data])];

    return $method->invoke($agent, $question, $calls);
}

/**
 * @return array<string, mixed>
 */
function storeWithoutVirtualStock(): array
{
    return [
        'action' => 'overview',
        'totals' => [
            'positions' => 812, 'sold_revenue' => 9999999.99, 'stock_quantity' => 15300.5, 'stock_available' => 15000.0,
            'stock_value' => 1234567.89, 'stock_virtual_value' => 0.0, 'stock_real_cost' => 987654.32,
        ],
    ];
}

test('the stock value of a store without virtual stock is answered by the calculation and not by the sales next to it', function (): void {
    config(['one-c.currency' => 'TJS']);
    Currency::forget();

    $answer = stockValueAnswerOf('магазин 11 на какую сумму есть товары на полках', ['action' => 'overview', 'warehouse' => SHELF_STORE], storeWithoutVirtualStock());

    expect($answer)->toContain('«'.SHELF_STORE.'»')
        ->toContain('1 234 567,89 сомони')
        ->toContain('987 654,32 сомони по себестоимости')
        ->toContain('15 301 ед.')
        ->toContain('15 000 ед.')
        // Выручка лежит в тех же итогах, но о ней не спрашивали.
        ->not->toContain('9 999 999,99');

    Currency::forget();
});

test('the answer for the whole network says that it is the whole network', function (): void {
    Currency::forget();

    $answer = stockValueAnswerOf('на какую сумму товара на полках', ['action' => 'overview'], storeWithoutVirtualStock());

    expect($answer)->toStartWith('По всей сети')->toContain('1 234 567,89');
});

test('the stores of the network are named as the scope', function (): void {
    $answer = stockValueAnswerOf('на какую сумму товара на полках', ['action' => 'overview', 'warehouse_kind' => 'stores'], storeWithoutVirtualStock());

    expect($answer)->toStartWith('Все магазины сети (без распределительных центров)');
});

test('the category limit of the user is named in the answer', function (): void {
    $data = storeWithoutVirtualStock() + ['category_scope' => ['Игрушки']];

    $answer = stockValueAnswerOf('на какую сумму товара на полках', ['action' => 'overview', 'warehouse_kind' => 'stores'], $data);

    expect($answer)->toContain('в пределах закреплённых за вами категорий: «Игрушки»');
});

test('the breakdown of the tool is kept and the store is named above it', function (): void {
    $answer = stockValueAnswerOf(
        'магазин 11 на какую сумму есть товары на полках',
        ['action' => 'overview', 'warehouse' => SHELF_STORE],
        ['appendix_title' => 'Стоимость запаса', 'answer_appendix' => '*Стоимость запаса без условного остатка 1С:* 100,00.'],
    );

    expect($answer)->toBe('*Область расчёта:* «'.SHELF_STORE."».\n\n*Стоимость запаса без условного остатка 1С:* 100,00.");
});

test('with virtual stock and no breakdown the answer is left to the tool conclusion and is never a bare sum', function (): void {
    $data = storeWithoutVirtualStock();
    $data['totals']['stock_virtual_value'] = 400.0;

    expect(stockValueAnswerOf('магазин 11 на какую сумму есть товары на полках', ['action' => 'overview', 'warehouse' => SHELF_STORE], $data))->toBeNull();
});

test('only a question about the sum gets the calculation as the answer', function (): void {
    $arguments = ['action' => 'overview', 'warehouse' => SHELF_STORE];

    expect(stockValueAnswerOf('магазин 11 сколько товаров на полках', $arguments, storeWithoutVirtualStock()))->toBeNull()
        ->and(stockValueAnswerOf('какие остатки по магазинам', $arguments, storeWithoutVirtualStock()))->toBeNull();
});

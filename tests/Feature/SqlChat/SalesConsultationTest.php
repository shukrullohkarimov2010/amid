<?php

declare(strict_types=1);

use App\Contracts\LLMDriver;
use App\Enums\AnswerStatus;
use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\Chat\ConversationService;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\PlanFormatException;
use App\Services\SqlChat\SalesConsultation;
use App\Services\SqlChat\SalesSelection;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\SqlExecutionException;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRunLoop;
use App\Services\Verification\NumericProvenanceChecker;
use Database\Seeders\RoleAndPermissionSeeder;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;

function salesAdviceRequest(array $turns = [], string $text = 'как сделать так чтобы они продавись заметно лучше'): SqlPlanRequest
{
    return new SqlPlanRequest($text, '2026-12-20', '', ['sales' => [
        'first_date' => '2026-09-07', 'last_date' => '2026-12-10', 'last_day_complete' => false,
    ]], turns: $turns);
}

function salesAdviceTotals(): array
{
    return [
        'current_window' => 1, 'receipts' => 21, 'locations' => 5, 'items' => 20, 'names_count' => 20,
        'turnover' => 85.43, 'per_receipt' => 4.07, 'pieces' => 19, 'weight' => 0.062, 'unknown_units' => 0,
        'missing_cost' => 10, 'sales_lines' => 22, 'known_profit' => 1234,
    ];
}

function salesAdviceHistory(): array
{
    $rows = [];
    for ($i = 1; $i <= 20; $i++) {
        $rows[] = ['product' => $i === 20 ? "Чай 'А' д\\подарков" : "Товар {$i}", 'unit_name' => 'шт', 'qty' => 999];
    }

    return [
        'sql_turn' => [
            'question' => 'сколько они продались',
            'sql' => "SELECT s.product_name AS product, s.unit AS unit_name, sum(s.quantity) AS qty FROM sales AS s WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01' AND s.store_number = 7 AND s.product_name IN (SELECT product_name FROM sales GROUP BY product_name ORDER BY sum(revenue) LIMIT 20) GROUP BY s.product_name, s.unit",
            'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'],
        ],
        'tool_calls' => [['result' => ['data' => ['rows' => $rows, 'row_count' => 20, 'total_rows' => 20, 'truncated' => true]]]],
    ];
}

it('reuses all twenty rows from the stored ranking after a refusal without reranking or mixing stores', function (): void {
    $chat = app(ConversationService::class);
    $user = User::factory()->create();
    $conversation = $chat->resolve($user, null, 'Ноябрь');
    $chat->append($conversation, $user, 'assistant', 'Товары', salesAdviceHistory());
    $chat->append($conversation, $user, 'assistant', 'Нет данных о рекламе', ['status' => 'out_of_scope']);
    $request = salesAdviceRequest($chat->sqlTurns($conversation));
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"previous"},"sql":"SELECT * FROM purchases"}');
    $stock = [
        'is_shortage' => 0, 'store' => 'Магазин 7', 'product_name' => 'Товар 3', 'unit' => 'шт',
        'available' => 12, 'as_of' => '2026-12-10', 'sales_through' => '2026-12-09', 'days_without_sales' => 36,
    ];
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], [salesAdviceTotals(), ['current_window' => 0] + salesAdviceTotals()]),
        FakeSqlExecutor::result([], [], [$stock]), FakeSqlExecutor::result([], [], []),
        FakeSqlExecutor::result([], [], [['product_name' => 'Товар 3', 'unit' => 'шт', 'sold' => 5, 'turnover' => 12.5]]),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    $answer = app(SalesConsultation::class)->answer($request, $plan, AccessScope::unrestricted());
    expect($answer->status)->toBe(AnswerStatus::Ok)
        ->and($answer->content)->toContain('Начните с проверки наличия')
        ->and($answer->content)->toContain('20', '0,062 кг', '10.12.2026', '36', 'себестоимости', 'гипотезу', '27 сентября')
        ->not->toContain('1234', '999')
        ->and(app(NumericProvenanceChecker::class)->findUnsourced($answer->content, $answer->toolCalls))->toBeEmpty()
        ->and($executor->runs)->toBe(4)
        ->and(array_column(array_slice($answer->widgets, 0, 4), 'type'))->toBe(['comparison', 'table', 'comparison', 'table'])
        ->and($answer->widgets)->toHaveCount(10)
        ->and($answer->widgets[9]['datasets'][0]['data'])->toBe([12, 10])
        ->and($answer->widgets[3]['rows'][0]['store'])->toBe('Магазин 7')
        ->and($answer->widgets[3]['rows'][0]['available'])->toBe('12 шт')
        ->and($answer->widgets[1]['rows'][0]['sold'])->toBe(5);
    $data = $answer->toolCalls[0]->result['data'];
    expect($data['period']['start'])->toBe('2026-11-01')
        ->and($data['consultation_selection']['rows'])->toHaveCount(20)
        ->and(substr_count($data['answer_appendix'], "Чай \\'А\\' д\\\\подарков"))->toBe(4)
        ->and(substr_count($data['answer_appendix'], 'store_number = 7'))->toBe(4)
        ->and($data['answer_appendix'])->not->toContain('purchases', '999', 'LIMIT 20');
});

it('restores the panel of an old consultation without writing to the stored message', function (): void {
    $chat = app(ConversationService::class);
    $user = User::factory()->create();
    $conversation = $chat->resolve($user, null, 'Ноябрь');
    $facts = [
        'goal' => 'sales', 'period_text' => 'Ноябрь', 'comparison_text' => 'Октябрь',
        'current' => salesAdviceTotals(), 'previous' => ['turnover' => 170.86, 'receipts' => 42],
    ];
    $meta = ['engine' => 'sql', 'widgets' => [], 'tool_calls' => [['result' => ['data' => ['consultation' => $facts]]]]];
    $message = $chat->append($conversation, $user, 'assistant', 'Продажи', $meta);
    $chat->append($conversation, $user, 'assistant', 'Скрыто', $meta + ['widgets_replaced' => true]);
    $this->actingAs($user)->getJson("/chat/conversations/{$conversation->id}")
        ->assertOk()->assertJsonCount(8, 'messages.0.meta.widgets')
        ->assertJsonPath('messages.0.meta.widgets.0.growth_percent', -50)
        ->assertJsonPath('messages.0.meta.widgets.1.after', 21)
        ->assertJsonPath('messages.1.meta.widgets', []);
    expect($message->fresh()->meta['widgets'])->toBeEmpty();
});

it('answers a combined sales and advice question with the same ranking in the widgets and totals', function (): void {
    $products = [['product_name' => 'Сыр', 'unit' => 'кг', 'sold' => 0.062, 'turnover' => 85.43]];
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], $products),
        FakeSqlExecutor::result([], [], [salesAdviceTotals()]),
        FakeSqlExecutor::result([], [], []), FakeSqlExecutor::result([], [], []),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    $request = salesAdviceRequest([], 'Какие товары меньше всего продаются за ноябрь, сколько они продались и как продавать лучше?');
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"lowest"},"period":{"start":"2026-11-01","end":"2026-11-30"}}');
    $answer = app(SalesConsultation::class)->answer($request, $plan, AccessScope::unrestricted());
    expect(array_column(array_slice($answer->widgets, 0, 3), 'type'))->toBe(['kpi', 'table', 'kpi'])
        ->and($answer->widgets[1]['rows'])->toBe($products)
        ->and($answer->extra['sql_turn']['sql'])->toContain("product_name = 'Сыр'", "unit = 'кг'")
        ->and($answer->toolCalls[0]->result['data']['answer_appendix'])->toContain('LIMIT 20');
});

it('never expands an unknown or incomplete selection to the network', function (): void {
    $meta = salesAdviceHistory();
    $meta['tool_calls'][0]['result']['data']['total_rows'] = 312;
    expect(SalesSelection::previous($meta))->toBeNull();
    $meta = salesAdviceHistory();
    $meta['sql_turn']['sql'] = 'SELECT product_name FROM sales WHERE revenue > 100';
    expect(SalesSelection::previous($meta))->toBeNull();
    $executor = new FakeSqlExecutor;
    app()->instance(SqlExecutor::class, $executor);
    foreach (['network', 'previous'] as $scope) {
        $plan = SqlPlanner::parse(json_encode(['consultation' => ['goal' => 'sales', 'scope' => $scope]], JSON_THROW_ON_ERROR));
        $answer = app(SalesConsultation::class)->answer(salesAdviceRequest(), $plan, AccessScope::unrestricted());
        expect($answer->status)->toBe(AnswerStatus::NeedsClarification);
    }
    expect($executor->runs)->toBe(0);
});

it('keeps products and stores paired across the whole previous selection', function (): void {
    $sql = SalesSelection::rowCondition([['sku' => 'A', 'store_number' => 7], ['sku' => 'B', 'store_number' => 1]]);
    expect($sql)->toBe("((sku = 'A' AND store_number = 7) OR (sku = 'B' AND store_number = 1))");
});

it('preserves the exact product and shop restriction after a single aggregate', function (): void {
    $meta = salesAdviceHistory();
    $meta['sql_turn']['sql'] = "SELECT sum(revenue) AS turnover FROM sales WHERE store_number IS NOT NULL AND product_name = 'Сыр'";
    $meta['tool_calls'][0]['result']['data'] = ['rows' => [['turnover' => 99]], 'row_count' => 1, 'total_rows' => 1];
    $selection = SalesSelection::previous($meta);
    expect($selection['shops_only'])->toBeTrue()
        ->and($selection['rows'])->toBeEmpty()
        ->and(SalesSelection::conditions($selection['filters']))->toBe(["product_name = 'Сыр'"]);
});

it('reconsiders a blanket refusal and never executes model SQL for advice', function (): void {
    config(['chat.sql.max_fixes' => 1]);
    $llm = new ScriptedLlm([
        '{"refusal":{"kind":"out_of_scope","reason":"Нет данных о рекламе"}}',
        '{"consultation":{"goal":"sales","scope":"previous"},"sql":"SELECT * FROM sales"}',
    ]);
    app()->instance(LLMDriver::class, $llm);
    $executor = new FakeSqlExecutor;
    app()->instance(SqlExecutor::class, $executor);
    $run = app(SqlRunLoop::class)->run(salesAdviceRequest(), AccessScope::unrestricted());
    iterator_to_array($run);
    expect($llm->calls)->toHaveCount(2)
        ->and($run->getReturn()->plan->consultation)->toBe(['goal' => 'sales', 'scope' => 'previous'])
        ->and($executor->runs)->toBe(0);
});

it('asks only for what the topic needs and skips the old report queries when advice is written', function (): void {
    config(['chat.sql.advice' => true]);
    $totals = static fn (string $name, int $receipts): array => [
        'period_name' => $name, 'revenue_total' => 1000, 'receipts' => $receipts, 'avg_receipt' => 50,
        'lines_per_receipt' => 2, 'margin_percent' => 15, 'without_cost_percent' => 1,
    ];
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], [$totals('выбранный период', 20), $totals('период сравнения', 25)]),
        FakeSqlExecutor::result([], [], [['operation' => 'Списание ФРОВ', 'amount_total' => 300]]),
        FakeSqlExecutor::result([], [], [['store' => 'Магазин Амид-4', 'amount_total' => 200]]),
        FakeSqlExecutor::result([], [], [['product_name' => 'Банан', 'amount_total' => 90]]),
        FakeSqlExecutor::result([], [], [['last_date' => '2026-12-05']]),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    app()->instance(LLMDriver::class, new ScriptedLlm(['Больше всего списывают в Амид-4: проверьте приёмку.']));
    $plan = SqlPlanner::parse('{"consultation":{"goal":"writeoffs","scope":"network"}}');
    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Как уменьшить списания?'), $plan, AccessScope::unrestricted());

    expect($executor->runs)->toBe(5)
        ->and($answer->content)->toContain('Амид-4', 'Что проверено', 'списания в базе есть только по 05.12.2026')
        ->and(array_column($answer->widgets, 'title'))->toContain('Списания по магазинам', 'Списания по видам')
        ->and($answer->extra['sql_turn']['sql'])->toContain('period_name')
        ->and($answer->toolCalls[0]->result['data']['views'])->toBe(['sales', 'writeoffs'])
        ->and(app(NumericProvenanceChecker::class)->findUnsourced($answer->content, $answer->toolCalls))->toBeEmpty();
});

it('says how much revenue has no cost whenever the advice talks about margin', function (string $advice, bool $noted): void {
    config(['chat.sql.advice' => true]);
    $totals = ['period_name' => 'выбранный период', 'revenue_total' => 1000, 'receipts' => 20, 'avg_receipt' => 50,
        'lines_per_receipt' => 2, 'margin_percent' => 14.34, 'without_cost_percent' => 11.9];
    $empty = array_map(static fn (): mixed => FakeSqlExecutor::result([], [], []), range(1, 12));
    app()->instance(SqlExecutor::class, new FakeSqlExecutor([FakeSqlExecutor::result([], [], [$totals]), ...$empty]));
    app()->instance(LLMDriver::class, new ScriptedLlm([$advice]));
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"network"}}');
    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Как повысить выручку?'), $plan, AccessScope::unrestricted());
    $note = 'Маржа посчитана только по продажам с известной себестоимостью: у 11,9% выручки за период себестоимость не заведена.';

    expect(str_contains($answer->content, $note))->toBe($noted)
        ->and(app(NumericProvenanceChecker::class)->findUnsourced($answer->content, $answer->toolCalls))->toBeEmpty();
})->with([
    'совет о марже' => ['Маржа снизилась: проверьте закупочные цены.', true],
    'без маржи' => ['Проверьте наличие ходовых товаров.', false],
]);

it('treats goods that do not sell as stale stock, not as the lowest twenty by revenue', function (): void {
    config(['chat.sql.advice' => true]);
    $idle = ['product_name' => 'Торт', 'store' => 'Магазин Амид-2', 'days_without_sales' => 40, 'cost_value' => 500, 'total_value' => 900, 'total_positions' => 3];
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], []), FakeSqlExecutor::result([], [], []), FakeSqlExecutor::result([], [], [$idle]),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    app()->instance(LLMDriver::class, new ScriptedLlm(['Начните с товара Торт в Амид-2.']));
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"lowest"}}');
    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Что делать с товаром который не продается?'), $plan, AccessScope::unrestricted());
    $data = $answer->toolCalls[0]->result['data'];

    expect($executor->runs)->toBe(3)
        ->and($data['consultation']['goal'])->toBe('stock')
        ->and($data['advice_facts'][0]['rows'][0])->toBe(['value_at_cost' => 900, 'positions' => 3])
        ->and($data['answer_appendix'])->not->toContain('LIMIT 20');
});

it('limits an unspecified product ranking and respects explicit full lists and limits', function (): void {
    $query = 'SELECT product_name, sum(revenue) AS total FROM sales GROUP BY product_name ORDER BY total';
    $plan = SqlPlanner::parse(json_encode(['interpretation' => 'Продажи', 'sql' => $query], JSON_THROW_ON_ERROR));
    $question = 'какие товары меньше всего продаются за месяц ноябрь';
    expect(SalesSelection::boundRanking($plan, $question)->sql)->toBe($query.' LIMIT 20')
        ->and(SalesSelection::boundRanking($plan, $question.' полный список')->sql)->toBe($query)
        ->and(SalesSelection::boundRanking($plan->withSql($query.' LIMIT 5'), $question)->sql)->toBe($query.' LIMIT 5');
});

it('counts the exact saved products and units without asking the model to re-rank them', function (): void {
    $meta = salesAdviceHistory();
    $selection = SalesSelection::previous($meta);
    $request = salesAdviceRequest([$meta['sql_turn'] + ['selection' => $selection]], 'сколько они продались');
    $plan = SalesSelection::quantityPlan($request);
    expect($plan->sql)->toContain("Чай \\'А\\' д\\\\подарков", 'store_number = 7', 'sum(quantity), 3', "unit = 'шт'")
        ->not->toContain('LIMIT 20', '999')
        ->and(app(SqlValidator::class)->validate($plan->sql)->views)->toBe(['sales'])
        ->and($plan->selection)->toBe($selection)
        ->and(SalesSelection::quantityPlan(salesAdviceRequest($request->turns, 'сколько они продались в другой точке?')))->toBeNull();
});

it('rejects missing or unsafe advice filters', function (array $filters): void {
    SqlPlanner::parse(json_encode(['consultation' => ['goal' => 'sales', 'scope' => 'filtered'], 'filters' => $filters], JSON_THROW_ON_ERROR));
})->with([
    [[]], [[['column' => 'store_number', 'value' => '7 OR 1']]],
    [[['column' => 'region', 'value' => 'Север']]], [[['column' => 'sku', 'value' => 'A', 'op' => 'or']]],
])->throws(PlanFormatException::class);

it('uses complete days and distinguishes unavailable inventory from zero inventory', function (): void {
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], [salesAdviceTotals()]),
        new SqlExecutionException('timeout'), FakeSqlExecutor::result([], [], []),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"network"}}');
    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Как повысить продажи?'), $plan, AccessScope::unrestricted());
    expect($answer->content)->toContain('Проверить остатки не удалось', '9 декабря')->not->toContain('Есть риск нехватки')
        ->and($answer->toolCalls[0]->result['data']['period']['end'])->toBe('2026-12-09');
});

it('propagates access denial even on secondary queries', function (): void {
    app()->instance(SqlExecutor::class, new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], [salesAdviceTotals()]), SqlAccessDeniedException::noAnalytics(),
    ]));
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"network"}}');
    app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Как увеличить продажи?'), $plan, AccessScope::unrestricted());
})->throws(SqlAccessDeniedException::class);

it('clarifies a broad category before reporting or suggesting a price', function (): void {
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], [['category' => 'Кукуруза'], ['category' => 'Чипсы кукурузные']]),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    $plan = SqlPlanner::parse('{"consultation":{"goal":"price","scope":"filtered"},"filters":[{"column":"category","op":"contains","value":"кукуруз"}]}');
    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Как повысить продажи кукурузы?'), $plan, AccessScope::unrestricted());
    expect($answer->status)->toBe(AnswerStatus::NeedsClarification)
        ->and($answer->content)->toContain('Кукуруза', 'Чипсы кукурузные')
        ->and($executor->runs)->toBe(1);
});

it('compares the companion share with and without the selected product using verified counts', function (): void {
    $spot = ['sku' => 'AB', 'product_name' => 'Сыр', 'unit' => 'кг', 'store' => 'Точка', 'receipt_count' => 50];
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], [['receipts' => 250] + salesAdviceTotals()]),
        FakeSqlExecutor::result([], [], []), FakeSqlExecutor::result([], [], [$spot]),
        FakeSqlExecutor::result([], [], [['shop_checks' => 250]]),
        FakeSqlExecutor::result([], [], [['product_name' => 'Хлеб', 'companion_checks' => 30, 'together' => 20]]),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    $plan = SqlPlanner::parse('{"consultation":{"goal":"basket","scope":"network"}}');
    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Как увеличить средний чек?'), $plan, AccessScope::unrestricted());
    expect($answer->content)->toContain('40 %', '5 %', 'Хлеб', 'не доказывает')
        ->and($answer->widgets[2]['datasets'][0]['data'])->toBe([40.0, 5.0])
        ->and(app(NumericProvenanceChecker::class)->findUnsourced($answer->content, $answer->toolCalls))->toBeEmpty()
        ->and($executor->runs)->toBe(5);
});

it('avoids claiming a price change or making a replenishment order from a negative balance', function (): void {
    $spot = ['product_name' => 'Напиток', 'unit' => 'шт', 'store' => 'Точка', 'receipt_count' => 3, 'price_now' => 14.4, 'price_before' => 14.4];
    $stock = $spot + ['is_shortage' => 1, 'available' => -1, 'as_of' => '2026-12-10'];
    foreach (['sales', 'price'] as $goal) {
        app()->instance(SqlExecutor::class, new FakeSqlExecutor([
            FakeSqlExecutor::result([], [], [salesAdviceTotals()]),
            FakeSqlExecutor::result([], [], [$stock]), FakeSqlExecutor::result([], [], [$spot]),
        ]));
        $plan = SqlPlanner::parse(json_encode(['consultation' => ['goal' => $goal, 'scope' => 'network']], JSON_THROW_ON_ERROR));
        $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Что улучшить?'), $plan, AccessScope::unrestricted());
        expect($answer->content)->toContain($goal === 'sales' ? 'Отрицательный остаток' : 'в обоих периодах одинакова')
            ->not->toContain('пополните', 'изменилась с');
        if ($goal === 'price') {
            expect($answer->content)->toContain('Пока рано выбирать размер скидки');
        }
    }
});

it('only considers redistribution between stores for the same sku', function (): void {
    $short = ['sku' => 'S', 'store' => 'Юг', 'product_name' => 'Сок', 'unit' => 'шт', 'available' => -1, 'is_shortage' => 1, 'as_of' => '2026-12-10'];
    $idle = ['store' => 'Север', 'available' => 300, 'is_shortage' => 0, 'days_without_sales' => 56, 'sales_through' => '2026-12-09'] + $short;
    foreach (['S', 'B'] as $sku) {
        app()->instance(SqlExecutor::class, new FakeSqlExecutor([
            FakeSqlExecutor::result([], [], [salesAdviceTotals()]),
            FakeSqlExecutor::result([], [], [$short, ['sku' => $sku] + $idle]),
            FakeSqlExecutor::result([], [], []),
        ]));
        $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"network"}}');
        $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Как поднять продажи?'), $plan, AccessScope::unrestricted());
        expect(str_contains($answer->content, 'возможность перемещения'))->toBe($sku === 'S');
    }
});

// Ответ с числом, которого нет в данных, человек не видит вовсе: вместо него ошибка. Поэтому каждая цель консультации
// проверяется той же проверкой чисел, что и перед показом, на крупных несовпадающих числах.
it('keeps every number of the template report traceable to the data', function (string $goal, array $turns): void {
    config(['chat.sql.advice' => false]);
    $current = [
        'current_window' => 1, 'receipts' => 5123, 'locations' => 19, 'items' => 4310, 'names_count' => 4290,
        'turnover' => 987654.32, 'per_receipt' => 192.79, 'pieces' => 4321, 'weight' => 876.543, 'unknown_units' => 0,
        'missing_cost' => 1150, 'sales_lines' => 12345, 'known_profit' => 54321.09,
    ];
    $before = ['current_window' => 0, 'receipts' => 4987, 'turnover' => 912345.67, 'per_receipt' => 182.94] + $current;
    $spot = [
        'sku' => 'AB', 'product_name' => 'Сыр', 'unit' => 'кг', 'store' => 'Точка', 'receipt_count' => 430,
        'amount_now' => 12345.5, 'amount_before' => 15000.25, 'lost_revenue' => 2654.75, 'unpriced_revenue' => 1111.11,
        'profit_amount' => 2222.22, 'price_now' => 114.4, 'price_before' => 112.2,
    ];
    $short = ['sku' => 'S', 'store' => 'Юг', 'product_name' => 'Сок', 'unit' => 'кг', 'available' => 125.432, 'is_shortage' => 1, 'as_of' => '2026-12-10', 'sales_through' => '2026-12-09', 'supply' => 1.5, 'days_without_sales' => 0];
    $idle = ['store' => 'Север', 'available' => 300.125, 'is_shortage' => 0, 'days_without_sales' => 156, 'supply' => 1234.5] + $short;
    // Пары «что берут вместе» считаются только для роста продаж и среднего чека, список товаров — только для прошлого списка.
    $pairs = in_array($goal, ['sales', 'basket'], true) ? [
        FakeSqlExecutor::result([], [], [['shop_checks' => 2345]]),
        FakeSqlExecutor::result([], [], [['product_name' => 'Хлеб', 'companion_checks' => 300, 'together' => 200]]),
    ] : [];
    app()->instance(SqlExecutor::class, new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], [$current, $before]),
        FakeSqlExecutor::result([], [], [$short, $idle]),
        FakeSqlExecutor::result([], [], [$spot]),
        ...$pairs,
        FakeSqlExecutor::result([], [], [['product_name' => 'Товар 1', 'unit' => 'шт', 'receipts' => 999, 'sold' => 1999, 'turnover' => 1500.5]]),
    ]));
    $plan = SqlPlanner::parse(json_encode(['consultation' => ['goal' => $goal, 'scope' => $turns === [] ? 'network' : 'previous']], JSON_THROW_ON_ERROR));
    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest($turns, 'Что улучшить?'), $plan, AccessScope::unrestricted());

    expect($answer->status)->toBe(AnswerStatus::Ok)
        ->and(app(NumericProvenanceChecker::class)->findUnsourced($answer->content, $answer->toolCalls, 'Что улучшить?'))->toBe([]);
})->with(['sales', 'basket', 'margin', 'stock', 'price', 'writeoffs', 'general'])->with([
    'сеть' => [[]],
    'прошлый список' => fn (): array => [salesAdviceHistory()['sql_turn'] + ['selection' => SalesSelection::previous(salesAdviceHistory())]],
]);

it('advises a role without the stock section from sales alone and says so', function (): void {
    $this->seed(RoleAndPermissionSeeder::class);
    $user = User::factory()->create();
    $user->assignRole('marketer');
    $this->actingAs($user);
    // Только итоги продаж и один товар: запроса к остаткам нет, иначе заготовки кончились бы раньше.
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], [salesAdviceTotals()]), FakeSqlExecutor::result([], [], []),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"network"}}');
    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Как увеличить продажи?'), $plan, AccessScope::unrestricted());

    expect($answer->content)->toContain('нет права «Остатки и склады»')
        ->and($executor->runs)->toBe(2)
        ->and($answer->toolCalls[0]->result['data']['views'])->toBe(['sales']);
});

it('finds the weakest store itself and compares it with the rest of the network', function (): void {
    config(['chat.sql.advice' => true]);
    $stores = [
        ['store' => 'Магазин новый', 'days' => 3, 'revenue_per_day' => 1],
        ['store' => 'Магазин 16', 'days' => 27, 'revenue_per_day' => 40000],
        ['store' => 'Магазин 4', 'days' => 27, 'revenue_per_day' => 90000],
    ];
    $executor = new FakeSqlExecutor([
        FakeSqlExecutor::result([], [], $stores),
        ...array_fill(0, 29, FakeSqlExecutor::result([], [], [['category' => 'Лепешки', 'difference' => -1, 'store_share' => 1, 'network_share' => 6]])),
    ]);
    app()->instance(SqlExecutor::class, $executor);
    app()->instance(LLMDriver::class, new ScriptedLlm(['Сравните выкладку и наличие товара с похожим магазином.']));
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"network","store":"weakest"}}');

    $answer = app(SalesConsultation::class)->answer(salesAdviceRequest([], 'Что сделать, чтобы поднять выручку в самом слабом магазине?'), $plan, AccessScope::unrestricted());
    $data = $answer->toolCalls[0]->result['data'];

    expect($answer->content)->toContain('самым слабым считаю «Магазин 16»', 'Магазин новый')
        ->and($data['answer_appendix'])->toContain("store = 'Магазин 16'", 'receipts_per_day', 'network_share', 'lines_per_receipt')
        ->and($answer->content)->toContain('Сравните выкладку');
});

<?php

declare(strict_types=1);

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Agent\ConversationalAnalysis;
use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\ProductGroups;
use App\Services\Agent\QuestionLexicon;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SupplierGroups;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\EntityResolutionTool;
use App\Services\Tools\InventoryAnalyticsTool;
use App\Services\Tools\PivotQueryTool;
use App\Services\Tools\ToolRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeStores;

it('ignores missing store formats when identifying names in conversational sentences', function (): void {
    $stores = new FakeStores([['name' => 'Магазин А', 'city' => '', 'format' => ' ', 'is_distribution_center' => false]]);
    $resolver = new WarehouseResolver(new FakeAssortment(warehouses: ['Магазин А', 'Магазин Б']), $stores);

    expect($resolver->formatWords())->toBe(['Магазин']);
});

it('keeps a conditional scenario distinct from a prediction', function (): void {
    $advisor = app(DataGapAdvisor::class);
    expect($advisor->find('Сколько будет выручка, если выручка будет на 10% ниже?'))->toBeNull()
        ->and($advisor->find('Какая будет выручка в следующем году?'))->not->toBeNull();
});

it('exposes price weighting and the weekend grouping as different analytical operations', function (): void {
    $schema = new AnalyticsSchema;
    expect($schema->measureExpression('sales', 'average_line_price'))->toBe('avg(revenue / nullIf(quantity, 0))')
        ->and($schema->measureExpression('sales', 'average_price'))->toContain('sum(revenue)')
        ->and($schema->measure('receipts', 'receipt_amount')['price_basis'])->toContain('amount', 'retail_amount')
        ->and($schema->measure('supplier_returns', 'supplier_return_amount')['price_basis'])->toContain('amount', 'retail_amount')
        ->and($schema->dimensionExpression('sales', 'day_type'))->toContain('toDayOfWeek(date) IN (6, 7)');
});

it('subtracts unrounded weighted and unweighted prices in the pivot', function (): void {
    Http::fake(function (Request $request) {
        $rows = match (true) {
            str_contains($request->body(), 'min(date)') => [['first_date' => '2026-11-01', 'last_date' => '2026-11-30', 'rows' => 2]],
            str_contains($request->body(), 'm_average_line_price') => [['m_average_price' => 19.212660, 'm_average_line_price' => 19.204386]],
            default => [],
        };

        return Http::response(implode("\n", array_map(json_encode(...), $rows)));
    });
    $result = app(PivotQueryTool::class)->execute(['table' => 'sales', 'measures' => ['average_price', 'average_line_price'], 'period' => 'all_time']);
    expect($result['data']['price_comparison']['weighted_minus_mean_line_price'])->toBe(0.008274);
});

it('merges only the named supplier family before ranking the remaining individual suppliers', function (): void {
    $rows = [
        ['supplier' => 'Мир А', 'amount' => 40], ['supplier' => 'Мир Б', 'amount' => 40],
        ['supplier' => 'Сад А', 'amount' => 55], ['supplier' => 'Сад Б', 'amount' => 50],
    ];
    $result = (new SupplierGroups)->fold($rows, 'supplier', ['amount'], 'amount', 'desc', 'мир');
    expect(array_column($result['rows'], 'amount'))->toBe([80.0, 55, 50]);
});

it('shows distinct category spellings when their comparable amounts could be confused', function (): void {
    $call = static fn (string $label, string $period, float $value): ToolCall => new ToolCall('p', 'run_pivot_query', [
        'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => $label]],
    ], ['success' => true, 'data' => [
        'table' => 'sales', 'period' => $period, 'measures' => ['revenue' => ['label' => 'Выручка']],
        'dimensions' => ['category'], 'rows' => [['category' => $label, 'revenue' => $value]],
    ]]);
    $first = $call('Колбаса', '2026-11', 82);
    $analysis = new ConversationalAnalysis;
    expect($analysis->withCategorySpellings('Итог', [$first, $call('Колбаса.', '2026-11', 37)]))
        ->toContain('«Колбаса» — 82,00', '«Колбаса.» — 37,00')
        ->and($analysis->withCategorySpellings('«Колбаса» и «Колбаса.» по отдельности уступают тортам.', [
            $first, $call('Колбаса.', '2026-11', 37), $call('Торты', '2026-11', 100),
        ]))->toContain('на 18,00 меньше, чем у «Торты»', 'суммарная выручка — 119,00', 'на 19,00 больше, чем у «Торты»')
        ->and($analysis->withCategorySpellings('Итог', [$first, $call('Колбаса.', '2026-12', 37)]))->toBe('Итог');
});

it('recognizes a category in an unresolved article search regardless of word order', function (): void {
    $data = ['query' => 'полукопчёная колбаса', 'entity_type' => 'product', 'resolved' => null, 'candidates' => [
        ['label' => 'Колбаса А', 'category' => 'Колбаса полукопченая'],
        ['label' => 'Колбаса Б', 'category' => 'Колбаса полукопченая.'],
        ['label' => 'Нарезка', 'category' => 'Нарезки'],
    ]];
    expect((new ConversationalAnalysis)->evidence(['success' => true, 'data' => $data])['matching_categories'])
        ->toBe(['Колбаса полукопченая', 'Колбаса полукопченая.']);
    $categories = ['entity_type' => 'category', 'query' => $data['query'], 'resolved' => null, 'candidates' => [
        ['label' => 'Колбаса полукопченая'], ['label' => 'Колбаса полукопченая.'], ['label' => 'Колбасы вареные'],
    ]];
    expect((new ConversationalAnalysis)->evidence(['success' => true, 'data' => $categories])['matching_categories'])
        ->toBe(['Колбаса полукопченая', 'Колбаса полукопченая.']);
    $previous = [new ToolCall('entity', 'resolve_entity', [], ['success' => true, 'data' => $data])];
    $request = new ToolCall('sum', 'run_pivot_query', ['filters' => [['column' => 'product_name', 'operator' => 'contains', 'value' => 'Колбаса полукопченая']]]);
    $analysis = new ConversationalAnalysis;
    expect($analysis->categoryFilterCorrection('У неё или у категории тортов больше выручка?', $request, $previous))->toContain('filters по category')
        ->and($analysis->categoryFilterCorrection('Сравни конкретный товар и выручку категории тортов', $request, $previous))->toBeNull();
    $history = ['Если взять бананы, какие три магазина лидируют по этой категории?'];
    $request = new ToolCall('sum', 'run_pivot_query', ['filters' => [['column' => 'product_name', 'operator' => 'contains', 'value' => 'банан']]]);
    expect($analysis->categoryFilterCorrection('По какой цене продавались бананы?', $request, [], $history))->toContain('фильтр category')
        ->and($analysis->categoryFilterCorrection('Нужны товары со словом банан в названии', $request, [], $history))->toBeNull();
});

it('keeps the store, article, stock and rate from the same observation', function (): void {
    $items = [
        ['sku' => 'A15', 'product_name' => 'Мука', 'available' => 150, 'sold_quantity' => 300, 'average_daily_sales' => 10, 'days_of_supply' => 15, 'stock_value' => 600],
        ['sku' => 'B16', 'product_name' => 'Соль', 'available' => 42, 'sold_quantity' => 420, 'average_daily_sales' => 14, 'days_of_supply' => 3, 'stock_value' => 84],
    ];
    $data = ['warehouse' => 'Амид-15', 'action' => 'coverage_example', 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'], 'items' => $items];
    $query = 'Как отличить залежалость от нормального остатка по темпу продаж на примере?';
    $example = (new ConversationalAnalysis)->stockExample($query, [new ToolCall('stock', 'inventory_analytics', [], ['success' => true, 'data' => $data])]);
    expect($example)->toContain('Амид-15', '«Мука» (артикул A15) — 150', 'продано 300', 'примерно 15 дн.')
        ->not->toContain('B16', '420');
});

it('chooses a physical stock example by value after matching the same article and store', function (): void {
    Http::fake(function (Request $request) {
        $sql = $request->body();
        $rows = match (true) {
            str_contains($sql, 'min(date)') => [['first_date' => '2026-11-01', 'last_date' => '2026-11-30', 'rows' => 200]],
            str_contains($sql, 'ORDER BY (st.stock_available <= sl.sold_quantity)') => [[
                'warehouse' => 'Амид-15', 'sku' => 'A15', 'product_name' => 'Мука', 'quantity' => 150, 'available' => 150, 'sold_quantity' => 300,
            ]],
            default => [],
        };

        return Http::response(implode("\n", array_map(json_encode(...), $rows)));
    });
    $result = app(InventoryAnalyticsTool::class)->execute(['action' => 'coverage_example', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
    expect($result['data']['warehouse'])->toBe('Амид-15')
        ->and($result['data']['items'][0]['days_of_supply'])->toEqual(15);
    Http::assertSent(static fn (Request $r): bool => str_contains($r->body(), 'USING (sku, warehouse)')
        && str_contains($r->body(), 'NOT (quantity >=')
        && str_contains($r->body(), 'st.stock_value DESC, st.sku ASC, st.warehouse ASC LIMIT 1'));
});

it('resolves a named basket category before narrowing it to one product', function (): void {
    Http::fake(function (Request $r) {
        $rows = match (true) {
            str_contains($r->body(), 'SELECT category AS value, category AS label') => [['value' => 'Банан', 'label' => 'Банан', 'rows' => 12, 'distance' => 0]],
            str_contains($r->body(), 'SELECT DISTINCT category AS value') => [['value' => 'Банан'], ['value' => 'Ананас']],
            default => [],
        };

        return Http::response(implode("\n", array_map(json_encode(...), $rows)));
    });
    $result = app(EntityResolutionTool::class)->execute(['entity_type' => 'product', 'query' => 'банан', 'prefer_category' => true]);
    expect($result['data']['entity_type'])->toBe('category')->and($result['data']['resolved'])->toBe('Банан');
    $resolved = [new ToolCall('lookup', 'resolve_entity', [], $result)];
    $call = new ToolCall('basket', 'basket_analysis', ['query' => 'банан', 'period' => 'last_month']);
    expect((new ConversationalAnalysis)->withResolvedBasketCategory($call, $resolved)->arguments)
        ->toBe(['period' => 'last_month', 'category' => 'Банан']);
});

it('resolves all named groups to existing sales categories even with candidate limit one', function (string $lookup, array $members): void {
    Http::fake(function (Request $request) use ($members) {
        $rows = str_contains($request->body(), 'SELECT DISTINCT category FROM')
            ? array_map(static fn (string $member): array => ['category' => $member], $members)
            : [];

        return Http::response(implode("\n", array_map(json_encode(...), $rows)));
    });
    $result = app(EntityResolutionTool::class)->execute(['entity_type' => 'category', 'query' => $lookup, 'limit' => 1]);
    $evidence = (new ConversationalAnalysis)->evidence($result);
    expect(array_values($evidence['category_groups']))->toBe([[$members[0]], [$members[1]]]);
})->with([
    ['фруктам и овощам', ['Яблоко', 'морковь']],
    ['соки и хлеб', ['Сок т/п', 'Хлеб белый']],
]);

it('preserves qualifiers and unknown parts of a category lookup', function (): void {
    expect(ProductGroups::categoriesForLookup('замороженные овощи'))->toBe([])
        ->and(ProductGroups::categoriesForLookup('соки и неизвестная группа'))->toBe([]);
    $pivot = new ToolCall('sales', 'run_pivot_query', ['filters' => [
        ['column' => 'product_name', 'operator' => 'contains', 'value' => 'фрукт'],
    ]]);
    expect((new ConversationalAnalysis)->categoryFilterCorrection('Какие фрукты лучше продавались?', $pivot, []))->toContain('category_groups')
        ->and((new ConversationalAnalysis)->categoryFilterCorrection('Какие товары со словом фрукт в названии лучше продавались?', $pivot, []))->toBeNull();
});

it('keeps the monetary measure and the reference to a prior ranking', function (): void {
    $analysis = new ConversationalAnalysis;
    expect(QuestionLexicon::expand('Каково отставание в деньгах?')['text'])->toBe('Каково отставание в деньгах?')
        ->and(QuestionLexicon::expand('сумма списаний в деньгах')['text'])->toBe('сумма списаний в деньгах')
        ->and(QuestionLexicon::expand('топ категорий по деньгам')['text'])->toBe('топ категорий по выручке')
        ->and($analysis->applies('А без лидера?', true))->toBeTrue()
        ->and($analysis->applies('Теперь только эти две позиции', true))->toBeTrue()
        ->and($analysis->applies('Теперь только эти две позиции', false))->toBeFalse()
        ->and(app(PivotQueryTool::class)->definition()->inputSchema['properties']['rank_counterparties']['type'])->toBe('boolean');
});

it('keeps the original assortment in a denominator after intervening follow-ups', function (): void {
    $analysis = new ConversationalAnalysis;
    $history = ['Какие соки лучше продавались в ноябре?', 'А у лидера?', 'Теперь возьми второе место того же рейтинга.'];
    $question = 'Какова их доля в исходной выборке?';
    $total = new ToolCall('total', 'run_pivot_query', ['measures' => ['revenue']]);
    $filtered = new ToolCall('total', 'run_pivot_query', ['filters' => [
        ['column' => 'category', 'operator' => 'in', 'value' => ['Сок т/п']],
    ]]);
    expect($analysis->categoryFilterCorrection($question, $total, [], $history))->toContain('соки', 'category IN')
        ->and($analysis->categoryFilterCorrection($question, $filtered, [], $history))->toBeNull()
        ->and($analysis->categoryFilterCorrection($question, $total, [], [...$history, 'Теперь покажи списания всех магазинов']))->toBeNull();
});

it('records the successful ranked query including its filters for the next turn', function (): void {
    $analysis = new ConversationalAnalysis;
    $ranking = ['dimensions' => ['supplier'], 'measures' => ['receipt_amount'], 'order_by' => 'receipt_amount', 'rank_counterparties' => true, 'period' => 'last_month'];
    $empty = new ToolCall('empty', 'run_pivot_query', $ranking, ['success' => true, 'data' => ['rows' => []]]);
    $ranked = new ToolCall('ranked', 'run_pivot_query', $ranking, ['success' => true, 'data' => ['rows' => [['supplier' => 'А']]]]);
    expect($analysis->rankingArguments([$empty]))->toBeNull()
        ->and($analysis->rankingArguments([$empty, $ranked]))->toBe($ranking);
});

it('continues from resolved groups to sales when the model initially asks for clarification', function (): void {
    Http::fake(function (Request $request) {
        $rows = match (true) {
            str_contains($request->body(), 'SELECT 1 AS test') => [['test' => 1]],
            str_contains($request->body(), 'SELECT DISTINCT category FROM') => [['category' => 'Хлеб белый'], ['category' => 'Сок т/п']],
            str_contains($request->body(), 'SELECT DISTINCT category AS value') => [['value' => 'Хлеб белый'], ['value' => 'Сок т/п']],
            str_contains($request->body(), 'min(date)') => [['first_date' => '2026-10-01', 'last_date' => '2026-11-30', 'rows' => 10]],
            str_contains($request->body(), 'm_revenue') => [['m_revenue' => 120]],
            default => [],
        };

        return Http::response(implode("\n", array_map(json_encode(...), $rows)));
    });
    $user = User::factory()->create();
    $user->assignRole('admin');
    $llm = Mockery::mock(LLMDriver::class);
    $llm->shouldReceive('chat')->once()->ordered()->andReturn(new LLMResponse(toolCalls: [
        new ToolCall('groups', 'resolve_entity', ['entity_type' => 'category', 'query' => 'соки и хлеб']),
    ]));
    $llm->shouldReceive('chat')->once()->ordered()->andReturn(new LLMResponse('Уточните названия товаров.'));
    $llm->shouldReceive('chat')->once()->ordered()->andReturn(new LLMResponse(toolCalls: [
        new ToolCall('sales', 'run_pivot_query', ['measures' => ['revenue'], 'period' => 'all_time', 'filters' => [
            ['column' => 'category', 'operator' => 'in', 'value' => ['Хлеб белый', 'Сок т/п']],
        ]]),
    ]));
    $llm->shouldReceive('chat')->once()->ordered()->andReturn(new LLMResponse('Общая выручка составила 120.'));
    $agent = new AgentService(llm: $llm, accessControl: app(AccessControlService::class), rag: app(RAGService::class));
    foreach (app(ToolRegistry::class)->all() as $tool) {
        $agent->registerTool($tool);
    }
    $response = $agent->processQuery('Покажи общую выручку за весь доступный период по двум группам товаров: соки и хлеб. Какова сумма?', $user);
    expect(array_column($response->metadata['tool_calls'], 'name'))->toBe(['resolve_entity', 'run_pivot_query'])
        ->and($response->content)->toContain('120');
});

it('uses the prior period and verified operands for a conversational calculation', function (bool $streaming): void {
    Http::fake(function (Request $request) {
        $sql = $request->body();
        $rows = match (true) {
            str_contains($sql, 'SELECT 1 AS test') => [['test' => 1]],
            str_contains($sql, 'min(date)') => [['first_date' => '2026-09-01', 'last_date' => '2026-10-31', 'rows' => 20]],
            str_contains($sql, 'm_revenue') => [['m_revenue' => str_contains($sql, '2026-10-01') ? 8000 : 6000]],
            default => [],
        };

        return Http::response(implode("\n", array_map(fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $rows)));
    });
    $user = User::factory()->create();
    $user->assignRole('admin');
    $history = [['role' => 'user', 'content' => 'Посмотри сентябрь и октябрь 2026 года.']];
    $question = 'А если сравнить выручку за эти месяцы, на сколько денег больше мы получили во втором месяце?';
    $calls = [
        new ToolCall('sept', 'run_pivot_query', ['measures' => ['revenue'], 'period_start' => '2026-09-01', 'period_end' => '2026-09-30']),
        new ToolCall('oct', 'run_pivot_query', ['measures' => ['revenue'], 'period_start' => '2026-10-01', 'period_end' => '2026-10-31']),
    ];
    $llm = Mockery::mock(LLMDriver::class);
    $llm->shouldReceive('chat')->once()->ordered()
        ->withArgs(fn (array $messages, array $tools): bool => in_array($history[0], $messages, true) && in_array('calculate', array_column($tools, 'name'), true))
        ->andReturn(new LLMResponse(toolCalls: $calls));
    $llm->shouldReceive('chat')->once()->ordered()
        ->andReturn(new LLMResponse(toolCalls: [new ToolCall('diff', 'calculate', ['expression' => 'oct-sept', 'values' => ['oct' => 8000, 'sept' => 6000]])]));
    $llm->shouldReceive('chat')->once()->ordered()->andReturn(new LLMResponse('В октябре выручка выше на 2000.'));
    $agent = new AgentService(llm: $llm, accessControl: app(AccessControlService::class), rag: app(RAGService::class));
    foreach (app(ToolRegistry::class)->all() as $tool) {
        $agent->registerTool($tool);
    }

    if ($streaming) {
        $events = implode('', iterator_to_array($agent->streamQuery($question, $user, ['history' => $history]), false));
        expect($events)->toContain('event: done')->not->toContain('verification_failed');
        preg_match('/event: token\ndata: (.*)/', $events, $matches);
        $content = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR)['token'];
    } else {
        $response = $agent->processQuery($question, $user, ['history' => $history]);
        expect(array_column($response->metadata['tool_calls'], 'name'))->toBe(['run_pivot_query', 'run_pivot_query', 'calculate']);
        $content = $response->content;
    }

    expect(preg_replace('/[\s\x{00a0}]+/u', '', $content))->toContain('выручкавышена2000')
        ->and($content)->toContain('сентября', 'октября');
})->with([false, true]);

<?php

declare(strict_types=1);

use App\Contracts\LLMDriver;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\BusinessFacts;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Popularity;
use App\Services\SqlChat\SalesAdviceReport;
use App\Services\SqlChat\SalesConsultation;
use App\Services\SqlChat\SalesSelection;
use App\Services\SqlChat\SqlChatEngine;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRunLoop;
use App\Services\Verification\DataVerificationLayer;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\Support\SqlChat\ScriptedLlm;

const BOTH_LISTS_QUESTION = 'Какие товары больше продаются за период и почему и какие медленно продаются дай рекомендации чтобы они тоже лучше продавались';

function ranked(string $name, int $receipts, float $turnover, string $unit = 'шт'): array
{
    return [
        'product_name' => $name, 'unit' => $unit, 'receipts' => $receipts, 'sold' => $receipts, 'turnover' => $turnover,
        'locations' => 3, 'positions' => 21764, 'single' => 1705,
    ];
}

function listsAnswer(string $question, array $results, string $plan = '{"consultation":{"goal":"sales","scope":"network"}}'): array
{
    config(['chat.sql.advice' => true]);
    $executor = new FakeSqlExecutor($results);
    app()->instance(SqlExecutor::class, $executor);
    app()->instance(LLMDriver::class, new ScriptedLlm(['Начните с выкладки.']));
    $request = new SqlPlanRequest($question, '2026-12-20', '', ['sales' => [
        'first_date' => '2026-09-07', 'last_date' => '2026-12-19', 'last_day_complete' => true,
    ]]);
    $answer = app(SalesConsultation::class)->answer($request, SqlPlanner::parse($plan), AccessScope::unrestricted());

    return [$answer, $executor];
}

function rowsOf(array ...$rows): SqlResult
{
    return FakeSqlExecutor::result([], [], $rows);
}

it('reads which lists a question asks to see', function (string $question, array $lists): void {
    expect(Popularity::requestedLists($question))->toBe($lists);
})->with([
    ['Какие товары больше продаются ты не показалв', ['top']],
    [BOTH_LISTS_QUESTION, ['top', 'bottom']],
    ['что лучше всего берут в магазине 5', ['top']],
    ['покажи самые продаваемые товары', ['top']],
    ['какие товары меньше всего продаются за ноябрь и как продавать лучше', ['bottom']],
    ['что у нас плохо продаётся', ['bottom']],
    ['какие товары реже покупают', ['bottom']],
    ['как сделать чтобы они продавались лучше', []],
    ['что сделать, чтобы молоко продавалось лучше', []],
    ['как увеличить продажи', []],
    ['какой магазин больше всего продаёт', []],
    ['что больше не продаётся', []],
    ['сколько мы продали вчера', []],
    ['какие категории лучше всего продаются и что посоветуешь', []],
    ['в каких магазинах молоко продаётся лучше', []],
    ['какие товары в магазине 5 продаются лучше', ['top']],
    ['какие самые слабые магазины и где продаётся меньше', []],
    ['по каким дням лучше всего продаётся', []],
    ['какие отдельные товары плохо продаются', ['bottom']],
    ['какие часто берут товары и что лучше всего продаётся', ['top']],
    ['какие напитки плохо продаются', ['bottom']],
]);

it('ranks by receipts unless the question names money or quantity as the measure', function (string $question, string $measure): void {
    expect(Popularity::measure($question))->toBe($measure);
})->with([
    ['что больше всего продаётся', 'receipts'],
    ['какие товары больше покупают и сколько денег они принесли', 'receipts'],
    ['сколько штук самых продаваемых товаров', 'receipts'],
    ['самые продаваемые товары по выручке', 'money'],
    ['какие товары приносят больше денег', 'money'],
    ['что продаётся на большую сумму', 'money'],
    ['что больше всего продаётся по количеству', 'quantity'],
    ['что лучше берут в штуках', 'quantity'],
]);

it('objects to a goods ranking that answers a different question', function (): void {
    $money = 'SELECT product_name, sum(revenue) AS total FROM sales GROUP BY product_name ORDER BY total DESC LIMIT 20';
    $withBags = 'SELECT product_name, uniqExact(document_id) AS receipts FROM sales GROUP BY product_name ORDER BY receipts DESC LIMIT 20';
    $right = 'SELECT product_name, uniqExact(document_id) AS receipts FROM sales WHERE '.Popularity::WITHOUT_BAGS
        .' GROUP BY product_name ORDER BY receipts DESC LIMIT 20';
    $question = 'какие товары больше продаются';

    expect(Popularity::objections($question, $money))->toHaveCount(1)
        ->and(Popularity::objections($question, $money)[0])->toContain('по числу чеков')
        ->and(Popularity::objections($question, $withBags)[0])->toContain('пакеты')
        ->and(Popularity::objections($question, $right))->toBe([])
        ->and(Popularity::objections('какие товары меньше всего продаются', str_replace('DESC', 'ASC', $withBags)))->toBe([])
        ->and(Popularity::objections('какие товары продаются на большую сумму', $money))->toBe([])
        ->and(Popularity::objections($question, 'SELECT store, sum(revenue) AS total FROM sales GROUP BY store ORDER BY total DESC'))->toBe([])
        ->and(Popularity::objections('выручка по товарам за ноябрь', $money))->toBe([]);
});

it('sends a money ranking back to the model when the question is about what sells more', function (): void {
    $reply = static fn (string $sql): string => (string) json_encode([
        'interpretation' => 'Рейтинг товаров.', 'sql' => $sql, 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null],
    ], JSON_UNESCAPED_UNICODE);
    $where = "FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'";
    $llm = new ScriptedLlm([
        $reply("SELECT product_name, sum(revenue) AS total {$where} GROUP BY product_name ORDER BY total DESC LIMIT 20"),
        $reply("SELECT product_name, uniqExact(document_id) AS receipts {$where} AND category != 'Пакет Майка' GROUP BY product_name ORDER BY receipts DESC LIMIT 20"),
    ]);
    $executor = new FakeSqlExecutor([FakeSqlExecutor::result(['product_name', 'receipts'], ['String', 'UInt64'], [['product_name' => 'Банан', 'receipts' => 10]])]);
    $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, $executor, new FakeSqlCatalog);
    $generator = $loop->run(new SqlPlanRequest('какие товары больше продаются за ноябрь', '2026-12-19', 'sales'), null);
    iterator_to_array($generator, false);
    $run = $generator->getReturn();

    expect($run->problems[0]['kind'])->toBe('measure')
        ->and((string) $run->plan->sql)->toContain('ORDER BY receipts DESC');
});

it('computes both asked lists over the whole selection and keeps advice beside them', function (): void {
    [$answer, $executor] = listsAnswer(BOTH_LISTS_QUESTION, [
        rowsOf(ranked('Банан', 800, 1500.5, 'кг')),
        rowsOf(ranked('Корзина', 1, 900)),
        rowsOf(['product_name' => 'Корзина', 'unit' => 'шт', 'stock_left' => 4, 'stock_cost' => 2600]),
        rowsOf(
            ['period_name' => 'выбранный период', 'revenue_total' => 5000, 'receipts' => 200, 'avg_receipt' => 25, 'lines_per_receipt' => 2, 'margin_percent' => 20, 'without_cost_percent' => 0],
        ),
    ]);
    $data = $answer->toolCalls[0]->result['data'];
    $appendix = $data['answer_appendix'];

    expect($executor->runs)->toBe(4)
        ->and($answer->content)->toContain('Берут чаще всего', 'Банан', 'Берут реже всего', 'Корзина', 'Начните с выкладки.')
        ->and(strpos($answer->content, 'Банан'))->toBeLessThan(strpos($answer->content, 'Корзина'))
        ->and($appendix)->toContain('ORDER BY receipts DESC , turnover DESC', "category != 'Пакет Майка'", 'sku IN ( SELECT sku FROM stock')
        // Та же проверка чисел, что и перед показом человеку: ни одно число ответа не должно остаться без источника.
        ->and(app(DataVerificationLayer::class)->verify($answer->content, $answer->toolCalls)->violations)->toBe([])
        // Итоги считаются по всему отбору: ни один список не сужает остальное.
        ->and($appendix)->not->toContain("product_name = '")
        ->and(array_column($answer->widgets, 'title'))->toContain('Берут чаще всего', 'Берут реже всего')
        // «Как поднять их продажи» после такого ответа — это медленные.
        ->and($data['consultation_selection']['rows'])->toBe([['product_name' => 'Корзина', 'unit' => 'шт']]);
});

it('falls back to a plain slow list when stock gives nothing', function (): void {
    [$answer, $executor] = listsAnswer('что у нас медленно продаётся и что с этим делать', [
        rowsOf(), rowsOf(ranked('Файл', 1, 0.15)), rowsOf(),
    ]);

    expect($executor->runs)->toBe(3)
        ->and($answer->content)->toContain('Берут реже всего', 'Файл', 'Магазинов')
        ->not->toContain('Берут чаще всего', 'Остаток сейчас');
});

it('ranks the asked list by money when money is the named measure', function (): void {
    [$answer] = listsAnswer('какие товары больше всего продаются по выручке и что посоветуешь', [
        rowsOf(ranked('Мясо', 20, 900, 'кг')), rowsOf(),
    ]);

    expect($answer->content)->toContain('(по выручке, без кассовых пакетов)', 'Мясо')
        ->and($answer->toolCalls[0]->result['data']['answer_appendix'])->toContain('ORDER BY turnover DESC');
});

it('builds the lists the model declares, whatever words the question uses', function (): void {
    [$answer, $executor] = listsAnswer('что у нас хиты, а что не берут? подскажи что делать', [
        rowsOf(ranked('Банан', 800, 1500.5, 'кг')), rowsOf(ranked('Корзина', 1, 900)), rowsOf(), rowsOf(),
    ], '{"consultation":{"goal":"sales","scope":"network","show":["top","bottom"],"by":"receipts"}}');

    expect(Popularity::requestedLists('что у нас хиты, а что не берут? подскажи что делать'))->toBe([])
        ->and($answer->content)->toContain('Берут чаще всего', 'Банан', 'Берут реже всего', 'Корзина')
        ->and($executor->runs)->toBe(4);
});

it('takes the measure the model understood only when the question words do not name one', function (): void {
    $plan = '{"consultation":{"goal":"sales","scope":"network","show":["top"],"by":"money"}}';
    [$typo] = listsAnswer('хиты по выруче и что посоветуешь', [rowsOf(ranked('Мясо', 20, 900, 'кг')), rowsOf()], $plan);
    [$named] = listsAnswer('хиты по количеству и что посоветуешь', [rowsOf(ranked('Мясо', 20, 900, 'кг')), rowsOf()], $plan);

    expect($typo->content)->toContain('(по выручке, без кассовых пакетов)')
        ->and($named->content)->toContain('(по количеству, отдельно кг и шт, без кассовых пакетов)');
});

it('tells the writer that a receipt average over chosen goods is not the store average', function (string $filter, bool $warned): void {
    app()->instance(SqlExecutor::class, new FakeSqlExecutor([rowsOf(
        ['period_name' => 'выбранный период', 'revenue_total' => 100, 'receipts' => 10, 'avg_receipt' => 10, 'lines_per_receipt' => 1],
    )]));
    $facts = app(BusinessFacts::class)->collect($filter, ['start' => '2026-11-01', 'end' => '2026-11-30', 'baseline' => null, 'base_end' => null], AccessScope::unrestricted(), 'lists');

    expect(str_contains((string) $facts['sections'][0]['note'], 'не называй это средним чеком'))->toBe($warned);
})->with([
    'один магазин' => [' AND store_number = 5', false],
    'категория' => [" AND category = 'Напитки'", true],
    'список товаров' => [" AND (product_name, unit) IN (('Сыр', 'кг'))", true],
]);

it('ignores unknown list marks instead of sending the plan back', function (): void {
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"network","show":["all",7],"by":"profit"}}');

    expect($plan->consultation)->toBe(['goal' => 'sales', 'scope' => 'network']);
});

it('reads several categories of one group as any of them', function (): void {
    $filters = array_map(static fn (string $value): array => ['column' => 'category', 'op' => '=', 'value' => $value], ['Колы', 'Квас', 'Сок т/п', 'Сок п/б', 'Энергетик', 'Морс']);
    $filters[] = ['column' => 'store_number', 'op' => '=', 'value' => 5];

    expect(SalesSelection::conditions($filters))->toBe(["category IN ('Колы', 'Квас', 'Сок т/п', 'Сок п/б', 'Энергетик', 'Морс')", 'store_number = 5'])
        ->and((new SalesAdviceReport('ru'))->labels(['rows' => [], 'filters' => $filters]))
        ->toBe(['категории: Колы, Квас, Сок т/п, Сок п/б и ещё 2', 'магазин № 5']);
});

it('gives advice with lists for a whole group of categories', function (): void {
    $categories = ['Колы', 'Квас', 'Сок т/п', 'Сок п/б', 'Сок с/б', 'Сок ж/б', 'Энергетик', 'Морс', 'Чайный напиток', 'Минеральная вода', 'Вода для дет пит', 'Кофейный напиток', 'Компоты и морсы', 'Содовые напитки СП'];
    $plan = json_encode(['consultation' => ['goal' => 'sales', 'scope' => 'filtered', 'show' => ['bottom']],
        'filters' => array_map(static fn (string $value): array => ['column' => 'category', 'op' => '=', 'value' => $value], $categories)], JSON_UNESCAPED_UNICODE);
    [$answer] = listsAnswer('какие напитки плохо берут и что с ними делать?', [
        rowsOf(ranked('Сок', 1, 5.1)), rowsOf(), rowsOf(),
    ], $plan);
    $data = $answer->toolCalls[0]->result['data'];

    expect($answer->content)->toContain('Берут реже всего', 'Сок', 'категории: Колы, Квас, Сок т/п, Сок п/б и ещё 10')
        ->and($data['answer_appendix'])->toContain("category IN ( 'Колы' , 'Квас'")
        ->and(app(DataVerificationLayer::class)->verify($answer->content, $answer->toolCalls)->violations)->toBe([])
        ->and($data['consultation_selection']['filters'])->toHaveCount(14);
});

it('keeps the group of a previous list for the follow-up question', function (): void {
    $selection = SalesSelection::previous([
        'sql_turn' => ['sql' => "SELECT product_name, unit, uniqExact(document_id) AS receipts FROM sales WHERE date >= '2026-11-01' AND category IN ('Колы', 'Квас') GROUP BY product_name, unit ORDER BY receipts LIMIT 2"],
        'tool_calls' => [['result' => ['data' => ['rows' => [['product_name' => 'А', 'unit' => 'шт'], ['product_name' => 'Б', 'unit' => 'шт']], 'row_count' => 2, 'total_rows' => 2]]]],
    ]);

    expect($selection['rows'])->toHaveCount(2)
        ->and(SalesSelection::conditions($selection['filters']))->toBe(["category IN ('Колы', 'Квас')"]);
});

it('reads a list of categories in one advice filter', function (): void {
    $plan = SqlPlanner::parse('{"consultation":{"goal":"sales","scope":"filtered"},"filters":[{"column":"category","op":"in","value":["Вафли","Зефир","Халва"]}]}');

    expect(SalesSelection::conditions($plan->filters))->toBe(["category IN ('Вафли', 'Зефир', 'Халва')"])
        ->and($plan->filters)->toHaveCount(3);
});

it('sends invented category names back with the real ones before running anything', function (): void {
    $real = ['Конфеты батончики', 'Конфеты ирис', 'Торты (все) СП', 'Шоколад молочный', 'Колы'];
    $filtered = static fn (array $names): string => (string) json_encode(['consultation' => ['goal' => 'sales', 'scope' => 'filtered', 'show' => ['bottom']],
        'filters' => [['column' => 'category', 'op' => 'in', 'value' => $names]]], JSON_UNESCAPED_UNICODE);
    $llm = new ScriptedLlm([$filtered(['Конфеты', 'Торты']), $filtered(['Конфеты батончики', 'Конфеты ирис', 'Торты (все) СП'])]);
    $executor = new FakeSqlExecutor;
    $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, $executor, new FakeSqlCatalog(categories: $real));
    $generator = $loop->run(new SqlPlanRequest('какие сладости плохо берут и что делать', '2026-12-19', 'sales'), null);
    iterator_to_array($generator, false);
    $run = $generator->getReturn();

    expect($run->problems[0]['kind'])->toBe('category')
        ->and($run->problems[0]['error'])->toContain('«Конфеты», «Торты»', 'Конфеты батончики', 'Конфеты ирис', 'Торты (все) СП')
        ->not->toContain('«Колы»')
        ->and(array_column($run->plan->filters, 'value'))->toBe(['Конфеты батончики', 'Конфеты ирис', 'Торты (все) СП'])
        ->and($executor->runs)->toBe(0);
});

it('checks category names written inside a query too', function (): void {
    $reply = static fn (string $list): string => (string) json_encode([
        'interpretation' => 'Продажи сладостей.', 'sql' => "SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND category IN ({$list})",
        'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null],
    ], JSON_UNESCAPED_UNICODE);
    $llm = new ScriptedLlm([$reply("'Зефир', 'Шоколад'"), $reply("'Зефир', 'Шоколад молочный'")]);
    $executor = new FakeSqlExecutor([FakeSqlExecutor::result(['total'], ['Float64'], [['total' => 10]])]);
    $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, $executor, new FakeSqlCatalog(categories: ['Зефир', 'Шоколад молочный']));
    $generator = $loop->run(new SqlPlanRequest('выручка по сладостям за ноябрь', '2026-12-19', 'sales'), null);
    iterator_to_array($generator, false);
    $run = $generator->getReturn();

    expect($run->problems[0]['error'])->toContain('«Шоколад»', 'Шоколад молочный')
        ->and((string) $run->plan->sql)->toContain("'Шоколад молочный'")
        ->and($executor->runs)->toBe(1);
});

it('does not let a question that asks what to do end with a bare list', function (string $question, bool $returned): void {
    $sql = (string) json_encode([
        'interpretation' => 'Список товаров.', 'sql' => "SELECT product_name, uniqExact(document_id) AS receipts FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND category != 'Пакет Майка' GROUP BY product_name ORDER BY receipts LIMIT 20",
        'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null],
    ], JSON_UNESCAPED_UNICODE);
    $llm = new ScriptedLlm([$sql, '{"consultation":{"goal":"sales","scope":"lowest","show":["bottom"]}}']);
    $executor = new FakeSqlExecutor([FakeSqlExecutor::result(['product_name', 'receipts'], ['String', 'UInt64'], [['product_name' => 'Сок', 'receipts' => 1]])]);
    $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, $executor, new FakeSqlCatalog);
    $generator = $loop->run(new SqlPlanRequest($question, '2026-12-19', 'sales'), null);
    iterator_to_array($generator, false);

    expect($generator->getReturn()->plan->consultation !== null)->toBe($returned);
})->with([
    ['что плохо берут из бытовой химии и что с этим делать?', true],
    ['какие напитки плохо берут и что посоветуешь', true],
    ['какая молочка плохо уходит и как её продвинуть', true],
    ['какие товары меньше всего берут, дай рекомендации', true],
    ['что плохо берут из бытовой химии', false],
    ['сколько продали вчера и что это за день недели', false],
]);

it('gives the model every category name it may choose from, within the role', function (?array $allowed, string $listed): void {
    app()->instance(SemanticCatalog::class, new FakeSqlCatalog(categories: ['Шампуни', 'Крема для лица', 'Колы']));
    $engine = app(SqlChatEngine::class);
    $text = (fn (): string => $this->categoryList(new AccessScope(categories: $allowed)))->call($engine);

    expect($text)->toContain('КАТЕГОРИИ ТОВАРОВ')->toEndWith($listed);
})->with([
    'все категории' => [null, "\nКолы; Крема для лица; Шампуни"],
    'роль с одной категорией' => [['Шампуни'], "\nШампуни"],
]);

it('fits category hints into the remaining budget and keeps exact names within the role', function (): void {
    $allowed = [...array_map(static fn (int $id): string => "Категория {$id}", range(1, 150)), 'Шампуни'];
    app()->instance(SemanticCatalog::class, new FakeSqlCatalog(categories: [...$allowed, 'Шампуни для детей']));
    $engine = app(SqlChatEngine::class);
    $text = (fn (): string => $this->categoryList(new AccessScope(categories: $allowed), 'Какие шампуни продавались?', 200))->call($engine);

    expect(mb_strlen($text))->toBeLessThanOrEqual(200)
        ->and($text)->toContain('неполный', 'Шампуни')->not->toContain('Шампуни для детей');
});

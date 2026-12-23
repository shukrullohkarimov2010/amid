<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Services\Agent\PeriodProvenance;
use App\Services\Analytics\PeriodResolver;
use App\Services\Llm\LlmRouter;
use App\Services\SqlChat\AnswerReview;
use App\Services\SqlChat\CalendarLabels;
use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\ColumnMeanings;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\NumberCheck;
use App\Services\SqlChat\Popularity;
use App\Services\SqlChat\SoldWithoutStock;
use App\Services\SqlChat\SqlAnswerComposer;
use App\Services\SqlChat\SqlChatEngine;
use App\Services\SqlChat\SqlClauses;
use App\Services\SqlChat\SqlPeriod;
use App\Services\SqlChat\SqlPlan;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlQuestion;
use App\Services\SqlChat\SqlRun;
use App\Services\SqlChat\SqlRunLoop;
use App\Services\SqlChat\TopicCheck;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Механизмы по разбору двадцати живых вопросов: каждая проверка — класс ошибки, а не один вопрос.
 */
final class LiveReviewFixesTest extends TestCase
{
    private function reply(string $sql, array $period = ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => null]): string
    {
        return (string) json_encode(['interpretation' => 'Считаем.', 'sql' => $sql, 'period' => $period], JSON_UNESCAPED_UNICODE);
    }

    private function revenue(): SqlResult
    {
        return FakeSqlExecutor::result(['revenue'], ['Float64'], [['revenue' => '1000']]);
    }

    private function answered(SqlRunLoop $loop, string $question, string $today = '2026-12-19'): SqlRun
    {
        $generator = $loop->run(new SqlPlanRequest($question, $today, 'sales'), null);
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }

    public function test_an_ordered_union_is_ordered_as_a_whole(): void
    {
        $query = app(SqlValidator::class)->validate(
            "SELECT store, sum(revenue) AS total FROM sales GROUP BY store UNION ALL SELECT 'ИТОГО' AS store, sum(revenue) AS total FROM sales ORDER BY total DESC LIMIT 5",
        );

        $this->assertMatchesRegularExpression('/^SELECT \* FROM \(.+UNION ALL.+\) ORDER BY total DESC LIMIT 5$/s', $query->sql);
    }

    public function test_a_group_share_of_another_views_grand_total_is_caught(): void
    {
        $wrong = 'SELECT store, round(100 * sum(sales_amount) / nullIf((SELECT sum(revenue) FROM sales), 0), 2) AS share FROM card_payments GROUP BY store';
        $sameView = 'SELECT supplier, sum(amount) / nullIf((SELECT sum(amount) FROM purchases), 0) AS share FROM purchases GROUP BY supplier';

        $this->assertTrue(SqlClauses::dividesByOtherViewTotal($wrong, ['card_payments', 'sales']));
        $this->assertFalse(SqlClauses::dividesByOtherViewTotal($sameView, ['purchases']));
    }

    public function test_a_query_that_counts_only_the_first_rows_of_a_list_is_recognised(): void
    {
        $sql = 'WITH hot AS (SELECT sku, uniqExact(document_id) AS receipts FROM sales GROUP BY sku ORDER BY receipts DESC LIMIT 100) SELECT c.product_name FROM hot AS h INNER JOIN stock_coverage AS c ON c.sku = h.sku';

        $cut = SqlClauses::cutUniverse($sql);
        $this->assertSame([100, 'product', 'receipts'], [$cut['limit'], $cut['what'], $cut['by']]);
        $this->assertStringStartsWith('SELECT', $cut['query']);
        $this->assertNull(SqlClauses::cutUniverse('SELECT sku FROM sales ORDER BY sku LIMIT 100'));
    }

    public function test_the_answer_says_the_list_was_cut_unless_the_question_named_the_number(): void
    {
        $sql = "WITH top AS (SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store ORDER BY total DESC LIMIT 5) SELECT sum(total) AS revenue FROM top WHERE total > 0 AND store IN (SELECT store FROM top)";
        $loop = fn (): SqlRunLoop => new SqlRunLoop(new SqlPlanner(new ScriptedLlm([$this->reply($sql)])), new FakeSqlValidator, new FakeSqlExecutor([$this->revenue()]), new FakeSqlCatalog);

        $this->assertStringContainsString('только первые 5 по выручке', implode(' ', $this->answered($loop(), 'Выручка крупных магазинов за ноябрь')->headlines));
        $this->assertSame([], $this->answered($loop(), 'Выручка пяти крупнейших магазинов за ноябрь')->headlines);
    }

    public function test_a_result_the_review_rejected_is_never_shown_without_a_warning(): void
    {
        config(['chat.sql.review' => true]);
        $plan = $this->reply("SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'");
        $llm = new ScriptedLlm([$plan, '{"ok": false, "problem": "Спрошено другое."}', 'не JSON', 'не JSON']);
        $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, new FakeSqlExecutor([$this->revenue()]), new FakeSqlCatalog, answerReview: new AnswerReview($llm));

        $run = $this->answered($loop, 'выручка за ноябрь');

        $this->assertNull($run->failure);
        $this->assertStringContainsString('проверка этого расчёта нашла неточность', implode(' ', $run->headlines));
    }

    public function test_a_category_misspelled_with_latin_letters_is_respelled_without_a_retry(): void
    {
        $sql = "SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND category IN ('Каймak жирность 45%', 'Сметана.') AND positionUTF8(product_name, 'сметана') > 0";
        $llm = new ScriptedLlm([$this->reply($sql)]);
        $catalog = new FakeSqlCatalog(categories: ['Каймак жирность 45%', 'Сметана']);
        $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, new FakeSqlExecutor([$this->revenue()]), $catalog);

        $run = $this->answered($loop, 'выручка по каймаку за ноябрь');

        $this->assertCount(1, $llm->calls);
        $this->assertStringContainsString("category IN ('Каймак жирность 45%', 'Сметана')", (string) $run->plan->sql);
        $this->assertStringContainsString("positionUTF8(product_name, 'сметана')", (string) $run->plan->sql);
    }

    public function test_an_end_of_period_without_data_is_not_sent_back_to_the_model(): void
    {
        foreach ([
            ['start' => '2026-12-01', 'end' => '2026-12-23', 'before' => '2026-12-23', 'covers' => '2026-12-22'],
            ['start' => '2026-11-01', 'end' => '2026-12-01', 'before' => '2026-12-01', 'covers' => '2026-11-30'],
        ] as $case) {
            $sql = "SELECT sum(revenue) AS revenue FROM sales WHERE date >= '{$case['start']}' AND date < '{$case['before']}'";
            $llm = new ScriptedLlm([$this->reply($sql, ['start' => $case['start'], 'end' => $case['end'], 'named' => null])]);
            $loop = new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, new FakeSqlExecutor([$this->revenue()]), new FakeSqlCatalog(salesLast: '2026-12-22'));

            $run = $this->answered($loop, 'выручка за период', '2026-12-23');

            $this->assertCount(1, $llm->calls);
            $this->assertSame($case['covers'], $run->plan->period['end']);
        }
    }

    public function test_one_rows_value_is_not_accepted_as_the_grand_total(): void
    {
        $result = FakeSqlExecutor::result(['operation', 'amount'], ['String', 'Float64'], [
            ['operation' => 'Инвентаризация-недостача', 'amount' => '448004.34'],
            ['operation' => 'Списание ФРОВ', 'amount' => '361973.52'],
        ]);
        $meanings = [
            'operation' => new ColumnMeaning('operation', 'Причина', ColumnMeaning::LABEL, null, null),
            'amount' => new ColumnMeaning('amount', 'Сумма списания', ColumnMeaning::MONEY, 'сомони', null),
        ];
        $totals = '**Итого по строкам таблицы (2): Сумма списания — 809 977,86 сомони.**';
        $false = fn (string $text): ?string => TopicCheck::falseTotal($text, $result, $meanings, str_replace(' ', "\u{00a0}", $totals), true);

        $this->assertNotNull($false('В декабре списания по всей сети составили 448 004,34 сомони по причине «Инвентаризация-недостача» плюс остальные виды.'));
        $this->assertNotNull($false('Всего списали 448 004,34 сомони.'));
        $this->assertNull($false('Больше всего списано по причине «Инвентаризация-недостача» — 448 004,34 сомони.'));
        $this->assertNull($false('Списания по причине «Списание ФРОВ» составили 361 973,52 сомони.'));
        $this->assertNull($false('Всего по причине Списание ФРОВ списано 361 973,52 сомони.'));
        $this->assertNull($false('Всего списано 809 977,86 сомони.'));
    }

    public function test_how_much_was_written_off_is_answered_with_the_total_of_all_reasons(): void
    {
        $result = FakeSqlExecutor::result(['operation', 'amount', 'share'], ['String', 'Float64', 'Float64'], [
            ['operation' => 'Инвентаризация-недостача', 'amount' => '448004.34', 'share' => '55.31'],
            ['operation' => 'Списание ФРОВ', 'amount' => '361973.52', 'share' => '44.69'],
        ]);
        $sql = 'SELECT operation, sum(amount) AS amount, 100 AS share FROM writeoffs GROUP BY operation';
        $plan = new SqlPlan('Списания по причинам.', $sql, null, [['column' => 'hour', 'op' => 'is not null', 'value' => '']], [], [
            ['name' => 'operation', 'title' => 'Причина', 'source' => null, 'kind' => 'label'],
            ['name' => 'amount', 'title' => 'Сумма списания, сомони', 'source' => null, 'kind' => 'money'],
            ['name' => 'share', 'title' => 'Доля, %', 'source' => null, 'kind' => 'percent'],
        ], null, null);
        $run = new SqlRun($plan, new ValidatedSql($sql.' LIMIT 200', ['writeoffs'], ['writeoffs' => ['operation', 'amount']], 200), $result);
        $catalog = new FakeSqlCatalog;
        $composer = new SqlAnswerComposer(new ScriptedLlm, $catalog, provenanceFor: static fn (string $language): PeriodProvenance => new PeriodProvenance(new PeriodResolver, $language));

        $answer = $composer->compose('Сколько списали и по каким причинам?', $run, (new ColumnMeanings($catalog))->resolve($plan, $result, $run->validated), 'ru');
        $text = str_replace("\u{00a0}", ' ', $answer->content);

        $this->assertStringContainsString('Сумма списания, сомони — 809 977,86.', $text);
        $this->assertStringNotContainsString('сомони — 809 977,86 сомони', $text);
        $this->assertSame([], $answer->toolCall->result['data']['filters_text']);
    }

    public function test_weekday_numbers_become_names(): void
    {
        $plan = new SqlPlan('Средняя выручка по дням недели.', 'SELECT toDayOfWeek(date) AS weekday_num, avg(revenue) AS revenue FROM sales GROUP BY weekday_num', null, [], [], [
            ['name' => 'weekday_num', 'title' => 'День недели (1 — пн, 7 — вс)', 'source' => 'sales.date', 'kind' => 'label'],
        ], null, null);
        $run = new SqlRun($plan, result: FakeSqlExecutor::result(['weekday_num', 'revenue'], ['UInt8', 'Float64'], [
            ['weekday_num' => '7', 'revenue' => '10'], ['weekday_num' => '1', 'revenue' => '9'],
        ]));

        $named = CalendarLabels::apply($run, 'ru');

        $this->assertSame(['Воскресенье', 'Понедельник'], array_column($named->result->rows, 'weekday_num'));
        $this->assertSame('String', $named->result->types[0]);
        $this->assertSame('День недели', $named->plan->resultColumns[0]['title']);
    }

    public function test_a_light_cloud_model_has_a_stronger_one_and_a_local_model_has_none(): void
    {
        config([
            'services.anthropic.api_key' => 'test-key',
            'services.anthropic.model' => 'claude-sonnet-5-6',
            'services.anthropic.models' => ['claude-haiku-5-5'],
            'services.llm.hidden_models' => [],
            'services.llm.allow_switch' => true,
        ]);
        $router = app(LlmRouter::class);

        $router->select('anthropic:claude-haiku-5-5');
        $this->assertSame('anthropic', $router->strongerId());

        $router->select('anthropic');
        $this->assertNull($router->strongerId());

        $router->select('local');
        $this->assertNull($router->strongerId());
    }

    public function test_a_question_a_light_model_fails_goes_to_a_stronger_one_once(): void
    {
        config([
            'services.anthropic.api_key' => 'test-key',
            'services.anthropic.model' => 'claude-sonnet-5-6',
            'services.anthropic.models' => ['claude-haiku-5-5'],
            'services.llm.hidden_models' => [],
            'services.llm.allow_switch' => true,
        ]);
        $router = app(LlmRouter::class);
        $router->select('anthropic:claude-haiku-5-5');
        $plan = $this->reply('SELECT sum(revenue) AS revenue FROM sales');
        $llm = new class($router, $plan) implements LLMDriver
        {
            public function __construct(private LlmRouter $router, private string $plan) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $strong = $this->router->selectedId() === 'anthropic';

                return new LLMResponse(content: $strong ? $this->plan : 'не получилось');
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                return [];
            }
        };
        app()->instance(LLMDriver::class, $llm);
        app()->instance(SemanticCatalog::class, new FakeSqlCatalog);
        app()->instance(SqlExecutor::class, new FakeSqlExecutor([$this->revenue()]));

        $answer = app(SqlChatEngine::class)->answer(new SqlQuestion('Какая выручка за ноябрь?', null));
        iterator_to_array($answer, false);

        $this->assertTrue($answer->getReturn()->isAnswer());
        $this->assertStringContainsString('составила модель посильнее', $answer->getReturn()->content);
        $this->assertSame('anthropic:claude-haiku-5-5', $router->selectedId());
    }

    public function test_windows_of_very_different_length_are_recognised(): void
    {
        $unequal = "SELECT sumIf(revenue, date >= '2026-11-01' AND date < '2026-12-01') AS base, sumIf(revenue, date >= '2026-12-01' AND date < '2026-12-23') AS current FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-23'";
        $halves = "SELECT sumIf(revenue, date < '2026-12-01') AS base, sumIf(revenue, date >= '2026-12-01') AS current FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-23'";

        foreach ([$unequal, $halves] as $sql) {
            $found = SqlPeriod::unequalWindows($sql, '2026-09-01', '2026-12-22');

            $this->assertSame([30, 22], [$found['long']['days'], $found['short']['days']]);
        }

        // Равные отрезки, соседние полные месяцы и среднее за день сравниваются честно.
        foreach ([
            str_replace("date < '2026-12-01')", "date < '2026-11-23')", $unequal),
            "SELECT sumIf(revenue, date >= '2026-10-01' AND date < '2026-11-01') AS base, sumIf(revenue, date >= '2026-11-01' AND date < '2026-12-01') AS current FROM sales",
            str_replace('sumIf(revenue, date >= \'2026-11-01\' AND date < \'2026-12-01\') AS base', "sumIf(revenue, date >= '2026-11-01' AND date < '2026-12-01') / 30 AS base", $unequal),
        ] as $sql) {
            $this->assertNull(SqlPeriod::unequalWindows($sql, '2026-09-01', '2026-12-22'), $sql);
        }
    }

    public function test_an_unfair_comparison_goes_back_once_and_is_labelled_if_the_model_insists(): void
    {
        $sql = fn (string $baseEnd): string => "SELECT sumIf(revenue, date >= '2026-11-01' AND date < '{$baseEnd}') AS base, sumIf(revenue, date >= '2026-12-01' AND date < '2026-12-23') AS change_now FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-23'";
        $period = ['start' => '2026-11-01', 'end' => '2026-12-22', 'named' => null];
        $result = fn (): SqlResult => FakeSqlExecutor::result(['base', 'change_now'], ['Float64', 'Float64'], [['base' => '2', 'change_now' => '1']]);
        $loop = fn (ScriptedLlm $llm): SqlRunLoop => new SqlRunLoop(new SqlPlanner($llm), new FakeSqlValidator, new FakeSqlExecutor([$result()]), new FakeSqlCatalog(salesLast: '2026-12-22'));

        $fixed = new ScriptedLlm([$this->reply($sql('2026-12-01'), $period), $this->reply($sql('2026-11-23'), $period)]);
        $run = $this->answered($loop($fixed), 'выросла или упала молочка в этом месяце', '2026-12-23');

        $this->assertSame('windows', $run->problems[0]['kind']);
        $this->assertStringContainsString('2026-11-01 — 2026-11-22', $run->problems[0]['error']);
        $this->assertSame([], $run->headlines);

        $insists = new ScriptedLlm([$this->reply($sql('2026-12-01'), $period), $this->reply($sql('2026-12-01'), $period)]);
        $run = $this->answered($loop($insists), 'сравни весь ноябрь с 1–22 декабря', '2026-12-23');

        $this->assertNull($run->failure);
        $this->assertStringContainsString('30 дн. против 22 дн.', implode(' ', $run->headlines));
    }

    public function test_fast_selling_goods_running_out_are_taken_from_the_top_of_the_list(): void
    {
        $question = 'Каких ходовых товаров в Амид-4 хватит меньше чем на 3 дня?';
        $all = 'SELECT product_name, days_of_supply FROM stock_coverage WHERE days_of_supply < 3 ORDER BY daily_sales DESC LIMIT 30';
        $top = 'WITH hot AS (SELECT sku, uniqExact(document_id) AS receipts FROM sales GROUP BY sku ORDER BY receipts DESC LIMIT 100) SELECT c.product_name FROM hot AS h INNER JOIN stock_coverage AS c ON c.sku = h.sku WHERE c.days_of_supply < 3';

        $this->assertStringContainsString('первые 100', implode(' ', Popularity::objections($question, $all)));
        $this->assertSame([], Popularity::objections($question, $top));
        $this->assertSame([], Popularity::objections('Каких товаров хватит меньше чем на 3 дня?', $all));
        $this->assertSame([], Popularity::lists('Сколько денег в товарах, которые не продаются больше 30 дней?'));
    }

    public function test_a_term_named_in_the_question_and_a_receipt_column_named_by_its_period_are_accepted(): void
    {
        $result = FakeSqlExecutor::result(['receipts', 'matches_total'], ['UInt64', 'UInt64'], [['receipts' => '10060', 'matches_total' => '694']]);
        $meanings = [
            'receipts' => new ColumnMeaning('receipts', 'Чеков с товаром за 30 дней', ColumnMeaning::COUNT, null, null),
            'matches_total' => new ColumnMeaning('matches_total', 'Всего найдено', ColumnMeaning::COUNT, null, null),
        ];

        $checked = (new NumberCheck)->check('Меньше чем на 3 дня хватит 694 товаров; у первого 10 060 чеков.', $result, $meanings, 'Чего хватит меньше чем на 3 дня?', 694, 'ru', dayLimits: [3.0]);

        $this->assertSame([], $checked['bad']);
    }

    public function test_a_number_that_fits_several_cells_is_still_confirmed(): void
    {
        $result = FakeSqlExecutor::result(['cover_days', 'share'], ['Float64', 'Float64'], [
            ['cover_days' => '2.7', 'share' => '12.34'],
            ['cover_days' => '0.4', 'share' => '12.26'],
            ['cover_days' => '0', 'share' => '5'],
        ]);
        $meanings = [
            'cover_days' => new ColumnMeaning('cover_days', 'Хватит на дней', ColumnMeaning::NUMBER, null, null),
            'share' => new ColumnMeaning('share', 'Доля, %', ColumnMeaning::PERCENT, '%', null),
        ];
        $check = static fn (string $text): array => (new NumberCheck)->check($text, $result, $meanings, 'Чего хватит меньше чем на 3 дня?', 3, 'ru', dayLimits: [3.0])['bad'];

        $this->assertSame([], $check('Меньше чем на 3 дня хватит трёх товаров, у одного значение 0 дней.'));
        $this->assertSame([], $check('Доля — 5 %.'));
        // Процент переписывает код: из двух разных значений с одним округлением выбрать нечем.
        $this->assertSame(['12,3'], $check('Доля — 12,3 %.'));
        $this->assertSame(['8'], $check('Хватит на 8 дней.'));
    }

    public function test_popular_items_without_a_stock_record_are_counted_and_named(): void
    {
        $hot = 'SELECT sku, uniqExact(document_id) AS receipts FROM sales WHERE store_number = 4 GROUP BY sku ORDER BY receipts DESC LIMIT 100';
        $sql = "WITH hot AS ({$hot}) SELECT c.product_name FROM stock_coverage AS c INNER JOIN hot AS h ON c.sku = h.sku WHERE c.store_number = 4 AND c.days_of_supply < 3";
        $validated = static fn (string $query, array $views = ['sales', 'stock_coverage']): ValidatedSql => new ValidatedSql($query, $views, [], 100);
        $executor = new FakeSqlExecutor([
            FakeSqlExecutor::result(['sku', 'receipts'], ['String', 'UInt64'], [['sku' => 'b', 'receipts' => 30], ['sku' => 'c', 'receipts' => 20], ['sku' => 'a', 'receipts' => 10]]),
            FakeSqlExecutor::result(['sku', 'item_name'], ['String', 'String'], [['sku' => 'a', 'item_name' => 'Каймак'], ['sku' => 'b', 'item_name' => 'Фатир']]),
        ]);
        $gaps = new SoldWithoutStock(new FakeSqlCatalog, new FakeSqlValidator, $executor);

        $note = (string) $gaps->unchecked($validated($sql), null, 'ru');

        $this->assertStringContainsString('Из этих 3 товаров проверены не все:** у 2 нет записи об остатке в этом магазине', $note);
        $this->assertStringContainsString('«Фатир», «Каймак»', $note);
        // Товары без остатка запрос показывает сам, списка первых N нет, магазинов несколько — дописывать нечего.
        $this->assertNull($gaps->unchecked($validated(str_replace('INNER JOIN', 'LEFT JOIN', $sql)), null, 'ru'));
        $this->assertNull($gaps->unchecked($validated('SELECT product_name FROM stock_coverage WHERE store_number = 4 AND days_of_supply < 3'), null, 'ru'));
        $this->assertNull($gaps->unchecked($validated(str_replace('c.store_number = 4', 'c.store_number IN (4, 5)', $sql)), null, 'ru'));
        $this->assertNull($gaps->unchecked($validated($sql, ['sales']), null, 'ru'));
        $this->assertSame(2, $executor->runs);
    }
}

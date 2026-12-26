<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\CostProbe;
use App\Services\SqlChat\CrossCheck;
use App\Services\SqlChat\FilterProbes;
use App\Services\SqlChat\QuestionConstraints;
use App\Services\SqlChat\SqlClauses;
use App\Services\SqlChat\SqlExecutionException;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRun;
use App\Services\SqlChat\SqlRunLoop;
use Generator;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Механизмы цикла ответа, которые работают без модели: заземление отборов по названиям, снятие лишнего условия,
 * реестр условий, части вопроса и зонды кода (оговорка о себестоимости, состав отбора, другие единицы).
 */
final class SqlRunLoopMechanismsTest extends TestCase
{
    private const NOVEMBER = ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'];

    private const DATES = "date >= '2026-11-01' AND date < '2026-12-01'";

    private FakeSqlValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new FakeSqlValidator;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function reply(string $sql, array $extra = []): string
    {
        return (string) json_encode($extra + ['interpretation' => 'Считаем за ноябрь.', 'sql' => $sql, 'period' => self::NOVEMBER], JSON_UNESCAPED_UNICODE);
    }

    private function loop(ScriptedLlm $llm, FakeSqlExecutor $executor): SqlRunLoop
    {
        $catalog = new FakeSqlCatalog;

        return new SqlRunLoop(
            new SqlPlanner($llm),
            $this->validator,
            $executor,
            $catalog,
            null,
            new CostProbe($this->validator, $executor),
            new FilterProbes($this->validator, $executor, $catalog),
        );
    }

    /**
     * @param  Generator<int, array<string, string>, mixed, SqlRun>  $generator
     */
    private function finish(Generator $generator): SqlRun
    {
        foreach ($generator as $ignored) {
            // этапы нужны только потоку
        }

        return $generator->getReturn();
    }

    private function answer(string $question, ScriptedLlm $llm, FakeSqlExecutor $executor, array $candidates = []): SqlRun
    {
        return $this->finish($this->loop($llm, $executor)->run(new SqlPlanRequest($question, '2026-12-19', 'sales', candidates: $candidates), null));
    }

    private function revenue(string $value = '1000'): SqlResult
    {
        return FakeSqlExecutor::result(['revenue'], ['Float64'], [['revenue' => $value]]);
    }

    /** Зонды отбора, которым здесь нечего показать. */
    private function empty(): SqlResult
    {
        return FakeSqlExecutor::result([], [], []);
    }

    private function categories(string ...$names): SqlResult
    {
        return FakeSqlExecutor::result(['category', 'category_weight'], ['String', 'Float64'], array_map(
            static fn (string $name): array => ['category' => $name, 'category_weight' => '1'],
            $names,
        ));
    }

    public function test_a_group_glued_from_word_roots_goes_back_with_what_it_caught(): void
    {
        $pattern = $this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND match(lowerUTF8(category), 'фрукт|овощ')");
        $exact = $this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND category IN ('Банан', 'помидор')");
        $llm = new ScriptedLlm([$pattern, $exact]);
        $executor = new FakeSqlExecutor([$this->revenue('2000'), $this->categories('Ягодно-фруктовые газированные', 'Ассорти овощные конс.'), $this->revenue('900'), $this->empty(), $this->empty()]);

        $run = $this->answer('Выручка отдела свежей продукции за ноябрь', $llm, $executor);

        $this->assertSame('categories', $run->problems[0]['kind']);
        $this->assertStringContainsString('«Ягодно-фруктовые газированные», «Ассорти овощные конс»', $llm->calls[1][3]['content']);
        $this->assertStringContainsString("category IN ('Банан', 'помидор')", (string) $run->plan->sql);
        $this->assertSame('900', $run->result?->rows[0]['revenue']);
    }

    public function test_the_answer_names_the_categories_a_name_pattern_caught(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND category ILIKE '%колбас%'";
        $executor = new FakeSqlExecutor([$this->revenue(), $this->categories('Колбаса вареная', 'Колбаса полукопченая'), $this->empty(), $this->empty()]);

        $run = $this->answer('Выручка по колбасам за ноябрь', new ScriptedLlm([$this->reply($sql)]), $executor);

        $this->assertNull($run->failure);
        $this->assertSame([], $run->problems);
        $this->assertStringContainsString('«Колбаса вареная», «Колбаса полукопченая»', implode(' ', $run->notes));
    }

    public function test_leaving_the_unfinished_last_day_out_of_the_query_is_not_sent_back_to_the_model(): void
    {
        $reply = (string) json_encode([
            'interpretation' => 'Считаем декабрь по полным дням.',
            'sql' => "SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-12-01' AND date < '2026-12-22'",
            'period' => ['start' => '2026-12-01', 'end' => '2026-12-22', 'named' => null],
        ], JSON_UNESCAPED_UNICODE);
        $catalog = new FakeSqlCatalog;
        $catalog->salesLast = '2026-12-22';
        $catalog->salesLastComplete = false;
        $loop = new SqlRunLoop(new SqlPlanner(new ScriptedLlm([$reply])), $this->validator, new FakeSqlExecutor([$this->revenue()]), $catalog);

        $run = $this->finish($loop->run(new SqlPlanRequest('Выручка за декабрь', '2026-12-22', 'sales'), null));

        $this->assertSame([], $run->problems);
        $this->assertSame('2026-12-21', $run->plan->period['end']);
    }

    public function test_a_form_word_is_dropped_with_a_note_and_the_rest_of_the_query_runs(): void
    {
        $sql = 'SELECT avg(unit_price) AS price FROM sales WHERE '.self::DATES." AND positionCaseInsensitiveUTF8(product_name, 'кукуруз') > 0 AND positionCaseInsensitiveUTF8(product_name, 'банк') > 0";
        $executor = new FakeSqlExecutor([$this->revenue('55')]);

        $run = $this->answer('Сколько стоит банка кукурузы в магазинах?', new ScriptedLlm([$this->reply($sql)]), $executor);

        $this->assertNull($run->failure);
        $this->assertGreaterThanOrEqual(1, $executor->runs);
        $this->assertStringNotContainsString('банк', (string) $run->plan->sql);
        $this->assertStringContainsString('кукуруз', (string) $run->plan->sql);
        $this->assertCount(1, $run->dropped);
        $this->assertStringContainsString('«банк»', $run->dropped[0]);
    }

    public function test_the_same_works_for_other_form_words_in_other_phrasing(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND product_name LIKE '%майонез%' AND product_name LIKE '%упаков%'";
        $run = $this->answer('Выручка по майонезу в упаковке за ноябрь', new ScriptedLlm([$this->reply($sql)]), new FakeSqlExecutor([$this->revenue()]));

        $this->assertStringNotContainsString('упаков', (string) $run->plan->sql);
        $this->assertStringContainsString('«упаков»', $run->dropped[0]);
    }

    public function test_a_cut_of_a_question_word_goes_back_to_the_model_and_a_proper_query_then_runs(): void
    {
        $cut = $this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND positionCaseInsensitiveUTF8(product_name, 'карт') > 0");
        $proper = $this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES);
        $llm = new ScriptedLlm([$cut, $proper]);

        $run = $this->answer('Сколько продано по дисконтным картам за ноябрь?', $llm, new FakeSqlExecutor([$this->revenue()]));

        $this->assertNull($run->failure);
        $this->assertSame([], $run->unresolved);
        $this->assertStringContainsString('«карт»', $llm->calls[1][3]['content']);
        $this->assertStringContainsString('discount_card_sales', $llm->calls[1][3]['content']);
        $this->assertSame('grounding', $run->problems[0]['kind']);
    }

    public function test_a_cut_that_survives_every_fix_is_handed_to_the_person_and_nothing_runs(): void
    {
        $cut = $this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND positionCaseInsensitiveUTF8(product_name, 'мол') > 0");
        $executor = new FakeSqlExecutor;

        $run = $this->answer('Продажи молочки за ноябрь', new ScriptedLlm([$cut, $cut, $cut]), $executor);

        $this->assertSame(['мол'], $run->unresolved);
        $this->assertSame(0, $executor->runs);
        $this->assertNull($run->result);
    }

    public function test_a_candidate_from_the_directory_lets_a_short_stem_through(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND positionCaseInsensitiveUTF8(product_name, 'сыр') > 0";
        $executor = new FakeSqlExecutor([$this->revenue()]);

        $run = $this->answer('Продажи сыров за ноябрь', new ScriptedLlm([$this->reply($sql)]), $executor, ['сыр']);

        $this->assertSame([], $run->unresolved);
        $this->assertSame([], $run->dropped);
        $this->assertGreaterThanOrEqual(1, $executor->runs);
    }

    public function test_an_empty_result_with_a_word_from_nowhere_is_rerun_without_it_and_says_so(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND positionCaseInsensitiveUTF8(product_name, 'горошек') > 0 AND positionCaseInsensitiveUTF8(product_name, 'консерв') > 0";
        $executor = new FakeSqlExecutor([FakeSqlExecutor::result(['revenue'], ['Float64'], []), $this->revenue('777')]);

        $run = $this->answer('Сколько продали горошек за ноябрь', new ScriptedLlm([$this->reply($sql)]), $executor, ['горошек']);

        $this->assertGreaterThanOrEqual(2, $executor->runs);
        $this->assertStringNotContainsString('консерв', (string) $run->plan->sql);
        $this->assertStringContainsString('горошек', (string) $run->plan->sql);
        $this->assertStringContainsString('«консерв»', $run->dropped[0]);
        $this->assertSame('777', $run->result->rows[0]['revenue']);
    }

    public function test_an_empty_result_with_a_confirmed_word_is_not_rerun_without_it(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND positionCaseInsensitiveUTF8(product_name, 'горошек') > 0";
        $executor = new FakeSqlExecutor([FakeSqlExecutor::result(['revenue'], ['Float64'], [])]);

        $run = $this->answer('Сколько продали горошек за ноябрь', new ScriptedLlm([$this->reply($sql)]), $executor, ['горошек']);

        $this->assertSame(1, $executor->runs);
        $this->assertSame([], $run->dropped);
        $this->assertTrue($run->result->isEmpty());
    }

    public function test_a_condition_with_no_such_column_is_returned_and_never_replaced_by_the_grand_total(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES;
        $reply = $this->reply($sql, ['filters' => [['column' => 'channel', 'op' => '=', 'value' => 'онлайн']]]);
        $executor = new FakeSqlExecutor;

        $run = $this->answer('Выручка онлайн-канала за ноябрь', new ScriptedLlm([$reply, $reply, $reply]), $executor);

        $this->assertSame(0, $executor->runs);
        $this->assertSame([['column' => 'channel', 'exists' => false]], $run->missingDimensions);
        $this->assertNull($run->result);
    }

    public function test_whole_network_scope_is_not_a_dimension_but_a_named_network_stays_required(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES;
        $reply = $this->reply($sql, ['filters' => [
            ['column' => 'network', 'op' => '=', 'value' => 'вся сеть'],
            ['column' => 'по всей сети', 'op' => '=', 'value' => true],
        ]]);
        $run = $this->answer('Выручка по всей сети за ноябрь', new ScriptedLlm([$reply]), new FakeSqlExecutor([$this->revenue()]));
        $this->assertSame([], $run->plan->filters);
        $this->assertNotNull($run->result);

        $named = $this->reply($sql, ['filters' => [['column' => 'network', 'op' => '=', 'value' => 'Север']]]);
        $run = $this->answer('Выручка по всей сети Север за ноябрь', new ScriptedLlm([$named, $named, $named]), new FakeSqlExecutor);
        $this->assertSame([['column' => 'network', 'exists' => false]], $run->missingDimensions);
    }

    public function test_a_condition_the_model_applies_under_another_name_is_not_a_false_alarm(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE store_number = 5 AND '.self::DATES;
        $reply = $this->reply($sql, ['filters' => [['column' => 'магазин', 'op' => '=', 'value' => 'Амид-5'], ['column' => 'store', 'op' => '=', 'value' => 5]]]);
        $executor = new FakeSqlExecutor([$this->revenue()]);

        $run = $this->answer('Выручка магазина 5 за ноябрь', new ScriptedLlm([$reply]), $executor);

        $this->assertSame([], $run->missingDimensions);
        $this->assertSame(1, $executor->runs);
    }

    public function test_several_named_periods_need_their_own_parts_and_the_model_is_asked_again(): void
    {
        $sql = "SELECT sumIf(revenue, date = '2026-12-09') AS revenue_one, sumIf(revenue, date >= '2026-12-01') AS revenue_two FROM sales WHERE date >= '2026-12-01' AND date < '2026-12-10'";
        $plain = $this->reply($sql, ['period' => ['start' => '2026-12-01', 'end' => '2026-12-09', 'named' => null]]);
        $withParts = $this->reply($sql, ['period' => ['start' => '2026-12-01', 'end' => '2026-12-09', 'named' => null], 'parts' => [
            ['what' => 'вчера', 'column' => 'revenue_one', 'period' => ['start' => '2026-12-09', 'end' => '2026-12-09']],
            ['what' => 'этот месяц', 'column' => 'revenue_two', 'period' => ['start' => '2026-12-01', 'end' => '2026-12-09']],
        ]]);
        $result = FakeSqlExecutor::result(['revenue_one', 'revenue_two'], ['Float64', 'Float64'], [['revenue_one' => 5, 'revenue_two' => 50]]);
        $llm = new ScriptedLlm([$plain, $withParts]);

        $run = $this->answer('Сколько продали вчера и в этом месяце?', $llm, new FakeSqlExecutor([$result]));

        $this->assertNull($run->failure);
        $this->assertSame('parts', $run->problems[0]['kind']);
        $this->assertCount(2, $run->plan->parts);
    }

    public function test_a_part_that_points_to_a_missing_column_is_returned_once_the_result_is_known(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES;
        $wrong = $this->reply($sql, ['parts' => [['what' => 'маржа', 'column' => 'margin_total']]]);
        $right = $this->reply($sql, ['parts' => [['what' => 'выручка', 'column' => 'revenue']]]);
        $executor = new FakeSqlExecutor([$this->revenue(), $this->revenue()]);

        $run = $this->answer('Выручка за ноябрь', new ScriptedLlm([$wrong, $right]), $executor);

        $this->assertSame(2, $executor->runs);
        $this->assertSame('parts', $run->problems[0]['kind']);
        $this->assertStringContainsString('margin_total', $run->problems[0]['error']);
    }

    public function test_the_cost_probe_counts_the_uncosted_share_over_the_same_filters_and_period(): void
    {
        $sql = 'SELECT store_number, round(sum(margin), 2) AS margin FROM sales WHERE store_number IN (11, 12) AND '.self::DATES.' GROUP BY store_number';
        $main = FakeSqlExecutor::result(['store_number', 'margin'], ['UInt16', 'Float64'], [['store_number' => 11, 'margin' => 100]]);
        $probe = FakeSqlExecutor::result(['total_revenue', 'revenue_without_cost', 'margin_known_cost', 'revenue_known_cost'], ['Float64', 'Float64', 'Float64', 'Float64'], [['total_revenue' => 5113796.1, 'revenue_without_cost' => 1374751.6, 'margin_known_cost' => 559760.95, 'revenue_known_cost' => 3739044.5]]);

        $run = $this->answer('Сравни магазины 11 и 12 по марже как в учёте за ноябрь', new ScriptedLlm([$this->reply($sql)]), new FakeSqlExecutor([$main, $probe]));

        $this->assertCount(1, $run->probes);
        $this->assertStringContainsString('у 26,88 % выручки (1'."\u{00A0}".'374'."\u{00A0}".'751,60 сомони) её нет', $run->probes[0]);
        $this->assertStringContainsString('маржа — 559'."\u{00A0}".'760,95 сомони (14,97 % выручки этих строк)', $run->probes[0]);
        $this->assertStringContainsString('store_number IN ( 11 , 12 )', $this->validator->seen[1], 'зонд берёт отборы запроса, а не общий итог');
        $this->assertStringContainsString("date >= '2026-11-01'", $this->validator->seen[1]);
    }

    public function test_the_cost_probe_says_so_when_every_line_has_a_cost_and_stays_silent_without_margin_columns(): void
    {
        $sql = 'SELECT round(sum(margin), 2) AS margin FROM sales WHERE '.self::DATES;
        $probe = FakeSqlExecutor::result(['total_revenue', 'revenue_without_cost', 'margin_known_cost', 'revenue_known_cost'], ['Float64', 'Float64', 'Float64', 'Float64'], [['total_revenue' => 100, 'revenue_without_cost' => 0, 'margin_known_cost' => 30, 'revenue_known_cost' => 100]]);
        $with = $this->answer('Маржа как в учёте за ноябрь', new ScriptedLlm([$this->reply($sql)]), new FakeSqlExecutor([$this->revenue('30'), $probe]));
        $without = $this->answer('Выручка за ноябрь', new ScriptedLlm([$this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES)]), $executor = new FakeSqlExecutor([$this->revenue()]));

        $this->assertStringContainsString('во всех строках продаж этого отбора', $with->probes[0]);
        $this->assertSame([], $without->probes);
        $this->assertSame(1, $executor->runs);
    }

    public function test_a_failed_probe_does_not_fail_the_answer(): void
    {
        $sql = 'SELECT round(sum(margin), 2) AS margin FROM sales WHERE '.self::DATES;
        $run = $this->answer('Маржа как в учёте за ноябрь', new ScriptedLlm([$this->reply($sql)]), new FakeSqlExecutor([$this->revenue('30'), new SqlExecutionException('boom')]));

        $this->assertNull($run->failure);
        $this->assertSame([], $run->probes);
    }

    public function test_a_margin_over_uncosted_lines_is_sent_back_before_it_is_run(): void
    {
        $llm = new ScriptedLlm([
            $this->reply('SELECT round(sum(margin), 2) AS margin FROM sales WHERE '.self::DATES),
            $this->reply('SELECT round(sum(margin_known), 2) AS margin FROM sales WHERE '.self::DATES),
        ]);
        $executor = new FakeSqlExecutor([$this->revenue('30'), FakeSqlExecutor::result([], [], [])]);

        $run = $this->answer('Маржа за ноябрь', $llm, $executor);

        $this->assertCount(2, $llm->calls);
        $this->assertSame('margin', $run->problems[0]['kind']);
        $this->assertStringContainsString('margin_known', (string) $run->plan->sql);
    }

    public function test_a_margin_percent_over_all_revenue_is_sent_back_before_it_is_run(): void
    {
        $llm = new ScriptedLlm([
            $this->reply('SELECT 100 * sum(margin_known) / nullIf(sum(revenue), 0) AS margin FROM sales WHERE '.self::DATES),
            $this->reply('SELECT 100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0) AS margin FROM sales WHERE '.self::DATES),
        ]);
        $executor = new FakeSqlExecutor([$this->revenue('30'), FakeSqlExecutor::result([], [], [])]);

        $run = $this->answer('Маржа за ноябрь в процентах', $llm, $executor);

        $this->assertCount(2, $llm->calls);
        $this->assertSame('margin', $run->problems[0]['kind']);
        $this->assertStringContainsString('revenue_with_cost', (string) $run->plan->sql);
    }

    public function test_having_matches_only_the_alias_of_the_filtered_expression(): void
    {
        $sql = 'SELECT store, uniqExact(document_id) AS receipts_count, sum(revenue) AS total FROM checks GROUP BY store HAVING uniqExact(document_id) >= 500';
        $this->assertContains('receipts_count', SqlClauses::predicateColumns($sql));
        $this->assertNotContains('total', SqlClauses::predicateColumns($sql));
        $this->assertNotContains('receipts_count', SqlClauses::predicateColumns(str_replace('HAVING uniqExact(document_id)', 'HAVING uniqExact(store)', $sql)));
    }

    public function test_failed_cartesian_join_gets_a_scalar_total_correction(): void
    {
        $this->validator = new FakeSqlValidator(forbidden: ['CROSS JOIN']);
        $llm = new ScriptedLlm([
            $this->reply('SELECT store, total FROM sales CROSS JOIN totals WHERE '.self::DATES),
            $this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES),
        ]);
        $this->answer('Выручка за ноябрь', $llm, new FakeSqlExecutor([$this->revenue()]));
        $this->assertStringContainsString('скалярным подзапросом', $llm->calls[1][3]['content']);
    }

    public function test_store_totals_do_not_require_an_operation_breakdown(): void
    {
        $this->validator = new FakeSqlValidator(views: ['writeoffs']);
        $llm = new ScriptedLlm([
            $this->reply('SELECT store, operation, sum(amount) AS total FROM writeoffs WHERE '.self::DATES.' GROUP BY store, operation'),
            $this->reply('SELECT store, sum(amount) AS total FROM writeoffs WHERE '.self::DATES.' GROUP BY store ORDER BY total DESC'),
        ]);
        $rows = FakeSqlExecutor::result(['store', 'total'], ['String', 'Float64'], [['store' => 'Амид-1', 'total' => 500]]);
        $run = $this->answer('Покажи итоговую сумму списаний по магазинам за ноябрь', $llm, new FakeSqlExecutor([$rows]));

        $this->assertSame('parts', $run->problems[0]['kind']);
        $this->assertSame($rows, $run->result);
        $this->assertStringNotContainsString('operation', $run->plan->sql);
    }

    public function test_numbered_stores_are_not_supplier_names_or_prefixes(): void
    {
        $this->validator = new FakeSqlValidator(views: ['supplier_orders']);
        $base = 'SELECT sum(ordered) AS revenue FROM supplier_orders WHERE '.self::DATES.' AND ';
        foreach (["store_number = 5 AND positionCaseInsensitiveUTF8(supplier, 'амид') > 0", "store LIKE 'Амид-5%'", 'store_number = 8', 'ordered > 0'] as $predicate) {
            $llm = new ScriptedLlm([$this->reply($base.$predicate), $this->reply($base.'store_number = 5')]);
            $run = $this->answer('Сколько заказано поставщикам в Амид-5 за ноябрь?', $llm, new FakeSqlExecutor([$this->revenue()]));
            $this->assertSame('parts', $run->problems[0]['kind']);
            $this->assertSame($base.'store_number = 5', $run->plan->sql);
        }
    }

    public function test_supplier_ranking_respects_the_requested_grouping(): void
    {
        $this->validator = new FakeSqlValidator(views: ['supplier_returns']);
        $individual = 'SELECT supplier, sum(amount) AS revenue FROM supplier_returns WHERE '.self::DATES.' GROUP BY supplier';
        $family = str_replace(['SELECT supplier,', 'GROUP BY supplier'], ['SELECT supplier_family,', 'GROUP BY supplier_family'], $individual);
        $llm = new ScriptedLlm([$this->reply($family), $this->reply($individual)]);
        $run = $this->answer('Рейтинг отдельных поставщиков за ноябрь', $llm, new FakeSqlExecutor([$this->revenue()]));
        $this->assertSame($individual, $run->plan->sql);
        $llm = new ScriptedLlm([$this->reply($family)]);
        $run = $this->answer('Рейтинг семейств поставщиков за ноябрь', $llm, new FakeSqlExecutor([$this->revenue()]));
        $this->assertSame($family, $run->plan->sql);
    }

    public function test_an_enumerated_shift_breakdown_keeps_missing_statuses(): void
    {
        $this->validator = new FakeSqlValidator(views: ['cash_shifts']);
        $counts = "SELECT countIf(shift_time_status = 'корректно') AS valid, countIf(shift_time_status = 'совпадает') AS same, countIf(shift_time_status = 'закрытие раньше открытия') AS early, countIf(shift_time_status = 'нет отметки') AS missing FROM cash_shifts WHERE ".self::DATES;
        $llm = new ScriptedLlm([
            $this->reply('SELECT shift_time_status, count() FROM cash_shifts WHERE '.self::DATES.' GROUP BY shift_time_status'),
            $this->reply($counts),
        ]);
        $run = $this->answer('Смены за ноябрь, закрытие позже, совпадает, раньше, отсутствует', $llm, new FakeSqlExecutor([$this->revenue()]));
        $this->assertSame($counts, $run->plan->sql);
    }

    public function test_mixed_payments_require_a_receipt_level_calculation(): void
    {
        $this->validator = new FakeSqlValidator(views: ['check_payments']);
        $llm = new ScriptedLlm([
            $this->reply('SELECT payment_method, sum(amount) AS total FROM check_payments WHERE '.self::DATES.' GROUP BY payment_method'),
            $this->reply("SELECT countIf(cash > 0 AND card > 0) AS receipts FROM (SELECT document_id, sumIf(amount, payment_method = 'Наличные') AS cash, sumIf(amount, payment_method = 'Банковская карта') AS card FROM check_payments WHERE ".self::DATES.' GROUP BY document_id) AS t'),
        ]);
        $rows = FakeSqlExecutor::result(['receipts'], ['UInt64'], [['receipts' => 34]]);
        $run = $this->answer('Сколько чеков за ноябрь оплатили частично наличными и картой?', $llm, new FakeSqlExecutor([$rows]));

        $this->assertSame('parts', $run->problems[0]['kind']);
        $this->assertSame($rows, $run->result);
    }

    public function test_a_one_sided_cash_report_is_rejected_even_on_the_last_attempt(): void
    {
        config(['chat.sql.max_fixes' => 0]);
        $this->validator = new FakeSqlValidator(views: ['cash_in_documents']);
        $llm = new ScriptedLlm([$this->reply('SELECT sum(amount) AS total FROM cash_in_documents WHERE '.self::DATES)]);
        $run = $this->answer('Каковы приход и расход по кассовым ордерам в ноябре?', $llm, new FakeSqlExecutor([]));

        $this->assertNull($run->result);
        $this->assertStringContainsString('cash_out_documents', $run->failure);
    }

    public function test_write_offs_are_never_one_sum_of_all_kinds(): void
    {
        $this->validator = new FakeSqlValidator(views: ['writeoffs']);
        $llm = new ScriptedLlm([
            $this->reply('SELECT round(sum(amount), 2) AS amount FROM writeoffs WHERE '.self::DATES),
            $this->reply('SELECT operation, round(sum(amount), 2) AS amount FROM writeoffs WHERE '.self::DATES.' GROUP BY operation'),
        ]);

        $run = $this->answer('Списания за ноябрь', $llm, new FakeSqlExecutor([$this->revenue('30'), FakeSqlExecutor::result([], [], [])]));

        $this->assertSame('writeoffs', $run->problems[0]['kind']);
        $this->assertStringContainsString('GROUP BY operation', (string) $run->plan->sql);
    }

    public function test_the_count_of_a_with_query_and_a_count_taken_before_a_filter(): void
    {
        $this->assertSame(
            'WITH t AS ( SELECT sku FROM sales ) SELECT count() AS total_rows FROM (SELECT sku FROM t)',
            SqlClauses::rowCount('WITH t AS (SELECT sku FROM sales) SELECT sku FROM t'),
        );
        $this->assertSame('SELECT count() AS total_rows FROM (SELECT 1)', SqlClauses::rowCount('SELECT 1'));
        $this->assertTrue(SqlClauses::countsBeforeFilter('SELECT * FROM (SELECT sku, days, count() OVER () AS matches_total FROM stock) AS t WHERE days < 14'));
        $this->assertFalse(SqlClauses::countsBeforeFilter('SELECT sku, count() OVER () AS matches_total FROM (SELECT sku FROM stock WHERE quantity > 0) AS t ORDER BY sku'));
    }

    public function test_a_store_that_opened_inside_the_period_is_named_with_the_same_store_change(): void
    {
        $period = ['start' => '2026-10-01', 'end' => '2026-11-30'];
        $sql = "SELECT toStartOfMonth(date) AS month, sum(revenue) AS revenue FROM sales WHERE date >= '2026-10-01' AND date < '2026-12-01' GROUP BY month";
        $months = FakeSqlExecutor::result(['month', 'revenue'], ['Date', 'Float64'], [['month' => '2026-10-01', 'revenue' => 100], ['month' => '2026-11-01', 'revenue' => 150]]);
        $cohort = FakeSqlExecutor::result(['store', 'month', 'days', 'month_revenue'], ['String', 'Date', 'UInt64', 'Float64'], [
            ['store' => 'Амид-1', 'month' => '2026-10-01', 'days' => 31, 'month_revenue' => 100],
            ['store' => 'Амид-1', 'month' => '2026-11-01', 'days' => 30, 'month_revenue' => 90],
            ['store' => 'Амид-19', 'month' => '2026-10-01', 'days' => 10, 'month_revenue' => 20],
            ['store' => 'Амид-19', 'month' => '2026-11-01', 'days' => 30, 'month_revenue' => 60],
        ]);

        $run = $this->answer('Почему выросла выручка в ноябре к октябрю?', new ScriptedLlm([$this->reply($sql, ['period' => $period])]), new FakeSqlExecutor([$months, $cohort]));

        // Новый магазин меняет ответ с «упала» на «выросла»: об этом говорят первыми строками.
        $this->assertStringContainsString('«Амид-19» (октябрь — 10 из 31 дней)', $run->headlines[0]);
        $this->assertStringContainsString('работавшим весь отрезок, −10,0 %, по всей сети +25,0 %', $run->headlines[0]);

        $byStore = str_replace(['SELECT toStart', 'GROUP BY month'], ['SELECT store, toStart', 'GROUP BY store, month'], $sql);
        $run = $this->answer('Сравни выручку по каждому магазину', new ScriptedLlm([$this->reply($byStore, ['period' => $period])]), new FakeSqlExecutor([$months, $cohort]));
        $this->assertSame([], $run->headlines);
    }

    public function test_goods_that_sell_but_have_no_stock_record_are_named_with_a_shortage_list(): void
    {
        $this->validator = new FakeSqlValidator(views: ['stock_coverage']);
        $list = FakeSqlExecutor::result(['product_name'], ['String'], [['product_name' => 'Банан']]);
        $missing = FakeSqlExecutor::result(['product_name', 'sold_revenue'], ['String', 'Float64'], [['product_name' => 'Молоко 1л', 'sold_revenue' => 90]]);
        $sql = 'SELECT product_name FROM stock_coverage WHERE store_number = 11 AND is_shortage = 1';

        $run = $this->answer('Чего не хватает в магазине 11?', new ScriptedLlm([$this->reply($sql, ['period' => null])]), new FakeSqlExecutor([$list, $missing, $this->empty()]));

        $this->assertNotEmpty(array_filter($run->notes, static fn (string $note): bool => str_contains($note, '«Молоко 1л»')));
    }

    public function test_two_calculations_that_agree_are_said_to_match(): void
    {
        config(['chat.sql.cross_check' => true]);
        $llm = new ScriptedLlm([
            $this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES),
            $this->reply('SELECT sum(revenue) AS total FROM sales WHERE '.self::DATES),
        ]);
        $executor = new FakeSqlExecutor([$this->revenue('1000'), FakeSqlExecutor::result(['total'], ['Float64'], [['total' => '1000.0']])]);

        $run = $this->checked($llm, $executor, 'Выручка за ноябрь');

        $this->assertStringContainsString('числа совпали', implode(' ', $run->notes));
        $this->assertStringContainsString('независимая перепроверка', (string) end($llm->calls[1])['content']);
    }

    public function test_a_different_second_calculation_sends_the_query_back(): void
    {
        config(['chat.sql.cross_check' => true]);
        $first = $this->reply('SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES);
        $other = $this->reply("SELECT sum(revenue) AS revenue FROM sales WHERE category = 'Колы' AND ".self::DATES);
        $llm = new ScriptedLlm([$first, $other, $other]);
        $executor = new FakeSqlExecutor([$this->revenue('1000'), $this->revenue('10'), $this->revenue('10'), $this->empty()]);

        $run = $this->checked($llm, $executor, 'Выручка колы за ноябрь');

        $this->assertStringContainsString("category = 'Колы'", (string) $run->plan->sql);
        $this->assertSame('cross', $run->problems[0]['kind']);
        $this->assertStringContainsString('Два расчёта разошлись', implode(' ', $run->notes));
        $this->assertStringContainsString('Независимый второй расчёт', (string) end($llm->calls[2])['content']);
    }

    public function test_a_second_calculation_with_a_known_mistake_is_corrected_before_it_is_compared(): void
    {
        config(['chat.sql.cross_check' => true]);
        $llm = new ScriptedLlm([
            $this->reply('SELECT sum(margin_known) AS margin FROM sales WHERE '.self::DATES),
            $this->reply('SELECT sum(margin) AS margin FROM sales WHERE '.self::DATES),
            $this->reply('SELECT sum(margin_known) AS total FROM sales WHERE '.self::DATES),
        ]);
        $margin = FakeSqlExecutor::result(['margin'], ['Float64'], [['margin' => '170.0']]);
        $executor = new FakeSqlExecutor([$margin, $margin]);

        $run = $this->checked($llm, $executor, 'Маржа за ноябрь');

        $this->assertStringContainsString('числа совпали', implode(' ', $run->notes));
        $this->assertStringContainsString('sum(margin_known)', (string) end($llm->calls[2])['content']);
        $this->assertStringContainsString('margin_known', (string) $run->plan->sql);
    }

    public function test_numbers_are_compared_by_value_not_by_column_name(): void
    {
        $ranking = FakeSqlExecutor::result(['product', 'revenue'], ['String', 'Float64'], [['product' => 'А', 'revenue' => 900], ['product' => 'Б', 'revenue' => 100]]);

        $this->assertTrue(CrossCheck::agree($ranking, FakeSqlExecutor::result(['name', 'total'], ['String', 'Float64'], [['name' => 'А', 'total' => 900.001], ['name' => 'Б', 'total' => 100]])));
        $this->assertNull(CrossCheck::agree($ranking, FakeSqlExecutor::result(['total'], ['Float64'], [['total' => 1000]])), 'Один общий итог не подтверждает разбивку по товарам.');
        $this->assertFalse(CrossCheck::agree($ranking, FakeSqlExecutor::result(['name', 'total'], ['String', 'Float64'], [['name' => 'А', 'total' => 1200], ['name' => 'Б', 'total' => 150]])));
    }

    public function test_cross_check_checks_each_measure_and_its_group_even_after_row_five(): void
    {
        $rows = array_map(static fn (int $i): array => ['category' => 'C'.$i, 'amount' => 1000000, 'pieces' => $i], range(1, 8));
        $result = static fn (array $values): SqlResult => FakeSqlExecutor::result(['category', 'amount', 'pieces'], ['String', 'Float64', 'UInt64'], $values);
        $first = $result($rows);
        $this->assertTrue(CrossCheck::agree($first, $result(array_reverse($rows))));
        $rows[6]['pieces'] = 8;
        $rows[7]['pieces'] = 7;
        $this->assertFalse(CrossCheck::agree($first, $result($rows)));
        $rows = $first->rows;
        $rows[0]['amount'] += 0.01;
        $this->assertFalse(CrossCheck::agree($first, $result($rows)));
        $rows = $first->rows;
        $rows[1]['pieces'] = null;
        $this->assertFalse(CrossCheck::agree($first, $result($rows)));
    }

    public function test_an_explanation_in_parentheses_is_not_part_of_a_filter_column(): void
    {
        $sql = 'SELECT count() AS revenue FROM (SELECT document_id, sum(revenue) AS receipt_revenue FROM sales WHERE '.self::DATES.' GROUP BY document_id) WHERE receipt_revenue >= 500';
        $reply = $this->reply($sql, ['filters' => [['column' => 'receipt_revenue (сумма по document_id)', 'op' => '>=', 'value' => 500]]]);
        $run = $this->answer('Чеки от 500 сомони за ноябрь', new ScriptedLlm([$reply]), new FakeSqlExecutor([$this->revenue()]));
        $this->assertNotNull($run->result);
        $this->assertSame('receipt_revenue', $run->plan->filters[0]['column']);
    }

    public function test_overlap_requires_the_union_and_exclusive_counts_only_when_requested(): void
    {
        $question = 'Продажи Амид-2 и Амид-3 в обоих магазинах';
        $this->assertNull((new QuestionConstraints($question))->missingMeasures(1, 1));
        $rules = new QuestionConstraints($question.', только в каждом и в объединении');
        $this->assertNotNull($rules->missingMeasures(1, 1));
        $this->assertNull($rules->missingMeasures(1, 4));
    }

    public function test_unit_conversions_do_not_filter_skus_and_fractional_pieces_survive(): void
    {
        $rules = new QuestionConstraints('Количество и число разных товаров только для штучных товаров');
        $query = static fn (string $amount, string $filter): ValidatedSql => new ValidatedSql("SELECT uniqExact(sku), {$amount} FROM store_supplies WHERE {$filter}", ['store_supplies'], [], 200);
        $this->assertNotNull($rules->objection($query('sum(quantity_pcs)', 'quantity_pcs IS NOT NULL')));
        $this->assertNotNull($rules->objection($query('round(sum(quantity_pcs), 0)', "unit = 'шт'")));
        $this->assertNull($rules->objection($query('round(sum(quantity_pcs), 3)', "unit = 'шт'")));
    }

    public function test_all_movements_and_turnover_are_distinct_requests(): void
    {
        $query = new ValidatedSql("SELECT sum(issued_kg) FROM stock_movements WHERE document_kind != 'внутри магазина'", ['stock_movements'], [], 200);
        $this->assertNotNull((new QuestionConstraints('Расход по регистру всех движений'))->objection($query));
        $this->assertNull((new QuestionConstraints('Оборот без внутренних перемещений'))->objection($query));
        $positive = new QuestionConstraints('Категории с положительным превышением прихода над расходом');
        $this->assertNotNull($positive->objection($query));
        $this->assertNull($positive->objection(new ValidatedSql('SELECT category, sum(received_kg-issued_kg) AS diff FROM stock_movements GROUP BY category HAVING diff > 0', ['stock_movements'], [], 200)));
    }

    public function test_booked_surplus_is_not_silently_replaced_with_retail_documents(): void
    {
        $rules = new QuestionConstraints('Покажи сумму по документам оприходования излишков');
        $retail = new ValidatedSql('SELECT sum(amount) FROM retail_inbound_surplus', ['retail_inbound_surplus'], [], 200);
        $this->assertNotNull($rules->objection($retail));
        $this->assertNull($rules->objection(new ValidatedSql('SELECT sum(amount) FROM stock_surpluses', ['stock_surpluses'], [], 200)));
        $this->assertNull((new QuestionConstraints('Покажи оприходование излишков розницы'))->objection($retail));
    }

    public function test_warehouse_receipts_are_distinguished_from_other_stores(): void
    {
        $rules = new QuestionConstraints('Поступления по источникам от поставщиков и со складов');
        $this->assertNotNull($rules->objection(new ValidatedSql('SELECT is_from_supplier, count() FROM store_supplies GROUP BY is_from_supplier', ['store_supplies'], [], 200)));
        $this->assertNull($rules->objection(new ValidatedSql('SELECT is_from_supplier, from_store_number, count() FROM store_supplies GROUP BY is_from_supplier, from_store_number', ['store_supplies'], [], 200)));
    }

    public function test_a_single_ranking_cannot_expand_to_the_entire_catalogue(): void
    {
        $rules = new QuestionConstraints('Назови три категории с наибольшей суммой. Для каждой покажи сумму.');
        $this->assertNotNull($rules->missingMeasures(200, 3));
        $this->assertNull($rules->missingMeasures(3, 3));
        $this->assertNull((new QuestionConstraints('Три категории с наибольшей суммой в каждом магазине'))->missingMeasures(60, 3));
        $this->assertNull((new QuestionConstraints('Топ за 3 дня по видам операций'))->missingMeasures(10, 3));
    }

    public function test_a_previous_day_join_must_not_match_the_date_to_itself(): void
    {
        $rules = new QuestionConstraints('Сравни продажи с предыдущим календарным днём');
        $sql = 'SELECT d.date FROM daily AS d INNER JOIN daily AS p ON d.date = p.date';
        $this->assertNotNull($rules->objection(new ValidatedSql($sql, ['sales'], [], 200)));
        $this->assertNull($rules->objection(new ValidatedSql($sql.' + 1', ['sales'], [], 200)));
    }

    public function test_two_groups_cannot_replace_three_even_after_the_last_retry(): void
    {
        $this->validator = new FakeSqlValidator(views: ['inventory_counts']);
        $question = 'Раздели строки на три группы по сумме: ниже учёта, выше или равна';
        $bad = $this->reply('SELECT countIf(amount_diff < 0), countIf(amount_diff >= 0) FROM inventory_counts WHERE '.self::DATES);
        $executor = new FakeSqlExecutor;
        $run = $this->answer($question, new ScriptedLlm([$bad, $bad, $bad]), $executor);
        $this->assertSame(0, $executor->runs);
        $this->assertSame('parts', $run->problems[0]['kind']);
        $this->assertNull($run->result);
    }

    private function checked(ScriptedLlm $llm, FakeSqlExecutor $executor, string $question): SqlRun
    {
        $planner = new SqlPlanner($llm);
        $loop = new SqlRunLoop($planner, $this->validator, $executor, new FakeSqlCatalog, crossCheck: new CrossCheck($planner, $this->validator, $executor));

        return $this->finish($loop->run(new SqlPlanRequest($question, '2026-12-19', 'sales'), null));
    }

    public function test_the_composition_probe_names_what_a_substring_filter_caught(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND positionCaseInsensitiveUTF8(product_name, 'сыр') > 0";
        $composition = FakeSqlExecutor::result(['probe_category', 'probe_products', 'category_count', 'product_count'], ['String', 'UInt64', 'UInt64', 'UInt64'], [
            ['probe_category' => 'Сыры твёрдые', 'probe_products' => 40, 'category_count' => 2, 'product_count' => 45],
            ['probe_category' => 'Чипсы сырные', 'probe_products' => 5, 'category_count' => 2, 'product_count' => 45],
        ]);

        $run = $this->answer('Сколько продали сыра в ноябре?', new ScriptedLlm([$this->reply($sql)]), new FakeSqlExecutor([$this->revenue(), $composition]), ['сыр']);

        $this->assertCount(1, $run->notes);
        $this->assertStringContainsString('товаров: 45, категорий: 2 — «Сыры твёрдые» (40), «Чипсы сырные» (5)', $run->notes[0]);
    }

    public function test_the_composition_probe_is_silent_for_exact_categories(): void
    {
        $sql = 'SELECT sum(revenue) AS revenue FROM sales WHERE '.self::DATES." AND category = 'Масла подсолнечные'";
        $executor = new FakeSqlExecutor([$this->revenue()]);

        $run = $this->answer('Продажи подсолнечного масла за ноябрь', new ScriptedLlm([$this->reply($sql)]), $executor);

        $this->assertSame([], $run->notes);
        $this->assertSame(1, $executor->runs);
    }

    public function test_the_units_probe_names_the_other_unit_of_the_same_goods_separately(): void
    {
        $sql = 'SELECT round(sum(quantity_kg), 1) AS kilograms FROM sales WHERE '.self::DATES." AND category = 'Мандарин'";
        $units = FakeSqlExecutor::result(['probe_unit', 'probe_quantity', 'probe_revenue'], ['String', 'Float64', 'Float64'], [
            ['probe_unit' => 'кг', 'probe_quantity' => 84252.3, 'probe_revenue' => 1000000.5],
            ['probe_unit' => 'шт', 'probe_quantity' => 159, 'probe_revenue' => 5148.16],
        ]);
        $this->validator = new FakeSqlValidator(views: ['sales']);

        $run = $this->answer('Сколько килограммов мандаринов продали за ноябрь?', new ScriptedLlm([$this->reply($sql)]), new FakeSqlExecutor([FakeSqlExecutor::result(['kilograms'], ['Float64'], [['kilograms' => 84252.3]]), $units]));

        $this->assertCount(1, $run->notes);
        $this->assertStringContainsString('159 шт на 5'."\u{00A0}".'148,16 сомони', $run->notes[0]);
        $this->assertStringContainsString('выше только кг', $run->notes[0]);
        $this->assertStringNotContainsString('84', $run->notes[0], 'основная единица не повторяется');
    }
}

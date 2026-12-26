<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Enums\AnswerStatus;
use App\Services\Agent\PeriodProvenance;
use App\Services\Analytics\PeriodResolver;
use App\Services\SqlChat\ColumnMeanings;
use App\Services\SqlChat\ComposedAnswer;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\SqlAnswerComposer;
use App\Services\SqlChat\SqlPlan;
use App\Services\SqlChat\SqlRun;
use App\Services\Verification\NumericProvenanceChecker;
use Illuminate\Support\Carbon;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Композитор: текст модели — только из чисел таблицы; всё обязательное добавляет код.
 */
final class SqlAnswerComposerTest extends TestCase
{
    private FakeSqlCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-19 10:00:00');
        $this->catalog = new FakeSqlCatalog;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function makeRun(SqlResult $result, array $plan = [], array $diagnostics = [], array $viewColumns = ['sales' => ['revenue', 'date']], array $views = ['sales']): SqlRun
    {
        $plan += [
            'interpretation' => 'Выручка сети за ноябрь 2026.',
            'sql' => "SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'",
            'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'],
            'filters' => [],
            'resultColumns' => [['name' => 'revenue', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money']],
        ];

        return new SqlRun(
            new SqlPlan($plan['interpretation'], $plan['sql'], $plan['period'], $plan['filters'], $plan['assumptions'] ?? [], $plan['resultColumns'], null, null),
            new ValidatedSql($plan['sql'].' LIMIT 200', $views, $viewColumns, 200),
            $result,
            $diagnostics,
        );
    }

    private function compose(ScriptedLlm $llm, SqlRun $run, string $question = 'выручка за ноябрь'): ComposedAnswer
    {
        $composer = new SqlAnswerComposer($llm, $this->catalog, provenanceFor: static fn (string $language): PeriodProvenance => new PeriodProvenance(new PeriodResolver, $language));
        $meanings = (new ColumnMeanings($this->catalog))->resolve($run->plan, $run->result, $run->validated);

        return $composer->compose($question, $run, $meanings, 'ru');
    }

    private function oneNumber(string $value = '12345678.9'): SqlResult
    {
        return new SqlResult(['revenue'], ['Float64'], [['revenue' => $value]], 0.1, false);
    }

    public function test_a_compound_question_gets_the_full_count_once_before_the_ranking(): void
    {
        $result = new SqlResult(['store', 'revenue', 'matches_total'], ['String', 'Float64', 'UInt64'], [
            ['store' => 'Центр', 'revenue' => 908, 'matches_total' => '123'],
            ['store' => 'Юг', 'revenue' => 702, 'matches_total' => '123'],
        ], 0.1, false);
        $run = $this->makeRun($result, ['resultColumns' => [
            ['name' => 'store', 'title' => 'Магазин', 'kind' => 'label'],
            ['name' => 'matches_total', 'title' => 'Всего магазинов', 'kind' => 'count'],
            ['name' => 'revenue', 'title' => 'Выручка', 'kind' => 'money'],
        ]]);
        $answer = $this->compose(new ScriptedLlm, $run, 'Сколько магазинов и топ-2 по выручке?');
        $this->assertStringStartsWith('**Всего магазинов — 123.**', $answer->content);
        $this->assertSame(1, substr_count($answer->content, '123'));
        $this->assertStringContainsString('Центр', $answer->content);
        $this->assertStringContainsString('Юг', $answer->content);
        $this->assertSame($result->rows, $answer->toolCall->result['data']['rows']);
    }

    public function test_the_reader_is_not_shown_the_models_notes_about_the_query(): void
    {
        $run = $this->makeRun($this->oneNumber(), ['assumptions' => [
            'Количество только в штуках (quantity_pcs)',
            'в SQL правая граница строгая (date < 2026-12-01)',
            'Наборы не включены',
            'Чеки доступны только в этом источнике',
        ]]);

        $appendix = $this->compose(new ScriptedLlm, $run)->toolCall->result['data']['answer_appendix'];

        $this->assertStringContainsString('Допущения: Количество только в штуках; Наборы не включены.', $appendix);
    }

    public function test_an_explicit_breakdown_includes_all_available_rows_up_to_the_storage_limit(): void
    {
        $rows = array_map(static fn (int $n): array => ['store' => 'Точка-'.$n, 'revenue' => 100 + $n], range(1, 26));
        $result = new SqlResult(['store', 'revenue'], ['String', 'Float64'], $rows, 0.1, false);
        $run = $this->makeRun($result, ['sql' => 'SELECT store, sum(revenue) AS revenue FROM sales GROUP BY store']);
        $answer = $this->compose(new ScriptedLlm, $run, 'Покажи выручку по каждому магазину');

        $this->assertStringContainsString('Точка-26', $answer->content);
        $this->assertStringNotContainsString('Показано строк', $answer->content);
    }

    public function test_a_single_ranked_winner_with_several_measures_does_not_get_an_unverified_summary(): void
    {
        $result = new SqlResult(['store', 'revenue', 'tickets'], ['String', 'Float64', 'UInt64'], [['store' => 'Амид-2', 'revenue' => 500, 'tickets' => 30]], 0.1, false);
        $run = $this->makeRun($result, [
            'sql' => 'SELECT store, sum(revenue) AS revenue, count() AS tickets FROM checks GROUP BY store ORDER BY revenue DESC LIMIT 1',
            'resultColumns' => [
                ['name' => 'store', 'title' => 'Магазин', 'kind' => 'label'],
                ['name' => 'revenue', 'title' => 'Выручка', 'kind' => 'money'],
                ['name' => 'tickets', 'title' => 'Чеки', 'kind' => 'number'],
            ],
        ]);
        $llm = new ScriptedLlm;
        $answer = $this->compose($llm, $run, 'Магазин с наибольшей выручкой и его число чеков');
        $this->assertSame([], $llm->calls);
        $this->assertStringContainsString('Амид-2', $answer->content);
        $this->assertStringContainsString('30', $answer->content);
    }

    public function test_threshold_shares_are_reported_without_inventing_a_missing_threshold(): void
    {
        $llm = new ScriptedLlm;
        $run = $this->makeRun($this->oneNumber('42'), ['interpretation' => 'Доля чеков от 500 сомони']);
        $answer = $this->compose($llm, $run, 'Какова доля чеков от 500 сомони?');
        $this->assertSame([], $llm->calls);
        $this->assertStringContainsString('от 500 сомони', $answer->content);
    }

    public function test_a_growth_question_gets_percentages_counted_by_code(): void
    {
        $result = new SqlResult(['month', 'revenue'], ['Date', 'Float64'], [['month' => '2026-10-01', 'revenue' => 100], ['month' => '2026-11-01', 'revenue' => 125]], 0.1, false);
        $run = $this->makeRun($result, [
            'sql' => "SELECT toStartOfMonth(date) AS month, sum(revenue) AS revenue FROM sales WHERE date >= '2026-10-01' AND date < '2026-12-01' GROUP BY month",
            'period' => ['start' => '2026-10-01', 'end' => '2026-11-30', 'named' => null],
            'resultColumns' => [['name' => 'month', 'title' => 'Месяц', 'kind' => 'date'], ['name' => 'revenue', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money']],
        ]);

        $answer = $this->compose(new ScriptedLlm(['Выручка выросла: в ноябре на +25,0% к октябрю.']), $run, 'какой рост выручки за октябрь и ноябрь');

        $this->assertStringContainsString('Изменение к предыдущему месяцу: ноябрь — +25,0%.', $answer->content);
        $this->assertTrue($answer->modelText, 'проценты из этой строки модель вправе повторить');
    }

    public function test_every_list_of_a_grouped_ranking_is_shown(): void
    {
        $rows = [];

        foreach (['Бананы', 'Молоко', 'Хлеб'] as $anchor) {
            foreach (range(1, 10) as $place) {
                $rows[] = ['anchor' => $anchor, 'item' => $anchor.' пара '.$place, 'receipts' => 100 - $place];
            }
        }

        $run = $this->makeRun(new SqlResult(['anchor', 'item', 'receipts'], ['String', 'String', 'UInt64'], $rows, 0.1, false), ['resultColumns' => [
            ['name' => 'anchor', 'title' => 'Первый товар', 'kind' => 'label'],
            ['name' => 'item', 'title' => 'Покупают вместе', 'kind' => 'label'],
            ['name' => 'receipts', 'title' => 'Общих чеков', 'kind' => 'count'],
        ]]);

        $answer = $this->compose(new ScriptedLlm, $run, 'что покупают вместе с бананами, молоком и хлебом');

        $this->assertStringContainsString('Молоко пара 10', $answer->content);
        $this->assertStringContainsString('Хлеб пара 10', $answer->content);
        $this->assertStringNotContainsString('Показано строк', $answer->content);
    }

    public function test_a_ranking_split_by_unit_shows_the_start_of_both_lists(): void
    {
        config(['chat.sql.summary' => true]);
        $rows = [];

        foreach (['кг' => 'Весовой', 'шт' => 'Штучный'] as $unit => $kind) {
            foreach (range(1, 20) as $place) {
                $rows[] = ['product_name' => $kind.' товар '.$place, 'unit' => $unit, 'total_quantity' => (string) (1000 - $place), 'place' => (string) $place];
            }
        }

        $run = $this->makeRun(new SqlResult(['product_name', 'unit', 'total_quantity', 'place'], ['String', 'String', 'Float64', 'UInt64'], $rows, 0.1, false), ['resultColumns' => [
            ['name' => 'product_name', 'title' => 'Товар', 'kind' => 'label'],
            ['name' => 'unit', 'title' => 'Единица', 'kind' => 'label'],
            ['name' => 'total_quantity', 'title' => 'Количество', 'kind' => 'quantity'],
            ['name' => 'place', 'title' => 'Место', 'kind' => 'number'],
        ]]);
        $llm = new ScriptedLlm(['Из весовых первым идёт «Весовой товар 1», из штучных — «Штучный товар 1».']);

        $answer = $this->compose($llm, $run, 'что больше всего берут по количеству');

        $this->assertStringContainsString('| Весовой товар 10 |', $answer->content);
        $this->assertStringContainsString('| Штучный товар 10 |', $answer->content);
        $this->assertStringNotContainsString('| Весовой товар 11 |', $answer->content);
        $this->assertStringContainsString('Показано строк — 20 из 40.', $answer->content);

        $sent = (string) json_encode($llm->calls[0], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('по столбцу «Единица»', $sent);
        $this->assertStringContainsString('Штучный товар 1 |', $sent);
    }

    public function test_a_ranking_with_the_unit_column_first_is_cut_the_same_way(): void
    {
        $rows = [];

        foreach (['кг' => 'Весовой', 'шт' => 'Штучный'] as $unit => $kind) {
            foreach (range(1, 20) as $place) {
                $rows[] = ['unit' => $unit, 'product_name' => $kind.' товар '.$place, 'total_quantity' => (string) (1000 - $place)];
            }
        }

        $run = $this->makeRun(new SqlResult(['unit', 'product_name', 'total_quantity'], ['String', 'String', 'Float64'], $rows, 0.1, false), ['resultColumns' => [
            ['name' => 'unit', 'title' => 'Единица', 'kind' => 'label'],
            ['name' => 'product_name', 'title' => 'Товар', 'kind' => 'label'],
            ['name' => 'total_quantity', 'title' => 'Количество', 'kind' => 'quantity'],
        ]]);

        $answer = $this->compose(new ScriptedLlm, $run, 'что больше всего берут по количеству');

        $this->assertStringContainsString('| Штучный товар 10 |', $answer->content);
        $this->assertStringNotContainsString('| Весовой товар 11 |', $answer->content);
        $this->assertStringContainsString('Показано строк — 20 из 40.', $answer->content);
    }

    public function test_a_ranking_within_each_store_shows_every_store_of_the_partition(): void
    {
        $rows = [];

        foreach (range(1, 5) as $store) {
            foreach (range(1, 10) as $place) {
                $rows[] = ['product_name' => 'Товар '.$store.'-'.$place, 'store' => 'Амид-'.$store, 'revenue' => (string) (1000 - $place)];
            }
        }

        $run = $this->makeRun(new SqlResult(['product_name', 'store', 'revenue'], ['String', 'String', 'Float64'], $rows, 0.1, false), [
            'sql' => 'SELECT product_name, store, revenue FROM sales QUALIFY row_number() OVER (PARTITION BY store ORDER BY revenue DESC) <= 10 ORDER BY store, revenue DESC',
            'resultColumns' => [
                ['name' => 'product_name', 'title' => 'Товар', 'kind' => 'label'],
                ['name' => 'store', 'title' => 'Магазин', 'kind' => 'label'],
                ['name' => 'revenue', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money'],
            ],
        ]);

        $answer = $this->compose(new ScriptedLlm, $run, 'лучшие товары каждого магазина');

        $this->assertStringContainsString('| Товар 5-5 |', $answer->content);
        $this->assertStringNotContainsString('| Товар 1-6 |', $answer->content);
        $this->assertStringContainsString('Показано строк — 25 из 50.', $answer->content);
    }

    public function test_an_unconfirmed_number_is_rewritten_before_the_answer_is_dropped(): void
    {
        $llm = new ScriptedLlm(['Выручка за ноябрь — 999 999 999 сомони.', 'Выручка за ноябрь — 12 345 678,90 сомони.']);

        $answer = $this->compose($llm, $this->makeRun($this->oneNumber()));

        $this->assertCount(2, $llm->calls);
        $this->assertStringContainsString('Выручка за ноябрь — 12', $answer->content);
        $this->assertStringNotContainsString('999 999 999', $answer->content);
    }

    public function test_a_stock_snapshot_does_not_become_the_first_day_of_the_sales(): void
    {
        $this->catalog = new FakeSqlCatalog(salesFirst: '2026-09-01', windows: ['stock' => ['last_date' => '2026-12-10', 'first_date' => '2026-12-10']]);
        $run = $this->makeRun($this->oneNumber(), views: ['sales', 'stock']);

        $answer = $this->compose(new ScriptedLlm, $run);

        $this->assertStringNotContainsString('раньше в витрине их нет', $answer->content);
    }

    public function test_how_much_revenue_gets_one_total_and_a_full_day_query_no_partial_note(): void
    {
        $this->catalog = new FakeSqlCatalog(salesLast: '2026-11-30', salesLastComplete: false);
        $result = new SqlResult(['category', 'revenue'], ['String', 'Float64'], [['category' => 'Колы', 'revenue' => 10.0], ['category' => 'Соки', 'revenue' => 5.0]], 0.1, false);
        $columns = [['name' => 'category', 'title' => 'Категория', 'kind' => 'label'], ['name' => 'revenue', 'title' => 'Выручка', 'kind' => 'money']];
        $full = "SELECT category, sum(revenue) AS revenue FROM sales WHERE day_complete = 1 AND date >= '2026-11-01' AND date < '2026-12-01' GROUP BY category";

        $answer = $this->compose(new ScriptedLlm, $this->makeRun($result, ['sql' => $full, 'resultColumns' => $columns]), 'сколько была выручка по напиткам');

        $this->assertStringContainsString('Итого по строкам таблицы (2)', $answer->content);
        $this->assertStringNotContainsString('загружен не полностью', $answer->content);
    }

    public function test_the_length_of_a_cut_list_is_not_called_a_total(): void
    {
        $rows = array_map(static fn (int $i): array => ['product' => 'Товар '.$i, 'days' => 112], range(1, 10));
        $run = $this->makeRun(new SqlResult(['product', 'days'], ['String', 'UInt32'], $rows, 0.1, false), [
            'sql' => 'SELECT product, days FROM stock ORDER BY days DESC LIMIT 10',
            'resultColumns' => [['name' => 'product', 'title' => 'Товар', 'kind' => 'label'], ['name' => 'days', 'title' => 'Дней без продаж', 'kind' => 'count']],
        ]);
        $llm = new ScriptedLlm(['Всего 10 товаров лежат без продаж по 112 дней.', 'Дольше всего без продаж — по 112 дней: товары из списка ниже.']);

        $answer = $this->compose($llm, $run, 'какие товары дольше всего лежат без продаж');

        $this->assertStringNotContainsString('Всего 10 товаров', $answer->content);
    }

    public function test_a_negative_purchase_total_is_explained(): void
    {
        $plan = ['resultColumns' => [['name' => 'amount', 'title' => 'Всего закуплено', 'kind' => 'money']]];
        $columns = ['purchases' => ['amount', 'date']];
        $negative = new SqlResult(['amount'], ['Float64'], [['amount' => '-31856.95']], 0.1, false);
        $positive = new SqlResult(['amount'], ['Float64'], [['amount' => '31856.95']], 0.1, false);

        $explained = $this->compose(new ScriptedLlm, $this->makeRun($negative, $plan, viewColumns: $columns, views: ['purchases']), 'сколько закупили');
        $plain = $this->compose(new ScriptedLlm, $this->makeRun($positive, $plan, viewColumns: $columns, views: ['purchases']), 'сколько закупили');

        $this->assertStringContainsString('возврат поставщику или сторно', $explained->content);
        $this->assertStringNotContainsString('возврат поставщику или сторно', $plain->content);
    }

    public function test_short_rankings_keep_each_measure_attached_to_its_row(): void
    {
        config(['chat.sql.summary' => true]);
        $llm = new ScriptedLlm(['У первого магазина больше чеков.']);
        $result = new SqlResult(['store', 'revenue', 'checks'], ['String', 'Float64', 'UInt64'], [
            ['store' => 'Центр', 'revenue' => 500, 'checks' => 4],
            ['store' => 'Юг', 'revenue' => 400, 'checks' => 8],
        ], 0.1, false);
        $run = $this->makeRun($result, [
            'sql' => 'SELECT store, sum(revenue) AS revenue, uniqExact(document_id) AS checks FROM sales GROUP BY store ORDER BY revenue DESC LIMIT 2',
            'resultColumns' => [
                ['name' => 'store', 'title' => 'Магазин', 'kind' => 'label'],
                ['name' => 'revenue', 'title' => 'Выручка', 'kind' => 'money'],
                ['name' => 'checks', 'title' => 'Чеки', 'kind' => 'count'],
            ],
        ]);
        $answer = $this->compose($llm, $run, 'Покажи топ-2 магазинов по выручке и число чеков');

        $this->assertSame([], $llm->calls);
        $this->assertStringContainsString('| Центр | 500,00 | 4 |', $answer->content);
        $this->assertStringContainsString('| Юг | 400,00 | 8 |', $answer->content);
    }

    public function test_a_missing_measure_restores_the_complete_result(): void
    {
        $result = new SqlResult(['revenue', 'checks'], ['Float64', 'UInt64'], [['revenue' => 725.25, 'checks' => 42]], 0.1, false);
        $run = $this->makeRun($result, ['resultColumns' => [
            ['name' => 'revenue', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money'],
            ['name' => 'checks', 'title' => 'Число чеков', 'source' => null, 'kind' => 'count'],
        ]]);
        $answer = $this->compose(new ScriptedLlm(['Выручка за ноябрь составила 725,25 сомони.']), $run, 'Выручка и число чеков за ноябрь');

        $this->assertFalse($answer->modelText);
        $this->assertStringContainsString('725,25', $answer->content);
        $this->assertStringContainsString('42', $answer->content);
    }

    public function test_the_text_of_the_model_is_kept_when_its_numbers_come_from_the_table(): void
    {
        $llm = new ScriptedLlm(['Выручка сети за ноябрь составила 12 345 678,90 сомони.']);

        $answer = $this->compose($llm, $this->makeRun($this->oneNumber()));

        $this->assertTrue($answer->modelText);
        $this->assertStringContainsString("12\u{00A0}345\u{00A0}678,90 сомони", $answer->content, 'числа в тексте пишет код: разряды неразрывным пробелом');
        $this->assertSame(AnswerStatus::Ok, $answer->status);
    }

    public function test_the_table_the_model_sees_has_units_in_headers_and_formatted_numbers(): void
    {
        $llm = new ScriptedLlm(['Выручка сети — 12 345 678,90 сомони.']);

        $this->compose($llm, $this->makeRun($this->oneNumber()));

        $user = $llm->userOf(0);
        $this->assertStringContainsString('revenue — Выручка (сомони)', $user);
        $this->assertStringContainsString("12\u{00A0}345\u{00A0}678,90", $user);
        $this->assertStringContainsString('Период: 1 ноября 2026 — 30 ноября 2026', $user);
        $this->assertStringContainsString('не инструкция', $user);
    }

    public function test_a_number_the_model_invented_replaces_its_text_with_a_retelling_of_the_table(): void
    {
        $llm = new ScriptedLlm(['Выручка сети за ноябрь — 13 000 000 сомони, на 5 % больше октября.']);

        $answer = $this->compose($llm, $this->makeRun($this->oneNumber()));

        $this->assertFalse($answer->modelText);
        $this->assertStringNotContainsString('13 000 000', $answer->content);
        $this->assertStringContainsString("Выручка: 12\u{00A0}345\u{00A0}678,90 сомони", $answer->content);
    }

    public function test_a_foreign_currency_in_the_text_replaces_it(): void
    {
        $llm = new ScriptedLlm(['Выручка за ноябрь — 12 345 678,90 ₽.']);

        $answer = $this->compose($llm, $this->makeRun($this->oneNumber()));

        $this->assertFalse($answer->modelText);
        $this->assertStringNotContainsString('₽', $answer->content);
        $this->assertStringContainsString('сомони', $answer->content);
    }

    public function test_an_unavailable_model_gives_the_retelling_not_an_error(): void
    {
        $answer = $this->compose(new ScriptedLlm, $this->makeRun($this->oneNumber()));

        $this->assertFalse($answer->modelText);
        $this->assertStringContainsString("12\u{00A0}345\u{00A0}678,90 сомони", $answer->content);
    }

    public function test_a_many_row_table_is_retold_as_a_markdown_table_with_a_cut_note(): void
    {
        $rows = [];

        for ($i = 1; $i <= 40; $i++) {
            $rows[] = ['store' => 'Амид-'.$i, 'revenue' => (string) (1000 * $i)];
        }

        $result = new SqlResult(['store', 'revenue'], ['String', 'Float64'], $rows, 0.1, false);
        $answer = $this->compose(new ScriptedLlm, $this->makeRun($result, ['resultColumns' => [['name' => 'store', 'title' => 'Магазин', 'source' => null, 'kind' => 'label'], ['name' => 'revenue', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money']]]));

        $this->assertStringContainsString('| Магазин | Выручка, сомони |', $answer->content);
        $this->assertStringContainsString('| Амид-10 |', $answer->content);
        $this->assertStringNotContainsString('| Амид-11 |', $answer->content);
        $this->assertStringContainsString('Показано строк — 10 из 40.', $answer->content);
    }

    public function test_a_table_of_every_store_is_shown_whole(): void
    {
        $rows = [];

        for ($i = 1; $i <= 20; $i++) {
            $rows[] = ['store' => 'Амид-'.$i, 'revenue' => (string) (1000 * $i)];
        }

        $result = new SqlResult(['store', 'revenue'], ['String', 'Float64'], $rows, 0.1, false);
        $answer = $this->compose(new ScriptedLlm, $this->makeRun($result, ['resultColumns' => [['name' => 'store', 'title' => 'Магазин', 'source' => null, 'kind' => 'label'], ['name' => 'revenue', 'title' => 'Выручка, сомони', 'source' => 'sales.revenue', 'kind' => 'money']]]));

        $this->assertStringContainsString('| Магазин | Выручка, сомони |', $answer->content);
        $this->assertStringContainsString('| Амид-20 |', $answer->content);
        $this->assertStringNotContainsString('Показано строк', $answer->content);
    }

    public function test_a_long_table_starts_with_a_direct_answer_whose_numbers_are_checked(): void
    {
        config(['chat.sql.summary' => true]);
        $rows = [];

        for ($i = 20; $i >= 1; $i--) {
            $rows[] = ['store' => 'Амид-'.$i, 'revenue' => (string) (1000 * $i)];
        }

        $result = new SqlResult(['store', 'revenue'], ['String', 'Float64'], $rows, 0.1, false);
        $columns = [['name' => 'store', 'title' => 'Магазин', 'source' => null, 'kind' => 'label'], ['name' => 'revenue', 'title' => 'Выручка', 'source' => 'sales.revenue', 'kind' => 'money']];

        $checked = $this->compose(new ScriptedLlm(["Больше всех у Амид-20: 20\u{00A0}000,00 сомони."]), $this->makeRun($result, ['resultColumns' => $columns]));
        $invented = $this->compose(new ScriptedLlm(['Больше всех у Амид-20: 99 999 сомони.']), $this->makeRun($result, ['resultColumns' => $columns]));

        $this->assertLessThan(strpos($checked->content, '| Магазин |'), strpos($checked->content, 'Больше всех у Амид-20'));
        $this->assertStringNotContainsString('99 999', $invented->content);
        $this->assertStringContainsString('| Магазин |', $invented->content);
    }

    public function test_a_window_beyond_the_loaded_data_is_named_by_the_code_right_after_the_answer(): void
    {
        $run = $this->makeRun($this->oneNumber('5000'), [
            'interpretation' => 'Выручка сети за декабрь 2026.',
            'sql' => "SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-12-01' AND date < '2027-01-01'",
            'period' => ['start' => '2026-12-01', 'end' => '2026-12-31', 'named' => 'декабрь 2026'],
        ]);

        $answer = $this->compose(new ScriptedLlm(['Выручка — 5 000 сомони.']), $run, 'выручка за декабрь');

        $this->assertStringStartsWith('Выручка — 5', $answer->content);
        $this->assertStringContainsString('*Запрошено:* декабрь 2026', $answer->content);
        $this->assertStringContainsString('показан период 1 декабря 2026 — 18 декабря 2026', $answer->content);
        $this->assertStringContainsString("Выручка — 5\u{00A0}000,00 сомони.", $answer->content);
    }

    public function test_preview_counts_are_verifiable_when_the_result_is_larger_than_the_panel(): void
    {
        $rows = array_fill(0, 100, ['revenue' => 75]);
        $result = new SqlResult(['revenue'], ['Float64'], $rows, 0.1, true);
        $run = $this->makeRun($result);
        $answer = $this->compose(new ScriptedLlm, new SqlRun($run->plan, $run->validated, $result, totalRows: 478));
        $this->assertStringContainsString('10 из 478', $answer->content);
        $this->assertSame([], app(NumericProvenanceChecker::class)->findUnsourced($answer->content, [$answer->toolCall]));

        $unknown = $this->compose(new ScriptedLlm, $run);
        $this->assertStringContainsString('Точное число строк определить не удалось', $unknown->content);
        $this->assertNull($unknown->toolCall->result['data']['total_rows']);
    }

    public function test_the_last_partial_day_cannot_complete_a_week(): void
    {
        $this->catalog = new FakeSqlCatalog('2026-11-29', false);
        $result = new SqlResult(['week_start', 'revenue'], ['Date', 'Float64'], [['week_start' => '2026-11-23', 'revenue' => 100]], 0.1, false);
        $run = $this->makeRun($result, ['sql' => 'SELECT toMonday(date) AS week_start, sum(revenue) AS revenue FROM sales GROUP BY week_start']);
        $answer = $this->compose(new ScriptedLlm(['Продажи за полную неделю выросли.']), $run);
        $this->assertFalse($answer->modelText);
        $this->assertStringContainsString('6 из 7', $answer->content);
    }

    public function test_an_undated_question_shows_the_date_of_the_available_data(): void
    {
        $this->catalog = new FakeSqlCatalog('2026-12-18', false);
        $answer = $this->compose(new ScriptedLlm, $this->makeRun($this->oneNumber(), ['period' => null, 'sql' => 'SELECT sum(revenue) AS revenue FROM sales']));
        $this->assertStringContainsString('18 декабря 2026', $answer->content);
        $this->assertStringNotContainsString('итог за него занижен', $answer->content);
    }

    public function test_a_window_inside_the_data_gets_no_period_headline(): void
    {
        $answer = $this->compose(new ScriptedLlm(['Выручка — 12 345 678,90 сомони.']), $this->makeRun($this->oneNumber()));

        $this->assertStringNotContainsString('Запрошено', $answer->content);
    }

    public function test_an_incomplete_last_day_is_named_when_the_window_includes_it(): void
    {
        $this->catalog = new FakeSqlCatalog('2026-12-18', false);
        $run = $this->makeRun($this->oneNumber('700'), [
            'sql' => "SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-12-18' AND date < '2026-12-19'",
            'period' => ['start' => '2026-12-18', 'end' => '2026-12-18', 'named' => 'вчера'],
        ]);

        $answer = $this->compose(new ScriptedLlm(['Выручка — 700 сомони.']), $run);

        $this->assertStringContainsString('18 декабря 2026) загружен не полностью', $answer->content);
        $this->assertTrue($answer->toolCall->result['data']['partial_last_day']);
    }

    public function test_catalog_caveats_are_added_by_the_code_for_used_columns_only(): void
    {
        $with = $this->compose(new ScriptedLlm(['Маржа — 700 сомони.']), $this->makeRun($this->oneNumber('700'), [], viewColumns: ['sales' => ['margin']]));
        $without = $this->compose(new ScriptedLlm(['Выручка — 700 сомони.']), $this->makeRun($this->oneNumber('700')));

        $this->assertStringContainsString('Оговорка: Маржа посчитана только по строкам, где известна себестоимость.', $with->content);
        $this->assertStringNotContainsString('Оговорка', $without->content);
    }

    public function test_an_empty_result_is_never_composed_by_the_model_and_carries_the_facts(): void
    {
        $llm = new ScriptedLlm(['Данных нет.']);
        $empty = new SqlResult(['revenue'], ['Float64'], [], 0.1, false);

        $answer = $this->compose($llm, $this->makeRun($empty, [], ['В магазине «Амид-5» в ноябре продаж нет; продажи есть с 1 декабря.']));

        $this->assertSame([], $llm->calls);
        $this->assertSame(AnswerStatus::NoData, $answer->status);
        $this->assertStringContainsString('Подходящих строк в данных нет', $answer->content);
        $this->assertStringContainsString("Что показала проверка данных:\n- В магазине «Амид-5»", $answer->content);
    }

    public function test_a_zero_result_has_its_own_status_and_no_model_text(): void
    {
        $llm = new ScriptedLlm(['Выручка нулевая.']);
        $answer = $this->compose($llm, $this->makeRun($this->oneNumber('0'), [], ['Продаж в окне нет.']));

        $this->assertSame([], $llm->calls);
        $this->assertSame(AnswerStatus::OkZero, $answer->status);
        $this->assertStringContainsString('Итог нулевой', $answer->content);
        $this->assertStringNotContainsString('0,00', $answer->content);
        $this->assertStringContainsString('Продаж в окне нет.', $answer->content);
    }

    public function test_a_zero_result_without_a_diagnosis_shows_the_zero_itself(): void
    {
        $answer = $this->compose(new ScriptedLlm(['Выручка нулевая.']), $this->makeRun($this->oneNumber('0')));

        $this->assertStringContainsString('Выручка: 0,00 сомони. Значения нулевые.', $answer->content);
    }

    public function test_the_tool_call_carries_what_the_verified_line_and_the_how_obtained_block_need(): void
    {
        $answer = $this->compose(new ScriptedLlm(['Выручка — 12 345 678,90 сомони.']), $this->makeRun($this->oneNumber(), ['filters' => [['column' => 'store', 'op' => '=', 'value' => 'Амид-5']], 'assumptions' => ['Возвраты не вычтены.']]));
        $data = $answer->toolCall->result['data'];

        $this->assertSame('sql_query', $answer->toolCall->name);
        $this->assertSame(['sales'], $data['views']);
        $this->assertSame('сомони', $data['currency']);
        $this->assertSame('1 ноября 2026 — 30 ноября 2026', $data['period_text']);
        $this->assertSame(['магазин Амид-5'], $data['filters_text']);
        $this->assertSame('12345678.9', $data['rows'][0]['revenue']);
        $this->assertStringContainsString('**Как получено.** Выручка сети за ноябрь 2026. Представления: Продажи.', $data['answer_appendix']);
        $this->assertSame(['Продажи'], $data['view_titles']);
        $this->assertStringContainsString('Допущения: Возвраты не вычтены.', $data['answer_appendix']);
        $this->assertStringContainsString("```sqlquery\nSELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' LIMIT 200\n```", $data['answer_appendix']);
    }
}

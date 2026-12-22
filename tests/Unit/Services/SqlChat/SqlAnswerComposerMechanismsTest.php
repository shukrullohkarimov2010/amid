<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\Agent\PeriodProvenance;
use App\Services\Analytics\PeriodResolver;
use App\Services\SqlChat\ColumnMeanings;
use App\Services\SqlChat\ComposedAnswer;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\SqlAnswerComposer;
use App\Services\SqlChat\SqlPlan;
use App\Services\SqlChat\SqlRun;
use Illuminate\Support\Carbon;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Что композитор делает кодом, не доверяя тексту модели: чужие числа и SQL в тексте, потеря строк короткой таблицы,
 * допущения первой строкой, неполные недели, части вопроса с разными периодами, база сравнения, оговорка о себестоимости.
 */
final class SqlAnswerComposerMechanismsTest extends TestCase
{
    private FakeSqlCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-19 10:00:00');
        $this->catalog = new FakeSqlCatalog('2026-12-10', true, '2026-09-07');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  list<array{name: string, source: string|null, kind: string|null, title: string|null}>  $columns
     * @param  array<string, mixed>  $plan  поля SqlPlan, которые нужно задать
     * @param  array<string, mixed>  $run  поля SqlRun, которые нужно задать
     */
    private function composed(ScriptedLlm $llm, SqlResult $result, array $columns, array $plan = [], array $run = [], string $question = 'выручка за ноябрь'): ComposedAnswer
    {
        $sql = $plan['sql'] ?? "SELECT sum(revenue) AS revenue FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'";
        $period = array_key_exists('period', $plan) ? $plan['period'] : ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'];
        $sqlPlan = new SqlPlan(
            interpretation: $plan['interpretation'] ?? 'Выручка сети за ноябрь 2026.',
            sql: $sql,
            period: $period,
            filters: [],
            assumptions: [],
            resultColumns: $columns,
            clarification: null,
            refusal: null,
            periodAssumed: $plan['periodAssumed'] ?? false,
            lead: $plan['lead'] ?? null,
            comparison: $plan['comparison'] ?? null,
            parts: $plan['parts'] ?? [],
        );
        $sqlRun = new SqlRun($sqlPlan, new ValidatedSql($sql.' LIMIT 200', ['sales'], ['sales' => ['revenue', 'date']], 200), $result, ...$run);
        $composer = new SqlAnswerComposer($llm, $this->catalog, provenanceFor: static fn (string $language): PeriodProvenance => new PeriodProvenance(new PeriodResolver, $language));
        $meanings = (new ColumnMeanings($this->catalog))->resolve($sqlPlan, $result, $sqlRun->validated);

        return $composer->compose($question, $sqlRun, $meanings, 'ru');
    }

    /**
     * @return list<array{name: string, source: string|null, kind: string|null, title: string|null}>
     */
    private function storeColumns(): array
    {
        return [
            ['name' => 'store', 'source' => null, 'kind' => 'label', 'title' => 'Магазин'],
            ['name' => 'revenue', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Выручка'],
        ];
    }

    /**
     * @param  list<string>  $stores
     */
    private function storeResult(array $stores, int $step = 1000): SqlResult
    {
        $rows = [];

        foreach ($stores as $index => $store) {
            $rows[] = ['store' => $store, 'revenue' => (string) (($index + 1) * $step)];
        }

        return new SqlResult(['store', 'revenue'], ['String', 'Float64'], $rows, 0.1, false);
    }

    public function test_sql_fragments_in_the_text_replace_it_with_the_table(): void
    {
        $result = $this->storeResult(['Амид-1', 'Амид-2']);

        foreach (["Выручка по условию product_name LIKE '%сыр%': Амид-1 — 1 000 сомони, Амид-2 — 2 000 сомони.", 'Условие WHERE date >= 2026-11-01: Амид-1 1 000 сомони, Амид-2 2 000 сомони.', 'Проверено по lower(store): Амид-1 — 1 000 сомони, Амид-2 — 2 000 сомони.'] as $text) {
            $answer = $this->composed(new ScriptedLlm([$text]), $result, $this->storeColumns());

            $this->assertFalse($answer->modelText, $text);
            $this->assertStringContainsString('| Амид-2 |', $answer->content);
        }
    }

    public function test_a_short_table_must_be_named_in_full_or_the_code_lists_every_row(): void
    {
        $result = $this->storeResult(['Магазин Амид-1', 'Магазин Амид-2', 'Магазин Амид-3']);
        $lost = $this->composed(new ScriptedLlm(['Лидер — Амид-3, 3 000,00 сомони.']), $result, $this->storeColumns());
        $all = $this->composed(new ScriptedLlm(['Амид-1 — 1 000,00 сомони, Амид-2 — 2 000,00 сомони, Амид-3 — 3 000,00 сомони.']), $result, $this->storeColumns());

        $this->assertFalse($lost->modelText);
        $this->assertStringContainsString('| Магазин Амид-1 |', $lost->content);
        $this->assertTrue($all->modelText);
    }

    public function test_a_long_table_is_retold_by_the_first_ten_and_the_rest_counted_from_the_real_total(): void
    {
        $stores = array_map(static fn (int $n): string => 'Магазин Амид-'.$n, range(1, 12));
        $answer = $this->composed(new ScriptedLlm, $this->storeResult($stores), $this->storeColumns(), run: ['totalRows' => 45]);

        $this->assertStringContainsString('| Магазин Амид-10 |', $answer->content);
        $this->assertStringNotContainsString('| Магазин Амид-11 |', $answer->content);
        $this->assertStringContainsString('Показано строк — 10 из 45', $answer->content, 'число строк берётся из полного COUNT, а не из превью');
    }

    public function test_a_percent_the_model_rounded_differently_is_rejected_and_a_matching_one_is_written_by_the_code(): void
    {
        $result = new SqlResult(['share_percent'], ['Float64'], [['share_percent' => '2.01']], 0.1, false);
        $columns = [['name' => 'share_percent', 'source' => null, 'kind' => 'percent', 'title' => 'Доля, %']];

        $wrong = $this->composed(new ScriptedLlm(['Доля магазина — 2,00 %.']), $result, $columns, question: 'какая доля');
        $right = $this->composed(new ScriptedLlm(['Доля магазина — 2,01 %.']), $result, $columns, question: 'какая доля');
        $rounded = $this->composed(new ScriptedLlm(['Доля магазина — около 2,0 %.']), $result, $columns, question: 'какая доля');

        $this->assertFalse($wrong->modelText);
        $this->assertTrue($right->modelText);
        $this->assertTrue($rounded->modelText);
        $this->assertStringContainsString('2,01', $rounded->content, 'число с лишним округлением переписано кодом по таблице');
    }

    public function test_a_count_with_a_unit_word_must_come_from_the_right_column_or_the_real_total(): void
    {
        $result = new SqlResult(['days_with_sales', 'orders'], ['UInt32', 'UInt32'], [['days_with_sales' => 16, 'orders' => 30]], 0.1, false);
        $columns = [
            ['name' => 'days_with_sales', 'source' => null, 'kind' => 'count', 'title' => 'Дней с продажами'],
            ['name' => 'orders', 'source' => null, 'kind' => 'count', 'title' => 'Чеков'],
        ];

        $wrong = $this->composed(new ScriptedLlm(['Продажи были 30 дней, чеков 30.']), $result, $columns, question: 'сколько дней продавали');
        $right = $this->composed(new ScriptedLlm(['Продажи были 16 дней, чеков 30.']), $result, $columns, question: 'сколько дней продавали');

        $this->assertFalse($wrong->modelText);
        $this->assertTrue($right->modelText);
    }

    public function test_the_comparison_base_and_direction_are_named_by_the_code(): void
    {
        $result = new SqlResult(['change_percent'], ['Float64'], [['change_percent' => '-4.7']], 0.1, false);
        $columns = [['name' => 'change_percent', 'source' => null, 'kind' => 'percent', 'title' => 'Изменение, %']];

        $answer = $this->composed(new ScriptedLlm(['Изменение составило −4,70 %.']), $result, $columns, ['comparison' => ['base' => 'октябрь 2026', 'current' => 'ноябрь 2026']], question: 'на сколько изменилась выручка');

        $this->assertStringContainsString('База сравнения — октябрь 2026; сравнивается ноябрь 2026.', $answer->content);
        $this->assertStringContainsString('рост — со знаком плюс, снижение — со знаком минус', $answer->content);
    }

    public function test_the_default_period_and_the_first_loaded_day_are_said_by_the_code_after_the_answer(): void
    {
        $result = new SqlResult(['revenue'], ['Float64'], [['revenue' => '5000']], 0.1, false);
        $columns = [['name' => 'revenue', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Выручка']];

        $assumed = $this->composed(new ScriptedLlm(['Выручка — 5 000 сомони.']), $result, $columns, ['periodAssumed' => true, 'period' => ['start' => '2026-11-11', 'end' => '2026-12-10', 'named' => null]], question: 'какая выручка');
        $september = $this->composed(new ScriptedLlm(['Выручка — 5 000 сомони.']), $result, $columns, ['period' => ['start' => '2026-09-01', 'end' => '2026-09-30', 'named' => 'сентябрь 2026']], question: 'выручка за сентябрь');

        $this->assertStringStartsWith('Выручка — 5', $assumed->content);
        $this->assertStringContainsString('Период в вопросе не назван: беру 11 ноября 2026 — 10 декабря 2026.', $assumed->content);
        $this->assertStringContainsString('есть только с 7 сентября 2026', $september->content);
    }

    public function test_a_part_whose_own_window_has_no_data_is_named_and_a_part_with_the_whole_window_is_not_repeated(): void
    {
        $result = new SqlResult(['revenue_yesterday', 'revenue_week'], ['Float64', 'Float64'], [['revenue_yesterday' => '0', 'revenue_week' => '900']], 0.1, false);
        $columns = [
            ['name' => 'revenue_yesterday', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Вчера'],
            ['name' => 'revenue_week', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'За неделю'],
        ];
        $parts = [
            ['what' => 'вчера', 'column' => 'revenue_yesterday', 'period' => ['start' => '2026-12-18', 'end' => '2026-12-18']],
            ['what' => 'эта неделя', 'column' => 'revenue_week', 'period' => ['start' => '2026-12-07', 'end' => '2026-12-13']],
        ];

        $answer = $this->composed(new ScriptedLlm(['За неделю — 900 сомони.']), $result, $columns, ['parts' => $parts, 'period' => ['start' => '2026-12-07', 'end' => '2026-12-18', 'named' => null]], question: 'вчера и за эту неделю');

        $this->assertStringContainsString('«вчера» (18 декабря 2026): данных нет, последние данные — за 10 декабря 2026.', $answer->content);
        $this->assertStringContainsString('«эта неделя» (7 декабря 2026 — 13 декабря 2026): данные есть только по 10 декабря 2026.', $answer->content);
    }

    public function test_the_model_lead_is_shown_only_when_it_carries_no_new_numbers(): void
    {
        $result = new SqlResult(['revenue'], ['Float64'], [['revenue' => '5000']], 0.1, false);
        $columns = [['name' => 'revenue', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Выручка']];

        $plain = $this->composed(new ScriptedLlm(['Выручка — 5 000 сомони.']), $result, $columns, ['lead' => 'Показываю все фасовки кукурузы отдельно.']);
        $invented = $this->composed(new ScriptedLlm(['Выручка — 5 000 сомони.']), $result, $columns, ['lead' => 'Рост к прошлому году составил 17 %.']);
        $sqlish = $this->composed(new ScriptedLlm(['Выручка — 5 000 сомони.']), $result, $columns, ['lead' => "Взято product_name LIKE '%кукуруз%'."]);

        $this->assertStringStartsWith('Выручка — 5', $plain->content);
        $this->assertStringContainsString('Показываю все фасовки кукурузы отдельно.', $plain->content);
        $this->assertStringNotContainsString('17 %', $invented->content);
        $this->assertStringNotContainsString('LIKE', $sqlish->content);
    }

    public function test_the_edge_weeks_of_a_weekly_series_are_named_with_their_real_number_of_days(): void
    {
        $rows = [
            ['week_start' => '2026-11-30', 'total_revenue' => '700'],
            ['week_start' => '2026-12-07', 'total_revenue' => '300'],
        ];
        $result = new SqlResult(['week_start', 'total_revenue'], ['Date', 'Float64'], $rows, 0.1, false);
        $columns = [['name' => 'week_start', 'source' => null, 'kind' => 'date', 'title' => 'Неделя'], ['name' => 'total_revenue', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Выручка']];
        $sql = "SELECT toMonday(date) AS week_start, sum(revenue) AS total_revenue FROM sales WHERE date >= '2026-11-30' AND date < '2026-12-14' GROUP BY week_start ORDER BY week_start";

        $answer = $this->composed(new ScriptedLlm, $result, $columns, ['sql' => $sql, 'period' => ['start' => '2026-11-30', 'end' => '2026-12-13', 'named' => null]]);

        $this->assertStringContainsString('Неделю с 7 декабря 2026 нельзя сравнивать с полной. Полных дней с данными — 4 из 7.', $answer->content);
        $this->assertStringNotContainsString('Неделю с 30 ноября 2026 нельзя сравнивать', $answer->content);
    }

    public function test_a_zero_with_only_generic_diagnostics_still_shows_the_zero_and_hides_the_generic_line(): void
    {
        $result = new SqlResult(['days_above'], ['UInt64'], [['days_above' => '0']], 0.1, false);
        $columns = [['name' => 'days_above', 'source' => null, 'kind' => 'count', 'title' => 'Дней выше миллиона']];

        $answer = $this->composed(new ScriptedLlm, $result, $columns, run: ['diagnostics' => ['Нулевой итог получен по существующим записям.']]);

        $this->assertStringContainsString('Дней выше миллиона: 0', $answer->content);
        $this->assertStringNotContainsString('Что показала проверка данных', $answer->content);
    }

    public function test_the_probe_caveat_comes_first_and_replaces_the_static_one(): void
    {
        $result = new SqlResult(['margin'], ['Float64'], [['margin' => '100']], 0.1, false);
        $columns = [['name' => 'margin', 'source' => 'sales.margin', 'kind' => 'money', 'title' => 'Маржа']];
        $probe = 'Себестоимость заведена не во всех строках: у 26,88 % выручки (1 374 751,60 сомони) её нет, и там маржа равна выручке, поэтому показанная маржа завышена.';

        $answer = $this->composed(new ScriptedLlm(['Маржа — 100 сомони.']), $result, $columns, ['sql' => "SELECT sum(margin) AS margin FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01'"], ['probes' => [$probe]], 'маржа за ноябрь');

        $this->assertSame(1, substr_count($answer->content, 'Себестоимость заведена не во всех строках'));
        $this->assertStringContainsString('Оговорка: '.$probe, $answer->content);
        $this->assertSame($probe, $answer->caveats[0]);
    }
}

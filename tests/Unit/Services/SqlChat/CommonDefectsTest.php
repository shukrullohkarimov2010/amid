<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\Agent\PeriodProvenance;
use App\Services\Analytics\PeriodResolver;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\AbsentTopics;
use App\Services\SqlChat\AnswerReview;
use App\Services\SqlChat\ColumnMeanings;
use App\Services\SqlChat\ComposedAnswer;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\FilterProbes;
use App\Services\SqlChat\SqlAnswerComposer;
use App\Services\SqlChat\SqlClauses;
use App\Services\SqlChat\SqlPeriod;
use App\Services\SqlChat\SqlPlan;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRun;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Классы ошибок из живых прогонов: чего нет в данных, даты за пределами данных, итог по списку, акционные наборы.
 */
final class CommonDefectsTest extends TestCase
{
    public function test_questions_about_things_that_are_not_in_the_data_are_recognised(): void
    {
        $this->assertSame('visitors', AbsentTopics::find('сколько людей вчера зашли в магазин и ушли без покупки'));
        $this->assertSame('visitors', AbsentTopics::find('какая конверсия посетителей в чеки?'));
        $this->assertSame('staff', AbsentTopics::find('какой кассир пробил больше всех чеков'));
        $this->assertSame('competitors', AbsentTopics::find('чем мы хуже конкурентов'));
        $this->assertNull(AbsentTopics::find('сколько чеков было вчера'));
        $this->assertNull(AbsentTopics::find('какие товары лежат без покупки'));
        $this->assertNull(AbsentTopics::find('выручка на одного сотрудника'));
        // Кассовые смены и общая сумма оплаты труда в данных есть, а отдельных людей нет.
        $this->assertNull(AbsentTopics::find('сколько кассовых смен было в ноябре'));
        $this->assertNull(AbsentTopics::find('сколько начислили зарплаты сотрудникам в октябре'));
        $this->assertNull(AbsentTopics::find('сколько покупателей было в ноябре'));
    }

    public function test_a_day_range_past_the_last_data_day_is_cut_to_it(): void
    {
        $this->assertSame('декабрь 2026 (1–10 декабря)', SqlPeriod::clampDays('декабрь 2026 (1–22 декабря)', '2026-12-10'));
        $this->assertSame('учитываю данные с 1 по 10 декабря.', SqlPeriod::clampDays('учитываю данные с 1 по 22 декабря.', '2026-12-10'));
        $this->assertSame('с 1 по 22 ноября и 22 декабря', SqlPeriod::clampDays('с 1 по 22 ноября и 22 декабря', '2026-12-10'));
        $this->assertSame('1–22 декабря 2025', SqlPeriod::clampDays('1–22 декабря 2025', '2026-12-10'));
    }

    public function test_the_total_of_a_list_is_added_by_code_and_a_formula_of_the_model_is_dropped(): void
    {
        $result = new SqlResult(['product', 'stock_value'], ['String', 'Float64'], [
            ['product' => 'Думба', 'stock_value' => 1000.5], ['product' => 'Финики', 'stock_value' => 2000.0],
        ], 0.1, false);

        $answer = $this->compose(
            new ScriptedLlm(['Думба и Финики: 1 000,50 + 2 000,00 + 1 000,50 сомони.']),
            $result,
            [['name' => 'product', 'title' => 'Товар', 'kind' => 'label'], ['name' => 'stock_value', 'title' => 'Сумма запаса', 'kind' => 'money']],
            'какие товары дольше всего без продаж и на какую сумму',
        );

        $this->assertStringContainsString("Итого по строкам таблицы (2): Сумма запаса — 3\u{00A0}000,50 сомони", $answer->content);
        $this->assertStringNotContainsString('1 000,50 +', $answer->content);
    }

    public function test_an_incomplete_month_in_a_monthly_series_is_named(): void
    {
        $result = new SqlResult(['month', 'total_revenue'], ['Date', 'Float64'], [
            ['month' => '2026-11-01', 'total_revenue' => 300.0], ['month' => '2026-12-01', 'total_revenue' => 120.0],
        ], 0.1, false);
        $sql = "SELECT toStartOfMonth(date) AS month, sum(revenue) AS total_revenue FROM sales WHERE date >= '2026-11-01' AND date < '2027-01-01' GROUP BY month";

        $answer = $this->compose(
            new ScriptedLlm(['Выручка упала.']),
            $result,
            [['name' => 'month', 'title' => 'Месяц', 'kind' => 'date'], ['name' => 'total_revenue', 'title' => 'Выручка', 'kind' => 'money']],
            'сравни выручку за ноябрь и декабрь',
            $sql,
            ['start' => '2026-11-01', 'end' => '2026-12-31', 'named' => 'ноябрь и декабрь 2026'],
        );

        $this->assertStringContainsString('«декабрь 2026» — неполный месяц', $answer->content);
        $this->assertStringNotContainsString('«ноябрь 2026» — неполный месяц', $answer->content);
        $this->assertStringNotContainsString('В среднем за день', $answer->content);
    }

    public function test_the_total_is_not_added_twice_when_the_result_has_its_own_total_row(): void
    {
        $result = new SqlResult(['product', 'stock_value'], ['String', 'Float64'], [
            ['product' => 'Думба', 'stock_value' => 1000.0], ['product' => 'Всего', 'stock_value' => 1000.0],
        ], 0.1, false);

        $answer = $this->compose(
            new ScriptedLlm(['Думба.']),
            $result,
            [['name' => 'product', 'title' => 'Товар', 'kind' => 'label'], ['name' => 'stock_value', 'title' => 'Сумма запаса', 'kind' => 'money']],
            'сколько всего на складе',
        );

        $this->assertStringNotContainsString('Итого по строкам таблицы', $answer->content);
    }

    public function test_only_window_and_subquery_columns_are_repeated_totals(): void
    {
        $result = new SqlResult(['category', 'idle_days', 'total_october', 'checks_october', 'change'], [], [
            ['category' => 'Колы', 'idle_days' => 94, 'total_october' => 500.0, 'checks_october' => 7, 'change' => 1],
            ['category' => 'Чай', 'idle_days' => 94, 'total_october' => 500.0, 'checks_october' => 7, 'change' => 2],
        ], 0.01, false);
        $sql = "WITH c AS (SELECT count() AS n FROM checks WHERE shop = 'a,(b') SELECT category, idle_days, round(sum(before_sum) OVER (), 2) AS total_october, (SELECT n FROM c) AS checks_october, sum(x) AS change FROM sales GROUP BY category";

        $this->assertSame(['total_october' => 500.0, 'checks_october' => 7], SqlClauses::constantTotals($sql, $result));

        $derived = new SqlResult(['category', 'total_oct', 'total_change', 'daily_oct', 'revenue_change'], [], [
            ['category' => 'Колы', 'total_oct' => 500.0, 'total_change' => 5.0, 'daily_oct' => 16.1, 'revenue_change' => 3],
            ['category' => 'Чай', 'total_oct' => 500.0, 'total_change' => 5.0, 'daily_oct' => 16.1, 'revenue_change' => 3],
        ], 0.01, false);
        $chained = "SELECT category, round(sum(sumIf(revenue, date < '2026-11-01')) OVER (), 2) AS total_oct, round(total_oct - 495, 2) AS total_change, round(total_oct / 31, 1) AS daily_oct, "
            .'round(revenue_nov - revenue_oct, 2) AS revenue_change FROM sales GROUP BY category';

        $this->assertSame(['total_oct' => 500.0, 'total_change' => 5.0, 'daily_oct' => 16.1], SqlClauses::constantTotals($chained, $derived));
    }

    public function test_a_total_counted_in_a_subquery_is_still_a_total(): void
    {
        $result = new SqlResult(['product', 'revenue', 'network_total'], [], [
            ['product' => 'Банан', 'revenue' => 10.0, 'network_total' => 2517.0],
            ['product' => 'Нон', 'revenue' => 7.0, 'network_total' => 2517.0],
        ], 0.01, false);
        $sql = 'SELECT t.product, t.revenue, t.network_total FROM (SELECT product, sum(amount) AS revenue, sum(sum(amount)) OVER () AS network_total FROM sales GROUP BY product) AS t';

        $this->assertSame(['network_total' => 2517.0], SqlClauses::constantTotals($sql, $result));
    }

    public function test_the_model_is_told_what_the_reader_already_sees(): void
    {
        $result = new SqlResult(['category', 'revenue', 'all_revenue'], ['String', 'Float64', 'Float64'], [
            ['category' => 'Колы', 'revenue' => 200.0, 'all_revenue' => 500.0],
            ['category' => 'Чай', 'revenue' => 300.0, 'all_revenue' => 500.0],
        ], 0.1, false);
        $llm = new ScriptedLlm(['Колы — 200,00 сомони, Чай — 300,00 сомони, всего 500,00 сомони.']);

        $answer = $this->compose(
            $llm,
            $result,
            [['name' => 'category', 'title' => 'Категория', 'kind' => 'label'], ['name' => 'revenue', 'title' => 'Выручка', 'kind' => 'money'], ['name' => 'all_revenue', 'title' => 'Вся выручка', 'kind' => 'money']],
            'выручка по категориям',
            'SELECT category, sum(revenue) AS revenue, sum(sum(revenue)) OVER () AS all_revenue FROM sales GROUP BY category',
        );

        $this->assertStringContainsString('**Вся выручка — 500,00 сомони.**', $answer->content);
        $this->assertStringContainsString('Вместе с твоим текстом человек увидит', $llm->userOf(0));
        $this->assertStringContainsString('всего 500,00 сомони', $answer->content);
    }

    public function test_a_code_total_is_answered_for_how_many_and_the_model_may_repeat_it(): void
    {
        $result = new SqlResult(['product', 'unit', 'total_quantity'], ['String', 'String', 'Float64'], [
            ['product' => 'Coca-Cola 1,5л Классик', 'unit' => 'шт', 'total_quantity' => 3541.0],
            ['product' => 'Coca-Cola 1,5л без сахара', 'unit' => 'шт', 'total_quantity' => 16.0],
        ], 0.1, false);
        $llm = new ScriptedLlm(['Всего продано 3 557 шт.: Классик и без сахара.']);

        $answer = $this->compose(
            $llm,
            $result,
            [['name' => 'product', 'title' => 'Товар', 'kind' => 'label'], ['name' => 'unit', 'title' => 'Единица', 'kind' => 'label'], ['name' => 'total_quantity', 'title' => 'Продано', 'kind' => 'quantity']],
            'сколько Coca-Cola 1,5 л продали',
        );

        $this->assertStringStartsWith('Всего продано 3 557 шт.', $answer->content);
        $this->assertStringContainsString('Продано — 3', $answer->content);
        $this->assertTrue($answer->modelText);
    }

    public function test_the_meaning_review_sees_the_limits_of_the_data(): void
    {
        config(['chat.sql.review' => true]);
        $llm = new ScriptedLlm(['{"ok": false, "problem": "Неполный декабрь сравнён с полным ноябрём."}']);
        $request = new SqlPlanRequest('сравни ноябрь и декабрь', '2026-12-22', 'каталог', windows: ['sales' => ['first_date' => '2026-09-07', 'last_date' => '2026-12-10']]);
        $plan = new SqlPlan('Сравнение.', 'SELECT 1', null, [], [], [], null, null);

        $complaint = (new AnswerReview($llm))->complaint($request, $plan, 'SELECT 1', new SqlResult(['x'], [], [['x' => 1]], 0.01, false), 1);

        $this->assertSame('Неполный декабрь сравнён с полным ноябрём.', $complaint);
        $this->assertStringContainsString('ГРАНИЦЫ ДАННЫХ: продажи с 2026-09-07 по 2026-12-10.', json_encode($llm->calls, JSON_UNESCAPED_UNICODE));
    }

    public function test_promotional_bundles_in_a_name_filter_are_named(): void
    {
        $executor = new class implements SqlExecutor
        {
            public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
            {
                $rows = str_contains($sql->sql, 'probe_bundle') ? [['probe_bundle' => 'Акция Coca-Cola 1,5л +Фанта 1,5л', 'probe_lines' => 5, 'bundle_count' => 1]] : [];

                return new SqlResult(array_keys($rows[0] ?? []), [], $rows, 0.01, false);
            }
        };
        $catalog = new FakeSqlCatalog;
        $probes = new FilterProbes(new FakeSqlValidator(views: ['sales']), $executor, $catalog);
        $sql = "SELECT sum(quantity) AS quantity FROM sales WHERE positionCaseInsensitiveUTF8(product_name, 'cola') > 0";
        $plan = new SqlPlan('Кола.', $sql, null, [], [], [], null, null);

        $notes = $probes->notes($plan, new ValidatedSql($sql, ['sales'], [], 200), new SqlResult(['quantity'], [], [['quantity' => 7]], 0.01, false), null, 'ru');

        $this->assertStringContainsString('акционные наборы', implode(' ', $notes));
        $this->assertStringContainsString('Фанта', implode(' ', $notes));
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     */
    private function compose(ScriptedLlm $llm, SqlResult $result, array $columns, string $question, string $sql = 'SELECT product, stock_value FROM sales LIMIT 10', ?array $period = null): ComposedAnswer
    {
        $catalog = new FakeSqlCatalog;
        $run = new SqlRun(
            new SqlPlan('Список.', $sql, $period, [], [], $columns, null, null),
            new ValidatedSql($sql, ['sales'], [], 200),
            $result,
        );
        $composer = new SqlAnswerComposer($llm, $catalog, provenanceFor: static fn (string $language): PeriodProvenance => new PeriodProvenance(new PeriodResolver, $language));

        return $composer->compose($question, $run, (new ColumnMeanings($catalog))->resolve($run->plan, $result, $run->validated), 'ru');
    }
}

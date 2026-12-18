<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\MeaningMismatch;
use App\DTO\ToolCall;
use App\Services\Agent\QueryMeaningGuard;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Сторож отдаёт типизированные находки: вид расхождения и ожидаемое значение, а текст уточнения остаётся прежним.
 *
 * По находкам вызов можно перестроить (MeaningRepair), по тексту — нельзя.
 */
class MeaningFindingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Окна периодов подгоняются под загруженные данные: тест не должен обращаться к настоящей витрине.
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 503)]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $data
     */
    private function pivot(array $arguments = [], array $data = []): ToolCall
    {
        return new ToolCall('1', 'run_pivot_query', $arguments + ['measures' => ['revenue']], [
            'success' => true,
            'data' => $data + ['table' => 'sales', 'measures' => ['revenue' => ['label' => 'Выручка']], 'dimensions' => [], 'rows' => [['revenue' => 100.0]]],
        ]);
    }

    public function test_a_missing_breakdown_is_a_typed_finding_and_the_text_is_unchanged(): void
    {
        $guard = new QueryMeaningGuard;
        $call = $this->pivot();

        $verdict = $guard->findings('выручка по магазинам', [$call]);

        $this->assertCount(1, $verdict);
        $this->assertSame($call, $verdict[0]['call']);
        $this->assertSame(MeaningMismatch::Breakdown, $verdict[0]['findings'][0]->kind);
        $this->assertSame(['warehouse'], $verdict[0]['findings'][0]->expected['dimensions']);
        $this->assertSame('Не получилось применить все условия запроса. Уточните, пожалуйста, разбивку по магазинам.', $guard->clarification('выручка по магазинам', [$call]));
    }

    public function test_a_matching_result_has_no_findings(): void
    {
        $guard = new QueryMeaningGuard;
        $call = $this->pivot(['dimensions' => ['warehouse']], ['dimensions' => ['warehouse']]);

        $this->assertSame([], $guard->findings('выручка по магазинам', [$call]));
        $this->assertNull($guard->clarification('выручка по магазинам', [$call]));
    }

    public function test_a_named_measure_that_was_not_calculated_carries_all_named_measures(): void
    {
        $call = $this->pivot(['dimensions' => ['category']], ['dimensions' => ['category']]);

        $finding = (new QueryMeaningGuard)->findings('маржа по категориям', [$call])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::Measure, $finding->kind);
        $this->assertSame('margin', $finding->expected['measure']);
        $this->assertSame(['margin'], $finding->expected['named']);
    }

    public function test_every_mismatch_of_one_call_is_reported_and_the_first_gives_the_wording(): void
    {
        $guard = new QueryMeaningGuard;
        $call = $this->pivot();

        $findings = $guard->findings('маржа по магазинам и по месяцам', [$call])[0]['findings'];

        $this->assertSame(
            [MeaningMismatch::Measure, MeaningMismatch::Breakdown, MeaningMismatch::Breakdown],
            array_map(static fn ($finding): MeaningMismatch => $finding->kind, $findings),
        );
        $this->assertSame([['warehouse'], ['month']], [$findings[1]->expected['dimensions'], $findings[2]->expected['dimensions']]);
        $this->assertStringEndsWith('показатель для расчёта.', (string) $guard->clarification('маржа по магазинам и по месяцам', [$call]));
    }

    public function test_the_guard_names_the_sales_measures_the_question_mentions(): void
    {
        $guard = new QueryMeaningGuard;

        $this->assertEqualsCanonicalizing(['revenue', 'margin'], $guard->namedSalesMetrics('выручка и маржа по магазинам, только топ 3'));
        $this->assertSame([], $guard->namedSalesMetrics('топ 5 товаров по количеству'));
        $this->assertSame([], $guard->namedSalesMetrics('покажи магазин «Выручка плюс»'), 'слова внутри кавычек — название, а не показатель');
    }

    public function test_the_size_of_a_ranking_and_the_sort_direction_carry_the_value_from_the_question(): void
    {
        $guard = new QueryMeaningGuard;

        $top = $this->pivot(['dimensions' => ['product_name'], 'limit' => 5], ['dimensions' => ['product_name'], 'truncated' => true]);
        $topFinding = $guard->findings('топ 10 товаров по выручке', [$top])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::TopSize, $topFinding->kind);
        $this->assertSame(10, $topFinding->expected['limit']);

        $sorted = $this->pivot(['dimensions' => ['warehouse'], 'order_by' => 'revenue', 'order_direction' => 'desc'], ['dimensions' => ['warehouse'], 'truncated' => true]);
        $sortFinding = $guard->findings('наименьшая выручка по магазинам', [$sorted])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::SortDirection, $sortFinding->kind);
        $this->assertSame('asc', $sortFinding->expected['order_direction']);
    }

    public function test_a_quoted_name_and_an_exclusion_carry_column_value_and_sign(): void
    {
        $guard = new QueryMeaningGuard;
        $call = $this->pivot();

        $named = $guard->findings('выручка категории «Мука»', [$call])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::FilterName, $named->kind);
        $this->assertSame(['column' => 'category', 'value' => 'Мука', 'negative' => false], $named->expected);

        $excluded = $guard->findings('выручка кроме категории «Мука»', [$call])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::FilterExclusion, $excluded->kind);
        $this->assertTrue($excluded->expected['negative']);
    }

    public function test_a_store_named_without_quotes_is_reported_with_the_phrase(): void
    {
        $finding = (new QueryMeaningGuard)->findings('выручка в магазине Ф1 Исфара2', [$this->pivot()])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::StoreName, $finding->kind);
        $this->assertSame('ф1 исфара2', $finding->expected['store_phrase']);
    }

    public function test_explicit_dates_and_a_named_month_carry_the_expected_window(): void
    {
        $guard = new QueryMeaningGuard;

        $dates = $this->pivot([], ['period' => ['start' => '2026-07-05', 'end' => '2026-07-08']]);
        $bounds = $guard->findings('выручка с 2026-07-01 по 2026-07-08', [$dates])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::PeriodBounds, $bounds->kind);
        $this->assertSame(['start' => '2026-07-01', 'end' => '2026-07-08'], $bounds->expected['period']);

        $month = $this->pivot([], ['period' => ['start' => '2026-09-01', 'end' => '2026-11-30']]);
        $named = $guard->findings('выручка за октябрь 2026', [$month])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::PeriodMonth, $named->kind);
        $this->assertSame('2026-10-01', $named->expected['period']['start']);
    }

    public function test_a_wrong_register_names_the_expected_table_and_measure(): void
    {
        $call = $this->pivot([], ['table' => 'receipts']);

        $finding = (new QueryMeaningGuard)->findings('выручка за июль', [$call])[0]['findings'][0];

        $this->assertSame(MeaningMismatch::SalesSource, $finding->kind);
        $this->assertSame(['table' => 'sales'], $finding->expected);
    }

    public function test_one_matching_call_clears_the_whole_question(): void
    {
        $wrong = $this->pivot();
        $right = new ToolCall('2', 'run_pivot_query', ['measures' => ['revenue'], 'dimensions' => ['warehouse']], [
            'success' => true,
            'data' => ['table' => 'sales', 'measures' => ['revenue' => []], 'dimensions' => ['warehouse'], 'rows' => [['revenue' => 1.0]]],
        ]);

        $this->assertSame([], (new QueryMeaningGuard)->findings('выручка по магазинам', [$wrong, $right]));
    }
}

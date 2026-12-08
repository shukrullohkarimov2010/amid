<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Дефекты второго круга прогона на 268 вопросов: составные вопросы теряли вторую половину,
 * «в каких магазинах нет X» отвечалось списком магазинов, где X есть, сравнение двух месяцев
 * по категориям отдавалось модели сырой таблицей, «за 5 лет» читалось как отбор по товару «лет».
 */
final class CompoundAndAbsenceQuestionsTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-30');

        $assortment = new FakeAssortment;

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return list<QueryPlan> */
    private function plans(string $question): array
    {
        return $this->planner->planAll($question);
    }

    public function test_revenue_and_a_count_of_checks_are_one_query_with_both_measures(): void
    {
        $plans = $this->plans('какая выручка и сколько чеков');

        $this->assertCount(1, $plans);
        $this->assertEqualsCanonicalizing(['revenue', 'orders_count'], $plans[0]->arguments['measures']);
    }

    public function test_two_cuts_of_the_same_measure_are_two_queries(): void
    {
        $plans = $this->plans('выручка лимонада по магазинам и по категориям');

        $this->assertCount(2, $plans);
        $this->assertSame(['warehouse'], $plans[0]->arguments['dimensions']);
        $this->assertSame(['category'], $plans[1]->arguments['dimensions']);
        $this->assertSame($plans[0]->arguments['filters'], $plans[1]->arguments['filters'], 'Товар назван один раз и действует на обе части.');
    }

    public function test_each_part_keeps_its_own_month(): void
    {
        $plans = $this->plans('какая выручка в августе и какая в сентябре');

        $this->assertCount(2, $plans);
        $this->assertSame(['2026-08-01', '2026-08-31'], [$plans[0]->arguments['period_start'], $plans[0]->arguments['period_end']]);
        $this->assertSame(['2026-09-01', '2026-09-30'], [$plans[1]->arguments['period_start'], $plans[1]->arguments['period_end']]);
    }

    public function test_the_second_part_without_a_subject_takes_the_subject_of_the_first(): void
    {
        $plans = $this->plans('сколько продали молока и сколько осталось');

        $this->assertCount(2, $plans);
        $this->assertSame('stock', $plans[1]->arguments['table'] ?? null, 'Остаток считается по таблице остатков.');
        $this->assertSame($plans[0]->arguments['filters'], $plans[1]->arguments['filters']);
    }

    public function test_a_sequence_with_a_then_keeps_both_requests(): void
    {
        $plans = $this->plans('покажи выручку и маржу по магазинам, а потом топ 5 товаров');

        $this->assertCount(2, $plans);
        $this->assertSame(['warehouse'], $plans[0]->arguments['dimensions']);
        $this->assertSame(['product_name'], $plans[1]->arguments['dimensions']);
        $this->assertSame(5, $plans[1]->arguments['limit']);
    }

    public function test_how_much_is_left_is_a_question_about_stock(): void
    {
        $plan = $this->plans('сколько осталось молока')[0];

        $this->assertSame('stock', $plan->arguments['table']);
    }

    public function test_a_question_about_absence_asks_for_the_warehouses_without_stock(): void
    {
        foreach (['в каких магазинах нет молока', 'на каких складах нет молока', 'где нет молока'] as $question) {
            $plan = $this->plans($question)[0];

            $this->assertSame('run_pivot_query', $plan->tool, $question);
            $this->assertSame('warehouse', $plan->arguments['absent_in'] ?? null, $question);
            $this->assertSame('stock', $plan->arguments['table'], $question);
        }
    }

    public function test_a_question_about_missing_sales_is_not_a_question_about_absence_from_stock(): void
    {
        $plan = $this->plans('в каких магазинах не продаётся молоко')[0] ?? null;

        $this->assertArrayNotHasKey('absent_in', $plan?->arguments ?? []);
    }

    public function test_two_named_months_by_a_dimension_are_compared_by_the_change_tool(): void
    {
        $plan = $this->plans('сравни выручку сентября с августом по категориям')[0];

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('category', $plan->arguments['dimension']);
        $this->assertSame('2026-09-01', $plan->arguments['period_start']);
        $this->assertSame('2026-08-01', $plan->arguments['baseline_start']);
        $this->assertSame('2026-08-31', $plan->arguments['baseline_end']);
    }

    public function test_a_period_given_in_years_is_not_a_product_named_years(): void
    {
        foreach (['выручка за 5 лет', 'выручка за пять лет'] as $question) {
            $plan = $this->plans($question)[0];

            $this->assertArrayNotHasKey('filters', $plan->arguments, $question);
        }
    }
}

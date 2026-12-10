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
 * «Выручка по каждому магазину по месяцам» и «сравни три месяца по магазинам, топ 5 по росту» теряли разрез:
 * план был рядом сети по месяцам, и ответ гласил «по отдельным магазинам данных нет».
 */
final class StoreByMonthPlanningTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04');

        $assortment = new FakeAssortment(
            names: ['Молоко «Простоквашино» 3,2% 0,9 л'],
            categories: ['Молочные продукты', 'Кондитерские изделия'],
            categoryOfStem: ['молок' => 'Молочные продукты'],
            warehouses: ['Магазин Амид- 4 (Шелкокомбинат)', 'Магазин Амид- 3 (13 мкр.)'],
        );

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

    private function onlyPlan(string $question): QueryPlan
    {
        $plans = $this->planner->planAll($question);

        $this->assertCount(1, $plans, $question);

        return $plans[0];
    }

    public function test_revenue_by_each_store_by_months_is_a_store_by_month_pivot(): void
    {
        $plan = $this->onlyPlan('выручка по каждому магазину по месяцам: сентябрь, октябрь, ноябрь');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['revenue'], $plan->arguments['measures']);
        $this->assertSame(['warehouse', 'month'], $plan->arguments['dimensions']);
        $this->assertSame('2026-09-01', $plan->arguments['period_start']);
        $this->assertSame('2026-11-30', $plan->arguments['period_end']);
    }

    public function test_store_by_month_pivot_cap_holds_every_row_of_twenty_stores_and_three_months(): void
    {
        $plan = $this->onlyPlan('выручка по каждому магазину по месяцам: сентябрь, октябрь, ноябрь');

        $this->assertGreaterThanOrEqual(60, $plan->arguments['limit']);
    }

    public function test_categories_by_months_keep_the_category_dimension_and_a_row_cap_over_the_default(): void
    {
        $plan = $this->onlyPlan('выручка по категориям по месяцам сентябрь октябрь ноябрь');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['category', 'month'], $plan->arguments['dimensions']);
        $this->assertGreaterThan(50, $plan->arguments['limit']);
    }

    public function test_dynamics_by_stores_over_named_months_keeps_the_store_dimension(): void
    {
        $plan = $this->onlyPlan('динамика выручки по магазинам сентябрь октябрь ноябрь');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['warehouse', 'month'], $plan->arguments['dimensions']);
    }

    public function test_top_five_stores_by_growth_over_three_months_compares_first_with_last_month(): void
    {
        $plan = $this->onlyPlan('сравни сентябрь, октябрь и ноябрь по магазинам, топ 5 по росту выручки');

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame([
            'measure' => 'revenue',
            'dimension' => 'warehouse',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'baseline_start' => '2026-09-01',
            'baseline_end' => '2026-09-30',
            'limit' => 5,
        ], $plan->arguments);
    }

    public function test_two_month_store_growth_question_returns_a_short_ranked_top(): void
    {
        $plan = $this->onlyPlan('какой магазин показал самый большой рост выручки в ноябре к октябрю');

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('warehouse', $plan->arguments['dimension']);
        $this->assertSame('2026-11-01', $plan->arguments['period_start']);
        $this->assertSame('2026-10-01', $plan->arguments['baseline_start']);
        $this->assertSame(5, $plan->arguments['limit']);
        $this->assertSame('top_up', $plan->arguments['list_changes']);
    }

    public function test_two_named_months_without_dimension_still_go_to_the_month_series_pivot(): void
    {
        $plan = $this->onlyPlan('выручка в сентябре и октябре');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['month'], $plan->arguments['dimensions']);
    }

    public function test_network_trend_by_months_without_store_dimension_stays_a_trend(): void
    {
        $plan = $this->onlyPlan('выручка по месяцам: сентябрь, октябрь, ноябрь');

        $this->assertSame('analyze_trend', $plan->tool);
        $this->assertArrayNotHasKey('dimensions', $plan->arguments);
    }
}

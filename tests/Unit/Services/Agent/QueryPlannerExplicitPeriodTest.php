<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Период из вопроса доезжает до инструмента датами, а не догадкой.
 *
 * Найдено живым прогоном ста вопросов: на «выручка за 2025 год» приходили
 * последние двенадцать месяцев, на «за первый квартал 2026» — выручка товаров
 * с названием на «первый», на «в феврале 2025» — цифра февраля 2026-го под
 * подписью «2025», на «с 1 по 15 июня» — весь июнь. Везде число настоящее,
 * и ни один рубеж проверки чисел такой ответ не останавливает.
 */
class QueryPlannerExplicitPeriodTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-13');

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_named_year_becomes_the_calendar_year(): void
    {
        $plan = $this->planner->planAll('выручка за 2025 год')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('2025-01-01', $plan->arguments['period_start']);
        $this->assertSame('2025-12-31', $plan->arguments['period_end']);
        $this->assertArrayNotHasKey('period', $plan->arguments);
    }

    public function test_a_named_quarter_is_not_read_as_a_product_word(): void
    {
        $plan = $this->planner->planAll('какая выручка за первый квартал 2026 года')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('2026-01-01', $plan->arguments['period_start']);
        $this->assertSame('2026-03-31', $plan->arguments['period_end']);
        $this->assertArrayNotHasKey(
            'filters',
            $plan->arguments,
            '«первый» — порядковое числительное квартала, а не начало названия товара',
        );
    }

    public function test_a_month_with_a_year_keeps_that_year(): void
    {
        $plan = $this->planner->planAll('сколько выручки было в феврале 2025')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('2025-02-01', $plan->arguments['period_start']);
        $this->assertSame('2025-02-28', $plan->arguments['period_end']);
    }

    public function test_a_day_range_is_not_widened_to_the_month(): void
    {
        $plan = $this->planner->planAll('выручка с 1 по 15 июня 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('2026-06-01', $plan->arguments['period_start']);
        $this->assertSame('2026-06-15', $plan->arguments['period_end']);
    }

    public function test_a_single_day_is_not_widened_to_the_month(): void
    {
        $plan = $this->planner->planAll('выручка за 12 августа 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('2026-08-12', $plan->arguments['period_start']);
        $this->assertSame('2026-08-12', $plan->arguments['period_end']);
    }

    public function test_two_named_years_are_compared_as_a_series_by_year(): void
    {
        $plan = $this->planner->planAll('сравни выручку 2024 и 2025 годов')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('2024-01-01', $plan->arguments['period_start']);
        $this->assertSame('2025-12-31', $plan->arguments['period_end']);
        $this->assertContains('year', $plan->arguments['dimensions'] ?? []);
    }

    public function test_a_rolling_window_is_left_alone(): void
    {
        $plan = $this->planner->planAll('выручка за последние 90 дней')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('last_90_days', $plan->arguments['period']);
    }

    public function test_a_price_is_not_taken_for_a_year(): void
    {
        $plan = $this->planner->planAll('какая выручка по товарам дороже 2000 рублей за месяц')[0] ?? null;

        if ($plan !== null) {
            $this->assertNotSame('2000-01-01', $plan->arguments['period_start'] ?? null);
        }

        $this->addToAssertionCount(1);
    }

    public function test_an_impossible_date_is_answered_without_a_calculation(): void
    {
        $advisor = new DataGapAdvisor;

        $gap = $advisor->find('выручка за 30 февраля 2025');

        $this->assertNotNull($gap);
        $this->assertStringContainsString('30 февраля 2025', $advisor->answer($gap));
        $this->assertStringContainsString('не существует', $advisor->answer($gap));
    }

    public function test_a_real_date_is_not_a_gap(): void
    {
        $this->assertNull((new DataGapAdvisor)->find('выручка за 29 февраля 2024'));
    }
}

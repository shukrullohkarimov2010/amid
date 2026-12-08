<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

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
 * Цепочка коротких реплик разрешается по всей истории диалога.
 *
 * «Выручка за 2025 год» → «а за 2024?» → «а по категориям?»: третья реплика
 * продолжает вторую, а вторая сама ничего не значит без первой. Прежде
 * продолжение видело только «а за 2024?», не находило в нём плана и отвечало
 * «я не понял» на понятный вопрос.
 */
class QueryPlannerEllipsisChainTest extends TestCase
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

    public function test_a_dimension_follow_up_after_a_period_follow_up_keeps_the_new_period(): void
    {
        $plan = $this->planner->planAll('а по категориям?', null, 'а за 2024?', ['выручка за 2025 год'])[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertSame('2024-01-01', $plan->arguments['period_start']);
        $this->assertSame('2024-12-31', $plan->arguments['period_end']);
    }

    public function test_the_asking_form_of_a_period_follow_up_is_recognised(): void
    {
        $plan = $this->planner->planAll('а что по июню?', null, 'какая выручка за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('2026-06-01', $plan->arguments['period_start']);
        $this->assertSame('2026-06-30', $plan->arguments['period_end']);
    }

    public function test_a_measure_follow_up_after_a_period_follow_up_keeps_both(): void
    {
        $plan = $this->planner->planAll('а по марже?', null, 'а за июнь?', ['какая выручка за июль 2026'])[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame(['margin'], $plan->arguments['measures']);
        $this->assertSame('2026-06-01', $plan->arguments['period_start']);
    }

    public function test_a_chain_without_an_anchor_is_not_invented(): void
    {
        $this->assertNull($this->planner->planAll('а по категориям?', null, 'а за 2024?')[0] ?? null);
    }
}

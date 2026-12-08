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
use Tests\TestCase;

/**
 * Короткая реплика «а за июнь?», «а по марже?», «а худший?» продолжает
 * прошлый вопрос, а не начинает новый.
 *
 * Живой диалог показал три вида ошибки:
 *  - «а за июнь?» не узнавалось вовсе и отвечалось «я не понял»;
 *  - «а по марже?» после «топ 3 категории за 2025 год» отвечалось маржой за
 *    прошлый месяц по всему магазину — период и разрез терялись;
 *  - «а какой из них самый дорогой?» после «найди сыр» отвечалось самым
 *    дорогим товаром магазина — предмет «сыр» терялся молча.
 */
class QueryPlannerEllipsisTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-13');

        $assortment = new FakeAssortment;

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment),
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function follow(string $previous, string $question): ?QueryPlan
    {
        return $this->planner->planAll($question, null, $previous)[0] ?? null;
    }

    public function test_a_new_month_replaces_only_the_period(): void
    {
        $plan = $this->follow('какая выручка за июль 2026', 'а за июнь?');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertContains('revenue', $plan->arguments['measures']);
        $this->assertSame('2026-06-01', $plan->arguments['period_start']);
        $this->assertSame('2026-06-30', $plan->arguments['period_end']);
        $this->assertArrayNotHasKey('period', $plan->arguments);
    }

    public function test_a_new_year_replaces_only_the_period(): void
    {
        $plan = $this->follow('какая выручка за июль 2026', 'а в 2025 году?');

        $this->assertNotNull($plan);
        $this->assertSame('2025-01-01', $plan->arguments['period_start']);
        $this->assertSame('2025-12-31', $plan->arguments['period_end']);
        $this->assertContains('revenue', $plan->arguments['measures']);
    }

    public function test_a_named_window_replaces_the_period(): void
    {
        $plan = $this->follow('какая выручка за июль 2026', 'а за прошлую неделю?');

        $this->assertNotNull($plan);
        $this->assertSame('last_week', $plan->arguments['period'] ?? null);
        $this->assertArrayNotHasKey('period_start', $plan->arguments);
    }

    public function test_a_new_measure_keeps_the_period_and_the_breakdown(): void
    {
        $plan = $this->follow('топ 3 категории по выручке за 2025 год', 'а по марже?');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['margin'], $plan->arguments['measures']);
        $this->assertSame('2025-01-01', $plan->arguments['period_start']);
        $this->assertSame('2025-12-31', $plan->arguments['period_end']);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertSame('margin', $plan->arguments['order_by']);
    }

    public function test_the_average_check_keeps_the_named_month(): void
    {
        $plan = $this->follow('сколько чеков в июле 2026', 'а средний чек?');

        $this->assertNotNull($plan);
        $this->assertSame(['average_check'], $plan->arguments['measures']);
        $this->assertSame('2026-07-01', $plan->arguments['period_start']);
        $this->assertSame('2026-07-31', $plan->arguments['period_end']);
    }

    public function test_the_opposite_end_of_a_ranking_flips_the_direction(): void
    {
        $best = $this->planner->planAll('какой склад лучший по выручке за июль 2026')[0] ?? null;
        $worst = $this->follow('какой склад лучший по выручке за июль 2026', 'а худший?');

        $this->assertNotNull($best);
        $this->assertNotNull($worst);
        $this->assertSame('desc', $best->arguments['order_direction']);
        $this->assertSame('asc', $worst->arguments['order_direction']);
        $this->assertSame($best->arguments['dimensions'], $worst->arguments['dimensions']);
        $this->assertSame($best->arguments['period_start'], $worst->arguments['period_start']);
        $this->assertContains('revenue', $worst->arguments['measures']);
    }

    public function test_a_complete_new_question_is_not_a_continuation(): void
    {
        $plan = $this->follow('какая выручка за июль 2026', 'а какая маржа была за июнь 2025');

        $this->assertNotNull($plan);
        $this->assertSame(['margin'], $plan->arguments['measures']);
        $this->assertSame('2025-06-01', $plan->arguments['period_start']);
    }

    public function test_a_reference_that_cannot_be_resolved_is_not_answered_with_something_else(): void
    {
        // Данных прошлого ответа у планировщика нет: «из них» ничему не
        // соответствует, и отвечать самым дорогим товаром магазина — значит
        // молча потерять слово «сыр».
        $this->assertNull($this->follow('найди товары со словом сыр', 'а какой из них самый дорогой?'));
        $this->assertNull($this->follow('какая выручка за июль 2026', 'а какая разница между ними?'));
        $this->assertNull($this->follow('сколько MILK-00011 на складах', 'где ноль?'));
    }
}

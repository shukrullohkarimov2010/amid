<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Verification\DataVerificationLayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionMethod;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Четыре находки последнего живого прогона.
 */
class FinalRepairsTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_small_talk_between_questions_does_not_break_the_chain(): void
    {
        $plan = $this->planner->planAll('а что по июню?', null, 'спасибо', ['выручка за июль 2026'])[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('2026-06-01', $plan->arguments['period_start']);
        $this->assertSame('2026-06-30', $plan->arguments['period_end']);
    }

    public function test_a_price_only_question_gets_price_measures_and_a_valid_sort(): void
    {
        $plan = $this->planner->planAll('какая самая низкая цена у CHEM-00001 по складам')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame(['min_price', 'max_price', 'average_price'], $plan->arguments['measures']);
        $this->assertContains($plan->arguments['order_by'], $plan->arguments['measures']);
    }

    public function test_price_and_stock_together_keep_both(): void
    {
        $plan = $this->planner->planAll('какая цена и остаток CHEM-00001 по складам')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertContains('quantity', $plan->arguments['measures']);
        $this->assertContains('min_price', $plan->arguments['measures']);
    }

    public function test_the_controller_check_knows_the_numbers_of_the_question(): void
    {
        $layer = app(DataVerificationLayer::class);
        $response = 'Выручка за последние 99 999 999 999 дней по данным системы отсутствует.';

        $calls = [new ToolCall('c', 'run_pivot_query', [], ['success' => true, 'data' => ['rows' => [['revenue' => 45381100.85]]]])];

        $this->assertFalse($layer->verify($response, $calls, null)->passed, 'без вопроса число выглядит выдуманным');
        $this->assertTrue($layer->verify($response, $calls, null, 'выручка за последние 99999999999 дней')->passed);
    }

    public function test_a_period_warning_of_the_tool_reaches_the_reader(): void
    {
        $agent = app(AgentService::class);
        $method = new ReflectionMethod($agent, 'withCoverageWarning');
        $method->setAccessible(true);

        $call = new ToolCall('c', 'run_pivot_query', [], [
            'success' => true,
            'data' => ['period_warning' => 'Запрошенный период закончился раньше первой загруженной даты (2023-08-14). Данных за него нет.'],
        ]);

        $answer = $method->invoke($agent, 'Итог: 0,00 ₽.', [$call]);

        $this->assertStringContainsString('Данных за него нет', $answer);
        $this->assertSame('Итог: 100 ₽.', $method->invoke($agent, 'Итог: 100 ₽.', []));
    }
}

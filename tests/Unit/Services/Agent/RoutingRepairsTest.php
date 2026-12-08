<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Пять формулировок, найденных живым прогоном, которые уходили не туда.
 */
class RoutingRepairsTest extends TestCase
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

    /**
     * @return array<string, array{string, string, float}>
     */
    public static function verbalArithmetic(): array
    {
        return [
            'умножить' => ['сколько будет 12500 умножить на 0,18', '*', 12500],
            'разделить без вводных слов' => ['12500 разделить на 4', '/', 12500],
            'плюс' => ['сколько будет 100 плюс 250', '+', 100],
            'минус' => ['посчитай 900 минус 150', '-', 900],
        ];
    }

    #[DataProvider('verbalArithmetic')]
    public function test_arithmetic_written_in_words_goes_to_the_calculator(string $question, string $operator, float $left): void
    {
        $plan = $this->planner->planAll($question)[0] ?? null;

        $this->assertNotNull($plan, $question);
        $this->assertSame('calculate', $plan->tool);
        $this->assertSame("left {$operator} right", $plan->arguments['expression']);
        $this->assertEqualsWithDelta($left, $plan->arguments['values']['left'], 0.0001);
    }

    public function test_the_word_all_in_a_superlative_does_not_turn_a_brand_question_into_a_product_ranking(): void
    {
        $plan = $this->planner->planAll('какие бренды продаются лучше всего')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('analyze_product_attributes', $plan->tool);
    }

    public function test_stores_that_are_lagging_are_a_shortfall_question_not_a_list_of_stores(): void
    {
        $plan = $this->planner->planAll('какие магазины отстают от остальных')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('analyze_underperformance', $plan->tool);
    }

    public function test_the_lowest_stores_are_sorted_ascending(): void
    {
        $plan = $this->planner->planAll('какие два склада продали меньше всех в июле 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('asc', $plan->arguments['order_direction']);
    }

    public function test_a_store_ranking_by_month_is_not_a_best_month_question(): void
    {
        $plan = $this->planner->planAll('какой склад продал больше всего за месяц')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertNotContains('month', $plan->arguments['dimensions'] ?? [], 'ранжируется склад, а не месяц');
        $this->assertContains('warehouse', $plan->arguments['dimensions'] ?? []);
    }

    public function test_a_real_best_month_question_is_still_a_best_month_question(): void
    {
        $plan = $this->planner->planAll('какой месяц был самым прибыльным')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertContains('month', $plan->arguments['dimensions'] ?? []);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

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
 * Склад из вопроса доезжает до запроса отбором.
 *
 * Найдено живым прогоном: «выручка Гипермаркет Север за июль» и «сколько
 * продал Гипермаркет Юг» отвечались итогом по всей сети — название склада
 * просто пропадало, — а «на складе Гипермаркет Юг» отвергалось фразой
 * «в данных нет ни товара, ни категории с названием „Гипермаркет“».
 */
class QueryPlannerNamedWarehouseTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function warehouseFilter(array $arguments): mixed
    {
        foreach ($arguments['filters'] ?? [] as $filter) {
            if (($filter['column'] ?? null) === 'warehouse') {
                return $filter;
            }
        }

        return null;
    }

    public function test_a_named_store_becomes_a_filter_on_sales(): void
    {
        $plan = $this->planner->planAll('выручка Гипермаркет Север за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Гипермаркет Север'],
            $this->warehouseFilter($plan->arguments),
        );
    }

    public function test_a_store_named_after_the_word_warehouse_is_not_a_missing_product(): void
    {
        $plan = $this->planner->planAll('выручка на складе Гипермаркет Юг за июль 2026')[0] ?? null;

        $this->assertNotNull($plan, 'Склад из витрины отвергнут как отсутствующий товар.');
        $this->assertSame('Гипермаркет Юг', $this->warehouseFilter($plan->arguments)['value'] ?? null);
        $this->assertNull($this->planner->missingEntity('выручка на складе Гипермаркет Юг за июль 2026'));
    }

    public function test_an_unknown_store_is_still_refused(): void
    {
        $this->assertNotNull($this->planner->missingEntity('выручка на складе Гипермаркет Луна за июль 2026'));
    }

    public function test_two_named_stores_are_compared_by_warehouse(): void
    {
        $plan = $this->planner->planAll('сравни выручку складов Юг и Север за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);

        $filter = $this->warehouseFilter($plan->arguments);

        $this->assertSame('in', $filter['operator']);
        $this->assertSame(['Гипермаркет Юг', 'Гипермаркет Север'], $filter['value']);
        $this->assertContains('warehouse', $plan->arguments['dimensions'] ?? []);
    }

    public function test_a_tool_with_a_warehouse_argument_gets_it(): void
    {
        $plan = $this->planner->planAll('какой средний чек в Гипермаркет Казань за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('analyze_average_check', $plan->tool);
        $this->assertSame('Гипермаркет Казань', $plan->arguments['warehouse'] ?? null);
    }

    public function test_a_question_without_a_store_is_left_alone(): void
    {
        $plan = $this->planner->planAll('выручка за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertNull($this->warehouseFilter($plan->arguments));
        $this->assertArrayNotHasKey('warehouse', $plan->arguments);
    }
}

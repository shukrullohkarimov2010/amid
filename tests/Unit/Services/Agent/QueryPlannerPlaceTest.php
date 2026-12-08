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
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Город и формат в вопросе отбирают магазины, а не пропадают молча.
 *
 * Название склада в продажах — название магазина («Гипермаркет Москва
 * Северный»), и по одному слову «в Москве» склад раньше не находился: выручка
 * «в Москве» отвечалась итогом по всей сети, а читалась как московская.
 * Теперь город берётся из справочника магазинов.
 */
final class QueryPlannerPlaceTest extends TestCase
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
            warehouses: new WarehouseResolver($assortment, new FakeStores),
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param  array<string, mixed>  $arguments */
    private function warehouseFilter(array $arguments): mixed
    {
        foreach ($arguments['filters'] ?? [] as $filter) {
            if (($filter['column'] ?? null) === 'warehouse') {
                return $filter;
            }
        }

        return null;
    }

    public function test_a_city_selects_the_stores_of_that_city(): void
    {
        $plan = $this->planner->planAll('какая выручка в Москве за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);

        $filter = $this->warehouseFilter($plan->arguments);

        $this->assertSame('in', $filter['operator']);
        $this->assertEqualsCanonicalizing(
            ['Гипермаркет Москва Северный', 'Супермаркет Москва Заречный', 'Экспресс Москва Парковый'],
            $filter['value'],
        );
        $this->assertNotContains('warehouse', $plan->arguments['dimensions'] ?? [], 'Город — один предмет, а не сравнение его магазинов.');
        $this->assertStringContainsString('городу «Москва»', (string) $plan->focus);
    }

    public function test_a_format_in_the_plural_selects_the_stores_of_that_format(): void
    {
        $plan = $this->planner->planAll('выручка гипермаркетов за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertEqualsCanonicalizing(
            ['Гипермаркет Москва Северный', 'Гипермаркет Омск Северный'],
            (array) $this->warehouseFilter($plan->arguments)['value'],
        );
    }

    public function test_city_and_format_narrow_each_other(): void
    {
        $plan = $this->planner->planAll('выручка в гипермаркетах Москвы за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('Гипермаркет Москва Северный', $this->warehouseFilter($plan->arguments)['value']);
    }

    public function test_a_compound_city_name_is_found(): void
    {
        $plan = $this->planner->planAll('выручка в Нижнем Новгороде за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('Супермаркет Нижний Новгород Заречный', $this->warehouseFilter($plan->arguments)['value']);
    }

    public function test_a_city_word_without_a_preposition_is_not_a_place(): void
    {
        $plan = $this->planner->planAll('выручка москвич за июль 2026')[0] ?? null;

        $this->assertNull($plan === null ? null : $this->warehouseFilter($plan->arguments));
    }

    public function test_a_tool_that_cannot_filter_by_city_says_so(): void
    {
        // Аналитика заказов отбирать по складам не умеет — и признаётся в этом, а не отвечает итогом сети.
        $plan = $this->planner->planAll('сколько заказов в Москве за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('order_analytics', $plan->tool);
        $this->assertArrayNotHasKey('warehouse', $plan->arguments);
        $this->assertArrayNotHasKey('warehouses', $plan->arguments);
        $this->assertStringContainsString('отобрать магазины не умеет', (string) $plan->focus);
    }

    public function test_the_average_check_takes_the_stores_of_the_city(): void
    {
        $plan = $this->planner->planAll('какой средний чек в Москве за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('analyze_average_check', $plan->tool);
        $this->assertNotEmpty($plan->arguments['warehouses'] ?? []);
    }

    public function test_a_named_store_wins_over_its_city(): void
    {
        $plan = $this->planner->planAll('выручка Гипермаркет Север за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('Гипермаркет Север', $this->warehouseFilter($plan->arguments)['value']);
    }

    public function test_the_store_directory_resolves_the_place_itself(): void
    {
        $plan = $this->planner->planAll('сколько магазинов в Москве')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('store_directory', $plan->tool);
        $this->assertArrayNotHasKey('filters', $plan->arguments);
        $this->assertSame('сколько магазинов в москве', $plan->arguments['question']);
    }

    public function test_without_a_directory_the_question_is_answered_as_before(): void
    {
        $assortment = new FakeAssortment;
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores([])),
        );

        $plan = $planner->planAll('какая выручка в Москве за июль 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertNull($this->warehouseFilter($plan->arguments));
    }
}

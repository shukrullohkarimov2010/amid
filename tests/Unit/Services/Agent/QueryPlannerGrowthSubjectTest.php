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
 * Вопрос о росте по категории считает рост категории, а не магазина.
 *
 * Живой прогон: «на сколько рублей выросла выручка молочных продуктов
 * в июле по сравнению с июнем» получал итог по всему магазину — 3 743 531 ₽
 * вместо 828 215 ₽ — и фразу «рост объясняется продажами молочных
 * продуктов». Категория из вопроса в план не попадала вовсе, а число
 * настоящее и проходит любую проверку.
 */
class QueryPlannerGrowthSubjectTest extends TestCase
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

    public function test_a_named_category_reaches_the_comparison(): void
    {
        $plan = $this->planner->planAll(
            'на сколько рублей выросла выручка молочных продуктов в июле 2026 по сравнению с июнем',
        )[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('get_sales_analytics', $plan->tool);
        $this->assertSame('Молочные продукты', $plan->arguments['category'] ?? null);
        $this->assertSame('2026-07-01', $plan->arguments['period_start']);
        $this->assertSame('2026-07-31', $plan->arguments['period_end']);
    }

    public function test_a_growth_question_without_a_subject_stays_a_whole_store_question(): void
    {
        $plan = $this->planner->planAll('на сколько процентов выросла выручка в июле 2026 по сравнению с июнем')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('get_sales_analytics', $plan->tool);
        $this->assertArrayNotHasKey('category', $plan->arguments);
    }

    public function test_a_product_word_is_not_silently_dropped_from_the_comparison(): void
    {
        $plan = $this->planner->planAll('на сколько процентов выросла выручка лимонада в июле 2026 по сравнению с июнем')[0] ?? null;

        // Инструмент сравнения не умеет отбирать по названию товара, поэтому
        // вопрос уходит другим маршрутом; общий итог магазина под именем
        // лимонада — как раз то, чего допустить нельзя.
        if ($plan !== null && $plan->tool === 'get_sales_analytics') {
            $this->fail('Рост по товару отвечен итогом магазина: фильтр по названию потерян.');
        }

        $this->addToAssertionCount(1);
    }
}

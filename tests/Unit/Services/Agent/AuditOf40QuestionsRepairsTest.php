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
 * Прогон 40 вопросов администратора на живой витрине за три месяца (04.12.2026).
 *
 * Слово «октябрь» отбирало конфеты «Красный Октябрь»: выручка за октябрь отвечалась цифрой по двум товарам
 * («530,92» вместо 111 891 331,62), а средний чек, доли магазинов и сравнения с октябрём ломались вместе с ней.
 * «Вчера» после «по каждому магазину» читалось названием магазина; «что не брать», «скоро закончится» и «остатки
 * большие, продажи маленькие» отбирали товары по словам «брать», «скоро», «маленькие» и отвечали «данных нет».
 */
final class AuditOf40QuestionsRepairsTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04');

        $assortment = new FakeAssortment(
            names: [
                'Конфеты карамель Алёнка вареная сгущенка Красный Октябрь',
                'Конфеты шоколадные Красный Октябрь Трюфель',
                'Конфеты вафельные Красный Октябрь Алёнка конверт',
                'Молоко «Простоквашино» 3,2% 0,9 л',
            ],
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

    /** @return list<QueryPlan> */
    private function plans(string $question): array
    {
        return $this->planner->planAll($question);
    }

    /** @param  array<string, mixed>  $arguments */
    private function assertNoProductFilter(array $arguments): void
    {
        foreach ((array) ($arguments['filters'] ?? []) as $filter) {
            $this->assertNotSame('product_name', $filter['column'] ?? null, 'слово вопроса стало отбором по товару: '.json_encode($filter, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_a_month_is_a_period_not_a_product_even_when_a_brand_contains_its_name(): void
    {
        foreach ([
            'выручка за октябрь',
            'топ 10 товаров по выручке за октябрь',
            'выручка по магазинам за октябрь, топ 5',
            'средний чек по всем магазинам за октябрь',
            'доля каждого магазина в общей выручке за октябрь',
            'выручка за сентябрь и октябрь',
        ] as $question) {
            $plans = $this->plans($question);

            $this->assertNotSame([], $plans, $question);
            $this->assertNoProductFilter($plans[0]->arguments);
        }
    }

    public function test_two_months_without_a_cut_are_a_series_by_month_not_one_sum(): void
    {
        $plan = $this->plans('сравни сентябрь и октябрь 2026 по выручке')[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['month'], $plan->arguments['dimensions']);
        $this->assertSame('2026-09-01', $plan->arguments['period_start']);
        $this->assertSame('2026-10-31', $plan->arguments['period_end']);
        $this->assertNoProductFilter($plan->arguments);
    }

    public function test_a_comparison_with_a_cut_stays_a_difference_per_element(): void
    {
        $plan = $this->plans('сравни все магазины сентябрь и октябрь')[0];

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('warehouse', $plan->arguments['dimension']);
    }

    public function test_the_last_days_against_the_previous_ones_are_compared(): void
    {
        $plan = $this->plans('сравни выручку за последние 7 дней с предыдущими 7 днями')[0];

        $this->assertSame('get_sales_analytics', $plan->tool);
        $this->assertSame('previous_period', $plan->arguments['compare_period']);
        $this->assertSame('last_7_days', $plan->arguments['period']);
    }

    public function test_the_two_halves_of_a_month_are_two_named_periods(): void
    {
        $plan = $this->plans('сравни первую и вторую половину ноября по выручке')[0];

        $this->assertSame('get_sales_analytics', $plan->tool);
        $this->assertSame('2026-11-16', $plan->arguments['period_start']);
        $this->assertSame('2026-11-30', $plan->arguments['period_end']);
        $this->assertSame('2026-11-01', $plan->arguments['compare_start']);
        $this->assertSame('2026-11-15', $plan->arguments['compare_end']);
    }

    public function test_the_days_of_a_month_are_ranked_by_day(): void
    {
        $plan = $this->plans('в какие дни ноября выручка была максимальной')[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['day'], $plan->arguments['dimensions']);
        $this->assertSame('desc', $plan->arguments['order_direction']);
        $this->assertSame('2026-11-01', $plan->arguments['period_start']);
        $this->assertNoProductFilter($plan->arguments);
    }

    public function test_yesterday_after_a_store_word_is_a_period_not_a_store(): void
    {
        $plan = $this->plans('сколько чеков по каждому магазину вчера')[0];

        $this->assertSame('yesterday', $plan->arguments['period']);
        $this->assertSame(['warehouse'], $plan->arguments['dimensions']);
        $this->assertSame(['orders_count'], $plan->arguments['measures']);
    }

    public function test_checks_and_the_average_check_of_one_day_are_one_question(): void
    {
        $plans = $this->plans('сколько чеков было вчера и какой средний чек');

        $this->assertCount(1, $plans);
        $this->assertSame('yesterday', $plans[0]->arguments['period']);
        $this->assertContains('average_check', $plans[0]->arguments['measures']);
        $this->assertContains('orders_count', $plans[0]->arguments['measures']);
    }

    public function test_what_not_to_buy_goes_to_the_assortment_analysis(): void
    {
        $plan = $this->plans('какие товары ты не рекомендуешь брать')[0];

        $this->assertSame('abc_xyz_analysis', $plan->tool);
        $this->assertNoProductFilter($plan->arguments);
    }

    public function test_stock_questions_in_plain_words_go_to_the_stock_analysis(): void
    {
        $this->assertSame('stockout_risk', $this->plans('какие товары скоро закончатся на складе')[0]->arguments['action']);
        $this->assertSame('stockout_risk', $this->plans('какие товары нужно срочно дозаказать')[0]->arguments['action']);
        $this->assertSame('dead_stock', $this->plans('по каким товарам остатки большие а продажи маленькие')[0]->arguments['action']);
    }

    public function test_the_assortment_word_is_the_subject_of_the_analysis_not_a_product(): void
    {
        $plan = $this->plans('что убрать из ассортимента')[0];

        $this->assertSame('abc_xyz_analysis', $plan->tool);
        $this->assertNoProductFilter($plan->arguments);
    }
}

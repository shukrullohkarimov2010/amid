<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use ReflectionMethod;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Названный месяц, год или сравнение доходит до КАЖДОГО инструмента.
 *
 * Живой прогон нашёл семейство одной ошибки: «средний чек за июль»,
 * «ABC анализ за июнь», «сколько клиентов вернулось в июле», «что подорожало
 * в июле», «сколько заказов в июле» отвечались за последние 90 или 30 дней —
 * названный месяц был понятен только сводной таблице, остальные восемь
 * инструментов брали окно по умолчанию, и ни один рубеж проверки чисел этого
 * не видит: число настоящее, период чужой.
 */
class NamedPeriodsInEveryToolTest extends TestCase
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
     * @return array<string, array{string, string}>
     */
    public static function monthQuestions(): array
    {
        return [
            'средний чек' => ['какой средний чек за июль', 'analyze_average_check'],
            'корзина' => ['что покупают вместе с молоком в июле', 'basket_analysis'],
            'ABC' => ['сделай ABC анализ за июнь', 'abc_xyz_analysis'],
            'удержание' => ['сколько клиентов вернулось в июле', 'customer_retention'],
            'цены' => ['что подорожало в июле', 'analyze_price_change'],
            'заказы' => ['сколько заказов в июле', 'order_analytics'],
        ];
    }

    /**
     * @dataProvider monthQuestions
     */
    public function test_a_named_month_reaches_the_tool(string $question, string $tool): void
    {
        $plan = $this->planner->planAll($question)[0] ?? null;

        $this->assertNotNull($plan, $question);
        $this->assertSame($tool, $plan->tool);
        $this->assertArrayNotHasKey('period', $plan->arguments, 'окно по умолчанию не должно остаться рядом с названным месяцем');
        $this->assertStringStartsWith('2026-0', (string) ($plan->arguments['period_start'] ?? ''));
        $this->assertSame($plan->arguments['period_end'] === '2026-07-31' || $plan->arguments['period_end'] === '2026-06-30', true);
    }

    public function test_two_months_of_the_average_check_are_a_series_by_month(): void
    {
        $plan = $this->planner->planAll('как изменился средний чек в июле 2026 по сравнению с июнем')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['average_check'], $plan->arguments['measures']);
        $this->assertSame(['month'], $plan->arguments['dimensions']);
        $this->assertSame('2026-06-01', $plan->arguments['period_start']);
        $this->assertSame('2026-07-31', $plan->arguments['period_end']);
    }

    public function test_year_over_year_is_a_two_point_series_not_a_filter_by_a_growth_verb(): void
    {
        $plan = $this->planner->planAll('растёт ли выручка год к году, 2025 к 2024')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('analyze_trend', $plan->tool);
        $this->assertSame('year', $plan->arguments['grain']);
        $this->assertArrayNotHasKey('filters', $plan->arguments, '«растёт» — глагол, а не начало названия товара');
    }

    public function test_the_lowest_category_is_sorted_ascending_and_is_not_a_shortfall_question(): void
    {
        $plan = $this->planner->planAll('какая категория продаётся хуже всех в июле 2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('asc', $plan->arguments['order_direction']);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
    }

    public function test_a_turnover_question_is_a_total_not_a_list_of_products(): void
    {
        $plan = $this->planner->planAll('какой товарооборот за 07.2026')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame(['revenue'], $plan->arguments['measures']);
        $this->assertArrayNotHasKey('dimensions', $plan->arguments);
    }

    public function test_the_largest_order_is_a_query_not_a_pick_from_a_list(): void
    {
        $plan = $this->planner->planAll('какой самый крупный заказ по сумме')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('orders', $plan->arguments['table']);
        $this->assertSame(['max_order'], $plan->arguments['measures']);
    }

    public function test_a_future_tense_revenue_question_is_a_forecast_and_is_declined(): void
    {
        $gap = (new DataGapAdvisor)->find('какая выручка будет в 2031 году');

        $this->assertNotNull($gap);
        $this->assertStringContainsString('не строю', (new DataGapAdvisor)->answer($gap));
    }

    public function test_the_weekday_ranking_uses_a_long_window(): void
    {
        $plan = $this->planner->planAll('в какой день недели выручка максимальная')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame(['weekday'], $plan->arguments['dimensions']);
        $this->assertSame('last_90_days', $plan->arguments['period']);
    }

    public function test_every_status_reaches_the_answer_even_when_the_model_named_three(): void
    {
        $agent = app(AgentService::class);
        $method = new ReflectionMethod($agent, 'withStatusTable');
        $method->setAccessible(true);

        $call = new ToolCall('c', 'order_analytics', [], [
            'success' => true,
            'data' => [
                'action' => 'status_breakdown',
                'statuses' => [
                    ['status' => 'Доставлен', 'orders' => 2674, 'orders_share_percent' => 51.97, 'amount' => 12107155.75],
                    ['status' => 'Новый', 'orders' => 467, 'orders_share_percent' => 9.08, 'amount' => 2163436.27],
                    ['status' => 'Отменён', 'orders' => 345, 'orders_share_percent' => 6.71, 'amount' => 1493188.42],
                ],
            ],
        ]);

        $partial = 'Крупнейший статус — «Доставлен».';
        $filled = $method->invoke($agent, $partial, [$call]);

        $this->assertStringContainsString('Отменён', $filled);
        $this->assertStringContainsString('Новый', $filled);
        $this->assertStringContainsString('345', $filled);

        // Полный пересказ модели не дописывается.
        $complete = 'Доставлен — 2674, Новый — 467, Отменён — 345.';
        $this->assertSame($complete, $method->invoke($agent, $complete, [$call]));
    }
}

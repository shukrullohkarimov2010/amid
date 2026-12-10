<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\Agent\QueryPlan;
use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Agent\AudienceProfiles;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\ProductGroups;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\VerifiedLine;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Прогон 70 вопросов 08.12.2026: ответы, расходившиеся с витриной или не отвечавшие на спрошенное.
 */
final class SeventyQuestionFixesTest extends TestCase
{
    private const AMID_3 = 'Магазин Амид- 3 (13 мкр.)';

    private const AMID_4 = 'Магазин Амид- 4 (Шелкокомбинат)';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-12-08');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function planner(): QueryPlanner
    {
        Http::fake(fn () => Http::response(json_encode(['first_date' => '2026-09-06', 'last_date' => '2026-12-04', 'rows' => 1000])));

        $assortment = new FakeAssortment(
            names: ['Банан кг', 'Салат Амид', 'Тухм Акция', 'Газированный напиток Coca-Cola 1,5л'],
            categories: ['Банан', 'Яйцо куриное шт', 'Яйцо куриное по 10шт', 'Пакет Майка', 'Хлеб белый', 'Нон оби', 'Колы', 'Энергетик'],
            categoryOfStem: ['банан' => 'Банан'],
            warehouses: [self::AMID_3, self::AMID_4],
        );

        return new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );
    }

    /**
     * @param  list<string>  $chain
     * @return list<QueryPlan>
     */
    private function planChain(array $chain): array
    {
        $planner = $this->planner();
        $question = array_pop($chain);
        $history = array_reverse($chain);

        return $planner->planAll($question, null, $history[0] ?? null, array_slice($history, 1));
    }

    public function test_the_share_of_one_store_is_counted_against_the_whole_chain(): void
    {
        $plans = $this->planChain(['какая доля магазина амид 4 в выручке сети за ноябрь']);

        $this->assertCount(1, $plans);
        $this->assertTrue($plans[0]->arguments['share_of_whole']);
        $this->assertArrayNotHasKey('dimensions', $plans[0]->arguments);
        $this->assertSame(self::AMID_4, $plans[0]->arguments['filters'][0]['value']);
    }

    public function test_sold_at_a_loss_is_a_threshold_on_the_total_of_each_product(): void
    {
        $plan = $this->planChain(['какие товары продавались в убыток в ноябре'])[0];

        $this->assertSame([['measure' => 'margin', 'max_value' => 0]], $plan->arguments['materiality']);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
    }

    public function test_an_average_price_for_a_named_month_comes_from_sales(): void
    {
        $plan = $this->planChain(['средняя цена бананов в ноябре'])[0];

        $this->assertArrayNotHasKey('table', $plan->arguments);
        $this->assertContains('average_price', $plan->arguments['measures']);
        $this->assertSame('2026-11-01', $plan->arguments['period_start']);
    }

    public function test_out_of_stock_is_not_a_product_called_net(): void
    {
        $plan = $this->planChain(['каких товаров нет в наличии'])[0];

        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame([['measure' => 'quantity', 'at_most' => 0]], $plan->arguments['materiality']);
        $this->assertArrayNotHasKey('filters', $plan->arguments);
    }

    public function test_transfers_between_stores_show_both_directions(): void
    {
        $plan = $this->planChain(['перемещения между магазинами за ноябрь'])[0];

        $this->assertSame(['from_warehouse', 'to_warehouse'], $plan->arguments['dimensions']);
        $this->assertSame('2026-11-30', $plan->arguments['period_end']);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function groupWords(): array
    {
        return [
            'яйца' => ['сколько продали яиц', ['eggs']],
            'киндер — не яйца' => ['сколько продали яиц киндер', []],
            'пакеты' => ['сколько пакетов продали', ['bags']],
            'молоко в пакете — не пакеты' => ['молоко в пакете', ['milk']],
            'чай в пакетиках' => ['чай в пакетиках', []],
            'хлеб или лепёшки' => ['что лучше хлеб или лепешки', ['bread', 'flatbread']],
        ];
    }

    /**
     * @param  list<string>  $keys
     */
    #[DataProvider('groupWords')]
    public function test_everyday_group_words(string $question, array $keys): void
    {
        $this->assertSame($keys, array_column(ProductGroups::namedIn($question), 'key'));
    }

    public function test_eggs_are_counted_over_egg_categories_and_not_over_names(): void
    {
        $plan = $this->planChain(['сколько продали яиц за ноябрь'])[0];

        $this->assertSame([['column' => 'category', 'operator' => 'in', 'value' => ['Яйцо куриное шт', 'Яйцо куриное по 10шт']]], $plan->arguments['filters']);
        $this->assertSame(['quantity', 'revenue'], $plan->arguments['measures']);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
    }

    public function test_which_of_them_grew_compares_the_two_months_of_the_conversation(): void
    {
        $plan = $this->planChain(['топ 5 категорий по выручке за ноябрь', 'а за октябрь?', 'какая из них выросла больше всего'])[0];

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('2026-11-01', $plan->arguments['period_start']);
        $this->assertSame('2026-10-01', $plan->arguments['baseline_start']);
        $this->assertSame(5, $plan->arguments['among_top']);
    }

    public function test_the_difference_between_them_takes_both_stores_from_the_conversation(): void
    {
        $plan = $this->planChain(['выручка амид 4 за ноябрь', 'а амид 3?', 'а какая разница между ними?'])[0];

        $this->assertTrue($plan->arguments['difference']);
        $this->assertEqualsCanonicalizing([self::AMID_3, self::AMID_4], $plan->arguments['filters'][0]['value']);
        $this->assertSame('2026-11-01', $plan->arguments['period_start']);
    }

    public function test_their_margin_is_added_to_the_same_ranking(): void
    {
        $plan = $this->planChain(['топ 5 товаров по выручке за ноябрь', 'какая у них маржа'])[0];

        $this->assertContains('margin', $plan->arguments['measures']);
        $this->assertSame('revenue', $plan->arguments['measures'][0]);
        $this->assertSame('revenue', $plan->arguments['order_by']);
        $this->assertSame(5, $plan->arguments['limit']);
    }

    public function test_the_lowest_week_keeps_the_product_and_compares_full_weeks_only(): void
    {
        $plan = $this->planChain(['продажи бананов по неделям за ноябрь', 'в какой неделе было меньше всего'])[0];

        $this->assertSame(['week'], $plan->arguments['dimensions']);
        $this->assertSame('asc', $plan->arguments['order_direction']);
        $this->assertSame('Банан', $plan->arguments['filters'][0]['value']);
        $this->assertSame('2026-11-02', $plan->arguments['period_start']);
        $this->assertSame('2026-11-29', $plan->arguments['period_end']);
    }

    public function test_write_off_reasons_in_a_store_are_grouped_by_operation(): void
    {
        $plan = $this->planChain(['сколько списали за ноябрь', 'по магазинам', 'а по причинам в амид 4?'])[0];

        $this->assertSame(['operation'], $plan->arguments['dimensions']);
        $this->assertSame(self::AMID_4, $plan->arguments['filters'][0]['value']);
    }

    public function test_write_offs_as_a_percent_of_revenue_are_asked_from_the_tool(): void
    {
        $plan = $this->planChain(['списания в процентах от выручки по магазинам за ноябрь'])[0];

        $this->assertTrue($plan->arguments['percent_of_revenue']);
    }

    public function test_the_average_check_by_week_is_a_series_of_full_weeks(): void
    {
        $plan = $this->planChain(['как менялся средний чек по неделям в ноябре'])[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['week'], $plan->arguments['dimensions']);
        $this->assertSame('2026-11-02', $plan->arguments['period_start']);
    }

    public function test_checks_named_next_to_the_average_check_are_counted(): void
    {
        $plan = $this->planChain(['сравни амид 3 и амид 4 по выручке, чекам и среднему чеку за ноябрь'])[0];

        $this->assertContains('orders_count', $plan->arguments['measures']);
    }

    public function test_a_top_inside_a_named_category_stays_a_top_of_products(): void
    {
        $question = 'топ 10 энергетиков по выручке за ноябрь';
        $plan = $this->planner()->planAll($question, (new AudienceProfiles)->resolve(null, $question))[0];

        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
    }

    public function test_which_of_them_grew_is_not_answered_by_the_change_of_their_sum(): void
    {
        $method = new ReflectionMethod(AgentService::class, 'withPremiseNote');
        $call = new ToolCall('1', 'explain_change', ['among_top' => 5], ['success' => true, 'data' => [
            'totals' => ['current' => 90, 'baseline' => 100, 'change_absolute' => -10, 'change_percent' => -10],
        ]]);

        $this->assertSame('Больше всего выросло мясо.', $method->invoke(app(AgentService::class), 'Больше всего выросло мясо.', [$call], 'какая из них выросла больше всего'));
    }

    public function test_prices_that_are_not_filled_in_are_left_out_of_a_price_list(): void
    {
        $this->fakeMart(static fn (string $sql): array => str_contains($sql, 'price > 0') && str_contains($sql, 'GROUP BY')
            ? [['d_name' => 'Coca-Cola 1,5л', 'm_average_price' => 10.9]]
            : [['d_name' => 'Акция', 'm_average_price' => 0]]);

        $result = app(PivotQueryTool::class)->execute(['table' => 'nomenclature', 'measures' => ['average_price'], 'dimensions' => ['name']]);

        $this->assertSame('Coca-Cola 1,5л', $result['data']['rows'][0]['name']);
        $this->assertStringContainsString('не заполнена', $result['data']['conclusion']);
    }

    /**
     * @param  callable(string): list<array<string, mixed>>  $answer
     */
    private function fakeMart(callable $answer): void
    {
        Http::fake(function (Request $request) use ($answer) {
            $sql = $request->body();
            $rows = match (true) {
                str_contains($sql, 'min(date) AS first_date') => [['first_date' => '2026-09-06', 'last_date' => '2026-12-04', 'rows' => 1000]],
                str_contains($sql, 'max(updated_at)') => [['updated_at' => '2026-12-04 03:00:00']],
                default => $answer($sql),
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });
    }

    public function test_a_series_names_its_extremes_by_value_and_not_by_position(): void
    {
        $this->fakeMart(static fn (string $sql): array => str_contains($sql, 'GROUP BY') ? [
            ['d_week' => '2026-11-02', 'm_revenue' => 300],
            ['d_week' => '2026-11-09', 'm_revenue' => 100],
            ['d_week' => '2026-11-16', 'm_revenue' => 200],
        ] : [['m_revenue' => 600]]);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'dimensions' => ['week'], 'order_by' => 'week', 'order_direction' => 'asc',
            'period_start' => '2026-11-02', 'period_end' => '2026-11-22',
        ]);

        $this->assertStringContainsString('Наибольшее значение — «неделя с 02.11.2026»', $result['data']['conclusion']);
        $this->assertStringContainsString('Наименьшее значение — «неделя с 09.11.2026»', $result['data']['conclusion']);
    }

    public function test_the_difference_is_counted_by_the_tool(): void
    {
        $this->fakeMart(static fn (string $sql): array => str_contains($sql, 'GROUP BY') ? [
            ['d_warehouse' => self::AMID_4, 'm_revenue' => 150],
            ['d_warehouse' => self::AMID_3, 'm_revenue' => 100],
        ] : (str_contains($sql, 'DISTINCT') ? [['value' => self::AMID_3], ['value' => self::AMID_4]] : [['m_revenue' => 250]]));

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'dimensions' => ['warehouse'], 'order_by' => 'revenue', 'limit' => 2, 'difference' => true,
            'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
        ]);

        $this->assertEquals(50, $result['data']['difference']);
        $this->assertStringContainsString('на 50%', $result['data']['answer_appendix']);
    }

    public function test_write_offs_are_divided_by_the_revenue_of_the_same_store(): void
    {
        $this->fakeMart(static fn (string $sql): array => match (true) {
            str_contains($sql, 'AS rev FROM') => [['item' => self::AMID_3, 'rev' => 1000]],
            str_contains($sql, 'GROUP BY') => [['d_warehouse' => self::AMID_3, 'm_writeoff_amount' => 25]],
            default => [['m_writeoff_amount' => 25]],
        });

        $result = app(PivotQueryTool::class)->execute([
            'table' => 'writeoffs', 'measures' => ['writeoff_amount'], 'dimensions' => ['warehouse'], 'percent_of_revenue' => true,
            'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
        ]);

        $this->assertEquals(2.5, $result['data']['rows'][0]['percent_of_revenue']);
        $this->assertStringContainsString('2,50 %', $result['data']['answer_appendix']);
    }

    public function test_a_product_without_a_name_and_a_threshold_are_explained_under_the_answer(): void
    {
        $call = new ToolCall('1', 'run_pivot_query', [
            'measures' => ['margin'], 'dimensions' => ['product_name'], 'materiality' => [['measure' => 'margin', 'max_value' => 0]],
        ], ['success' => true, 'data' => [
            'table' => 'sales',
            'measures' => [['key' => 'margin']],
            'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'],
        ]]);

        $tail = app(VerifiedLine::class)->tailFor([$call], 'Меньше всего — 00000007683.');

        $this->assertStringContainsString('вместо названия записан код', $tail);
        $this->assertStringContainsString('маржа меньше 0', $tail);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Прогон 30 сложных вопросов 09.12.2026 и случайный отбор по категории из-за слова вопроса.
 */
final class ThirtyQuestionFixesTest extends TestCase
{
    private const CATEGORIES = [
        'Банан', 'Молоко пастеризованное', 'Хлеб белый', 'Каймак 25% и ниже', 'Соли Для Ванн', 'Соль обычная', 'Соль морская', 'Авто-Шампунь',
        'Кабели для смартфонов', 'Прокладки ежедневные', 'Приправа для первых блюд',
    ];

    private const NAMES = [
        'Банан кг', 'Соль поваренная 1кг', 'Соль морская 500г', 'Соль йодированная 1кг',
        'Шампунь Head 400 мл', 'Шампунь Elseve 400 мл', 'Шампунь Чистая линия 250 мл',
        'Молоко Простоквашино 1л', 'Хлеб белый нарезной',
    ];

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

    private function resolver(): SubjectResolver
    {
        return new SubjectResolver(new FakeAssortment(names: self::NAMES, categories: self::CATEGORIES, categoryOfStem: []));
    }

    /**
     * @param  list<string>  $chain
     * @return list<QueryPlan>
     */
    private function planChain(array $chain): array
    {
        Http::fake(fn () => Http::response(json_encode(['first_date' => '2026-09-06', 'last_date' => '2026-12-04', 'rows' => 1000])));

        $assortment = new FakeAssortment(
            names: self::NAMES,
            categories: self::CATEGORIES,
            categoryOfStem: ['банан' => 'Банан'],
            warehouses: ['Магазин Амид- 4 (Шелкокомбинат)'],
        );
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );

        $question = array_pop($chain);
        $history = array_reverse($chain);

        return $planner->planAll($question, null, $history[0] ?? null, array_slice($history, 1));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function wordsThatNameNoCategory(): array
    {
        return [
            'порог' => ['рентабельность ниже 10 процентов', 'Каймак 25% и ниже'],
            'соль' => ['продажи соли', 'Соли Для Ванн'],
            'шампунь' => ['продажи шампуня', 'Авто-Шампунь'],
            'ежедневные' => ['ежедневные продажи', 'Прокладки ежедневные'],
            'первые' => ['первые пять товаров', 'Приправа для первых блюд'],
        ];
    }

    #[DataProvider('wordsThatNameNoCategory')]
    public function test_a_word_inside_a_category_title_does_not_select_that_category(string $question, string $category): void
    {
        $this->assertNotSame($category, $this->resolver()->resolve($question)?->term);
    }

    public function test_a_category_named_by_its_own_words_is_still_found(): void
    {
        $this->assertSame('Молоко пастеризованное', $this->resolver()->resolve('выручка молока пастеризованного')?->term);
    }

    public function test_a_bare_percent_threshold_lists_the_categories_under_it(): void
    {
        $plan = $this->planChain(['рентабельность ниже 10 процентов за ноябрь'])[0];

        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertSame([['measure' => 'margin_percent', 'max_value' => 10]], $this->numbers($plan->arguments['materiality']));
        $this->assertArrayNotHasKey('filters', $plan->arguments);
    }

    public function test_below_cost_means_a_negative_margin_by_product(): void
    {
        $plan = $this->planChain(['какие товары в ноябре продавались ниже себестоимости'])[0];

        $this->assertSame('margin', $plan->arguments['materiality'][0]['measure']);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertArrayNotHasKey('filters', $plan->arguments);
    }

    public function test_the_ranking_follows_the_measure_named_after_by(): void
    {
        $plan = $this->planChain(['топ 10 категорий по марже за ноябрь и их рентабельность'])[0];

        $this->assertSame('margin', $plan->arguments['order_by']);
    }

    public function test_a_number_written_in_words_is_not_a_product(): void
    {
        $plan = $this->planChain(['магазины с выручкой ниже 3 миллионов за ноябрь'])[0];

        $this->assertArrayNotHasKey('filters', $plan->arguments);
    }

    public function test_weekdays_are_counted_together_with_the_number_of_days(): void
    {
        $plan = $this->planChain(['в какой день недели самая большая выручка за ноябрь'])[0];

        $this->assertContains('days_count', $plan->arguments['measures']);
    }

    public function test_a_follow_up_to_two_goods_keeps_both_of_them(): void
    {
        $plans = $this->planChain(['выручка по молоку и хлебу за ноябрь', 'а в октябре']);

        $this->assertCount(2, $plans);
        $this->assertNotSame($plans[0]->arguments['filters'], $plans[1]->arguments['filters']);

        foreach ($plans as $plan) {
            $this->assertSame('2026-10-01', $plan->arguments['period_start']);
        }
    }

    public function test_they_are_the_same_goods_in_another_month(): void
    {
        $plan = $this->planChain(['топ 5 товаров по выручке за ноябрь', 'а в октябре как они продавались'])[0];

        $this->assertSame('2026-10-01', $plan->arguments['period_start']);
        $this->assertSame('2026-11-01', $plan->arguments['within_top']['period_start']);
        $this->assertSame(5, $plan->arguments['within_top']['limit']);
    }

    public function test_the_margin_of_them_is_totalled_over_them_only(): void
    {
        $plan = $this->planChain(['топ 5 товаров по выручке за ноябрь', 'какая у них маржа'])[0];

        $this->assertContains('margin', $plan->arguments['measures']);
        $this->assertSame('product_name', $plan->arguments['within_top']['dimension']);
    }

    public function test_top_sellers_without_stock_join_the_ranking_and_the_stock(): void
    {
        $plan = $this->planChain(['у каких товаров из топ 50 по выручке за ноябрь сейчас нулевой остаток'])[0];

        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame([['measure' => 'quantity', 'at_most' => 0]], $plan->arguments['materiality']);
        $this->assertSame(50, $plan->arguments['within_top']['limit']);
        $this->assertSame('2026-11-30', $plan->arguments['within_top']['period_end']);
    }

    public function test_a_member_of_the_ranking_without_a_stock_row_is_named(): void
    {
        // Запрос остатков теперь тоже называет продажи (подзапрос правила условного слоя 1С): рейтинг продаж отличается тем, что читает только их.
        $this->fakeMart(static fn (string $sql): array => match (true) {
            ! str_contains($sql, 'analytics.stock') && str_contains($sql, 'sales') && str_contains($sql, 'GROUP BY') => [
                ['d_product_name' => 'Банан кг', 'm_revenue' => 200],
                ['d_product_name' => 'Хлеб белый нарезной', 'm_revenue' => 100],
            ],
            str_contains($sql, 'GROUP BY') => [['d_product_name' => 'Банан кг', 'm_quantity' => -3]],
            default => [['m_quantity' => -3]],
        });

        $result = app(PivotQueryTool::class)->execute([
            'table' => 'stock', 'measures' => ['quantity'], 'dimensions' => ['product_name'],
            'within_top' => ['dimension' => 'product_name', 'measure' => 'revenue', 'limit' => 2, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30'],
        ]);

        $this->assertSame(['members' => 2, 'without_rows' => 1], $result['data']['within_top']);
        $this->assertStringContainsString('Хлеб белый нарезной', $result['data']['answer_appendix']);
        $this->assertStringContainsString('это не ноль', $result['data']['answer_appendix']);
    }

    public function test_goods_sold_without_any_stock_row_are_mentioned_under_the_out_of_stock_list(): void
    {
        $this->fakeMart(static fn (string $sql): array => match (true) {
            str_contains($sql, 'NOT IN') => [['goods' => 1699]],
            str_contains($sql, 'GROUP BY') => [['d_product_name' => 'Банан кг', 'm_quantity' => -3]],
            default => [['m_quantity' => -3]],
        });

        $result = app(PivotQueryTool::class)->execute([
            'table' => 'stock', 'measures' => ['quantity'], 'dimensions' => ['product_name'], 'disclose_unlisted' => true,
        ]);

        $this->assertSame(1699, $result['data']['sold_without_stock_row']);
        $this->assertStringContainsString('1 699', $result['data']['answer_appendix']);
    }

    /**
     * Границы порога приходят то целым, то дробным числом: сравниваются значения.
     *
     * @param  list<array<string, mixed>>  $materiality
     * @return list<array<string, mixed>>
     */
    private function numbers(array $materiality): array
    {
        return array_map(
            static fn (array $rule): array => array_map(static fn (mixed $value): mixed => is_float($value) ? (int) $value : $value, $rule),
            $materiality,
        );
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
}

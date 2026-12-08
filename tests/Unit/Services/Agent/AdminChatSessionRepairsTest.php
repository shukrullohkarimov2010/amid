<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Agent\WriteRequestDetector;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Живой диалог администратора 2026-12-04: четыре вопроса из шести отвечались не о том.
 *
 * «Посмотри обе артикула…» — слово «посмотри» стало товаром, и выручка раскрасок «Посмотри и раскрась» была выдана
 * за продажи двух артикулов яиц; «чеков с суммой больше 1000 сомони» — «сомони» стало товаром, а порог по сумме чека
 * терялся (верно по витрине: 7 977 чеков в октябре, а не 210 и не отказ); «продажи номенклатуры X по магазинам и по дням»
 * отвечались числом артикулов.
 */
final class AdminChatSessionRepairsTest extends TestCase
{
    private const FIRST = 'посмотри продажи номенклатуры - тухм акция и сравни по магазинам и по дням где есть упущения по причине не выкладки товара на полку';

    private const SECOND = 'посмотри обе артикула, и данные по продажам по ним по дням';

    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04');

        $assortment = new FakeAssortment(
            names: [
                'Тухм Акция', 'Тухм Пахтакор акция', 'Тухм Саховат С-1',
                'Раскраска Посмотри и раскрась', 'Книга Красная таблетка. Посмотри правде в глаза!',
                'Сыр Полутвердый Шири Душанбе Сомониён', 'Книга Исмоили Сомони. Бароти Абдурахмон',
            ],
            categories: ['Яйцо куриное шт', 'Книги'],
            warehouses: ['Магазин Амид-18', 'Магазин Амид-21', 'Магазин Амид- 4 (Шелкокомбинат)'],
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

    /**
     * @param  list<string>  $earlier
     * @return list<QueryPlan>
     */
    private function plans(string $question, ?string $previous = null, array $earlier = []): array
    {
        return $this->planner->planAll($question, null, $previous, $earlier);
    }

    /**
     * @return list<string>
     */
    private function productWords(QueryPlan $plan): array
    {
        foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
            if (in_array($filter['column'] ?? null, ['product_name', 'name'], true)) {
                return array_values((array) $filter['value']);
            }
        }

        return [];
    }

    public function test_sales_of_a_nomenclature_item_are_sales_not_a_count_of_articles(): void
    {
        $plans = $this->plans(self::FIRST);

        $this->assertNotSame([], $plans);

        foreach ($plans as $plan) {
            $this->assertNotSame('nomenclature', $plan->arguments['table'] ?? 'sales', 'продажи не считаются по справочнику');
            $this->assertNotSame('search_nomenclature', $plan->tool, 'слово «полку» не товар');
            $this->assertEqualsCanonicalizing(['акция', 'тухм'], $this->productWords($plan), $plan->tool.' потерял товар');
        }

        $byStore = array_values(array_filter($plans, static fn (QueryPlan $plan): bool => in_array('warehouse', (array) ($plan->arguments['dimensions'] ?? []), true)));

        $this->assertNotSame([], $byStore, 'нужен разрез по магазинам');
        $this->assertContains('days_count', $byStore[0]->arguments['measures'], 'для упущений нужно число дней с продажами');
        $this->assertSame('days_count', $byStore[0]->arguments['order_by'] ?? null, 'магазины с наименьшим числом дней продаж — первыми');
        $this->assertSame('asc', $byStore[0]->arguments['order_direction'] ?? null);
        $this->assertStringContainsString('НЕТ данных о выкладке', (string) $byStore[0]->focus);
        $this->assertContains('analyze_trend', array_map(static fn (QueryPlan $plan): string => $plan->tool, $plans), 'нужна динамика по дням');
    }

    public function test_a_request_without_content_asks_what_to_show_instead_of_inventing_a_product(): void
    {
        foreach (['создай виджет', 'Создай виджет, пожалуйста', 'сделай мне график', 'покажи отчёт', 'построй график'] as $question) {
            $this->assertTrue($this->planner->isBareRequest($question), $question);
        }

        foreach (['создай виджет выручка по магазинам', 'покажи график выручки', 'выручка за октябрь', 'тухм акция'] as $question) {
            $this->assertFalse($this->planner->isBareRequest($question), $question);
        }
    }

    public function test_create_verbs_are_not_products(): void
    {
        foreach ($this->plans('создай тухм акция по дням') as $plan) {
            $this->assertNotContains('создай', $this->productWords($plan));
        }
    }

    public function test_two_named_products_are_compared_each_with_its_own_result(): void
    {
        $plans = $this->plans('сравни выручку тухм акция и тухм саховат за ноябрь');

        $this->assertCount(2, $plans);
        $this->assertEqualsCanonicalizing(['акция', 'тухм'], $this->productWords($plans[0]));
        $this->assertEqualsCanonicalizing(['саховат', 'тухм'], $this->productWords($plans[1]));

        foreach ($plans as $plan) {
            $this->assertSame(['revenue'], $plan->arguments['measures']);
            $this->assertSame('2026-11-01', $plan->arguments['period_start']);
            $this->assertStringContainsString('один из двух сравниваемых товаров', (string) $plan->focus);
        }
    }

    public function test_building_a_view_is_not_a_write_request_but_writes_and_deletes_still_are(): void
    {
        $detector = new WriteRequestDetector;

        foreach (['создай виджет выручка по магазинам за ноябрь', 'создай виджет по магазинам', 'сделай график по чекам'] as $question) {
            $this->assertFalse($detector->isWriteRequest($question), $question);
        }

        foreach (['создай магазин Тест', 'создай клиента Иванов', 'создай виджет и удали продажи за июль', 'создай отчёт и очисти таблицу продаж'] as $question) {
            $this->assertTrue($detector->isWriteRequest($question), $question);
        }
    }

    public function test_the_word_look_is_a_request_not_a_product(): void
    {
        $plans = $this->plans('посмотри продажи за октябрь');

        $this->assertNotSame([], $plans);

        foreach ($plans as $plan) {
            $this->assertNotContains('посмотри', $this->productWords($plan));
        }
    }

    public function test_both_articles_are_the_products_named_in_the_previous_question(): void
    {
        $plans = $this->plans(self::SECOND, self::FIRST);

        $this->assertNotSame([], $plans);
        $this->assertSame('analyze_trend', $plans[0]->tool);
        $this->assertEqualsCanonicalizing(['акция', 'тухм'], $this->productWords($plans[0]));
    }

    public function test_both_articles_with_nothing_named_before_get_no_plan_instead_of_the_whole_chain(): void
    {
        $this->assertSame([], $this->plans(self::SECOND));
    }

    public function test_a_check_amount_threshold_is_applied_to_the_whole_check(): void
    {
        foreach (['сколько чеков с суммой больше 1000 есть в месяце октябре', 'сколько чеков с суммой больше 1000 сомони есть в месяце октябре'] as $question) {
            $plans = $this->plans($question);

            $this->assertCount(1, $plans, $question);
            $this->assertSame(['orders_count'], $plans[0]->arguments['measures'], $question);
            $this->assertSame([['column' => 'check_total', 'operator' => 'gt', 'value' => 1000.0]], $plans[0]->arguments['filters'], $question);
            $this->assertSame('2026-10-01', $plans[0]->arguments['period_start'], $question);
            $this->assertSame('2026-10-31', $plans[0]->arguments['period_end'], $question);
        }
    }

    public function test_a_check_amount_range_gets_both_bounds(): void
    {
        $plans = $this->plans('сколько чеков от 500 до 1000 в октябре');

        $this->assertSame([
            ['column' => 'check_total', 'operator' => 'gte', 'value' => 500.0],
            ['column' => 'check_total', 'operator' => 'lte', 'value' => 1000.0],
        ], $plans[0]->arguments['filters']);
    }

    public function test_a_check_count_above_a_sum_keeps_the_exact_day_and_store(): void
    {
        $plans = $this->plans('сколько чеков было больше суммы 1200 на число 3.12.2026 в магазине амид 4');

        $this->assertCount(1, $plans);
        $this->assertSame('run_pivot_query', $plans[0]->tool);
        $this->assertSame(['orders_count'], $plans[0]->arguments['measures']);
        $this->assertSame('2026-12-03', $plans[0]->arguments['period_start']);
        $this->assertSame('2026-12-03', $plans[0]->arguments['period_end']);
        $this->assertSame([
            ['column' => 'check_total', 'operator' => 'gt', 'value' => 1200.0],
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 4 (Шелкокомбинат)'],
        ], $plans[0]->arguments['filters']);
    }

    public function test_a_check_count_with_an_inclusive_bound_and_decimal_amount(): void
    {
        $plans = $this->plans('сколько чеков было не меньше суммы 1 200,50 за вчера');

        $this->assertCount(1, $plans);
        $this->assertSame([
            ['column' => 'check_total', 'operator' => 'gte', 'value' => 1200.5],
        ], $plans[0]->arguments['filters']);
    }

    public function test_a_check_amount_in_the_range_of_year_numbers_is_not_a_period(): void
    {
        $plans = $this->plans('сколько чеков от 1 500,50 до 2025 в ноябре 2026 в магазине амид 21');

        $this->assertCount(1, $plans);
        $this->assertSame('2026-11-01', $plans[0]->arguments['period_start']);
        $this->assertSame('2026-11-30', $plans[0]->arguments['period_end']);
        $this->assertSame([
            ['column' => 'check_total', 'operator' => 'gte', 'value' => 1500.5],
            ['column' => 'check_total', 'operator' => 'lte', 'value' => 2025.0],
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид-21'],
        ], $plans[0]->arguments['filters']);
    }

    public function test_a_check_count_below_an_amount_in_somoni(): void
    {
        $plans = $this->plans('число чеков меньше суммы 2025 сомони за 15.11.2026 в магазине амид 18');

        $this->assertCount(1, $plans);
        $this->assertSame('2026-11-15', $plans[0]->arguments['period_start']);
        $this->assertSame('2026-11-15', $plans[0]->arguments['period_end']);
        $this->assertSame([
            ['column' => 'check_total', 'operator' => 'lt', 'value' => 2025.0],
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид-18'],
        ], $plans[0]->arguments['filters']);
    }

    public function test_an_average_check_threshold_is_not_a_check_amount_threshold(): void
    {
        $plans = $this->plans('какой средний чек выше 100 по магазинам');

        $this->assertNotSame([], $plans);

        foreach ($plans as $plan) {
            $this->assertNotContains('check_total', array_column((array) ($plan->arguments['filters'] ?? []), 'column'));
        }
    }

    public function test_the_currency_word_is_not_a_product(): void
    {
        $plans = $this->plans('выручка за октябрь в сомони');

        foreach ($plans as $plan) {
            $this->assertNotContains('сомони', $this->productWords($plan));
        }
    }
}

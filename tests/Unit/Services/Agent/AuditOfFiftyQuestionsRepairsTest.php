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
 * Дефекты проверки на 50 новых вопросов, сверенных с подключённой MySQL: из 49 ответов 39 точны,
 * десять — нет. Среди них два неверных числа и пять ложных утверждений «такого товара нет в данных».
 *
 * Все десять — маршрутизация: условие цены терялось («9 000» вместо 1 142), слово «Центральный»
 * из названия магазина называло ещё и распределительный центр (остаток 18,8 млн вместо 243 тысяч),
 * слово «Гигиена» из названия товара читалось как категория, товар пропадал при названном складе.
 */
final class AuditOfFiftyQuestionsRepairsTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-30');

        $assortment = new FakeAssortment(
            names: [
                'Чистящее средство «Гигиена Плюс» 500 мл',
                'Чистящее средство «Гигиена Плюс» 450 мл',
                'Шампунь «Гигиена Плюс» 400 мл',
                'Авокадо «Зелёная Миля» сетка 2,5 кг',
                'Авокадо «Зелёная Миля» мытый',
                'Авокадо «Зелёная Миля» ранний',
                'Молоко «Простоквашино» 3,2% 0,9 л',
            ],
            categories: ['Гигиена и красота', 'Овощи и фрукты', 'Молочные продукты'],
            categoryOfStem: ['гигиен' => 'Гигиена и красота', 'авокад' => 'Овощи и фрукты', 'молок' => 'Молочные продукты'],
            warehouses: ['Супермаркет Ижевск Центральный', 'Супермаркет Волгоград Южный', 'Гипермаркет Москва Северный', 'РЦ Центральный'],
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

    private function plan(string $question): QueryPlan
    {
        $plans = $this->planner->planAll($question);

        $this->assertNotEmpty($plans, "Нет плана: {$question}");

        return $plans[0];
    }

    /** @return list<array{column: string, operator: string, value: mixed}> */
    private function filters(QueryPlan $plan): array
    {
        return $plan->arguments['filters'] ?? [];
    }

    public function test_a_price_condition_is_a_filter_of_the_catalogue_count(): void
    {
        $plan = $this->plan('сколько товаров в каталоге стоят дороже 1000 рублей');

        $this->assertSame('nomenclature', $plan->arguments['table']);
        $this->assertContains(['column' => 'price', 'operator' => 'gt', 'value' => 1000], $this->filters($plan));

        $cheaper = $this->plan('сколько позиций в ассортименте дешевле 50 ₽');
        $this->assertContains(['column' => 'price', 'operator' => 'lt', 'value' => 50], $this->filters($cheaper));
    }

    public function test_a_catalogue_count_without_a_price_has_no_price_filter(): void
    {
        $plan = $this->plan('сколько позиций в ассортименте');

        $this->assertSame([], array_filter($this->filters($plan), static fn (array $f): bool => $f['column'] === 'price'));
    }

    public function test_the_word_of_a_store_name_does_not_name_the_distribution_center_too(): void
    {
        $plan = $this->plan('какой общий остаток на складе Супермаркет Ижевск Центральный');

        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertContains(['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Супермаркет Ижевск Центральный'], $this->filters($plan));
    }

    public function test_a_full_product_name_with_a_category_word_is_a_product_not_the_category(): void
    {
        $plan = $this->plan('сколько штук товара Чистящее средство «Гигиена Плюс» 500 мл продано в августе 2026');

        $columns = array_column($this->filters($plan), 'column');

        $this->assertContains('product_name', $columns);
        $this->assertNotContains('category', $columns, 'Товар прочитан как вся категория.');
    }

    public function test_the_bare_category_word_stays_a_category(): void
    {
        $plan = $this->plan('выручка по гигиене за август');

        $this->assertContains(['column' => 'category', 'operator' => 'eq', 'value' => 'Гигиена и красота'], $this->filters($plan));
    }

    public function test_a_product_on_a_named_warehouse_keeps_both_conditions(): void
    {
        $plan = $this->plan('какой остаток товара Авокадо «Зелёная Миля» сетка 2,5 кг на складе Супермаркет Волгоград Южный');

        $columns = array_column($this->filters($plan), 'column');

        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertContains('warehouse', $columns);
        $this->assertContains('product_name', $columns, 'Товар потерян: ответ был остатком по категориям склада.');
    }

    public function test_how_many_warehouses_have_a_product_counts_distinct_warehouses_with_stock(): void
    {
        $plan = $this->plan('на скольких складах есть товар Авокадо «Зелёная Миля» сетка 2,5 кг');

        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertContains('warehouse_count', $plan->arguments['measures']);
        $this->assertContains(['column' => 'quantity', 'operator' => 'gt', 'value' => 0], $this->filters($plan));
    }

    public function test_how_many_pieces_lie_on_all_warehouses_is_a_question_about_stock(): void
    {
        $plan = $this->plan('сколько всего штук товара Авокадо «Зелёная Миля» сетка 2,5 кг лежит на всех складах');

        $this->assertSame('stock', $plan->arguments['table']);
    }

    public function test_the_start_of_the_data_is_asked_of_the_availability_tool(): void
    {
        $this->assertSame('data_availability', $this->plan('с какой даты начинаются данные о продажах')->tool);
        $this->assertSame('data_availability', $this->plan('первая дата продаж в базе')->tool);
        $this->assertNotSame('data_availability', $this->plan('сколько продали с какой даты')->tool);
    }

    public function test_the_best_calendar_day_is_a_ranking_by_day(): void
    {
        $plan = $this->plan('в какой день сентября 2026 была максимальная выручка');

        $this->assertSame(['day'], $plan->arguments['dimensions']);
        $this->assertSame('desc', $plan->arguments['order_direction']);
    }

    public function test_a_weekday_question_is_still_a_weekday_ranking(): void
    {
        $this->assertSame(['weekday'], $this->plan('какой день недели самый прибыльный')->arguments['dimensions']);
    }

    public function test_an_explicit_number_of_stores_limits_the_closed_list(): void
    {
        $plan = $this->plan('назови пять магазинов с наибольшей выручкой за сентябрь 2026');

        $this->assertSame(5, $plan->arguments['limit']);
        $this->assertStringContainsString('назови все 5 строк', (string) $plan->focus);

        $this->assertSame(100, $this->plan('выручка по магазинам')->arguments['limit'], 'Без названного числа перечень остаётся целым.');
    }

    public function test_the_warehouse_count_is_a_measure_of_the_stock_table(): void
    {
        $measure = (new AnalyticsSchema)->measure('stock', 'warehouse_count');

        $this->assertSame('uniqExact(warehouse)', $measure['expression']);
    }
}

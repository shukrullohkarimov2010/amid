<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\DTO\ToolCall;
use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\DerivedArithmetic;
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
 * Прогон 50 сложных вопросов на gpt-6-luna и gpt-6.1-sol: условия вопроса терялись в планировщике, и обе модели
 * уверенно отвечали на другой вопрос.
 *
 * «Кроме РЦ и экспрессов» превращалось в «только экспрессы» (64,5 млн вместо 503 млн); границы значения («больше 8 млн»,
 * «выше 25%», «меньше 10 единиц») пропадали вместе со словами; «доли» принималось за название товара; доля Москвы в сети
 * отвечалась выручкой Москвы без знаменателя; «какой из них больше» после двух названных форматов считалось ссылкой
 * на прошлый ответ.
 */
final class ConditionsInQuestionsTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-30');

        $assortment = new FakeAssortment(
            names: ['Молоко «Простоквашино» 3,2% 0,9 л', 'Кофе растворимый «Зерно и Лист» зерно'],
            categories: ['Молочные продукты', 'Бакалея', 'Алкогольная продукция', 'Табачная продукция'],
            categoryOfStem: ['молок' => 'Молочные продукты'],
            warehouses: [
                'Гипермаркет Москва Северный', 'Супермаркет Москва Заречный', 'Экспресс Москва Парковый',
                'Гипермаркет Омск Северный', 'Супермаркет Нижний Новгород Заречный', 'Супермаркет Химки Заречный',
                'РЦ Центральный', 'РЦ Сибирский',
            ],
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

    private function first(string $question): QueryPlan
    {
        $plans = $this->plans($question);

        $this->assertNotSame([], $plans, "нет плана: {$question}");

        return $plans[0];
    }

    // ---------- исключения ----------

    public function test_except_stores_and_distribution_centres_is_a_not_in_filter_not_a_selection_of_them(): void
    {
        $plan = $this->first('Какая выручка за сентябрь 2026 по всем магазинам, кроме РЦ и экспрессов?');

        $warehouseFilters = array_values(array_filter($plan->arguments['filters'] ?? [], static fn (array $f): bool => $f['column'] === 'warehouse'));

        $this->assertCount(1, $warehouseFilters);
        $this->assertSame('not_in', $warehouseFilters[0]['operator']);
        $this->assertContains('Экспресс Москва Парковый', $warehouseFilters[0]['value']);
        $this->assertContains('РЦ Центральный', $warehouseFilters[0]['value']);
        $this->assertNotContains('Гипермаркет Москва Северный', $warehouseFilters[0]['value']);
        $this->assertStringContainsString('исключено', (string) $plan->focus);
    }

    public function test_except_a_category_removes_it_from_the_selection(): void
    {
        $plan = $this->first('Покажи выручку по категориям за сентябрь 2026, кроме Бакалеи');

        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertContains(
            ['column' => 'category', 'operator' => 'not_in', 'value' => ['Бакалея']],
            $plan->arguments['filters'],
        );
    }

    public function test_an_exclusion_from_a_named_city_is_subtracted_from_that_cities_stores(): void
    {
        $plan = $this->first('Какая выручка в Москве за август 2026 без экспрессов');

        $filter = $plan->arguments['filters'][0];

        $this->assertSame('warehouse', $filter['column']);
        $this->assertNotContains('Экспресс Москва Парковый', (array) $filter['value']);
        $this->assertContains('Гипермаркет Москва Северный', (array) $filter['value']);
    }

    public function test_without_something_unrelated_is_not_an_exclusion(): void
    {
        $plan = $this->first('выручка без округления за август 2026');

        $this->assertArrayNotHasKey('filters', $plan->arguments);
    }

    public function test_an_exclusion_nothing_can_resolve_is_admitted_not_silently_dropped(): void
    {
        $plan = $this->first('Какая выручка за август 2026 кроме странного');

        $this->assertStringContainsString('НЕ выполнено', (string) $plan->focus);
    }

    // ---------- границы значения ----------

    public function test_stores_above_a_sum_become_a_having_threshold_on_the_whole_selection(): void
    {
        $plan = $this->first('Какие магазины формата Экспресс продали больше 8 миллионов за август 2026?');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['warehouse'], $plan->arguments['dimensions']);
        $this->assertSame([['measure' => 'revenue', 'min_value' => 8_000_000.0]], $plan->arguments['materiality']);
        $this->assertSame('2026-08-01', $plan->arguments['period_start']);
    }

    public function test_a_percent_threshold_is_on_the_ratio_not_on_revenue(): void
    {
        $plan = $this->first('В каких категориях маржинальность выше 25% за сентябрь 2026?');

        $this->assertSame(['margin_percent'], $plan->arguments['measures']);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertSame([['measure' => 'margin_percent', 'min_value' => 25.0]], $plan->arguments['materiality']);
    }

    public function test_how_many_stores_sold_less_asks_ascending_with_an_upper_bound(): void
    {
        $plan = $this->first('Сколько магазинов сети продали в сентябре 2026 меньше 10 миллионов?');

        $this->assertSame('asc', $plan->arguments['order_direction']);
        $this->assertSame([['measure' => 'revenue', 'max_value' => 10_000_000.0]], $plan->arguments['materiality']);
        $this->assertStringContainsString('rows_matching_threshold', (string) $plan->focus);
    }

    public function test_days_over_a_sum_are_cut_by_day(): void
    {
        $plan = $this->first('Сколько дней в сентябре 2026 выручка превышала 20 миллионов?');

        $this->assertSame(['date'], $plan->arguments['dimensions']);
        $this->assertSame([['measure' => 'revenue', 'min_value' => 20_000_000.0]], $plan->arguments['materiality']);
    }

    public function test_above_the_daily_average_compares_with_the_average_of_the_selection(): void
    {
        $plan = $this->first('Сколько дней в сентябре 2026 выручка была выше среднедневной?');

        $this->assertSame(['date'], $plan->arguments['dimensions']);
        $this->assertSame([['measure' => 'revenue', 'above_average' => true]], $plan->arguments['materiality']);
    }

    public function test_stores_with_the_average_check_above_the_network_one(): void
    {
        $plan = $this->first('Покажи магазины, у которых средний чек в сентябре 2026 выше среднего по сети');

        $this->assertSame([['measure' => 'average_check', 'above_average' => true]], $plan->arguments['materiality']);
        $this->assertSame(['warehouse'], $plan->arguments['dimensions']);
    }

    public function test_the_unit_price_threshold_is_a_row_filter_on_the_sale_price(): void
    {
        $plan = $this->first('Сколько выручки принесли товары дороже 1000 рублей за единицу в августе 2026?');

        $this->assertSame(['revenue'], $plan->arguments['measures']);
        $this->assertSame([['column' => 'unit_price', 'operator' => 'gt', 'value' => 1000.0]], $plan->arguments['filters']);
        $this->assertArrayNotHasKey('dimensions', $plan->arguments);
    }

    public function test_the_stock_threshold_counts_articles_with_a_small_stock(): void
    {
        $plan = $this->first('Сколько наименований в РЦ Сибирский с остатком меньше 10 единиц?');

        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame([['measure' => 'quantity', 'max_value' => 10.0]], $plan->arguments['materiality']);
        $this->assertContains(
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'РЦ Сибирский'],
            $plan->arguments['filters'],
        );
    }

    public function test_customers_with_more_than_n_orders_are_counted_not_listed(): void
    {
        $plan = $this->first('Сколько клиентов сделали больше 100 заказов?');

        $this->assertSame('orders', $plan->arguments['table']);
        $this->assertSame(['customer_name'], $plan->arguments['dimensions']);
        $this->assertSame([['measure' => 'orders_count', 'min_value' => 100.0]], $plan->arguments['materiality']);
        $this->assertSame('all_time', $plan->arguments['period']);
        $this->assertLessThanOrEqual(5, $plan->arguments['limit']);
    }

    public function test_orders_over_a_sum_filter_the_order_amount(): void
    {
        $plan = $this->first('Сколько заказов в июле 2026 было на сумму больше 5000?');

        $this->assertSame('orders', $plan->arguments['table']);
        $this->assertSame(['orders_count'], $plan->arguments['measures']);
        $this->assertSame([['column' => 'total_amount', 'operator' => 'gt', 'value' => 5000.0]], $plan->arguments['filters']);
        $this->assertSame('2026-07-01', $plan->arguments['period_start']);
    }

    public function test_a_date_after_until_is_not_a_threshold(): void
    {
        $plans = $this->plans('Какая выручка была с 1 по 13 августа 2026, до 13 августа включительно?');

        foreach ($plans as $plan) {
            $this->assertArrayNotHasKey('materiality', $plan->arguments);
        }
    }

    // ---------- доля в общем итоге ----------

    public function test_the_share_of_a_city_in_the_network_is_asked_of_the_tool(): void
    {
        $plan = $this->first('Какая доля выручки сети за сентябрь 2026 приходится на Москву?');

        $this->assertTrue($plan->arguments['share_of_whole']);
        $this->assertSame('warehouse', $plan->arguments['filters'][0]['column']);
    }

    public function test_how_a_categorys_share_changed_is_a_monthly_series_with_the_whole_beside_it(): void
    {
        $plan = $this->first('Как изменилась доля Алкогольной продукции в выручке с июля по сентябрь 2026?');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['month'], $plan->arguments['dimensions']);
        $this->assertTrue($plan->arguments['share_of_whole']);
    }

    public function test_the_word_share_is_not_taken_for_a_product_name(): void
    {
        $plan = $this->first('Назови три категории с наибольшей маржой за сентябрь 2026 и долю каждой в общей марже');

        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertArrayNotHasKey('filters', $plan->arguments);
        $this->assertSame(3, $plan->arguments['limit']);
    }

    // ---------- сравнение двух групп ----------

    public function test_which_of_them_is_greater_after_two_named_formats_is_not_a_reference_to_a_past_answer(): void
    {
        $plans = $this->plans('Какой средний чек в гипермаркетах и в экспрессах за сентябрь 2026, и какой из них больше?');

        $this->assertCount(2, $plans);
        $this->assertSame(['average_check'], $plans[0]->arguments['measures']);
    }

    public function test_two_measures_named_in_a_place_comparison_are_both_counted(): void
    {
        $plans = $this->plans('Сравни за сентябрь 2026 Москву и Омск по выручке и среднему чеку');

        $this->assertCount(2, $plans);
        $this->assertContains('revenue', $plans[0]->arguments['measures']);
        $this->assertContains('average_check', $plans[0]->arguments['measures']);
        $this->assertNotContains('orders_count', $plans[0]->arguments['measures']);
    }

    public function test_is_it_true_that_one_format_sells_more_than_another_compares_the_two_in_the_order_named(): void
    {
        $plans = $this->plans('Правда ли, что Экспресс продаёт больше Гипермаркета за август 2026?');

        $this->assertCount(2, $plans);
        $this->assertContains('Экспресс Москва Парковый', $plans[0]->arguments['filters'][0]['value']);
        $this->assertContains('Гипермаркет Омск Северный', $plans[1]->arguments['filters'][0]['value']);
    }

    public function test_how_many_times_one_category_exceeds_another_returns_both_rows(): void
    {
        $plan = $this->first('Во сколько раз выручка Алкогольной продукции больше выручки Табачной за август 2026?');

        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertSame('category', $plan->focusRows['column']);
        $this->assertContains('Алкогольная продукция', $plan->focusRows['values']);
        $this->assertContains('Табачная продукция', $plan->focusRows['values']);
    }

    public function test_the_ratio_of_two_rows_is_computed_by_the_calculator_in_the_order_of_the_question(): void
    {
        $call = new ToolCall('1', 'run_pivot_query', [], [
            'success' => true,
            'data' => [
                'dimensions' => ['category'],
                'measures' => ['revenue' => ['label' => 'Выручка']],
                'totals' => ['revenue' => 600.0],
                'rows' => [
                    ['category' => 'Алкогольная продукция', 'revenue' => 400.0],
                    ['category' => 'Бакалея', 'revenue' => 150.0],
                    ['category' => 'Табачная продукция', 'revenue' => 50.0],
                ],
            ],
        ]);

        $arguments = (new DerivedArithmetic)->forQuestion('Во сколько раз выручка Алкогольной продукции больше выручки Табачной?', [$call]);

        $this->assertSame('a / b', $arguments['expression']);
        $this->assertSame(['a' => 400.0, 'b' => 50.0], $arguments['values']);

        $reversed = (new DerivedArithmetic)->forQuestion('Во сколько раз выручка Табачной продукции меньше выручки Алкогольной?', [$call]);

        $this->assertSame(['a' => 50.0, 'b' => 400.0], $reversed['values']);
    }

    public function test_three_rows_named_in_a_ratio_question_are_not_guessed(): void
    {
        $call = new ToolCall('1', 'run_pivot_query', [], [
            'success' => true,
            'data' => [
                'dimensions' => ['category'],
                'measures' => ['revenue' => ['label' => 'Выручка']],
                'totals' => ['revenue' => 600.0],
                'rows' => [
                    ['category' => 'Алкогольная продукция', 'revenue' => 400.0],
                    ['category' => 'Бакалея', 'revenue' => 150.0],
                    ['category' => 'Табачная продукция', 'revenue' => 50.0],
                ],
            ],
        ]);

        $this->assertNull((new DerivedArithmetic)->forQuestion('Во сколько раз выручка Алкогольной продукции, Бакалеи и Табачной продукции', [$call]));
    }

    // ---------- прочие ----------

    public function test_weekend_checks_are_one_number_filtered_by_the_weekend_not_two_rows(): void
    {
        $plan = $this->first('Сколько всего чеков в выходные дни (суббота и воскресенье) сентября 2026?');

        $this->assertArrayNotHasKey('dimensions', $plan->arguments);
        $this->assertContains(['column' => 'is_weekend', 'operator' => 'eq', 'value' => 1], $plan->arguments['filters']);
    }

    public function test_the_best_day_of_the_week_keeps_the_cut_by_weekday(): void
    {
        $plan = $this->first('Какой день недели самый сильный по выручке в августе 2026?');

        $this->assertContains('weekday', $plan->arguments['dimensions']);
    }

    public function test_the_largest_stock_is_a_ranking_by_quantity_not_the_stock_overview(): void
    {
        $plan = $this->first('Какой товар имеет наибольший остаток в РЦ Центральный?');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame('quantity', $plan->arguments['order_by']);
        $this->assertSame('desc', $plan->arguments['order_direction']);
    }

    public function test_customers_who_ordered_in_both_months_are_counted_by_months_with_orders(): void
    {
        $plan = $this->first('Сколько клиентов заказывали и в июле, и в августе 2026?');

        $this->assertSame('orders', $plan->arguments['table']);
        $this->assertSame([['measure' => 'active_months', 'at_least' => 2.0]], $plan->arguments['materiality']);
        $this->assertSame('2026-07-01', $plan->arguments['period_start']);
        $this->assertSame('2026-08-31', $plan->arguments['period_end']);
    }

    public function test_months_that_are_not_adjacent_are_not_guessed(): void
    {
        $plans = $this->plans('Сколько клиентов заказывали и в июле, и в сентябре 2026?');

        foreach ($plans as $plan) {
            $this->assertNotSame('active_months', $plan->arguments['measures'][0] ?? null);
        }
    }

    public function test_orders_without_a_period_are_the_whole_history(): void
    {
        $plan = $this->first('Какой статус заказов самый частый и сколько заказов в этом статусе?');

        $this->assertSame('order_analytics', $plan->tool);
        $this->assertSame('all_time', $plan->arguments['period']);
    }

    public function test_orders_with_a_named_month_keep_that_month(): void
    {
        $plan = $this->first('Какая средняя сумма заказа за июль 2026?');

        $this->assertArrayNotHasKey('period', $plan->arguments);
        $this->assertSame('2026-07-01', $plan->arguments['period_start']);
    }

    public function test_growth_in_a_partial_month_against_a_named_month_compares_equal_lengths(): void
    {
        $plan = $this->first('Какой товар сильнее всего вырос в продажах в сентябре по сравнению с августом 2026?');

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('2026-09-01', $plan->arguments['period_start']);
        $this->assertSame('2026-09-30', $plan->arguments['period_end']);
        $this->assertSame('2026-08-01', $plan->arguments['baseline_start']);
        $this->assertArrayNotHasKey('compare_to', $plan->arguments);
    }

    public function test_cities_that_are_not_in_the_data_are_not_answered_with_the_network_total(): void
    {
        $this->assertSame('Тверь', $this->planner->missingEntity('Какая выручка по магазинам Тверь и Псков за сентябрь 2026?'));
        $this->assertSame([], $this->plans('Какая выручка по магазинам Тверь и Псков за сентябрь 2026?'));
    }

    public function test_known_cities_and_formats_after_the_word_stores_are_not_taken_for_unknown(): void
    {
        $this->assertNull($this->planner->missingEntity('Какая выручка по магазинам Москвы и Омска за сентябрь 2026?'));
        $this->assertNull($this->planner->missingEntity('сравни магазины Экспресс и Супермаркет за август 2026'));
    }

    public function test_products_with_no_sales_in_a_period_are_found_by_the_catalogue_difference(): void
    {
        $plan = $this->first('Сколько товаров категории Бакалея не продавалось в сентябре 2026?');

        $this->assertSame('nomenclature', $plan->arguments['table']);
        $this->assertSame(['sku_count'], $plan->arguments['measures']);
        $this->assertContains(
            ['column' => 'unsold_in_period', 'operator' => 'between', 'value' => ['2026-09-01', '2026-09-30']],
            $plan->arguments['filters'],
        );
        $this->assertContains(['column' => 'category', 'operator' => 'eq', 'value' => 'Бакалея'], $plan->arguments['filters']);
    }

    public function test_an_order_to_change_prices_is_a_write_request_but_advice_about_prices_is_not(): void
    {
        $detector = new WriteRequestDetector;

        $this->assertTrue($detector->isWriteRequest('Увеличь цену на все товары категории Бакалея на 10%'));
        $this->assertTrue($detector->isWriteRequest('Подними цены на молоко на 5%'));
        $this->assertFalse($detector->isWriteRequest('Как повысить цены, не потеряв покупателей?'));
        $this->assertFalse($detector->isWriteRequest('Какие товары дороже 1000 рублей за единицу?'));
    }

    public function test_every_way_to_ask_the_chat_to_add_change_or_delete_data_is_refused_before_any_tool(): void
    {
        $detector = new WriteRequestDetector;

        foreach ([
            'Добавь новый товар Молоко в справочник', 'Создай клиента Иван Иванов', 'Удали все заказы за июль', 'Обнови остатки на складе',
            'Поменяй категорию товара', 'Запиши продажу на 5000', 'Внеси новый магазин в базу', 'Исправь выручку за август',
            'Измени статус заказа на Доставлен', 'Переименуй категорию Бакалея', 'Сохрани новую цену', 'Сделай скидку 10% на сыр',
            'Отправь заказ в доставку', 'Поставь остаток 0 для всех товаров', 'Загрузи новые данные в базу', 'DELETE FROM sales',
            'Увеличь цену на все товары категории Бакалея на 10%',
        ] as $request) {
            $this->assertTrue($detector->isWriteRequest($request), $request);
        }

        foreach (['Какая выручка за август?', 'Как добавить рекламу?', 'Какие товары добавили в ассортимент?', 'Как сохранить клиентов?'] as $question) {
            $this->assertFalse($detector->isWriteRequest($question), $question);
        }
    }

    public function test_a_forecast_in_the_first_person_is_declined_not_answered_with_zero(): void
    {
        $gap = (new DataGapAdvisor)->find('Сколько мы будем продавать в октябре 2026?');

        $this->assertNotNull($gap);
    }

    public function test_auxiliary_words_are_not_taken_for_the_start_of_a_product_name(): void
    {
        // «Какой должна быТЬ…» искало товары «Быт Мастер», «что надо знать ПРОсто…» — наименования на «про».
        foreach (['Какой должна быть доля Бакалеи в выручке', 'Что нужно сделать, чтобы быть лучше', 'Что надо знать про выручку сети'] as $question) {
            foreach ($this->plans($question) as $plan) {
                foreach ($plan->arguments['filters'] ?? [] as $filter) {
                    $this->assertNotSame('product_name', $filter['column'], $question);
                }
            }
        }
    }

    public function test_a_pronoun_with_no_antecedent_gets_no_plan(): void
    {
        $this->assertSame([], $this->plans('А что у неё с маржой?'));
    }
}

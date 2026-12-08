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
 * Прогон 120 вопросов на облачной и локальной моделях: общие провалы обеих — это разбор вопроса в планировщике.
 *
 * Рост «в сентябре по сравнению с августом» считался к предыдущим 28 дням и назывался ростом к августу;
 * сравнение двух магазинов, городов, форматов, кварталов и остатков двух РЦ отдавало общий итог или срез по категориям;
 * «Гипермаркет Новосибирск Центральный» совпадал словом «Центральный» с «РЦ Центральный» и отвечался нулём или чужим
 * складом; «второе полугодие 2025» молча превращалось в окно по умолчанию, «за квартал по 28 сентября» — в один день,
 * «первого и второго квартала» — в один квартал; товар, названный полностью, отбирался по общим основам слов.
 */
final class AuditOf120QuestionsRepairsTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-30');

        $assortment = new FakeAssortment(
            names: [
                'Стиральный порошок «Белизна Про» 750 мл',
                'Стиральный порошок «Белизна» 1 кг',
                'Отбеливатель «Белизна Про» 1 л',
                'Ром «Рислинг Хаус» 0,75 л',
                'Кофе растворимый «Зерно и Лист» 25 пак.',
                'Кофе растворимый «Зерно и Лист» зерно',
                'Кофе растворимый «Зерно и Лист» молотый',
                'Ром «Рислинг Хаус» 0,5 л',
                'Виски «Виноградник» 0,33 л',
                'Виски «Виноградник» 0,5 л',
                'Виски «Виноградник» 0,7 л',
                'Ром «Рислинг Хаус» 1 л',
                'Сыр плавленый «Северянка» 3,2%',
                'Творог «Северянка» 3,2%',
                'Молоко «Простоквашино» 3,2% 0,9 л',
            ],
            categories: ['Молочные продукты', 'Бакалея'],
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

    public function test_growth_over_a_named_month_compares_with_that_month_not_the_previous_window(): void
    {
        $plan = $this->plans('на сколько процентов выросла выручка в августе по сравнению с июлем 2026')[0];

        $this->assertSame('get_sales_analytics', $plan->tool);
        $this->assertSame('2026-08-01', $plan->arguments['period_start']);
        $this->assertSame('2026-08-31', $plan->arguments['period_end']);
        $this->assertSame('2026-07-01', $plan->arguments['compare_start']);
        $this->assertSame('2026-07-31', $plan->arguments['compare_end']);
        $this->assertArrayNotHasKey('compare_period', $plan->arguments);
    }

    public function test_the_month_after_against_is_the_base_whatever_the_order(): void
    {
        $plan = $this->plans('на сколько выросла выручка в июле против августа 2026')[0];

        $this->assertSame('2026-07-01', $plan->arguments['period_start']);
        $this->assertSame('2026-08-01', $plan->arguments['compare_start']);
    }

    public function test_two_stores_compared_get_one_row_each_not_a_cut_by_category(): void
    {
        $plans = $this->plans('сравни выручку Супермаркет Москва Заречный и Экспресс Москва Парковый за июль 2026');

        $this->assertCount(1, $plans);
        $this->assertSame(['warehouse'], $plans[0]->arguments['dimensions']);
        $this->assertSame(
            ['Супермаркет Москва Заречный', 'Экспресс Москва Парковый'],
            $plans[0]->arguments['filters'][0]['value'],
        );
    }

    public function test_two_formats_compared_are_two_separate_selections(): void
    {
        $plans = $this->plans('сравни маржу форматов Экспресс и Супермаркет за август 2026');

        $this->assertCount(2, $plans);
        $this->assertSame(['margin'], $plans[0]->arguments['measures']);

        $groups = array_map(static fn (QueryPlan $plan): array => $plan->arguments['filters'][0]['value'], $plans);

        $this->assertContains('Экспресс Москва Парковый', array_merge(...$groups));
        $this->assertNotSame($groups[0], $groups[1]);
        $this->assertSame([], array_intersect($groups[0], $groups[1]));
    }

    public function test_two_cities_compared_are_two_separate_selections(): void
    {
        $plans = $this->plans('сравни средний чек в Москве и Омске за сентябрь 2026');

        $this->assertCount(2, $plans);
        $this->assertSame(['average_check'], $plans[0]->arguments['measures']);
        $this->assertContains('Гипермаркет Омск Северный', array_merge(...array_map(static fn (QueryPlan $plan): array => $plan->arguments['filters'][0]['value'], $plans)));
    }

    public function test_stock_of_two_distribution_centres_compared_is_one_row_each(): void
    {
        $plans = $this->plans('сравни остатки в РЦ Сибирский и РЦ Центральный');

        $this->assertCount(1, $plans);
        $this->assertSame(AnalyticsSchema::TABLE_STOCK, $plans[0]->arguments['table']);
        $this->assertSame(['warehouse'], $plans[0]->arguments['dimensions']);
    }

    public function test_a_store_with_the_format_of_a_known_one_but_a_foreign_word_does_not_exist(): void
    {
        $question = 'какая выручка у Гипермаркет Новосибирск Центральный за сентябрь 2026';

        $this->assertSame([], $this->plans($question));
        $this->assertSame('Гипермаркет Новосибирск Центральный', $this->planner->missingEntity($question));

        // Настоящий магазин по-прежнему находится.
        $this->assertNotSame([], $this->plans('какая выручка у Супермаркет Химки Заречный за сентябрь 2026'));
    }

    public function test_a_half_year_is_a_period_not_the_default_window(): void
    {
        $first = $this->plans('выручка за первое полугодие 2026')[0];
        $second = $this->plans('выручка за второе полугодие 2025')[0];

        $this->assertSame(['2026-01-01', '2026-06-30'], [$first->arguments['period_start'], $first->arguments['period_end']]);
        $this->assertSame(['2025-07-01', '2025-12-31'], [$second->arguments['period_start'], $second->arguments['period_end']]);
    }

    public function test_a_quarter_up_to_a_date_runs_from_the_start_of_that_quarter(): void
    {
        $plan = $this->plans('сколько выручки за квартал по 28 сентября 2026')[0];

        $this->assertSame(['2026-07-01', '2026-09-28'], [$plan->arguments['period_start'], $plan->arguments['period_end']]);
    }

    public function test_two_quarters_named_together_are_compared_as_a_series(): void
    {
        $plans = $this->plans('сравни выручку первого и второго квартала 2026');

        $this->assertCount(1, $plans);
        $this->assertSame(['quarter'], $plans[0]->arguments['dimensions']);
        $this->assertSame(['2026-01-01', '2026-06-30'], [$plans[0]->arguments['period_start'], $plans[0]->arguments['period_end']]);
    }

    public function test_a_product_named_in_full_is_selected_by_its_exact_name(): void
    {
        $plan = $this->plans('остаток Стирального порошка «Белизна Про» 750 мл по складам')[0];

        $filters = $plan->arguments['filters'];

        $this->assertContains(
            ['column' => 'product_name', 'operator' => 'eq', 'value' => 'Стиральный порошок «Белизна Про» 750 мл'],
            $filters,
        );
        $this->assertCount(1, $filters);
    }

    public function test_an_ambiguous_product_name_keeps_the_stem_selection(): void
    {
        // «Северянка» — и сыр, и творог с одной фасовкой: одного наименования нет, выбирать не из чего.
        $plan = $this->plans('какой остаток «Северянка» 3,2% на складах')[0] ?? null;

        if ($plan !== null) {
            $operators = array_column($plan->arguments['filters'] ?? [], 'operator');
            $this->assertNotContains('eq', $operators);
        } else {
            $this->addToAssertionCount(1);
        }
    }

    public function test_the_prices_of_two_products_named_in_full_are_asked_separately(): void
    {
        $plans = $this->plans('во сколько раз Ром «Рислинг Хаус» 0,75 л дороже Виски «Виноградник» 0,33 л');

        $this->assertGreaterThanOrEqual(2, count($plans));

        $names = [];

        foreach ($plans as $plan) {
            foreach ($plan->arguments['filters'] as $filter) {
                if (($filter['operator'] ?? '') === 'eq') {
                    $names[] = $filter['value'];
                }
            }
        }

        $this->assertContains('Ром «Рислинг Хаус» 0,75 л', $names);
        $this->assertContains('Виски «Виноградник» 0,33 л', $names);
    }

    /**
     * Исправления опираются на справочники подключённой базы, а не на названия, которые встретились в этой.
     * Здесь база другая: другие форматы («Маркет», «Мини»), другие города, другие товары.
     */
    private function plannerForAnotherDatabase(): QueryPlanner
    {
        $assortment = new FakeAssortment(
            names: [
                'Чай «Липтонов» зелёный 100 г', 'Чай «Липтонов» чёрный 100 г', 'Чай «Липтонов» чёрный 200 г',
                'Кофе «Арабика Плюс» 250 г', 'Кофе «Арабика Плюс» 500 г', 'Кофе «Арабика Плюс» 1 кг',
            ],
            categories: ['Чай и кофе', 'Бакалея'],
            categoryOfStem: [],
            warehouses: ['Маркет Тверь Южный', 'Маркет Псков Северный', 'Мини Тверь Центр', 'Мини Псков Центр', 'Склад Дальний'],
        );

        $stores = new FakeStores([
            ['name' => 'Маркет Тверь Южный', 'city' => 'Тверь', 'format' => 'Маркет', 'is_distribution_center' => false],
            ['name' => 'Маркет Псков Северный', 'city' => 'Псков', 'format' => 'Маркет', 'is_distribution_center' => false],
            ['name' => 'Мини Тверь Центр', 'city' => 'Тверь', 'format' => 'Мини', 'is_distribution_center' => false],
            ['name' => 'Мини Псков Центр', 'city' => 'Псков', 'format' => 'Мини', 'is_distribution_center' => false],
            ['name' => 'Склад Дальний', 'city' => 'Тверь', 'format' => 'Распределительный центр', 'is_distribution_center' => true],
        ]);

        return new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, $stores),
            martIsTheSource: static fn (): bool => true,
        );
    }

    public function test_comparisons_follow_the_stores_of_whatever_database_is_connected(): void
    {
        $planner = $this->plannerForAnotherDatabase();

        $stores = $planner->planAll('сравни выручку Маркет Тверь Южный и Мини Псков Центр за июль 2026');
        $this->assertCount(1, $stores);
        $this->assertSame(['warehouse'], $stores[0]->arguments['dimensions']);
        $this->assertSame(['Маркет Тверь Южный', 'Мини Псков Центр'], $stores[0]->arguments['filters'][0]['value']);

        $cities = $planner->planAll('сравни выручку в Твери и Пскове за июль 2026');
        $this->assertCount(2, $cities);
        $this->assertSame(['Маркет Тверь Южный', 'Мини Тверь Центр'], $cities[0]->arguments['filters'][0]['value']);

        $formats = $planner->planAll('сравни маржу форматов Маркет и Мини за август 2026');
        $this->assertCount(2, $formats);
        $this->assertSame(['Маркет Тверь Южный', 'Маркет Псков Северный'], $formats[0]->arguments['filters'][0]['value']);
    }

    public function test_an_unknown_store_is_recognised_by_the_formats_of_the_connected_database(): void
    {
        $planner = $this->plannerForAnotherDatabase();

        // Формат «Маркет» известен этой базе, города «Орёл» в ней нет.
        $this->assertSame([], $planner->planAll('какая выручка у Маркет Орёл Южный за июль 2026'));
        $this->assertSame('Маркет Орёл Южный', $planner->missingEntity('какая выручка у Маркет Орёл Южный за июль 2026'));

        // «Гипермаркет» в этой базе форматом не является: слова «Гипермаркет Орёл» здесь не магазин.
        $this->assertNull($planner->missingEntity('сколько продали Кофе «Арабика Плюс» 500 г в июле 2026'));
        $this->assertNotSame([], $planner->planAll('какая выручка у Маркет Тверь Южный за июль 2026'));
    }

    public function test_a_product_is_selected_by_its_exact_name_in_another_database_too(): void
    {
        $plan = $this->plannerForAnotherDatabase()->planAll('остаток Чая «Липтонов» чёрного 200 г по складам')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertContains(
            ['column' => 'product_name', 'operator' => 'eq', 'value' => 'Чай «Липтонов» чёрный 200 г'],
            $plan->arguments['filters'],
        );
    }

    public function test_a_word_after_the_quotes_that_ends_exactly_one_name_selects_that_name(): void
    {
        $plan = $this->plans('сколько продали Кофе растворимый «Зерно и Лист» зерно за сентябрь 2026')[0];

        $this->assertContains(
            ['column' => 'product_name', 'operator' => 'eq', 'value' => 'Кофе растворимый «Зерно и Лист» зерно'],
            $plan->arguments['filters'],
        );
    }

    /**
     * «Каких товаров в магазине меньше всего» отвечалось итогом выручки или «нельзя». Слово «Северный» из названия
     * магазина принималось за товар и уносило с собой разрез по товарам, «непопулярные» сортировались по убыванию.
     */
    public function test_the_worst_products_of_a_store_are_a_list_in_ascending_order_of_units(): void
    {
        $plan = $this->plans('каких товаров в Гипермаркет Омск Северный меньше всего')[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertSame('quantity', $plan->arguments['order_by']);
        $this->assertSame('asc', $plan->arguments['order_direction']);
        $this->assertSame(10, $plan->arguments['limit']);
        $this->assertContains(['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Гипермаркет Омск Северный'], $plan->arguments['filters']);
        // Штуки сравниваются только у штучных товаров: количество весовых — килограммы.
        $this->assertContains(['column' => 'piece_goods', 'operator' => 'eq', 'value' => 1], $plan->arguments['filters']);
        $this->assertStringContainsString('не продавали', (string) $plan->focus);
        $this->assertStringContainsString('весовых', (string) $plan->focus);
    }

    public function test_unpopular_products_are_sorted_ascending_and_the_number_is_respected(): void
    {
        $plan = $this->plans('назови три самых непопулярных товара за август 2026')[0];

        $this->assertSame('asc', $plan->arguments['order_direction']);
        $this->assertSame(3, $plan->arguments['limit']);
        $this->assertSame('2026-08-01', $plan->arguments['period_start']);
    }

    public function test_other_questions_about_the_least_are_not_taken_for_the_worst_products(): void
    {
        // Разрез по категориям, остаток на складе и цена — отдельные ветки.
        foreach (['какие категории продаются хуже всего', 'какой товар меньше всего на складе', 'какой товар дешевле всего'] as $question) {
            $plans = $this->plans($question);

            foreach ($plans as $plan) {
                // Не план «худших товаров»: у него отбор штучных товаров и разрез по наименованию.
                $this->assertNotContains(['column' => 'piece_goods', 'operator' => 'eq', 'value' => 1], $plan->arguments['filters'] ?? [], $question);
            }

            if ($question === 'какие категории продаются хуже всего') {
                $this->assertSame(['category'], $plans[0]->arguments['dimensions'], 'Разрез по категориям сохраняется.');
            }
        }
    }

    /**
     * «У какого клиента самый большой средний заказ» шло в общий топ клиентов по сумме, и модели искали максимум среди этих
     * двадцати: верное число на одном уровне и неверное на другом.
     */
    public function test_the_customer_with_the_biggest_average_order_is_ranked_among_all_customers(): void
    {
        $plan = $this->plans('у какого клиента самый большой средний заказ')[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(AnalyticsSchema::TABLE_ORDERS, $plan->arguments['table']);
        $this->assertSame(['customer_name'], $plan->arguments['dimensions']);
        $this->assertSame('average_order', $plan->arguments['order_by']);
        $this->assertSame('desc', $plan->arguments['order_direction']);
        $this->assertContains('orders_count', $plan->arguments['measures']);

        $this->assertSame(3, $this->plans('топ 3 клиента по среднему заказу')[0]->arguments['limit']);

        // Топ клиентов по сумме — прежний разбор.
        $this->assertNotSame('average_order', $this->plans('кто наши топ 5 клиентов по сумме заказов')[0]->arguments['order_by'] ?? null);
    }
}

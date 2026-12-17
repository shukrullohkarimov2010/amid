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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Дефекты, найденные прогоном двухсот двадцати вопросов через чат.
 *
 * Каждый — вопрос, который отвечался неверно или не отвечался вовсе: лидер «по количеству»
 * сортировался по выручке, «Октябрьский» в названии магазина читался месяцем, вымышленный
 * магазин, город и склад отвечались выручкой всей сети, остатки склада и отделы требовали
 * сервиса 1С по HTTP, которого при подключённой SQL-базе нет.
 */
final class ChatSweepRepairsTest extends TestCase
{
    private QueryPlanner $planner;

    /** План целиком, с отбором по магазину, периодом и остальной обработкой. */
    private function first(string $question): ?QueryPlan
    {
        return $this->planner->planAll($question)[0] ?? null;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-30');

        $assortment = new FakeAssortment(warehouses: [
            'Гипермаркет Москва Северный', 'Супермаркет Москва Заречный', 'Экспресс Москва Парковый',
            'Гипермаркет Омск Северный', 'Супермаркет Иркутск Октябрьский', 'Супермаркет Нижний Новгород Заречный',
            'Супермаркет Краснодар Заречный', 'Экспресс Краснодар Октябрьский', 'РЦ Центральный',
        ]);

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores([
                ...(new FakeStores)->stores(),
                ['name' => 'Супермаркет Краснодар Заречный', 'city' => 'Краснодар', 'format' => 'Супермаркет', 'is_distribution_center' => false],
                ['name' => 'Экспресс Краснодар Октябрьский', 'city' => 'Краснодар', 'format' => 'Экспресс', 'is_distribution_center' => false],
            ])),
            martIsTheSource: static fn (): bool => true,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_leader_by_quantity_is_sorted_by_quantity(): void
    {
        $plan = $this->first('какой товар лидер по количеству продаж за июль 2026');

        $this->assertSame('quantity', $plan->arguments['order_by']);
        $this->assertSame('quantity', $plan->arguments['measures'][0]);
    }

    public function test_a_store_word_that_looks_like_a_month_is_not_a_period(): void
    {
        $plan = $this->first('выручка магазина Супермаркет Иркутск Октябрьский за август 2026');

        $this->assertSame('2026-08-01', $plan->arguments['period_start']);
        $this->assertSame('2026-08-31', $plan->arguments['period_end']);
        $this->assertNotContains('month', $plan->arguments['dimensions'] ?? []);
    }

    public function test_a_store_word_is_not_a_product_filter(): void
    {
        $plan = $this->first('выручка магазина Супермаркет Нижний Новгород Заречный за август 2026');

        $columns = array_column($plan->arguments['filters'] ?? [], 'column');

        $this->assertSame(['warehouse'], $columns, 'Слово «Заречный» из названия магазина стало отбором по товару.');
    }

    public function test_a_city_word_is_not_a_product_filter(): void
    {
        $plan = $this->first('какая выручка в городе Краснодар за июль 2026');

        $this->assertSame(['warehouse'], array_column($plan->arguments['filters'] ?? [], 'column'));
    }

    public function test_a_dash_range_of_days_is_a_range(): void
    {
        $plan = $this->first('выручка по дням за 1–7 августа 2026');

        $this->assertSame('2026-08-01', $plan->arguments['period_start']);
        $this->assertSame('2026-08-07', $plan->arguments['period_end']);
    }

    /** @return array<string, array{string}> */
    public static function everyDayPhrases(): array
    {
        return [
            'каждый день' => ['составь на месяц ноябрь каждый день сколько принесла выручка'],
            'день за днём' => ['выручка за ноябрь день за днём'],
            'посуточно' => ['выручка за ноябрь посуточно'],
            'выручка в день' => ['выручка в день с 20 по 30 ноября'],
        ];
    }

    /** Живой вопрос: «каждый день» читалось итогом за месяц, а в ответе стояло «данных по дням нет». */
    #[DataProvider('everyDayPhrases')]
    public function test_every_day_asks_for_a_daily_series(string $question): void
    {
        $plan = $this->first($question);

        $this->assertNotNull($plan);
        $this->assertSame('day', $plan->arguments['grain'] ?? null, $question);
    }

    public function test_a_day_of_the_week_or_a_named_day_is_not_a_daily_series(): void
    {
        $plan = $this->first('выручка в день недели понедельник за ноябрь');

        $this->assertNotNull($plan);
        $this->assertNotSame('day', $plan->arguments['grain'] ?? null);
    }

    public function test_every_day_of_the_week_is_still_a_weekday_slice(): void
    {
        $plan = $this->first('выручка в каждый день недели за ноябрь');

        $this->assertNotNull($plan);
        $this->assertNotSame('day', $plan->arguments['grain'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function inventedPlaces(): array
    {
        return [
            'магазин в родительном падеже' => ['выручка магазина Супермаркет Атлантида за август 2026'],
            'город' => ['какая выручка в городе Томск за июль 2026'],
            'город в вопросе о числе' => ['сколько магазинов в городе Париж'],
            'распределительный центр' => ['остатки на складе РЦ Марсианский'],
            'товар с цифрой' => ['сколько единиц товара Тест-1 на складе РЦ Центральный'],
            'наличие товара без слова «товар»' => ['есть ли в наличии квазар'],
        ];
    }

    #[DataProvider('inventedPlaces')]
    public function test_a_place_or_product_that_does_not_exist_is_refused(string $question): void
    {
        $this->assertNotNull($this->planner->missingEntity($question), "«{$question}» не отвергнут");
    }

    /** @return array<string, array{string}> */
    public static function realPlaces(): array
    {
        return [
            ['какая выручка в городе Москва за июль'],
            ['сколько магазинов в городе Краснодар'],
            ['остатки на складе РЦ Центральный'],
            ['выручка магазина Гипермаркет Омск Северный'],
            ['есть ли в наличии молоко'],
            ['есть ли в наличии лимонад'],
            ['какая выручка в отделе Свежие продукты за август 2026'],
            ['что ты порекомендуешь для улучшении магазина чтобы выросла продажа'],
        ];
    }

    #[DataProvider('realPlaces')]
    public function test_real_places_are_not_refused(string $question): void
    {
        $this->assertNull($this->planner->missingEntity($question), "«{$question}» отвергнут напрасно");
    }

    public function test_an_invented_store_is_refused_even_in_lower_case(): void
    {
        // Разбор вызывается и по тексту без заглавных букв: вымышленный магазин не должен
        // отвечаться выручкой всей сети.
        $this->assertSame([], $this->planner->planAll('выручка магазина супермаркет атлантида за август 2026'));
    }

    /**
     * Прогон 03.10.2026: все три вопроса отвечались одним и тем же итогом по сети —
     * 567 530 026,89 — под именем магазина, которого в данных нет.
     *
     * @return array<string, array{string, string}>
     */
    public static function inventedStoresNamedByFormat(): array
    {
        return [
            'формат в родительном падеже' => ['выручка Гипермаркета Север за сентябрь 2026', 'Гипермаркета Север'],
            'формат в именительном падеже' => ['сколько заработал Гипермаркет Юг за квартал', 'Гипермаркет Юг'],
            'вымышленное имя' => ['выручка Гипермаркета Луна', 'Гипермаркета Луна'],
            'второй магазин настоящий, первый выдуманный' => ['сравни Гипермаркет Москва Северный и Гипермаркет Луна', 'Гипермаркет Луна'],
            'экспресс' => ['выручка Экспресс Марс за август 2026', 'Экспресс Марс'],
        ];
    }

    #[DataProvider('inventedStoresNamedByFormat')]
    public function test_a_store_named_by_format_that_is_not_in_the_directory_is_refused(string $question, string $name): void
    {
        $this->assertSame($name, $this->planner->missingEntity($question));
        $this->assertSame([], $this->planner->planAll($question), 'Вопрос получил план, и ответ придёт итогом по сети.');
    }

    /** @return array<string, array{string}> */
    public static function realStoresNamedByFormat(): array
    {
        return [
            'полное название' => ['выручка Гипермаркет Москва Северный за сентябрь 2026'],
            'полное название в родительном падеже' => ['выручка Гипермаркета Москва Северный за сентябрь 2026'],
            'экспресс' => ['выручка Экспресс Москва Парковый за сентябрь 2026'],
            'формат и город' => ['выручка Гипермаркет Москва за сентябрь 2026'],
            'формат без имени' => ['выручка гипермаркетов за сентябрь 2026'],
            'слово «Экспресс» вне названия' => ['сделай экспресс анализ выручки за сентябрь 2026'],
        ];
    }

    #[DataProvider('realStoresNamedByFormat')]
    public function test_a_real_store_named_by_format_is_not_refused(string $question): void
    {
        $this->assertNull($this->planner->missingEntity($question), "«{$question}» отвергнут напрасно");
        $this->assertNotSame([], $this->planner->planAll($question), "«{$question}» остался без плана");
    }

    /**
     * Прогон 03.10.2026, вопросы, у которых план строился, но не о том.
     */
    public function test_a_numeral_word_names_the_length_of_the_window(): void
    {
        $plan = $this->first('выручка за последние две недели');

        $this->assertSame('2026-09-17', $plan->arguments['period_start']);
        $this->assertSame('2026-09-30', $plan->arguments['period_end']);
    }

    public function test_checks_per_day_is_the_number_of_checks_not_the_average_check(): void
    {
        $plan = $this->first('сколько чеков в день в среднем');

        $this->assertSame('analyze_trend', $plan->tool);
        $this->assertSame('orders_count', $plan->arguments['measure']);
        $this->assertSame('day', $plan->arguments['grain']);

        $this->assertSame('analyze_average_check', $this->first('какой средний чек')->tool, 'Обычный вопрос о среднем чеке сломан.');
    }

    public function test_a_count_below_a_threshold_is_counted_in_the_stock_table(): void
    {
        $plan = $this->first('сколько позиций с остатком меньше десяти');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame(['sku_count'], $plan->arguments['measures']);
        $this->assertSame([['column' => 'quantity', 'operator' => 'lt', 'value' => 10]], $plan->arguments['filters']);
    }

    public function test_what_lies_across_warehouses_is_a_stock_question(): void
    {
        $plan = $this->first('сколько молока лежит по складам');

        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertContains('quantity', $plan->arguments['measures']);
        $this->assertSame(['warehouse'], $plan->arguments['dimensions']);

        $sales = $this->first('выручка молока по складам');

        $this->assertArrayNotHasKey('table', $sales->arguments, 'Вопрос о выручке ушёл в таблицу остатков.');
    }

    public function test_every_word_of_a_product_name_narrows_the_price(): void
    {
        $plan = $this->first('сколько стоит молоко простоквашино');

        $filter = $plan->arguments['filters'][0];

        $this->assertSame('words_start', $filter['operator']);
        $this->assertEqualsCanonicalizing(['молоко', 'простоквашино'], $filter['value']);
    }

    /** @return array<string, array{string, string}> */
    public static function whoChangedQuestions(): array
    {
        return [
            'категории выросли' => ['какие категории выросли за последний месяц', 'category'],
            'категории упали' => ['какие категории упали за прошлый месяц', 'category'],
            'магазины упали' => ['в каких магазинах упала выручка в сентябре 2026', 'warehouse'],
            'товары выросли' => ['какие три товара больше всех выросли в сентябре 2026', 'product_name'],
        ];
    }

    #[DataProvider('whoChangedQuestions')]
    public function test_who_grew_or_fell_is_a_breakdown_of_the_change(string $question, string $dimension): void
    {
        $plan = $this->first($question);

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame($dimension, $plan->arguments['dimension']);
    }

    public function test_a_comparative_word_is_not_a_product_name(): void
    {
        $this->assertNull($this->planner->missingEntity('какие три товара больше всех выросли в сентябре'));
    }

    public function test_two_periods_are_compared_without_a_named_measure(): void
    {
        // Два НЕсмежных месяца считаются каждый своим окном (раньше склеивались в один ряд из 13 месяцев с «лишними»
        // месяцами между ними): разницу покажут два числа рядом, а не ряд, в котором её нужно искать.
        $plans = $this->planner->planAll('сравни сентябрь 2026 с сентябрём 2025');

        $this->assertCount(2, $plans, 'Сравнение двух периодов должно дать по плану на каждый период.');

        $windows = [];

        foreach ($plans as $plan) {
            $this->assertSame(['revenue'], $plan->arguments['measures']);
            $this->assertArrayNotHasKey('dimensions', $plan->arguments);
            $windows[] = $plan->arguments['period_start'].'..'.$plan->arguments['period_end'];
        }

        sort($windows);
        $this->assertSame(['2025-09-01..2025-09-30', '2026-09-01..2026-09-30'], $windows);
    }

    public function test_a_share_of_revenue_is_an_abc_question(): void
    {
        foreach (['какие позиции дают восемьдесят процентов выручки', 'какие товары дают 80% выручки'] as $question) {
            $this->assertSame('abc_xyz_analysis', $this->first($question)->tool, $question);
        }
    }

    public function test_departments_come_from_the_directory_in_the_mart(): void
    {
        foreach (['какие отделы есть', 'сколько отделов в магазине', 'какие категории входят в отдел Свежие продукты'] as $question) {
            $plan = $this->first($question);

            $this->assertSame('store_directory', $plan?->tool, $question);
            $this->assertSame('departments', $plan->arguments['action']);
        }
    }

    public function test_the_cheapest_and_the_dearest_product_come_from_the_nomenclature_in_the_mart(): void
    {
        $dear = $this->first('какой самый дорогой товар');
        $cheap = $this->first('какой самый дешёвый товар');

        $this->assertSame('run_pivot_query', $dear->tool);
        $this->assertSame('nomenclature', $dear->arguments['table']);
        $this->assertSame(['desc', 'asc'], [$dear->arguments['order_direction'], $cheap->arguments['order_direction']]);
        $this->assertSame(1, $dear->arguments['limit']);
    }

    public function test_the_count_of_warehouses_includes_the_distribution_centers(): void
    {
        $plan = $this->first('сколько всего складов');

        $this->assertSame('store_directory', $plan?->tool);
        $this->assertSame('all', $plan->arguments['kind']);
    }

    public function test_a_count_of_positions_of_a_named_product_keeps_the_product(): void
    {
        $plan = $this->first('сколько позиций лимонада в номенклатуре');

        $this->assertSame('nomenclature', $plan->arguments['table']);
        $this->assertSame('name', $plan->arguments['filters'][0]['column']);
    }

    public function test_the_stockout_of_a_named_store_is_not_read_as_a_product_named_after_the_store(): void
    {
        $plan = $this->first('сколько позиций скоро закончится в Гипермаркет Омск Северный');

        $this->assertSame('inventory_analytics', $plan?->tool);
        $this->assertSame('stockout_risk', $plan->arguments['action']);
        $this->assertSame('Гипермаркет Омск Северный', $plan->arguments['warehouse']);
    }

    /** @return array<string, array{string}> */
    public static function runningOutQuestions(): array
    {
        return [
            'множественное число' => ['какие товары заканчиваются'],
            'будущее время' => ['какие товары скоро закончатся'],
            'по всем магазинам' => ['что заканчивается на полках во всех магазинах и скажи какие это магазины'],
            'в каких магазинах' => ['в каких магазинах заканчиваются товары'],
        ];
    }

    #[DataProvider('runningOutQuestions')]
    public function test_a_question_about_goods_running_out_is_a_stock_question_not_a_store_list(string $question): void
    {
        $plan = $this->first($question);

        $this->assertSame('inventory_analytics', $plan?->tool, $question);
        $this->assertSame('stockout_risk', $plan->arguments['action']);
    }

    /** @return array<string, array{string, string}> */
    public static function lossQuestions(): array
    {
        return [
            'товары убыточные' => ['какие товары убыточные', 'product_name'],
            'не окупаются' => ['какие товары не окупаются', 'product_name'],
            'в минус' => ['какие товары продаются в минус', 'product_name'],
            'магазины убыточные' => ['какие магазины убыточные', 'warehouse'],
            'категории с убытком' => ['какие категории приносят убыток', 'category'],
        ];
    }

    #[DataProvider('lossQuestions')]
    public function test_a_question_about_loss_is_a_question_about_the_margin_below_zero(string $question, string $dimension): void
    {
        $plan = $this->first($question);

        $this->assertSame('run_pivot_query', $plan?->tool, $question);
        $this->assertSame('margin', $plan->arguments['measures'][0], 'Убыток — это маржа, а не выручка.');
        $this->assertSame([$dimension], $plan->arguments['dimensions']);
        $this->assertSame([['measure' => 'margin', 'max_value' => 0]], $plan->arguments['materiality']);
    }

    /** @return array<string, array{string, string}> */
    public static function deviationQuestions(): array
    {
        return [
            'скачки по магазинам' => ['были ли резкие скачки продаж по магазинам', 'warehouse'],
            'падают сильнее остальных' => ['какие магазины падают сильнее остальных', 'warehouse'],
            'категории выбиваются' => ['какие категории выбиваются из нормы', 'category'],
        ];
    }

    #[DataProvider('deviationQuestions')]
    public function test_a_question_about_deviations_in_a_dimension_compares_the_members_of_it(string $question, string $dimension): void
    {
        $plan = $this->first($question);

        $this->assertSame('detect_anomalies', $plan?->tool, $question);
        $this->assertSame('by_dimension', $plan->arguments['mode']);
        $this->assertSame($dimension, $plan->arguments['dimension']);
    }

    public function test_a_question_about_anomalies_without_a_dimension_is_a_series_in_time(): void
    {
        $plan = $this->first('есть ли аномалии в продажах');

        $this->assertSame('detect_anomalies', $plan?->tool);
        $this->assertArrayNotHasKey('mode', $plan->arguments);
    }

    public function test_a_city_in_the_genitive_case_without_a_preposition_is_a_city(): void
    {
        $plan = $this->first('выручка Москвы за сентябрь 2026');

        $filters = array_column($plan->arguments['filters'] ?? [], null, 'column');

        $this->assertSame('in', $filters['warehouse']['operator'] ?? null, 'Город в родительном падеже потерялся: итог сети назван итогом города.');
        $this->assertContains('Гипермаркет Москва Северный', $filters['warehouse']['value']);
    }

    public function test_the_word_network_is_not_a_product(): void
    {
        $plan = $this->first('выручка сети за сентябрь 2026');

        $this->assertSame([], array_column($plan->arguments['filters'] ?? [], 'column'), 'Слово «сети» стало отбором по товару «сет…».');
        $this->assertArrayNotHasKey('dimensions', $plan->arguments);
    }

    /** @return array<string, array{string, string}> */
    public static function groupedByPlace(): array
    {
        return [
            'по городам' => ['какая выручка по городам', 'city'],
            'по форматам' => ['выручка по форматам магазинов', 'format'],
            'за месяц по городам' => ['выручка по городам за сентябрь 2026', 'city'],
        ];
    }

    #[DataProvider('groupedByPlace')]
    public function test_sales_grouped_by_the_city_or_the_format_come_from_the_directory(string $question, string $groupBy): void
    {
        $plan = $this->first($question);

        $this->assertSame('store_directory', $plan?->tool, $question);
        $this->assertSame('performance', $plan->arguments['action']);
        $this->assertSame($groupBy, $plan->arguments['group_by']);
    }

    public function test_the_stock_in_the_stores_and_in_the_distribution_centers_are_asked_apart(): void
    {
        $stores = $this->first('сколько остатков в магазинах');
        $centers = $this->first('сколько остатков в распределительных центрах');
        $network = $this->first('сколько остатков на складах');

        $this->assertSame('stores', $stores->arguments['warehouse_kind']);
        $this->assertSame('distribution_centers', $centers->arguments['warehouse_kind']);
        $this->assertArrayNotHasKey('warehouse_kind', $network->arguments);
    }

    public function test_a_city_reaches_the_tools_that_can_select_a_list_of_stores(): void
    {
        foreach ([
            'какие товары залежались в Москве' => 'inventory_analytics',
            'какой средний чек в Москве' => 'analyze_average_check',
            'какие товары недобирают в Москве' => 'analyze_underperformance',
        ] as $question => $tool) {
            $plan = $this->first($question);

            $this->assertSame($tool, $plan?->tool, $question);
            $this->assertContains('Гипермаркет Москва Северный', $plan->arguments['warehouses'] ?? [], $question);
        }
    }

    public function test_the_shortfall_window_is_long_enough_to_hold_two_weak_months(): void
    {
        $plan = $this->first('какие магазины недобирают');

        $this->assertSame('last_90_days', $plan->arguments['period']);
    }

    public function test_goods_without_sales_are_dead_stock(): void
    {
        foreach (['какие товары лежат без продаж', 'какие товары не продаются'] as $question) {
            $this->assertSame('dead_stock', $this->first($question)->arguments['action'], $question);
        }
    }

    public function test_questions_about_the_data_depth_and_the_stock_date_reach_the_data_description(): void
    {
        foreach (['за какой период у тебя есть данные', 'на какую дату остатки'] as $question) {
            $this->assertSame('data_availability', $this->first($question)?->tool, $question);
        }
    }

    public function test_the_count_of_product_categories_is_a_count_of_categories(): void
    {
        $this->assertSame('describe_data', $this->first('сколько всего товарных категорий')?->tool);
    }

    public function test_the_largest_order_is_asked_over_the_whole_history_by_default(): void
    {
        $plan = $this->first('какой самый крупный заказ');

        $this->assertSame('all_time', $plan->arguments['period']);
    }

    public function test_a_store_count_in_a_city_reaches_the_directory(): void
    {
        $plan = $this->first('сколько магазинов в городе Краснодар');

        $this->assertSame('store_directory', $plan?->tool);
    }

    public function test_a_quoted_brand_is_part_of_the_product_filter(): void
    {
        $plan = $this->first('сколько стоит Лимонад «Аква Лайн»');

        $values = array_column($plan->arguments['filters'], 'value');

        // Бренд в отборе либо основами, либо — когда по названию находится ровно один товар — полным наименованием.
        $text = mb_strtolower(implode(' ', array_map(static fn (mixed $v): string => is_array($v) ? implode(' ', $v) : (string) $v, $values)));

        $this->assertStringContainsString('аква', $text);
        $this->assertStringContainsString('лайн', $text);
    }
}

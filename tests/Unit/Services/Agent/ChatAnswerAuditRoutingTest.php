<?php

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Дефекты маршрута, найденные сквозной сверкой ответов чата с независимым SQL
 * на живой витрине (аудит 2026-11-16). Во всех случаях числа в ответе были настоящими,
 * а вопрос — другим: потерянный отбор по товару, чужое окно сравнения, обратный порядок.
 */
class ChatAnswerAuditRoutingTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $warehouses = ['Гипермаркет Москва Северный', 'Супермаркет Москва Заречный', 'Гипермаркет Омск Северный'];
        $assortment = new FakeAssortment(
            names: [
                'Лимонад «Аква Лайн» 0,33 л',
                'Лимонад «Бодрость» 5 л',
                'Лимонад «Живой Сок» 1,5 л',
                'Лимонад «Криница» 0,33 л',
                'Молоко «Простоквашино» 3,2% 0,9 л',
                'Молоко «Домик в деревне» 2,5% 1 л',
                'Молоко ультрапастеризованное «Луговое» 1 л',
                // Слово магазина («Северный») встречается и в названиях товаров, и чаще, чем «молоко».
                'Сыр «Северный Берег» 200 г',
                'Сметана «Северный Луг» 15%',
                'Кефир «Северный Ветер» 1 л',
                'Масло «Северный Двор» 180 г',
                'Йогурт «Северный» 125 г',
            ],
            skus: ['MILK-00001', 'MILK-00019', 'ALCO-00006'],
            warehouses: $warehouses,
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

    private function first(string $question): QueryPlan
    {
        $plans = $this->planner->planAll($question);

        $this->assertNotEmpty($plans, "Нет плана для «{$question}»");

        return $plans[0];
    }

    /**
     * Слова названного магазина («Северный») не становятся названием товара.
     *
     * Живой ответ: «сколько молока продано в Гипермаркет Москва Северный в октябре» искало
     * товар «северный» вместо «молок», отбор по товару пропадал, и чат называл «17 008,97 ед. молока» —
     * количество ВСЕХ товаров магазина (молока там 177).
     */
    public function test_a_named_store_does_not_swallow_the_product_filter(): void
    {
        $plan = $this->first('Сколько молока продано в магазине Гипермаркет Москва Северный в октябре 2026?');
        $filters = $plan->arguments['filters'];

        $columns = array_column($filters, 'column');
        $values = array_map('mb_strtolower', array_map('strval', array_column($filters, 'value')));

        $this->assertTrue(in_array('product_name', $columns, true) || in_array('category', $columns, true), 'Отбор по молоку потерян');
        $this->assertNotContains('северный', $values);
        $this->assertContains(['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Гипермаркет Москва Северный'], $filters);
    }

    /**
     * «По возрастанию» — порядок строк. Живой ответ отдавал строки по убыванию,
     * и модель назвала «наименьшими» категории из середины списка.
     */
    public function test_an_explicit_ascending_order_is_honoured(): void
    {
        $plan = $this->first('Покажи категории по выручке за октябрь 2026 по возрастанию');

        $this->assertSame('asc', $plan->arguments['order_direction']);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
    }

    public function test_an_explicit_descending_order_wins_over_a_low_end_word(): void
    {
        $plan = $this->first('Покажи магазины по выручке за октябрь по убыванию');

        $this->assertSame('desc', $plan->arguments['order_direction']);
    }

    /**
     * «Последние 7 дней против предыдущих 7» сравнивали октябрь с сентябрём
     * и отвечали «данные не найдены».
     */
    public function test_a_named_rolling_window_is_compared_with_the_window_before_it(): void
    {
        $plan = $this->first('Как изменилась выручка за последние 7 дней по сравнению с предыдущими 7 днями?');

        $this->assertSame('get_sales_analytics', $plan->tool);
        $this->assertSame('last_7_days', $plan->arguments['period']);
        $this->assertSame('previous_period', $plan->arguments['compare_period']);
    }

    public function test_a_growth_question_without_a_window_still_compares_the_last_full_month(): void
    {
        $plan = $this->first('На сколько процентов изменилась выручка по сравнению с прошлым месяцем?');

        $this->assertSame('last_month', $plan->arguments['period']);
    }

    /**
     * Артикул — это остаток по складам, а не справочник магазинов: «сколько единиц MILK-00001
     * на всех складах» отвечалось числом магазинов, городов и их площадью.
     */
    public function test_a_sku_on_all_warehouses_is_a_stock_question(): void
    {
        $plan = $this->first('Сколько всего единиц MILK-00001 на всех складах?');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertContains(['column' => 'sku', 'operator' => 'eq', 'value' => 'MILK-00001'], $plan->arguments['filters']);
    }

    public function test_how_many_warehouses_is_still_a_directory_question(): void
    {
        $this->assertSame('store_directory', $this->first('Сколько у нас складов?')->tool);
    }

    /**
     * «Последние 5 продаж» — перечень документов, а не итог за тридцать дней.
     */
    public function test_the_last_sales_are_listed_not_summed(): void
    {
        $plan = $this->first('Покажи последние 5 продаж');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(5, $plan->arguments['limit']);
        $this->assertContains('document_id', $plan->arguments['dimensions']);
        $this->assertSame('date', $plan->arguments['order_by']);
        $this->assertSame('desc', $plan->arguments['order_direction']);
    }

    public function test_the_last_sale_is_one_document(): void
    {
        $this->assertSame(1, $this->first('Какая была последняя продажа?')->arguments['limit']);
    }

    public function test_a_period_of_last_days_is_not_a_list_of_sales(): void
    {
        $plan = $this->first('Продажи за последние 7 дней');

        $this->assertArrayNotHasKey('dimensions', $plan->arguments);
    }

    /**
     * «Средняя цена товаров в категории» — цена справочника, а не взвешенная цена продаж.
     */
    public function test_an_average_price_question_reads_the_price_list(): void
    {
        $plan = $this->first('Какая средняя цена товаров в категории Молочные продукты?');

        $this->assertSame('nomenclature', $plan->arguments['table']);
        $this->assertContains('average_price', $plan->arguments['measures']);
    }

    public function test_an_average_sale_price_stays_on_sales(): void
    {
        $plan = $this->first('Средняя цена продажи молочных продуктов за октябрь');

        $this->assertArrayNotHasKey('table', $plan->arguments);
    }

    /**
     * «Найди товар X» — карточка или перечень найденного, а не отчёт о продажах.
     */
    public function test_finding_a_product_by_sku_opens_its_card(): void
    {
        $plan = $this->first('Найди товар MILK-00001');

        $this->assertSame('product_profile', $plan->tool);
        $this->assertSame(['sku' => 'MILK-00001'], $plan->arguments);
    }

    public function test_finding_a_product_by_name_lists_the_catalogue_positions(): void
    {
        $plan = $this->first('Найди товар Лимонад');

        $this->assertSame('nomenclature', $plan->arguments['table']);
        $this->assertSame(['sku', 'name'], $plan->arguments['dimensions']);
    }

    /**
     * «Самые свежие данные о продажах» — вопрос о дате данных, а не о товарах «Свежий …».
     */
    public function test_a_question_about_the_freshest_data_goes_to_data_availability(): void
    {
        $this->assertSame('data_availability', $this->first('За какую дату у нас самые свежие данные о продажах?')->tool);
    }

    /**
     * Страницы в инструментах нет: «покажи следующие 10» после топ-10 запрашивает двадцать строк,
     * а в фокусе велит пропустить первые десять. Прежде ответом было «не совсем понял вопрос».
     */
    public function test_the_next_page_asks_for_a_longer_list_and_skips_what_was_shown(): void
    {
        $plans = $this->planner->planAll('Покажи следующие 10', null, 'Топ-10 магазинов по выручке за октябрь 2026');

        $this->assertNotEmpty($plans);
        $this->assertSame(20, $plans[0]->arguments['limit']);
        $this->assertSame(['warehouse'], $plans[0]->arguments['dimensions']);
        $this->assertStringContainsString('с 11-й по 20-ю', (string) $plans[0]->focus);
    }

    public function test_the_next_page_of_a_single_total_has_nothing_to_continue(): void
    {
        $this->assertSame([], $this->planner->planAll('Покажи следующие 10', null, 'Выручка за октябрь 2026'));
    }

    /**
     * «А сколько его на складе РЦ Сибирский?» после вопроса про MILK-00001: «его» — этот артикул.
     * Прежде в ответ шёл перечень всех магазинов.
     */
    public function test_a_pronoun_after_a_question_about_a_sku_means_that_sku(): void
    {
        $plans = $this->planner->planAll('А сколько его на складе РЦ Сибирский?', null, 'Найди товар MILK-00001');

        $this->assertNotEmpty($plans);
        $this->assertSame('stock', $plans[0]->arguments['table']);
        $this->assertContains(['column' => 'sku', 'operator' => 'eq', 'value' => 'MILK-00001'], $plans[0]->arguments['filters']);
    }

    public function test_a_price_follow_up_about_the_same_sku_reads_the_price_list(): void
    {
        $plans = $this->planner->planAll('А какая у него цена?', null, 'Найди товар MILK-00001');

        $this->assertSame('nomenclature', $plans[0]->arguments['table']);
        $this->assertContains('average_price', $plans[0]->arguments['measures']);
    }

    public function test_a_pronoun_without_a_sku_in_the_previous_question_is_left_alone(): void
    {
        $plans = $this->planner->planAll('А сколько его на складе РЦ Сибирский?', null, 'Выручка за октябрь 2026');

        $this->assertArrayNotHasKey('sku', array_column($plans[0]->arguments['filters'] ?? [], 'column', 'column'));
    }

    /**
     * «А какой из них вырос больше всех за последнюю неделю?» после выручки по магазинам:
     * разрез (магазины) наследуется, рост считает инструмент разбора изменения.
     */
    public function test_a_follow_up_about_growth_inherits_the_stores_breakdown(): void
    {
        $plans = $this->planner->planAll('А какой из них вырос больше всех за последнюю неделю?', null, 'Покажи выручку по магазинам за октябрь 2026 в виде диаграммы');

        $this->assertNotEmpty($plans);
        $this->assertSame('explain_change', $plans[0]->tool);
        $this->assertSame('warehouse', $plans[0]->arguments['dimension']);
        $this->assertSame('last_7_days', $plans[0]->arguments['period']);
        $this->assertSame('previous_period', $plans[0]->arguments['compare_to']);
    }

    public function test_a_follow_up_with_the_stores_phrase_gets_the_same_plan(): void
    {
        $plans = $this->planner->planAll('А у какого из этих магазинов выручка за 7 дней выросла сильнее всего по сравнению с предыдущими 7?', null, 'Покажи выручку по магазинам за октябрь 2026');

        $this->assertSame('explain_change', $plans[0]->tool);
        $this->assertSame('warehouse', $plans[0]->arguments['dimension']);
    }

    /**
     * «Покажи из них топ-5» — те же магазины и тот же период, но пять строк, а не динамика итога.
     */
    public function test_a_top_n_follow_up_keeps_the_breakdown_and_the_period(): void
    {
        $plans = $this->planner->planAll('Покажи из них топ-5', null, 'Покажи выручку по магазинам за октябрь 2026 в виде диаграммы');

        $this->assertSame('run_pivot_query', $plans[0]->tool);
        $this->assertSame(['warehouse'], $plans[0]->arguments['dimensions']);
        $this->assertSame(5, $plans[0]->arguments['limit']);
        $this->assertSame('2026-10-01', $plans[0]->arguments['period_start']);
        $this->assertSame('desc', $plans[0]->arguments['order_direction']);
    }

    public function test_a_follow_up_after_a_single_total_has_nothing_to_inherit(): void
    {
        $plans = $this->planner->planAll('Покажи из них топ-5', null, 'Выручка за октябрь 2026');

        $this->assertSame([], $plans);
    }

    /**
     * Вопрос «какой магазин вырос больше всех» без контекста — рейтинг изменений, а не справочник магазинов по площади.
     */
    public function test_who_grew_the_most_is_a_change_ranking_not_a_store_directory(): void
    {
        $plan = $this->first('Какой магазин вырос больше всех за последнюю неделю?');

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('warehouse', $plan->arguments['dimension']);
    }

    public function test_a_why_question_is_not_taken_for_a_growth_ranking(): void
    {
        $plan = $this->first('Почему упала выручка магазина Гипермаркет Москва Северный?');

        $this->assertArrayHasKey('filters', $plan->arguments);
    }

    /**
     * «Остатки на складах по категориям» — остатки в разрезе категорий (прежде: обзор по складам,
     * и ответ оговаривался, что разбивки по категориям нет).
     */
    public function test_stock_by_categories_is_a_stock_pivot_by_category(): void
    {
        $plan = $this->first('Остатки на складах по категориям товаров');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
    }

    public function test_a_stockout_question_is_still_an_inventory_analysis(): void
    {
        $this->assertSame('inventory_analytics', $this->first('Какие товары закончились на складах по категориям?')->tool);
    }

    /**
     * «Подробный анализ продаж за период» без разреза давал одно число и ноль виджетов.
     */
    public function test_a_detailed_analysis_without_a_breakdown_gets_one(): void
    {
        $plan = $this->first('Сделай подробный анализ продаж за октябрь');

        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertContains('margin', $plan->arguments['measures']);
        $this->assertSame('2026-10-01', $plan->arguments['period_start']);
    }

    public function test_a_detailed_analysis_by_a_named_store_is_left_to_the_store_plan(): void
    {
        $plan = $this->first('Подробный анализ магазина Гипермаркет Москва Северный за октябрь');

        $this->assertArrayNotHasKey('dimensions', $plan->arguments);
    }

    /**
     * «По неделям» не должно теряться, когда названо два месяца и категория: ряд шёл по месяцам.
     */
    public function test_the_weekly_step_survives_two_named_months_and_a_category(): void
    {
        $plan = $this->first('Динамика продаж молочных продуктов по неделям за октябрь и ноябрь');

        $this->assertSame('analyze_trend', $plan->tool);
        $this->assertSame('week', $plan->arguments['grain']);
        $this->assertSame('2026-10-01', $plan->arguments['period_start']);
    }

    public function test_two_named_months_without_a_step_still_give_a_monthly_series(): void
    {
        $plan = $this->first('Динамика выручки за октябрь и ноябрь');

        $this->assertSame('month', $plan->arguments['grain']);
    }

    public function test_a_top_n_follow_up_after_a_change_ranking_keeps_the_ranking(): void
    {
        $plans = $this->planner->planAll('Покажи из них топ-3', null, 'Какой магазин вырос больше всех за последнюю неделю?');

        $this->assertNotEmpty($plans);
        $this->assertSame('explain_change', $plans[0]->tool);
        $this->assertSame(3, $plans[0]->arguments['limit']);
        $this->assertSame('warehouse', $plans[0]->arguments['dimension']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unitsSoldQuestions(): array
    {
        return [
            'больше продаётся' => ['мне нужно за последние 2 недели какой товар больше продаётся'],
            'продаётся лучше всего' => ['Какой товар продаётся лучше всего за октябрь'],
            'чаще покупают' => ['Что чаще покупают за последнюю неделю'],
            'хит продаж' => ['Хит продаж за ноябрь'],
            'лидер продаж' => ['Лидер продаж в октябре'],
            'ходовой' => ['Какие товары самые ходовые за октябрь'],
            'по количеству' => ['Топ-5 товаров по количеству за октябрь'],
            'магазин больше продаёт' => ['Какой магазин больше продаёт за октябрь'],
            'категория больше продаётся' => ['Какая категория больше продаётся в октябре'],
        ];
    }

    /**
     * «Какой товар больше продаётся» — рейтинг по КОЛИЧЕСТВУ проданных единиц, выручка рядом.
     * Живой случай: чат отвечал рейтингом по выручке без названия меры; за две недели в топ-5 по штукам
     * и по деньгам совпала одна позиция из пяти.
     */
    #[DataProvider('unitsSoldQuestions')]
    public function test_what_sells_more_is_ranked_by_units_with_revenue_beside_it(string $question): void
    {
        $plan = $this->first($question);

        $this->assertSame(['quantity', 'revenue'], $plan->arguments['measures'], $question);
        $this->assertSame('quantity', $plan->arguments['order_by'], $question);
        $this->assertSame('desc', $plan->arguments['order_direction'], $question);
        $this->assertStringContainsString('ПЕРВАЯ СТРОКА ответа обязана явно назвать меру', (string) $plan->focus);
        $this->assertStringContainsString('по количеству проданных единиц', (string) $plan->focus);
    }

    public function test_the_default_note_is_added_only_when_the_measure_is_not_named(): void
    {
        $this->assertStringNotContainsString('Если нужна выручка — скажите', (string) $this->first('мне нужно за последние 2 недели какой товар больше продаётся')->focus);
        $this->assertStringContainsString('Если нужна выручка — скажите', (string) $this->first('Топ-5 товаров за октябрь')->focus);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function namedMeasureQuestions(): array
    {
        return [
            'выручка' => ['Какой товар принёс больше выручки за 2 недели', 'revenue'],
            'доходный' => ['Самый доходный товар за октябрь', 'revenue'],
            'оборот' => ['Топ-5 товаров по обороту за октябрь', 'revenue'],
            'выручка в топе' => ['Топ-10 товаров по выручке за октябрь', 'revenue'],
            'прибыльнее' => ['Какие товары прибыльнее за октябрь', 'margin'],
        ];
    }

    #[DataProvider('namedMeasureQuestions')]
    public function test_a_named_revenue_or_margin_keeps_its_measure(string $question, string $measure): void
    {
        $plan = $this->first($question);

        $this->assertSame($measure, $plan->arguments['measures'][0], $question);
        $this->assertSame($measure, $plan->arguments['order_by'], $question);
        $this->assertNotContains('quantity', $plan->arguments['measures'], $question);
    }

    public function test_the_anti_top_is_ranked_by_units_ascending_and_says_so(): void
    {
        foreach (['Что хуже всего продаётся в октябре', 'Какой магазин меньше всего продаёт за октябрь'] as $question) {
            $plan = $this->first($question);

            $this->assertSame('quantity', $plan->arguments['order_by'], $question);
            $this->assertSame('asc', $plan->arguments['order_direction'], $question);
            $this->assertStringContainsString('Антирейтинг', (string) $plan->focus, $question);
        }
    }

    /**
     * «А по выручке?» после рейтинга по штукам пересчитывает рейтинг заново: меняется мера и название меры в указании.
     */
    public function test_a_follow_up_about_revenue_recomputes_the_ranking_and_renames_the_measure(): void
    {
        $plan = $this->planner->planAll('а по выручке?', null, 'мне нужно за последние 2 недели какой товар больше продаётся')[0];

        $this->assertSame(['revenue'], $plan->arguments['measures']);
        $this->assertSame('revenue', $plan->arguments['order_by']);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertStringContainsString('по выручке', (string) $plan->focus);
        $this->assertStringNotContainsString('по количеству проданных единиц', (string) $plan->focus);
        $this->assertStringNotContainsString('Если нужна выручка — скажите', (string) $plan->focus);
    }

    public function test_a_follow_up_about_units_after_a_revenue_ranking_puts_revenue_beside_it(): void
    {
        $plan = $this->planner->planAll('а по количеству?', null, 'какой товар принёс больше выручки за 2 недели')[0];

        $this->assertSame(['quantity', 'revenue'], $plan->arguments['measures']);
        $this->assertSame('quantity', $plan->arguments['order_by']);
        $this->assertStringContainsString('по количеству проданных единиц', (string) $plan->focus);
    }

    public function test_a_total_without_a_ranking_is_not_turned_into_units(): void
    {
        $plan = $this->first('Какая выручка за октябрь 2026?');

        $this->assertSame(['revenue'], $plan->arguments['measures']);
    }

    public function test_the_system_prompt_requires_the_measure_in_the_first_line(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../../app/Services/Agent/AgentService.php');

        $this->assertStringContainsString('the FIRST line of the answer MUST name the', $source);
    }

    public function test_the_assumed_measure_is_recognised_only_when_the_question_does_not_name_it(): void
    {
        $this->assertTrue($this->planner->rankingMeasureIsAssumed('Топ-5 товаров за октябрь'));
        $this->assertFalse($this->planner->rankingMeasureIsAssumed('какой товар больше продаётся'));
        $this->assertFalse($this->planner->rankingMeasureIsAssumed('Топ-5 товаров по выручке'));
        $this->assertFalse($this->planner->rankingMeasureIsAssumed('Какие товары прибыльнее'));
    }
}

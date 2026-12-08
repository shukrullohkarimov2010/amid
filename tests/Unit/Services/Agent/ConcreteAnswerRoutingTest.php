<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Вопрос обязан уходить к той величине, о которой спросили.
 *
 * Все случаи ниже найдены прогоном живого чата. Ни один не был ошибкой
 * счёта: числа сходились с витриной до копейки, а отвечали они не на тот
 * вопрос. Отличить такой ответ от верного по нему самому нельзя — товары
 * настоящие, суммы настоящие, — поэтому рубежи стоят на маршруте.
 */
class ConcreteAnswerRoutingTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        // Справочник — подставной, как в остальных тестах разбора вопроса. Раньше планировщик
        // брался из контейнера и ходил в настоящий ClickHouse: без него (или с другим набором
        // товаров) шесть из восемнадцати проверок падали, хотя маршрутизация ни при чём.
        $assortment = new FakeAssortment(
            names: [
                'Лимонад «Аква Лайн» 0,33 л',
                'Лимонад «Бодрость» 5 л',
                'Лимонад «Живой Сок» 1,5 л',
                'Лимонад «Криница» 0,33 л',
                'Напиток изотонический «Лимонадный Дом» 5 л',
                'Сок яблочный «Живой Сок» 1 л',
                'Сок апельсиновый «Солнечный» 1 л',
                'Сок томатный «Грядка» 1 л',
                'Молоко «Простоквашино» 3,2% 0,9 л',
                'Молоко «Домик в деревне» 2,5% 1 л',
                'Молоко ультрапастеризованное «Луговое» 1 л',
                'Сыр «Белая Ферма» 45%',
                'Сыр «Российский» 50%',
                'Сырок глазированный «Росинка» 45 г',
                'Хлеб «Ржаной Ряд» 400 г',
                'Хлеб «Бородинский» нарезной 350 г',
            ],
            categories: ['Напитки безалкогольные', 'Молочные продукты', 'Гигиена и красота', 'Бакалея', 'Хлеб и выпечка'],
            categoryOfStem: [
                'лимонад' => 'Напитки безалкогольные',
                'сок' => 'Напитки безалкогольные',
                'молок' => 'Молочные продукты',
                'сыр' => 'Молочные продукты',
                'хлеб' => 'Хлеб и выпечка',
            ],
        );

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            // Справочник магазинов пуст: тесты ниже проверяют маршрут вопроса, а не отбор по городу.
            warehouses: new WarehouseResolver($assortment, new FakeStores([])),
            martIsTheSource: static fn (): bool => false,
        );
    }

    /**
     * «Сколько стоит» — вопрос о ценнике, а не об обороте.
     *
     * Маршрута к цене не было вовсе: «сколько стоит лимонады» отвечалось
     * «общая выручка 2 513 136,36 ₽». Обе величины в рублях, и отличить
     * их читателю нечем.
     */
    public function test_a_price_question_goes_to_the_catalogue_not_to_sales(): void
    {
        $plans = $this->planner->planAll('сколько стоит лимонады');

        $this->assertNotEmpty($plans);
        $this->assertSame('nomenclature', $plans[0]->arguments['table']);
        $this->assertContains('min_price', $plans[0]->arguments['measures']);
        $this->assertContains('max_price', $plans[0]->arguments['measures']);
    }

    /**
     * Оба края разброса обязаны прийти строками.
     *
     * Одним запросом виден только тот конец, по которому идёт сортировка:
     * «сколько стоит сыр» отвечалось «от 40,90 до 49,90 ₽» при настоящих
     * 40,90–1099 ₽, потому что двадцать самых дешёвых позиций — это сырки.
     */
    public function test_a_price_question_asks_for_both_edges(): void
    {
        $plans = $this->planner->planAll('сколько стоит сыр');

        $this->assertCount(2, $plans);
        $this->assertSame(
            ['asc', 'desc'],
            array_map(static fn ($plan): string => $plan->arguments['order_direction'], $plans),
        );
    }

    /**
     * Отбор по наименованию идёт по началу слова.
     *
     * «Кола» стоит внутри «шоколад», «сок» — внутри «Колосок». Справочник
     * считал совпадения по началу слова, а отбор искал вхождение, и два
     * правила расходились молча.
     */
    public function test_a_name_filter_matches_the_start_of_a_word(): void
    {
        $plan = $this->planner->plan('какая выручка по молоку');

        $this->assertSame('word_starts', $plan->arguments['filters'][0]['operator']);
    }

    /**
     * Предмет из трёх букв — тоже предмет.
     *
     * Слова короче четырёх букв разбор не рассматривал вовсе, и «сколько
     * стоит сок» отвечалось «я не понял, что именно посчитать».
     */
    public function test_a_three_letter_subject_still_gets_a_plan(): void
    {
        $plans = $this->planner->planAll('сколько стоит сок');

        $this->assertNotEmpty($plans);
        $this->assertSame('сок', $plans[0]->arguments['filters'][0]['value']);
    }

    /**
     * Трёхбуквенное слово вопроса предметом не становится.
     *
     * Замер по справочнику: «для» начинает слово в 936 наименованиях
     * («Гель ДЛЯ душа»), «как» — в 83 («КАКао»).
     */
    public function test_a_three_letter_question_word_is_not_a_subject(): void
    {
        $plan = $this->planner->plan('как дела с продажами');

        $this->assertNotNull($plan);
        $this->assertArrayNotHasKey('filters', $plan->arguments);
    }

    /**
     * Размер ассортимента считается по справочнику, а не по продажам.
     */
    public function test_the_assortment_size_question_reaches_the_catalogue(): void
    {
        $plan = $this->planner->plan('сколько всего товаров в каталоге');

        $this->assertSame('nomenclature', $plan->arguments['table']);
        $this->assertSame(['sku_count'], $plan->arguments['measures']);
    }

    /**
     * «Сколько всего товаров ПРОДАЛИ» — вопрос о штуках, а не о каталоге.
     */
    public function test_a_sales_question_is_not_taken_for_the_catalogue(): void
    {
        $plan = $this->planner->plan('сколько всего товаров продали за месяц');

        $this->assertNotSame(
            'nomenclature',
            $plan->arguments['table'] ?? null,
            'вопрос о продажах не должен уходить в справочник',
        );
    }

    /**
     * Наценка — проценты, и показатель у неё свой.
     */
    public function test_markup_is_a_percentage_measure(): void
    {
        $plan = $this->planner->plan('какая наценка на молоко');

        $this->assertSame(['markup_percent'], $plan->arguments['measures']);
    }

    /**
     * «Сколько раз покупали» — это чеки.
     */
    public function test_how_many_times_bought_means_orders(): void
    {
        $plan = $this->planner->plan('сколько раз покупали хлеб');

        $this->assertSame(['orders_count'], $plan->arguments['measures']);
    }

    /**
     * Отдел товара спрашивается у 1С готовым ответом.
     *
     * Соединение категории с отделом модель делала неверно: имея обе
     * строки перед собой, отвечала «хлеб лежит в отделе „Бакалея
     * и заморозка“» при настоящем «Свежие продукты».
     */
    public function test_the_department_of_a_product_is_resolved_by_the_source(): void
    {
        $plan = $this->planner->plan('в каком отделе лежит хлеб');

        $this->assertSame('get_inventory', $plan->tool);
        $this->assertSame('department_of', $plan->arguments['action']);
    }

    /**
     * «Что подорожало» — вопрос о цене во времени.
     *
     * Маршрута не было, и вопрос уходил модели без единого инструмента.
     * Та отвечала пересказом собственной инструкции: «Понял. Я готов
     * отвечать на вопросы о продажах, остатках…» — служебный текст
     * вместо ответа.
     */
    public function test_a_price_change_question_reaches_the_comparison(): void
    {
        $plan = $this->planner->plan('что подорожало за последний месяц');

        $this->assertSame('analyze_price_change', $plan->tool);
        $this->assertSame('up', $plan->arguments['direction']);
    }

    /**
     * «Сколько у меня магазинов» — счёт значений разреза.
     *
     * Просьбу перечислить разбор узнавал, просьбу посчитать — нет,
     * и вопрос обрывался отказом «я не понял, что именно посчитать»
     * при готовом числе в справочнике.
     */
    public function test_counting_shops_reaches_the_directory(): void
    {
        $plan = $this->planner->plan('сколько у меня магазинов');

        // Число магазинов берётся из справочника магазинов, а не из перечня
        // складов: в нём вместе с магазинами числятся распределительные центры,
        // и ответ «42» был числом складов, названным числом магазинов.
        $this->assertSame('store_directory', $plan->tool);
        $this->assertSame('list', $plan->arguments['action']);

        // Счёт самих складов по-прежнему идёт перечнем значений разреза.
        $warehouses = $this->planner->plan('сколько у меня складов');

        $this->assertSame('describe_data', $warehouses->tool);
        $this->assertSame('warehouse', $warehouses->arguments['list_values_of']);
    }

    /**
     * «Сколько молока на складе» — остаток товара, а не число складов.
     *
     * Слово «склад» здесь обстоятельство, а не предмет счёта.
     */
    public function test_a_named_product_is_not_taken_for_a_dimension_count(): void
    {
        $plan = $this->planner->plan('сколько молока на складе');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('stock', $plan->arguments['table']);
    }

    /**
     * «Что тянет маржу вниз» — вопрос о причине, заданный без «почему».
     *
     * Падение названо образом, а не глаголом изменения, и вопрос уходил
     * в обычный отбор. Тот возвращал одно итоговое число, и ответ звучал
     * «данные для анализа причин отсутствуют» — при работающем разложении.
     */
    public function test_a_drag_down_question_reaches_the_decomposition(): void
    {
        $plan = $this->planner->plan('что тянет маржу вниз');

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('margin', $plan->arguments['measure']);
    }

    /**
     * «Какая категория просела сильнее всех» — та же раскладка, спрошенная
     * превосходной степенью вместо слова «почему». Плана не было вовсе.
     */
    public function test_a_superlative_decline_question_reaches_the_decomposition(): void
    {
        $plan = $this->planner->plan('какая категория просела сильнее всех');

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('category', $plan->arguments['dimension']);
    }

    /**
     * «Какие товары в группе A» — перечень группы ABC.
     */
    public function test_a_named_abc_group_reaches_the_analysis(): void
    {
        $this->assertSame('abc_xyz_analysis', $this->planner->plan('какие товары в группе A')?->tool);

        // Кириллическую «А» и латинскую «A» на глаз не различить, и пишут обе.
        $this->assertSame('abc_xyz_analysis', $this->planner->plan('какие товары в группе А')?->tool);
    }

    /**
     * «Во сколько нам обходится товар» — вопрос о себестоимости.
     *
     * Сначала перехватывался разметкой про час покупки («во сколько»),
     * потом обрывался отказом: показателя в вопросе как будто не названо.
     */
    public function test_a_cost_question_is_not_taken_for_a_time_question(): void
    {
        $plan = $this->planner->plan('во сколько нам обходится товар за месяц');

        $this->assertNotNull($plan);
        $this->assertSame(['cost'], $plan->arguments['measures']);
    }

    /**
     * «В каком отделе больше выручка» — вопрос о показателе, а не о месте.
     */
    public function test_a_measure_question_is_not_taken_for_a_department_lookup(): void
    {
        $plan = $this->planner->plan('в каком отделе больше всего выручка');

        $this->assertSame('run_pivot_query', $plan->tool);
    }
}

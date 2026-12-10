<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Выбор инструмента правилами.
 *
 * Появился по результатам замеров на живой qwen3.5:9b: свободный выбор
 * из двух десятков инструментов ей не по силам — она повторяла неудачный
 * вызов, пока не заканчивались круги, и отвечала «У меня нет данных»
 * за 310 секунд при полностью работающей витрине.
 *
 * Проверяется и обратное: неузнанный вопрос обязан вернуть null. Планировщик,
 * который берётся за всё подряд, увёл бы агента от верного инструмента там,
 * где модель справилась бы сама.
 */
class QueryPlannerTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
    }

    public function test_it_plans_a_plain_total(): void
    {
        $plan = $this->planner->plan('какая была выручка за прошлый месяц');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['revenue'], $plan->arguments['measures']);
        $this->assertSame('last_month', $plan->arguments['period']);
        // Без разреза — один итог, а не перечень строк.
        $this->assertArrayNotHasKey('dimensions', $plan->arguments);
    }

    /**
     * Вопрос про убыточные позиции — отбор по признаку, а не край рейтинга.
     *
     * Дефект возвращался дважды. Оба раза сортировка шла сверху, модель
     * видела самые прибыльные товары и добросовестно отвечала, что убыточных
     * позиций нет, — при пятнадцати таких позициях в витрине. Числа при этом
     * настоящие, и ни один рубеж проверки такой ответ не ловит.
     */
    public function test_a_question_about_losses_filters_by_sign_not_by_sort_order(): void
    {
        $plan = $this->planner->plan('сколько мы теряем на позициях с отрицательной маржой');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('asc', $plan->arguments['order_direction']);
        $this->assertSame(
            [['measure' => 'margin', 'max_value' => 0]],
            $plan->arguments['materiality'],
            'убыток должен отбираться условием margin < 0, а не двадцатью нижними строками',
        );
        // Оборот рядом с убытком показывает его вес: минус на трёх тысячах
        // продаж и минус на трёх миллионах — разные новости.
        $this->assertContains('revenue', $plan->arguments['measures']);
    }

    /**
     * Названный месяц — это явные даты, а не окно по умолчанию.
     */
    public function test_named_months_become_explicit_dates(): void
    {
        $plan = $this->planner->plan('сравни июль и август по выручке');

        $this->assertNotNull($plan);
        $this->assertArrayNotHasKey('period', $plan->arguments);
        $this->assertArrayHasKey('period_start', $plan->arguments);
        $this->assertSame(['month'], $plan->arguments['dimensions']);
        $this->assertStringEndsWith('-07-01', $plan->arguments['period_start']);
    }

    /**
     * «Из недели в неделю» описывает ритм, а не отрезок времени.
     */
    public function test_rhythm_wording_is_not_taken_for_a_period(): void
    {
        $plan = $this->planner->plan('какие товары продаются ровно из недели в неделю, а какие рывками');

        $this->assertNotNull($plan);
        $this->assertSame('abc_xyz_analysis', $plan->tool);
        $this->assertNotSame('last_7_days', $plan->arguments['period']);
        $this->assertSame('rhythm', $plan->arguments['sort_items']);
    }

    /**
     * «Какие отделы есть» — вопрос о составе данных, а не измерение по ним.
     *
     * Ветки для таких вопросов не было вовсе: план не строился, и модель
     * отвечала «я не понял, что посчитать» — при том, что справочник витрины
     * умеет перечислить и категории, и склады. Это первый вопрос, который
     * человек задаёт незнакомой системе, чтобы понять, о чём её спрашивать.
     */
    public function test_it_lists_dimension_values_instead_of_refusing(): void
    {
        $plan = $this->planner->plan('какие категории есть?');

        $this->assertNotNull($plan);
        $this->assertSame('describe_data', $plan->tool);
        $this->assertSame('category', $plan->arguments['list_values_of']);
    }

    /**
     * Отдел и категория — разные сущности магазина.
     *
     * Отделов четыре, они заведены в 1С («Напитки и табак», «Свежие
     * продукты»), товарных категорий восемнадцать, и каждый отдел объединяет
     * несколько категорий. Пока вопрос об отделах уходил к витрине, живой
     * прогон отвечал «в системе 18 товарных категорий (отделов магазина)» —
     * число настоящее, но не тех сущностей, о которых спросили. Описание
     * самого инструмента остатков всё это время говорило обратное: для
     * «какие есть отделы» вызывать action=all_departments.
     */
    public function test_departments_come_from_one_c_not_from_the_mart(): void
    {
        $plan = $this->planner->plan('какие отделы есть?');

        $this->assertNotNull($plan);
        $this->assertSame('get_inventory', $plan->tool);
        $this->assertSame('all_departments', $plan->arguments['action']);
    }

    /**
     * Названный отдел — это отбор; разрез приходит из другого слова вопроса.
     *
     * «Топ 10 товаров в отделе молочные продукты» просил перечень товаров,
     * а получал рейтинг категорий: слово «отдел» стояло первым и забирало
     * разрез себе.
     */
    public function test_a_named_department_filters_and_does_not_become_the_breakdown(): void
    {
        $plan = $this->planner->plan('топ 10 товаров в отделе молочные продукты');

        $this->assertNotNull($plan);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertSame('category', $plan->arguments['filters'][0]['column']);
    }

    /**
     * Отдел 1С отбирается всеми своими категориями, а не одной.
     *
     * Найдено живым прогоном: «топ 5 продаваемых товаров в отделе напитки
     * и табак» отбиралось по одной категории «Напитки безалкогольные».
     * Четырёх позиций настоящего топа отдела в ответе не было вовсе,
     * а про табак говорилось «данные отсутствуют» — при 4 363 строках
     * продаж табачной продукции за тот же период. Числа настоящие,
     * отдел — не тот.
     */
    public function test_a_named_department_is_filtered_by_all_of_its_categories(): void
    {
        $plan = $this->planner->plan('топ 5 продаваемых товаров в отделе напитки и табак');

        $this->assertNotNull($plan);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);

        $filter = $plan->arguments['filters'][0];

        $this->assertSame('category', $filter['column']);
        $this->assertSame('in', $filter['operator']);
        $this->assertEqualsCanonicalizing(
            ['Алкогольная продукция', 'Напитки безалкогольные', 'Табачная продукция'],
            $filter['value'],
        );
    }

    /**
     * Недоступный справочник отделов не должен превращаться в отбор
     * по одной категории: ответ по трети отдела под именем всего отдела
     * неотличим от верного.
     */
    public function test_an_unavailable_department_directory_does_not_narrow_to_one_category(): void
    {
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            FakeDepartments::unavailable(),
        );

        $plan = $planner->plan('топ 5 продаваемых товаров в отделе напитки и табак');

        // Плана нет — единственный честный исход: отбор поставить не по чему,
        // а отбор «почти по отделу» дал бы уверенный ответ по его трети.
        $this->assertNull(
            $plan,
            'при недоступном справочнике отделов вопрос об отделе получил план',
        );
    }

    public function test_it_plans_a_breakdown(): void
    {
        $plan = $this->planner->plan('покажи выручку по категориям за последний месяц');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
        // «прошлый» и «последний» месяц — разные периоды, и путать их нельзя.
        $this->assertSame('last_30_days', $plan->arguments['period']);
    }

    public function test_it_reads_the_requested_top_size(): void
    {
        $plan = $this->planner->plan('топ 5 товаров по выручке за последний месяц');

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertSame(5, $plan->arguments['limit']);
        $this->assertSame('revenue', $plan->arguments['order_by']);
    }

    public function test_it_routes_procurement_advice_to_abc_xyz(): void
    {
        $plan = $this->planner->plan('дай рекомендации какие товары закупать а какие вывести из ассортимента');

        $this->assertSame('abc_xyz_analysis', $plan->tool);
        $this->assertTrue($plan->arguments['include_xyz']);
    }

    /**
     * Вопрос о предпочтениях отвечается измерением, а не рассуждением.
     */
    public function test_it_routes_preference_questions_to_attribute_analysis(): void
    {
        $plan = $this->planner->plan('на что покупатели обращают внимание при выборе напитков на вкус или на объём');

        $this->assertSame('analyze_product_attributes', $plan->tool);
        // «Напитков» — не наименование товара, а категория витрины, и уходит
        // она отдельным аргументом: фильтр по категории требует точного
        // названия, а поиск по вхождению в наименование не нашёл бы ничего.
        $this->assertSame('Напитки безалкогольные', $plan->arguments['category']);
        $this->assertArrayNotHasKey('query', $plan->arguments);
        // Спрошено про два свойства — разбирается ровно два.
        $this->assertSame(['volume', 'flavour'], $plan->arguments['attributes']);
    }

    /**
     * Свойства, которые пользователь велит не учитывать, предметом вопроса не становятся.
     *
     * «Вне зависимости от тары упаковки, объёма и бренда» раньше делало предметом слово «тара»
     * и включало в разбор все три названных свойства, хотя они названы, чтобы их отбросить.
     * Вызов с таким предметом отклонялся проверкой аргументов, и стадия в чате становилась красной.
     */
    public function test_it_drops_properties_the_user_asked_to_ignore(): void
    {
        $plan = $this->planner->plan(
            'какие вкусы лимонадов предпочитают покупатели сделай рейтинг вне зависимости от тары упаковки, '
                .'объема в упаковке и бренда лимонадов за месяц ноябрь',
        );

        $this->assertSame('analyze_product_attributes', $plan->tool);
        $this->assertSame('лимонад', $plan->arguments['query']);
        $this->assertSame(['flavour'], $plan->arguments['attributes']);
        // «Предпочитают» — это сколько раз выбирали, то есть штуки, а не рубли.
        $this->assertSame('quantity', $plan->arguments['measure']);
    }

    /**
     * «Это какие бренды?» следом за вопросом про ноябрь — тоже про ноябрь.
     *
     * Наследование периода работало только для сводных запросов, и вопрос про марки молча уходил на «последние 90 дней»:
     * цифры другого периода под видом продолжения разговора.
     */
    public function test_a_follow_up_about_attributes_keeps_the_period_of_the_conversation(): void
    {
        $plans = $this->planner->planAll(
            'это какие бренды лимонадов?',
            null,
            'какие вкусы лимонадов предпочитают покупатели за месяц ноябрь',
        );

        $this->assertCount(1, $plans);
        $this->assertSame('analyze_product_attributes', $plans[0]->tool);
        $this->assertSame(['brand'], $plans[0]->arguments['attributes']);
        $this->assertSame('2026-11-01', $plans[0]->arguments['period_start']);
        $this->assertSame('2026-11-30', $plans[0]->arguments['period_end']);
        $this->assertArrayNotHasKey('period', $plans[0]->arguments);
    }

    /**
     * «Популярнее», «предпочитают» — слова о порядке, а не товар, даже если стоят в наименовании.
     *
     * В живой витрине есть «Популярн…», и вопрос «какие вкусы йогуртов популярнее» разбирал вместо йогуртов этот
     * пустой срез и отвечал «данные не найдены». Выбор предмета зависит от числа наименований в живой витрине,
     * в подставной он не воспроизводится, поэтому проверяется сам список слов вопроса.
     */
    public function test_ranking_words_are_never_candidates_for_the_subject(): void
    {
        $stems = (new \ReflectionClass(SubjectResolver::class))->getReflectionConstant('STOPWORD_STEMS')->getValue();

        foreach (['популярнее', 'популярные', 'предпочитают', 'предпочтения', 'востребованные'] as $word) {
            $this->assertTrue(
                array_reduce($stems, static fn (bool $found, string $stem): bool => $found || str_starts_with($word, $stem), false),
                $word.' должно быть словом вопроса, а не предметом',
            );
        }
    }

    /**
     * Те же слова без «вне зависимости» остаются запрошенными свойствами.
     */
    public function test_it_keeps_properties_that_are_not_excluded(): void
    {
        $plan = $this->planner->plan('что важнее для покупателей лимонадов: вкус или объём или бренд');

        $this->assertSame('analyze_product_attributes', $plan->tool);
        $this->assertEqualsCanonicalizing(['flavour', 'volume', 'brand'], $plan->arguments['attributes']);
    }

    /**
     * Тот самый вопрос, на котором прежний разбор ломался.
     *
     * Хвост после оборота давал в фильтр «напитков прежде чем купить какой
     * то лимонад обрашают» — строку, которой нет ни в одном наименовании.
     * Инструмент честно возвращал ноль позиций, и агент отвечал «продаж нет»
     * при полке, полной лимонада.
     *
     * Проверяется и опечатка: «обрашают» не должно ничего решать, потому что
     * предмет вопроса теперь опознаётся по справочнику, а не по обороту речи.
     */
    public function test_it_finds_the_subject_in_a_messy_question(): void
    {
        $plans = $this->planner->planAll(
            'на что покупатели напитков прежде чем купить какой то лимонад '
                .'обрашают внимание на вкус или мл и какие это напитки сделай анализ',
        );

        // Вопрос составной: «на что смотрят» и «какие это напитки» — две
        // разные задачи, и вторая отвечается перечнем позиций группы.
        $this->assertCount(2, $plans);
        $this->assertSame('run_pivot_query', $plans[1]->tool);

        $plan = $plans[0];
        $this->assertSame('analyze_product_attributes', $plan->tool);
        // Названо и «напитков», и «лимонад». Берётся то слово, которое нашлось
        // в справочнике целиком: пользователь спросил именно про лимонад,
        // а «напитков» опознаётся только после обрезки окончания.
        $this->assertSame('лимонад', $plan->arguments['query']);
        $this->assertSame(['volume', 'flavour'], $plan->arguments['attributes']);
    }

    /**
     * Слово «вкус» встречается в наименованиях («со вкусом лимона»), но
     * в этом вопросе оно называет свойство, а не товар. Приняв его за товар,
     * планировщик разобрал бы случайный срез и выдал бы его за ответ.
     */
    public function test_it_does_not_take_an_attribute_name_for_a_product(): void
    {
        $plan = $this->planner->plan('на что смотрят покупатели — на вкус или на объём');

        $this->assertNotNull($plan);
        $this->assertArrayNotHasKey('query', $plan->arguments);
        $this->assertArrayNotHasKey('category', $plan->arguments);
    }

    /**
     * Названной товарной группы в витрине нет.
     *
     * Разобрать в этом случае весь ассортимент значило бы ответить не о том,
     * о чём спросили, — и ответ при этом выглядел бы совершенно уверенно.
     * Вопрос уходит общему пути, где отсутствие товара будет названо вслух.
     */
    public function test_it_declines_when_the_named_group_is_absent(): void
    {
        $this->assertNull(
            $this->planner->plan('на что смотрят покупатели вувузел — на вкус или на объём'),
        );
    }

    /**
     * Недоступная витрина не должна превращаться в разбор всего ассортимента:
     * проверить слово не по чему, и подставлять непроверенное — значит выдать
     * догадку за найденное в данных.
     */
    public function test_it_declines_when_the_assortment_is_unreachable(): void
    {
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(FakeAssortment::unavailable()),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );

        $this->assertNull(
            $planner->plan('на что смотрят покупатели лимонада — на вкус или на объём'),
        );
    }

    /**
     * Составной вопрос — два вопроса, и ответ на один из них ответом не является.
     */
    public function test_it_plans_every_part_of_a_compound_question(): void
    {
        $plans = $this->planner->planAll('покажи выручку по категориям и сделай динамику по месяцам');

        $this->assertCount(2, $plans);
        $this->assertSame('run_pivot_query', $plans[0]->tool);
        $this->assertSame('analyze_trend', $plans[1]->tool);
        $this->assertSame('month', $plans[1]->arguments['grain']);
    }

    /**
     * Союз «и» внутри одного вопроса вопросом не является: «вкус и объём» —
     * перечисление свойств, а не второй вопрос. Лишнее деление дало бы вызов
     * инструмента не о том, о чём спросили.
     */
    public function test_it_does_not_split_a_listing(): void
    {
        $plans = $this->planner->planAll('на что смотрят покупатели лимонада — на вкус и на объём');

        $this->assertCount(1, $plans);
        $this->assertSame('лимонад', $plans[0]->arguments['query']);
    }

    public function test_it_routes_dynamics_to_the_trend_tool(): void
    {
        $plan = $this->planner->plan('динамика продаж по месяцам');

        $this->assertSame('analyze_trend', $plan->tool);
        $this->assertSame('month', $plan->arguments['grain']);
    }

    /**
     * Вопрос о причине покупки — не рассуждение, а измерение связи свойств
     * товара с продажами. Прежде такой вопрос не узнавался вовсе, и живой
     * чат отвечал «У меня нет данных» при полной витрине.
     */
    public function test_it_measures_instead_of_reasoning_about_why_people_buy(): void
    {
        $plan = $this->planner->plan('изза чего сейчас покупают товары в магазине?');

        $this->assertNotNull($plan);
        $this->assertSame('analyze_product_attributes', $plan->tool);
        // «Товары» и «магазин» — слова разреза, а не товарная группа: отбор
        // по ним сузил бы разбор до категории «Товары для дома».
        $this->assertArrayNotHasKey('query', $plan->arguments);
        $this->assertArrayNotHasKey('category', $plan->arguments);
    }

    /**
     * «Как X влияет на магазин» — два измеримых вопроса сразу: какую долю
     * группа занимает и что попадает в чек вместе с ней.
     */
    public function test_it_answers_a_contribution_question_with_two_measurements(): void
    {
        $plans = $this->planner->planAll('как покупка напитков влияет на магазин?');

        $this->assertCount(2, $plans);
        $this->assertSame('run_pivot_query', $plans[0]->tool);
        // Доля считается приложением в разрезе категорий, а не делением
        // одного числа на другое языковой моделью.
        $this->assertSame(['category'], $plans[0]->arguments['dimensions']);
        $this->assertArrayNotHasKey('filters', $plans[0]->arguments);

        $this->assertSame('basket_analysis', $plans[1]->tool);
        $this->assertSame('Напитки безалкогольные', $plans[1]->arguments['category']);
    }

    /**
     * Вопрос о причине изменения показателя — не вопрос о его величине.
     */
    public function test_it_routes_a_why_question_about_a_change_to_the_decomposition(): void
    {
        $plan = $this->planner->plan('почему упала выручка');

        $this->assertNotNull($plan);
        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('revenue', $plan->arguments['measure']);
        // «Упала» — глагол изменения, а не товар: основа «упа» встречается
        // в наименованиях с упаковкой, и отбор по ней считал бы не то.
        $this->assertArrayNotHasKey('filters', $plan->arguments);
    }

    /**
     * Названная группа обязана попасть в отбор. Молча потерянное условие даёт
     * уверенный ответ про весь магазин на вопрос про одну группу.
     *
     * Оператор — начало слова, а не вхождение: справочник принимает предмет,
     * считая совпадения по началу слова, и отбор обязан считать так же.
     * Пока правила расходились, предмет «кола» принимался по 57 настоящим
     * колам, а фильтр возвращал 188 позиций вместе со 131 шоколадом.
     */
    public function test_a_named_group_reaches_the_filter(): void
    {
        $plan = $this->planner->plan('почему упали продажи молока');

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame(
            [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'молок']],
            $plan->arguments['filters'],
        );
    }

    /**
     * Расплывчатый вопрос с названной группой — всё ещё вопрос о продажах
     * этой группы, а не повод отказать.
     */
    public function test_a_vague_question_about_a_group_still_gets_a_plan(): void
    {
        $plan = $this->planner->plan('что там с напитками');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(
            [['column' => 'category', 'operator' => 'eq', 'value' => 'Напитки безалкогольные']],
            $plan->arguments['filters'],
        );
    }

    /**
     * Рейтинг спрошен, показатель — нет. Умолчание берётся только здесь:
     * гадать показатель для произвольной фразы нельзя.
     */
    public function test_a_ranking_without_a_measure_defaults_to_units_sold_with_revenue_beside_it(): void
    {
        // Формулировка намеренно не содержит слова о показателе: «ходовые»
        // и «продаваемые» показатель называют — это штуки, и проверяются
        // они отдельным тестом ниже.
        $plan = $this->planner->plan('покажи топ 5 товаров');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        // Мера не названа: по решению заказчика — количество проданных единиц, выручка рядом, и об этом сказано.
        $this->assertSame(['quantity', 'revenue'], $plan->arguments['measures']);
        $this->assertSame('quantity', $plan->arguments['order_by']);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertStringContainsString('Если нужна выручка — скажите', (string) $plan->focus);
    }

    /**
     * «Продаваемые» и «ходовые» — это про штуки, а не про деньги.
     *
     * Найдено живым вопросом из чата: «топ 5 продаваемых товаров в отделе
     * напитки и табак» ранжировалось по выручке, и ответ выходил честный
     * по форме («топ-5 по выручке») и не о том, о чём спросили. По деньгам
     * отдел возглавляет виски (416 шт), по штукам — лимонад (9 476 шт);
     * из пяти позиций совпадает одна.
     *
     * Выручка при этом остаётся в ответе спутником: список, где лидер
     * продан 9 476 раз, а сколько он принёс — неизвестно, подталкивает
     * к неверному выводу не слабее подменённого показателя.
     */
    #[DataProvider('quantityWords')]
    public function test_bestselling_is_measured_in_units(string $question): void
    {
        $plan = $this->planner->plan($question);

        $this->assertNotNull($plan);
        $this->assertSame('quantity', $plan->arguments['order_by']);
        $this->assertContains('quantity', $plan->arguments['measures']);
        $this->assertContains('revenue', $plan->arguments['measures']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function quantityWords(): array
    {
        return [
            'продаваемые' => ['топ 5 продаваемых товаров'],
            'ходовые' => ['какие товары самые ходовые'],
        ];
    }

    /**
     * «Продукты» в обиходе — товары вообще, а не марка «Продукт №1».
     *
     * Найдено живым вопросом из чата: «топ продаваемых продуктов» отвечался
     * топом марки «Продукт №1» — рис 810 шт, специи 409, соль 365 — при
     * настоящем лидере магазина в 9 476 штук. Занижение в двенадцать раз,
     * и ни одного признака ошибки: товары настоящие, числа настоящие.
     *
     * Тот же класс, что «день» / «Свежий День» и «друг» / «Лучший Друг»:
     * обиходное слово совпадает с настоящей маркой.
     */
    public function test_a_common_word_for_goods_is_not_a_brand(): void
    {
        $plan = $this->planner->plan('топ продаваемых продуктов');

        $this->assertNotNull($plan);
        $this->assertArrayNotHasKey(
            'filters',
            $plan->arguments,
            'вопрос обо всех товарах сузился до марки, совпавшей со словом «продукты»',
        );
    }

    /**
     * Единственное число оставлено марке: блокировать основу целиком значило бы
     * потерять «Продукт №1» во всех формах — то же правило, что у «пути»,
     * где префикс «пут» убил бы марку «Путина».
     */
    public function test_the_singular_still_reaches_the_brand(): void
    {
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment(
                names: ['Рис «Продукт №1» 1 кг', 'Соль «Продукт №1» 800 г', 'Специи «Продукт №1» 5 кг'],
                categories: ['Бакалея'],
            )),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );

        $plan = $planner->plan('сколько продали продукт №1');

        $this->assertNotNull($plan);
        $this->assertSame('product_name', $plan->arguments['filters'][0]['column']);
    }

    /**
     * Основа «ходов» внутри слова показателя не называет: «расходов»
     * не превращает вопрос о деньгах в вопрос о штуках.
     */
    public function test_a_stem_inside_another_word_is_not_a_measure(): void
    {
        $plan = $this->planner->plan('покажи выручку по категориям за прошлый месяц');

        $this->assertNotNull($plan);
        $this->assertSame('revenue', $plan->arguments['order_by'] ?? 'revenue');
        $this->assertNotContains('quantity', $plan->arguments['measures']);
    }

    /**
     * «Улучшить» содержит «лучш», и без границы слева вопрос о советах
     * читался бы как просьба о рейтинге лучших товаров.
     */
    public function test_advice_is_not_mistaken_for_a_ranking(): void
    {
        $plan = $this->planner->plan('что можно улучшить в магазине');

        $this->assertNotNull($plan);
        $this->assertSame('abc_xyz_analysis', $plan->tool);
    }

    /**
     * «Выгоднее» содержит «год», и без границы слева период вопроса молча
     * становился прошлым годом.
     */
    public function test_a_period_is_not_read_out_of_the_middle_of_a_word(): void
    {
        $plan = $this->planner->plan('что выгоднее продавать молоко или сок');

        $this->assertNotNull($plan);
        $this->assertNotSame('last_year', $plan->arguments['period']);
        // Сравнение двух групп отбором не решается: отбор оставил бы одну.
        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertArrayNotHasKey('filters', $plan->arguments);
    }

    /**
     * Вопрос об остатках прежде не узнавался вовсе.
     */
    public function test_it_routes_stock_questions(): void
    {
        $this->assertSame('inventory_analytics', $this->planner->plan('каких товаров скоро не хватит')?->tool);
        $this->assertSame('stockout_risk', $this->planner->plan('каких товаров скоро не хватит')?->arguments['action']);

        // Остаток названной группы считается прямым отбором по таблице
        // остатков: аналитика запасов отбирает только по категории.
        $plan = $this->planner->plan('сколько молока на складе');

        $this->assertSame('run_pivot_query', $plan?->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        // У остатков нет истории, и период им не передаётся.
        $this->assertArrayNotHasKey('period', $plan->arguments);
    }

    /**
     * Названный объект, которого в витрине нет, обязан привести к отказу
     * на любом маршруте: иначе отбор теряет условие и возвращает итог
     * по всему магазину как будто по этому товару.
     */
    public function test_it_declines_a_question_about_a_missing_named_product(): void
    {
        $this->assertNull($this->planner->plan('какая выручка по товару Квазар-Омега-9000 за прошлый месяц'));
    }

    /**
     * Живой дефект: «сколько CHEM001 на складах, сколько в резерве
     * и сколько в пути» отвечало про рыбу «Путина» вместо остатка по
     * артикулу. Разбор на слова отбрасывал цифры («chem001» → «chem»),
     * основа «chem» ничего не находила, а слово «пути» из оборота
     * «в пути» совпадало с началом марки «Путина» — и находился именно
     * этот, случайный, предмет.
     *
     * Код артикула обязан распознаваться формой и уходить в фильтр по
     * столбцу sku точным совпадением, а не участвовать в подборе слова
     * по вхождению в наименование.
     */
    public function test_a_bare_sku_code_is_not_shadowed_by_an_unrelated_brand_word(): void
    {
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment(
                names: [
                    'Икра красная «Путина» 200 г',
                    'Скумбрия «Путина» слабосолёная',
                    'Креветки «Путина» охлаждённая',
                ],
                categories: ['Рыба и морепродукты'],
                skus: ['CHEM-00001'],
            )),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );

        $plan = $planner->plan('Сколько всего CHEM001 на складах, сколько из этого в резерве и сколько в пути?');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame(
            [['column' => 'sku', 'operator' => 'eq', 'value' => 'CHEM-00001']],
            $plan->arguments['filters'],
        );

        // Про товар в пути витрина ничего не знает — молчать об этой части
        // вопроса модели не разрешено.
        $this->assertNotNull($plan->focus);
        $this->assertStringContainsString('в пути', $plan->focus);
    }

    /**
     * Код, которого в витрине нет, приводит к отказу — и без слова «товар»
     * перед ним: код заявляет о себе формой.
     */
    public function test_missing_entity_recognises_a_bare_sku_code(): void
    {
        $this->assertSame(
            'CHEM999',
            $this->planner->missingEntity('сколько CHEM999 на складе'),
        );

        $this->assertNull($this->planner->plan('сколько CHEM999 на складе'));
    }

    /**
     * Разбор чеков принимает код артикула отдельным аргументом sku, а не
     * ищет его вхождением в наименование, где точный код не встретится
     * никогда.
     */
    public function test_basket_questions_use_the_sku_argument_for_an_article_code(): void
    {
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment(skus: ['CHEM-00001'])),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );

        $plan = $planner->plan('с чем берут CHEM001');

        $this->assertNotNull($plan);
        $this->assertSame('basket_analysis', $plan->tool);
        $this->assertSame('CHEM-00001', $plan->arguments['sku']);
        $this->assertArrayNotHasKey('query', $plan->arguments);
    }

    public function test_it_routes_basket_questions(): void
    {
        $plan = $this->planner->plan('с чем берут лимонад');

        $this->assertSame('basket_analysis', $plan->tool);
        $this->assertSame('together', $plan->arguments['mode']);

        // Предмет обрезается до основы: поиск идёт по вхождению, а падежная
        // форма из вопроса («лимонада», «напитков») в наименовании товара
        // не встречается — инструмент находил бы ноль позиций и отвечал
        // «продаж нет» при полной полке.
        $this->assertStringStartsWith($plan->arguments['query'], 'лимонад');
        $this->assertGreaterThanOrEqual(5, mb_strlen($plan->arguments['query']));
    }

    /**
     * Каждый план обязан нести период: инструменты витрины без него
     * подставляют собственное умолчание, и ответ оказывается про другой
     * отрезок времени, чем сообщено пользователю.
     *
     * @return array<string, array{string}>
     */
    public static function plannedQuestions(): array
    {
        return [
            'итог' => ['какая была выручка'],
            'разрез' => ['выручка по складам'],
            'топ' => ['топ 10 товаров по марже'],
            'ассортимент' => ['что вывести из ассортимента'],
            'предпочтения' => ['на что смотрят покупатели'],
            'динамика' => ['динамика выручки'],
            'корзина' => ['с чем берут молоко'],
        ];
    }

    #[DataProvider('plannedQuestions')]
    public function test_every_plan_carries_a_period(string $question): void
    {
        $plan = $this->planner->plan($question);

        $this->assertNotNull($plan, "Вопрос «{$question}» не был распознан.");
        $this->assertArrayHasKey('period', $plan->arguments);
        $this->assertNotNull($plan->arguments['period'], 'Период не должен быть пустым.');
    }

    /**
     * Вопрос «на сколько процентов вырос показатель» — о величине изменения.
     *
     * Живой прогон: ответом приходил обычный итог «Итог по показателю
     * „Выручка": 108 552 644,56» — число верное, вопрос другой. Процента
     * в ответе не было вовсе.
     */
    public function test_it_plans_a_comparison_for_a_growth_question(): void
    {
        $plan = $this->planner->plan('на сколько процентов выросла выручка по сравнению с прошлым месяцем');

        $this->assertNotNull($plan);
        $this->assertSame('get_sales_analytics', $plan->tool);
        $this->assertSame('comparison', $plan->arguments['metric']);
        $this->assertStringContainsString('revenue_pct', (string) $plan->focus);
    }

    /**
     * Текущий месяц берётся как спрошено, но он неполон — и об этом обязано
     * быть сказано: иначе разница с полным прошлым месяцем прочитается
     * как обвал продаж.
     */
    public function test_a_growth_question_about_the_current_month_warns_it_is_partial(): void
    {
        $plan = $this->planner->plan('на сколько процентов выросла выручка в этом месяце по сравнению с прошлым');

        $this->assertNotNull($plan);
        $this->assertSame('this_month', $plan->arguments['period']);
        $this->assertStringContainsString('не закончился', (string) $plan->focus);
    }

    /**
     * Причина изменения остаётся за разбором на эффекты: сравнение периодов
     * на вопрос «почему» не отвечает.
     */
    public function test_a_why_question_still_goes_to_the_decomposition(): void
    {
        $plan = $this->planner->plan('почему упала выручка по сравнению с прошлым месяцем');

        $this->assertNotNull($plan);
        $this->assertSame('explain_change', $plan->tool);
    }

    /**
     * Дорогой товар — это цена, а не выручка.
     *
     * Живой прогон отвечал «самым дорогим товаром по выручке является торт
     * бисквитный» — то есть лидером продаж. Числа настоящие, показатель
     * подменён, и ни один рубеж такого не ловит.
     */
    public function test_the_most_expensive_product_is_about_price(): void
    {
        $plan = $this->planner->plan('какой товар самый дорогой');

        $this->assertNotNull($plan);
        $this->assertSame('get_inventory', $plan->tool);
        $this->assertSame('all_products', $plan->arguments['action']);
        $this->assertSame('price_desc', $plan->arguments['sort_by']);
        $this->assertSame(1, $plan->arguments['limit']);
    }

    public function test_the_cheapest_product_is_about_price_too(): void
    {
        $plan = $this->planner->plan('назови самый дешёвый товар в ассортименте');

        $this->assertNotNull($plan);
        $this->assertSame('price_asc', $plan->arguments['sort_by']);
    }

    /**
     * Названный показатель сильнее оборота речи: «самая дорогая категория
     * по выручке» — вопрос о выручке.
     */
    public function test_a_named_measure_beats_the_word_expensive(): void
    {
        $plan = $this->planner->plan('какая самая дорогая категория по выручке');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
    }

    /**
     * Названы два показателя — считаются оба.
     *
     * Живой прогон: «покажи топ 5 товаров по выручке и их маржу» получал
     * ответ «в данных отсутствует информация о марже» — при том, что маржа
     * в витрине есть и её просто не запросили.
     */
    public function test_both_named_measures_are_requested(): void
    {
        $plan = $this->planner->plan('покажи топ 5 товаров по выручке и их маржу');

        $this->assertNotNull($plan);
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertContains('revenue', $plan->arguments['measures']);
        $this->assertContains('margin', $plan->arguments['measures']);

        // Рейтинг строится по первому названному: иначе «топ по выручке»
        // упорядочился бы по марже.
        $this->assertSame('revenue', $plan->arguments['measures'][0]);
        $this->assertSame('revenue', $plan->arguments['order_by']);
    }

    /**
     * Названный месяц обязан доехать до разбора причины.
     *
     * Живой прогон: «почему упала маржа в августе» разбирал ИЮЛЬ и отвечал
     * «маржа не упала, она выросла на 3,33%» — уверенный разбор не того
     * периода.
     */
    public function test_the_named_month_reaches_the_change_decomposition(): void
    {
        $plan = $this->planner->plan('почему упала маржа в августе');

        $this->assertNotNull($plan);
        $this->assertSame('explain_change', $plan->tool);
        $this->assertArrayNotHasKey('period', $plan->arguments);
        $this->assertStringContainsString('-08-01', (string) $plan->arguments['period_start']);
    }

    /**
     * Совет о росте продаж собирается из трёх посчитанных резервов.
     *
     * Живой прогон: вопрос доставался обычному отбору по магазинам, и ответ
     * выходил круговым — «сфокусироваться на „Гипермаркете Север", он
     * лидирует». Числа верные, совет пустой: лидеру советуют быть лидером.
     * Резерв виден в отставании слабых точек, в замороженном неликвиде
     * и в позициях, которые занимают полку без выручки.
     */
    public function test_advice_about_growth_is_planned_as_three_measured_reserves(): void
    {
        $plans = $this->planner->planAll('что ты порекомендуешь для улучшении магазина чтобы выросла продажа');

        // Первым идёт разбор конкретных пар товар — магазин: он отвечает
        // на «что делать» именами, а не классами.
        $this->assertSame(
            ['analyze_underperformance', 'inventory_analytics', 'abc_xyz_analysis'],
            array_map(static fn ($plan): string => $plan->tool, $plans),
        );

        // Указание прямо запрещает круговой совет — тот самый, что пришёл
        // на живом прогоне.
        $this->assertStringContainsString('лидер уже лидер', (string) $plans[0]->focus);
        $this->assertSame('dead_stock', $plans[1]->arguments['action']);
    }

    /**
     * Вопрос о марже остаётся за разбором ABC: три шага про выручку
     * ответили бы мимо.
     */
    public function test_advice_about_margin_stays_with_the_abc_analysis(): void
    {
        $plans = $this->planner->planAll('как повысить маржу');

        $this->assertSame(['abc_xyz_analysis'], array_map(static fn ($plan): string => $plan->tool, $plans));
    }

    /**
     * Неузнанный вопрос отдаётся общему пути, а не подгоняется под план.
     *
     * @return array<string, array{string}>
     */
    public static function unrecognisedQuestions(): array
    {
        return [
            'приветствие' => ['привет как дела'],
            'без показателя' => ['расскажи про компанию'],
        ];
    }

    /**
     * «Что ты умеешь» отвечается состоянием источников, а не памятью модели.
     *
     * Прежде вопрос намеренно отдавался общему пути, и живой прогон показал,
     * чем это кончается: модель отвечала общими словами без единого
     * обращения к данным — «Я готов отвечать на вопросы о продажах,
     * остатках, ассортименте…». Ответ звучит уверенно и не говорит главного:
     * какие источники живы сейчас и по какую дату загружены данные.
     * Это первый вопрос к незнакомой системе, и пустой ответ на нём стоит
     * дороже неточности в десятом.
     */
    public function test_a_question_about_its_own_abilities_is_answered_from_the_sources(): void
    {
        $plan = $this->planner->plan('чем ты можешь помочь и какими данными располагаешь');

        $this->assertNotNull($plan);
        $this->assertSame('data_availability', $plan->tool);
    }

    #[DataProvider('unrecognisedQuestions')]
    public function test_it_declines_to_plan_what_it_does_not_recognise(string $question): void
    {
        $this->assertNull(
            $this->planner->plan($question),
            "Вопрос «{$question}» не должен был получить план.",
        );
    }
}

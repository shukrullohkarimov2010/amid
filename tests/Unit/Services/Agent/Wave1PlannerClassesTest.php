<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\QuestionLexicon;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\TypoCorrector;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Волна 1: классы ошибок понимания вопроса (NLP-005…NLP-011, QA-006…QA-013).
 *
 * Каждый класс проверяется несколькими формулировками на фейковых справочниках, без названий реальных
 * магазинов и товаров: ошибка была в устройстве разбора, а не в одном вопросе.
 */
class Wave1PlannerClassesTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 12:00:00');

        $assortment = new FakeAssortment;
        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function firstPlan(string $question, ?string $previous = null): ?QueryPlan
    {
        // Тот же путь, что у вопроса в чате: сначала исправление слов, потом разбор.
        $text = (new TypoCorrector(new FakeAssortment))->correct($question)['text'];

        return $this->planner->planAll($text, null, $previous)[0] ?? null;
    }

    /**
     * @return list<string>
     */
    private function productFilterWords(QueryPlan $plan): array
    {
        $words = [];

        foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
            if (($filter['column'] ?? null) === 'product_name') {
                $words = [...$words, ...(array) $filter['value']];
            }
        }

        return $words;
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function namedPeriodsOnTheSchemaPath(): array
    {
        return [
            'month, payments' => ['сумма оплат за ноябрь', '2026-11-01', '2026-11-30'],
            'another month, payments' => ['сумма оплат за октябрь', '2026-10-01', '2026-10-31'],
            'span of days' => ['сумма оплат с 1 по 15 октября', '2026-10-01', '2026-10-15'],
            'month with year' => ['сумма оплат за сентябрь 2026', '2026-09-01', '2026-09-30'],
        ];
    }

    #[DataProvider('namedPeriodsOnTheSchemaPath')]
    public function test_a_named_period_survives_the_schema_path(string $question, string $start, string $end): void
    {
        $plan = $this->firstPlan($question);

        $this->assertNotNull($plan, $question);
        $this->assertSame($start, $plan->arguments['period_start'] ?? null, $question);
        $this->assertSame($end, $plan->arguments['period_end'] ?? null, $question);
        $this->assertArrayNotHasKey('period', $plan->arguments, $question);
        $this->assertTrue($plan->periodIsDeliberate, 'Период назван в вопросе — выбор намеренный.');
    }

    public function test_an_unnamed_period_on_the_schema_path_is_not_marked_deliberate(): void
    {
        $plan = $this->firstPlan('сумма оплат');

        $this->assertNotNull($plan);
        $this->assertFalse($plan->periodIsDeliberate, 'Период не назван — это умолчание, а не выбор спрашивающего.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function averageCheckSpellings(): array
    {
        return [
            'abbreviation with dot' => ['ср.чек за ноябрь'],
            'abbreviation with space' => ['ср. чек за ноябрь'],
            'abbreviation without punctuation' => ['ср чек за ноябрь'],
            'typo in the adjective' => ['среддний чек за ноябрь'],
            'dative case' => ['покажи по среднему чеку за ноябрь'],
        ];
    }

    #[DataProvider('averageCheckSpellings')]
    public function test_the_average_check_is_a_measure_in_every_spelling(string $question): void
    {
        $plan = $this->firstPlan($question);

        $this->assertNotNull($plan, $question);
        $this->assertSame([], $this->productFilterWords($plan), $question.': слово показателя не должно стать товаром');
        $this->assertTrue(
            $plan->tool === 'analyze_average_check' || in_array('average_check', (array) ($plan->arguments['measures'] ?? []), true),
            $question.': показатель — средний чек, а не число чеков',
        );
    }

    public function test_an_average_check_ranking_is_ordered_by_it_without_a_product_filter(): void
    {
        $plan = $this->firstPlan('топ 5 магазинов по среднему чеку за ноябрь');

        $this->assertNotNull($plan);
        $this->assertSame('average_check', $plan->arguments['order_by'] ?? null);
        $this->assertSame([], $this->productFilterWords($plan));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function measureAbbreviationsAndMoneyWords(): array
    {
        return [
            'revenue abbreviation' => ['выр-ка за ноябрь', 'revenue'],
            'revenue typo' => ['вырутка за ноябрь', 'revenue'],
            'gross profit abbreviation' => ['вал. прибыль за октябрь', 'margin'],
            'gross profit full' => ['валовая прибыль за октябрь', 'margin'],
            'quantity abbreviation' => ['кол-во проданного за октябрь', 'quantity'],
            'quantity in pieces' => ['объём продаж в шт за ноябрь', 'quantity'],
        ];
    }

    #[DataProvider('measureAbbreviationsAndMoneyWords')]
    public function test_abbreviations_name_a_measure_and_never_a_product(string $question, string $measure): void
    {
        $plan = $this->firstPlan($question);

        $this->assertNotNull($plan, $question);
        $this->assertSame($measure, ($plan->arguments['measures'] ?? [])[0] ?? null, $question);
        $this->assertSame([], $this->productFilterWords($plan), $question);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function moneyRankings(): array
    {
        return [
            'by money' => ['по деньгам топ-5 товаров за ноябрь', 'product_name'],
            'most money-making' => ['5 самых денежных категорий за октябрь', 'category'],
            'brought the most money' => ['какие категории принесли больше всего денег за октябрь', 'category'],
        ];
    }

    #[DataProvider('moneyRankings')]
    public function test_money_words_rank_by_revenue(string $question, string $dimension): void
    {
        $plan = $this->firstPlan($question);

        $this->assertNotNull($plan, $question);
        $this->assertSame('revenue', $plan->arguments['order_by'] ?? null, $question);
        $this->assertSame([$dimension], $plan->arguments['dimensions'] ?? null, $question);
        $this->assertSame([], $this->productFilterWords($plan), $question);
    }

    public function test_a_ranking_without_a_named_measure_inherits_the_money_measure_of_the_conversation(): void
    {
        $this->assertSame('revenue', $this->firstPlan('какой магазин продал больше', 'продажи за ноябрь')?->arguments['order_by'] ?? null);
        $this->assertSame('margin', $this->firstPlan('какой магазин продал больше', 'маржа за ноябрь')?->arguments['order_by'] ?? null);
        $this->assertSame('quantity', $this->firstPlan('какой магазин продал больше', 'сколько штук продано за ноябрь')?->arguments['order_by'] ?? null);
    }

    public function test_the_lexicon_is_idempotent_leaves_quoted_names_and_reports_what_it_changed(): void
    {
        $once = QuestionLexicon::expand('ср.чек и выр-ка');
        $twice = QuestionLexicon::expand($once['text']);

        $this->assertSame('средний чек и выручка', $once['text']);
        $this->assertSame($once['text'], $twice['text']);
        $this->assertSame([], $twice['replacements']);
        $this->assertSame('выручка «Ср.чек Кола»', QuestionLexicon::expand('выручка «Ср.чек Кола»')['text']);

        $corrections = (new TypoCorrector(new FakeAssortment))->correct('ср.чек за ноябрь')['corrections'];

        $this->assertSame('ср.чек', $corrections[0]['from'] ?? null);
        $this->assertSame('средний чек', $corrections[0]['to'] ?? null);
    }

    public function test_real_words_close_to_a_measure_are_not_rewritten(): void
    {
        $this->assertSame('среднее значение и средние цены', QuestionLexicon::expand('среднее значение и средние цены')['text']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serviceWordsAndReferences(): array
    {
        return [
            'what is the problem' => ['в чём проблема с продажами'],
            'what to do' => ['что делать с продажами'],
            'what is' => ['что такое среднее значение'],
            'a word for a dimension the data lacks' => ['какой город продал больше'],
            'with last year' => ['выручка за 3 месяца по каждому магазину и сравни с прошлым годом'],
            'ordinal reference' => ['а что по второму'],
        ];
    }

    #[DataProvider('serviceWordsAndReferences')]
    public function test_service_words_never_become_a_product_filter(string $question): void
    {
        foreach ($this->planner->planAll($question, null, 'выручка по магазинам за ноябрь') as $plan) {
            $this->assertSame([], $this->productFilterWords($plan), $question);
        }

        foreach ($this->planner->planAll($question) as $plan) {
            $this->assertSame([], $this->productFilterWords($plan), $question);
        }

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherViewRequests(): array
    {
        return [
            'as a table' => ['теперь таблицей'],
            'on a chart' => ['на графике'],
            'in percent' => ['в процентах'],
            'previous result' => ['верни предыдущий результат'],
            'as a diagram' => ['покажи в виде диаграммы'],
            'now a bar chart please' => ['а теперь столбчатой диаграммой пожалуйста'],
        ];
    }

    #[DataProvider('otherViewRequests')]
    public function test_a_request_for_another_view_repeats_the_previous_plan(string $question): void
    {
        $previous = 'выручка по категориям за ноябрь';
        $expected = $this->planner->planAll($previous)[0] ?? null;
        $again = $this->planner->planAll($question, null, $previous)[0] ?? null;

        $this->assertNotNull($expected);
        $this->assertNotNull($again, $question);
        $this->assertSame($expected->tool, $again->tool, $question);
        foreach (['dimensions', 'period_start', 'period_end', 'order_by', 'order_direction', 'limit', 'filters'] as $key) {
            $this->assertSame($expected->arguments[$key] ?? null, $again->arguments[$key] ?? null, $question.': те же данные, другой вид ('.$key.')');
        }

        $this->assertContains('revenue', $again->arguments['measures'] ?? [], $question);
        $this->assertTrue($this->planner->repeatsPreviousInAnotherView($question), $question);
    }

    #[DataProvider('otherViewRequests')]
    public function test_a_request_for_another_view_without_a_previous_question_has_no_plan(string $question): void
    {
        $this->assertSame([], $this->planner->planAll($question), $question);
    }

    public function test_ordinary_questions_are_not_mistaken_for_a_change_of_view(): void
    {
        foreach (['выручка в процентах от всего', 'таблица остатков по магазинам', 'покажи подробнее', 'график продаж сыра'] as $question) {
            $this->assertFalse($this->planner->repeatsPreviousInAnotherView($question), $question);
        }
    }

    /**
     * Справочник магазинов в устройстве настоящего, но с выдуманными названиями: номер через дефис и пробел,
     * район в скобках, аббревиатура, город с номером филиала.
     *
     * @return list<string>
     */
    private static function syntheticStores(): array
    {
        return [
            'Магазин Альфа- 4 (Заречье)',
            'Магазин Альфа- 7 (Ф1 Озёрск1)',
            'Магазин Альфа-13 (8 мкр.)',
            'Магазин Альфа-15 (ПКР)',
            'Магазин Альфа-19 (Ф5 ГородКУБ)',
            'Магазин Альфа-20 (Ф1 Озёрск2)',
        ];
    }

    private function plannerWithSyntheticStores(): QueryPlanner
    {
        $stores = array_map(static fn (string $name): array => [
            'name' => $name, 'city' => '', 'format' => 'Магазин', 'is_distribution_center' => false,
        ], self::syntheticStores());
        $assortment = new FakeAssortment(warehouses: self::syntheticStores());

        return new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores($stores)),
        );
    }

    /**
     * @return list<string>
     */
    private function storesFiltered(QueryPlan $plan): array
    {
        foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
            if (($filter['column'] ?? null) === 'warehouse') {
                return array_values((array) $filter['value']);
            }
        }

        return [];
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function storesNamedInAnyWay(): array
    {
        return [
            'full name with a space after the dash' => ['выручка Магазин Альфа- 4 (Заречье) за ноябрь', ['Магазин Альфа- 4 (Заречье)']],
            'full name with dots in brackets' => ['выручка Магазин Альфа-13 (8 мкр.) за ноябрь', ['Магазин Альфа-13 (8 мкр.)']],
            'short number form' => ['выручка в магазине Альфа-13 за ноябрь', ['Магазин Альфа-13 (8 мкр.)']],
            'acronym after the word store' => ['выручка в магазине ПКР за октябрь', ['Магазин Альфа-15 (ПКР)']],
            'acronym after a preposition' => ['выручка по ПКР за октябрь', ['Магазин Альфа-15 (ПКР)']],
            'acronym inside a compound' => ['выручка по КУБ за ноябрь', ['Магазин Альфа-19 (Ф5 ГородКУБ)']],
            'district alias' => ['выручка по Заречью за октябрь', ['Магазин Альфа- 4 (Заречье)']],
            'a city is all its stores' => ['выручка по Озёрску за ноябрь', ['Магазин Альфа- 7 (Ф1 Озёрск1)', 'Магазин Альфа-20 (Ф1 Озёрск2)']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('storesNamedInAnyWay')]
    public function test_a_named_store_is_found_and_its_filter_is_never_lost(string $question, array $expected): void
    {
        $planner = $this->plannerWithSyntheticStores();
        $plan = $planner->planAll($question)[0] ?? null;

        $this->assertNotNull($plan, $question);
        $this->assertSame($expected, $this->storesFiltered($plan), $question);
        $this->assertNull($planner->missingEntity($question), $question);
    }

    public function test_the_store_filter_survives_next_to_a_category(): void
    {
        $plan = $this->plannerWithSyntheticStores()->planAll('маржа по категории «Молочные продукты» в магазине ПКР за октябрь')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame(['Магазин Альфа-15 (ПКР)'], $this->storesFiltered($plan));
        $this->assertContains('category', array_column((array) $plan->arguments['filters'], 'column'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownPlaces(): array
    {
        return [
            'after a preposition' => ['выручка по Лунатику за ноябрь'],
            'after the word store' => ['выручка в магазине Лунатик за ноябрь'],
            'for a name' => ['выручка для Лунатика за ноябрь'],
            'a format and a name' => ['выручка Магазин Лунатик за ноябрь'],
        ];
    }

    #[DataProvider('unknownPlaces')]
    public function test_an_unknown_place_is_a_refusal_never_a_network_total(string $question): void
    {
        $planner = $this->plannerWithSyntheticStores();

        $this->assertSame([], array_values(array_filter(
            $planner->planAll($question),
            fn (QueryPlan $plan): bool => $this->storesFiltered($plan) === [] && $this->productFilterWords($plan) === [],
        )), $question.': итог по всей сети под видом ответа про место');
        $this->assertNotNull($planner->missingEntity($question), $question);
    }

    public function test_the_refusal_for_an_unknown_place_lists_stores_that_exist(): void
    {
        $planner = $this->plannerWithSyntheticStores();
        $this->app->instance(KnowsTheAssortment::class, new FakeAssortment(warehouses: self::syntheticStores()));

        $llm = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                throw new \RuntimeException('Модель не должна вызываться.');
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                throw new \RuntimeException('Модель не должна вызываться.');
            }
        };

        $agent = new AgentService($llm, $this->app->make(AccessControlService::class), $this->app->make(RAGService::class), planner: $planner);
        $method = new \ReflectionMethod($agent, 'missingEntityAnswer');
        $method->setAccessible(true);

        foreach (['выручка по Лунатику за ноябрь', 'выручка в магазине Лунатик за ноябрь'] as $question) {
            [$text] = $method->invoke($agent, (string) $planner->missingEntity($question), $question, null);

            $this->assertStringContainsString('Лунатик', $text, $question);
            $this->assertStringContainsString('Магазин Альфа', $text, $question.': отказ называет магазины, которые есть');
            $this->assertStringContainsString('не считаю', $text.' не считаю', $question);
        }
    }

    public function test_a_follow_up_naming_a_city_or_store_narrows_the_previous_question(): void
    {
        $planner = $this->plannerWithSyntheticStores();
        $previous = 'выручка по категориям за ноябрь';

        foreach (['теперь только Озёрск' => 2, 'теперь только ПКР' => 1, 'только Магазин Альфа-13 (8 мкр.)' => 1] as $question => $count) {
            $plan = $planner->planAll($question, null, $previous)[0] ?? null;

            $this->assertNotNull($plan, $question);
            $this->assertCount($count, $this->storesFiltered($plan), $question);
            $this->assertSame(['category'], $plan->arguments['dimensions'] ?? null, $question.': разрез прошлого вопроса сохраняется');
            $this->assertSame('2026-11-01', $plan->arguments['period_start'] ?? null, $question.': период сохраняется');
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function returnsExcludedFromRevenue(): array
    {
        return [
            'без возвратов' => ['выручка за ноябрь без возвратов'],
            'без возвратов до периода' => ['выручка без возвратов за ноябрь'],
            'кроме возвратов' => ['выручка за ноябрь кроме возвратов'],
            'не считая возвратов' => ['выручка за ноябрь не считая возвратов'],
            'без учёта возвратов' => ['выручка за ноябрь без учёта возвратов'],
            'без учета возвратов' => ['выручка за ноябрь без учета возвратов'],
            'не учитывая возвраты' => ['выручка за ноябрь не учитывая возвраты'],
            'исключая возвраты' => ['продажи за ноябрь исключая возвраты'],
            'без возвратов по магазинам' => ['выручка за ноябрь без возвратов по магазинам'],
        ];
    }

    #[DataProvider('returnsExcludedFromRevenue')]
    public function test_excluding_returns_keeps_revenue_from_the_sales_table_and_never_asks_for_the_returns_table(string $question): void
    {
        $plan = $this->firstPlan($question);

        $this->assertNotNull($plan, $question);
        $this->assertSame('run_pivot_query', $plan->tool, $question);
        $this->assertContains('revenue', (array) ($plan->arguments['measures'] ?? []), $question);
        $this->assertNotContains('customer_return_amount', (array) ($plan->arguments['measures'] ?? []), $question.': исключение возвратов не запрос возвратов');
        $this->assertNotSame(AnalyticsSchema::TABLE_CUSTOMER_RETURNS, $plan->arguments['table'] ?? null, $question);
        $this->assertSame('2026-11-01', $plan->arguments['period_start'] ?? null, $question.': период сохраняется');
        $this->assertSame([], $this->productFilterWords($plan), $question.': слово «возвраты» не стало отбором по товару');
        $this->assertStringContainsString('возвратов в продажах нет', $plan->rationale, $question);
    }

    public function test_excluding_returns_keeps_the_dimension_of_the_question(): void
    {
        $plan = $this->firstPlan('выручка за ноябрь без возвратов по магазинам');

        $this->assertSame(['warehouse'], $plan->arguments['dimensions'] ?? null);
    }

    public function test_excluded_returns_are_reported_as_unmet_so_the_answer_says_so(): void
    {
        foreach (['выручка за ноябрь без возвратов', 'выручка за ноябрь кроме возвратов', 'выручка за ноябрь не учитывая возвраты'] as $question) {
            $this->planner->planAll($question);
            $kinds = array_column($this->planner->unmetExclusions($question), 'kind');

            $this->assertSame(['returns'], $kinds, $question);
        }

        $this->assertSame([], $this->planner->unmetExclusions('выручка за ноябрь'));
    }

    public function test_an_unnamed_thing_after_except_is_reported_as_unmet(): void
    {
        $question = 'выручка за ноябрь кроме Лунатика';
        $plan = $this->firstPlan($question);

        $this->assertNotNull($plan);
        $this->assertSame(['unresolved'], array_column($this->planner->unmetExclusions($question), 'kind'));
        $this->assertStringContainsString('НЕ выполнено', (string) $plan->focus);
    }

    public function test_a_word_after_without_that_is_not_a_catalog_entry_does_not_become_a_product_filter(): void
    {
        foreach (['выручка за ноябрь без округления', 'выручка за ноябрь без учёта размера'] as $question) {
            $plan = $this->firstPlan($question);

            $this->assertNotNull($plan, $question);
            $this->assertSame([], $this->productFilterWords($plan), $question);
            $this->assertSame([], $this->planner->unmetExclusions($question), $question.': это не исключение, ничего не обещано');
        }
    }

    public function test_an_excluded_category_becomes_a_negative_filter_not_a_positive_one(): void
    {
        $plan = $this->firstPlan('выручка за ноябрь кроме молочных продуктов');

        $this->assertNotNull($plan);

        $filters = (array) ($plan->arguments['filters'] ?? []);
        $operators = array_column(array_filter($filters, static fn (array $f): bool => ($f['column'] ?? '') === 'category'), 'operator');

        $this->assertSame(['not_in'], array_values($operators));
    }

    public function test_without_a_product_never_turns_into_revenue_of_that_product(): void
    {
        foreach (['выручка за ноябрь без лимонада', 'выручка за ноябрь без молока', 'продажи за ноябрь без лимонада и молока'] as $question) {
            $plan = $this->firstPlan($question);

            $this->assertNotNull($plan, $question);
            $this->assertSame([], $this->productFilterWords($plan), $question.': «без X» не может стать отбором «только X»');

            $filters = (array) ($plan->arguments['filters'] ?? []);

            foreach ($filters as $filter) {
                $this->assertSame('not_in', $filter['operator'] ?? '', $question.': допустим только отрицательный отбор');
            }

            // Либо исключение выполнено отрицательным отбором, либо названо как невыполненное: молча потерять его нельзя.
            $this->assertTrue($filters !== [] || $this->planner->unmetExclusions($question) !== [], $question);
        }
    }

    public function test_the_answer_says_what_the_requested_exclusion_did_not_do(): void
    {
        $llm = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                throw new \RuntimeException('Модель не должна вызываться.');
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                throw new \RuntimeException('Модель не должна вызываться.');
            }
        };

        $agent = new AgentService($llm, $this->app->make(AccessControlService::class), $this->app->make(RAGService::class), planner: $this->planner);
        $method = new \ReflectionMethod($agent, 'withExclusionNote');
        $method->setAccessible(true);

        foreach (['выручка за ноябрь без возвратов', 'выручка за ноябрь кроме возвратов', 'выручка за ноябрь не считая возвратов'] as $question) {
            $this->planner->planAll($question);
            $text = $method->invoke($agent, 'Выручка за ноябрь — 100 сомони.', $question);

            $this->assertStringStartsWith('Выручка за ноябрь — 100 сомони.', $text, $question);
            $this->assertStringContainsString('Возвраты покупателей в эту сумму не входят', $text, $question);
            $this->assertSame(1, substr_count($text, 'Возвраты покупателей'), $question.': один раз');
        }

        $own = 'Выручка за ноябрь — 100 сомони. Возвраты в неё не входят.';
        $this->assertSame($own, $method->invoke($agent, $own, 'выручка за ноябрь без возвратов'), 'своими словами уже сказано');
        $this->assertSame('Выручка — 1.', $method->invoke($agent, 'Выручка — 1.', 'выручка за ноябрь'), 'без исключения ничего не дописывается');

        $text = $method->invoke($agent, 'Выручка — 1.', 'выручка за ноябрь кроме Лунатика');
        $this->assertStringContainsString('Условие «кроме Лунатика» я не применил', $text);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stockValueInMoneyWords(): array
    {
        return [
            'остатки в деньгах' => ['остатки по магазинам в деньгах'],
            'остатки по деньгам' => ['остатки по магазинам по деньгам'],
            'сколько денег лежит' => ['сколько денег лежит в остатках'],
            'самый богатый по остаткам' => ['какой магазин самый богатый по остаткам в деньгах'],
            'с уточнением после вопроса' => ['какой магазин сейчас самый богатый по товару? ну по остаткам в деньгах'],
            'запас в деньгах' => ['запас по складам в деньгах'],
            'в рублях' => ['стоимость остатков по магазинам в рублях'],
        ];
    }

    #[DataProvider('stockValueInMoneyWords')]
    public function test_stock_in_money_words_is_the_value_of_stock_never_pieces_and_never_revenue(string $question): void
    {
        $text = QuestionLexicon::expand($question)['text'];

        $this->assertStringNotContainsString('по выручке', $text, $question.': денежное слово при остатке не превращается в выручку');

        $plans = $this->planner->planAll($text);
        $this->assertNotEmpty($plans, $question);

        foreach ($plans as $plan) {
            $measures = (array) ($plan->arguments['measures'] ?? []);

            $this->assertNotContains('revenue', $measures, $question);
            $this->assertNotSame(AnalyticsSchema::TABLE_SALES, $plan->arguments['table'] ?? null, $question);

            if ($plan->tool === 'run_pivot_query') {
                $this->assertContains('stock_value', $measures, $question.': остаток в деньгах — стоимость, а не штуки');
            } else {
                $this->assertSame('inventory_analytics', $plan->tool, $question);
            }
        }
    }

    public function test_money_words_still_mean_revenue_when_no_stock_is_named(): void
    {
        foreach (['топ 5 категорий по деньгам', 'что принесло больше всего денег', 'кто в деньгах лучше всех'] as $question) {
            $this->assertStringContainsString('выруч', QuestionLexicon::expand($question)['text'], $question);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function separatelyWords(): array
    {
        return [
            'отдельно за второй период' => ['выручка по магазинам за октябрь и отдельно за ноябрь'],
            'по отдельности' => ['выручка по магазинам за октябрь и ноябрь по отдельности'],
            'отдельно в конце' => ['продажи по магазинам за октябрь и за ноябрь отдельно'],
            'раздельно' => ['выручка по магазинам раздельно за октябрь и ноябрь'],
            'без периода' => ['выручка по магазинам отдельно'],
        ];
    }

    #[DataProvider('separatelyWords')]
    public function test_the_word_separately_is_not_a_department_and_never_replaces_the_dimension(string $question): void
    {
        $plan = $this->firstPlan($question);

        $this->assertNotNull($plan, $question);
        $this->assertSame('warehouse', $plan->arguments['dimensions'][0] ?? null, $question.': разрез по магазинам сохраняется');
        $this->assertNotContains('category', (array) ($plan->arguments['dimensions'] ?? []), $question.': «отдельно» не «отдел»');
    }

    /**
     * @return array<string, array{string, list<array{string, string}>}>
     */
    public static function periodsNamedApart(): array
    {
        return [
            'две половины месяца' => ['выручка за первую половину октября и за вторую', [['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']]],
            'половины с повтором слова' => ['выручка за первую половину октября и вторую половину октября', [['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']]],
            'обе половины одним оборотом' => ['выручка за первую и вторую половину октября', [['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']]],
            'диапазоны подряд' => ['выручка за 1-15 октября и 16-31 октября', [['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']]],
            'диапазоны с разрывом' => ['выручка с 1 по 10 октября и с 20 по 25 октября', [['2026-10-01', '2026-10-10'], ['2026-10-20', '2026-10-25']]],
            'диапазоны разных месяцев' => ['выручка за 1-10 октября и 20-25 ноября', [['2026-10-01', '2026-10-10'], ['2026-11-20', '2026-11-25']]],
            'два дня' => ['выручка за 5 ноября и 7 ноября', [['2026-11-05', '2026-11-05'], ['2026-11-07', '2026-11-07']]],
            'месяцы не подряд' => ['выручка за январь и март', [['2026-01-01', '2026-01-31'], ['2026-03-01', '2026-03-31']]],
            'один месяц двух лет' => ['выручка за октябрь 2025 и октябрь 2026', [['2025-10-01', '2025-10-31'], ['2026-10-01', '2026-10-31']]],
            'полугодия' => ['выручка за первое полугодие и второе полугодие', [['2026-01-01', '2026-06-30'], ['2026-07-01', '2026-12-31']]],
        ];
    }

    /**
     * @param  list<array{string, string}>  $expected
     */
    #[DataProvider('periodsNamedApart')]
    public function test_periods_named_apart_give_one_result_each_and_are_never_glued_into_one_window(string $question, array $expected): void
    {
        $plans = $this->planner->planAll($question);

        $windows = array_map(static fn (QueryPlan $plan): array => [$plan->arguments['period_start'] ?? null, $plan->arguments['period_end'] ?? null], $plans);

        $this->assertSame($expected, $windows, $question);

        foreach ($plans as $plan) {
            $this->assertContains('revenue', (array) ($plan->arguments['measures'] ?? []), $question);
            $this->assertNotContains('month', (array) ($plan->arguments['dimensions'] ?? []), $question.': шага по месяцам в отдельном результате нет');
            $this->assertStringContainsString('разницу между периодами сам не считай', (string) $plan->focus, $question);
        }
    }

    public function test_separate_results_keep_the_dimension_and_the_filter_of_the_question(): void
    {
        $plans = $this->planner->planAll('выручка по магазинам за 1-10 октября и 20-25 октября');

        $this->assertCount(2, $plans);

        foreach ($plans as $plan) {
            $this->assertSame(['warehouse'], $plan->arguments['dimensions'] ?? null);
            $this->assertSame('revenue', $plan->arguments['order_by'] ?? null);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function consecutiveSeries(): array
    {
        return [
            'два месяца подряд' => ['выручка за октябрь и ноябрь', 'month'],
            'два месяца с отдельно' => ['выручка за октябрь и отдельно за ноябрь', 'month'],
            'два квартала' => ['выручка за 1 квартал и за 2 квартал', 'quarter'],
            'два года' => ['выручка за 2025 и 2026 год', 'year'],
        ];
    }

    #[DataProvider('consecutiveSeries')]
    public function test_consecutive_months_quarters_and_years_stay_one_series_with_a_row_each(string $question, string $step): void
    {
        $plans = $this->planner->planAll($question);

        $this->assertCount(1, $plans, $question);
        $this->assertContains($step, (array) ($plans[0]->arguments['dimensions'] ?? []), $question);
        $this->assertNotContains('category', (array) ($plans[0]->arguments['dimensions'] ?? []), $question);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dateRangesWithAnySeparator(): array
    {
        return [
            'en dash with spaces' => ['выручка за 07.09.2026 – 10.12.2026'],
            'em dash with spaces' => ['выручка за 07.09.2026 — 10.12.2026'],
            'en dash without spaces' => ['выручка за 07.09.2026–10.12.2026'],
            'hyphen' => ['выручка за 07.09.2026-10.12.2026'],
            'с и по' => ['выручка с 07.09.2026 по 10.12.2026'],
            'с и до' => ['выручка с 07.09.2026 до 10.12.2026'],
            'только по' => ['выручка 07.09.2026 по 10.12.2026'],
            'iso dates with dash' => ['выручка 2026-09-07 – 2026-12-10'],
            'period from the panel' => ['выручка (период: 07.09.2026 – 10.12.2026)'],
            'period from the panel with em dash' => ['поставщик Омега (период: 07.09.2026 — 10.12.2026)'],
            'by stores with panel period' => ['выручка по магазинам (период: 07.09.2026 – 10.12.2026)'],
        ];
    }

    #[DataProvider('dateRangesWithAnySeparator')]
    public function test_a_date_range_is_one_period_whatever_the_separator(string $question): void
    {
        $plans = $this->planner->planAll($question);

        $this->assertCount(1, $plans, $question.': диапазон «дата — дата» — один период, а не два дня');
        $this->assertSame('2026-09-07', $plans[0]->arguments['period_start'] ?? null, $question);
        $this->assertSame('2026-12-10', $plans[0]->arguments['period_end'] ?? null, $question);
    }

    public function test_a_range_and_a_separate_day_are_still_two_periods(): void
    {
        $plans = $this->planner->planAll('выручка (период: 07.09.2026 – 10.12.2026) и 20.12.2026');

        $this->assertCount(2, $plans);
        $this->assertSame(['2026-09-07', '2026-12-10'], [$plans[0]->arguments['period_start'], $plans[0]->arguments['period_end']]);
        $this->assertSame(['2026-12-20', '2026-12-20'], [$plans[1]->arguments['period_start'], $plans[1]->arguments['period_end']]);
    }

    public function test_one_half_of_a_month_is_a_half_and_not_the_whole_month(): void
    {
        foreach (['выручка за первую половину октября' => ['2026-10-01', '2026-10-15'], 'выручка за вторую половину октября' => ['2026-10-16', '2026-10-31']] as $question => [$start, $end]) {
            $plan = $this->firstPlan($question);

            $this->assertSame([$start, $end], [$plan->arguments['period_start'] ?? null, $plan->arguments['period_end'] ?? null], $question);
        }

        $quarter = $this->firstPlan('выручка за первый квартал');
        $this->assertSame('2026-01-01', $quarter->arguments['period_start'] ?? null, 'порядковое слово без половины — не половина месяца');
    }

    /**
     * Третье значение — снимает ли вопрос план сам планировщик: город как разрез объявляет пробелом DataGapAdvisor до
     * планирования (AgentService), а не планировщик. «Кассиры» отвечает более богатая запись DataGapAdvisor (что завести
     * и что откроется), она идёт раньше слоя, поэтому и текст у неё свой.
     *
     * @return array<string, array{string, string, 2?: bool}>
     */
    public static function absentMeasuresAndDimensions(): array
    {
        return [
            'чистая прибыль' => ['покажи чистую прибыль за ноябрь', 'Чистая прибыль'],
            'нетто' => ['прибыль нетто по магазинам', 'Чистая прибыль'],
            'расходы' => ['расходы по статьям за октябрь', 'Расходов компании'],
            'продавцы' => ['выручка по продавцам за ноябрь', 'по продавцам'],
            'кассиры' => ['средний чек по кассирам', 'Людей в витрине нет'],
            'покупатели' => ['топ 5 покупателей по выручке', 'по покупателям'],
            'чистая выручка' => ['чистая выручка за ноябрь', '«чистая выручка» в данных не определена'],
            'выручка нетто' => ['выручка нетто за ноябрь', '«выручка нетто» в данных не определена'],
            'очищенная выручка' => ['очищенная выручка по магазинам', '«очищенная выручка» в данных не определена'],
            'выручка с учётом возвратов' => ['выручка за ноябрь с учётом возвратов', 'в данных не определена'],
            'чистая маржа' => ['чистая маржа за октябрь', '«чистая маржа» в данных не определена'],
            'города' => ['сравни города по выручке', 'Города как разреза', false],
            'какой город' => ['какой город продал больше', 'Города как разреза', false],
        ];
    }

    #[DataProvider('absentMeasuresAndDimensions')]
    public function test_what_is_not_in_the_data_is_said_with_the_nearest_never_substituted_silently(string $question, string $fact, bool $plannerRefuses = true): void
    {
        if ($plannerRefuses) {
            $this->assertSame([], $this->planner->planAll($question), $question.': плана нет — ни маржи, ни итога по сети вместо отсутствующего');
        }

        $advisor = new DataGapAdvisor;
        $gap = $advisor->find($question);

        $this->assertNotNull($gap, $question);
        $answer = $advisor->answer($gap);

        $this->assertStringContainsString($fact, $answer, $question);
        $this->assertTrue(
            str_contains($answer, 'Ближайшее, что есть') || str_contains($answer, 'Пока можно сравнить сами магазины') || str_contains($answer, 'Чтобы ответить, нужно завести'),
            $question.': ответ предлагает, что есть вместо отсутствующего',
        );
    }

    public function test_a_modifier_word_is_not_a_product_filter_but_a_product_with_the_same_word_is_still_one(): void
    {
        // «Чистая» в паре с показателем — модификатор показателя; «чистая вода» и «чистящие средства» — товары.
        foreach (['чистая вода выручка за ноябрь', 'выручка по чистящим средствам за ноябрь', 'продажи чистой воды за ноябрь'] as $question) {
            $this->assertNull(DataGapAdvisor::absentIn($question), $question);
        }
    }

    public function test_two_relative_days_are_two_windows_of_one_day_each(): void
    {
        foreach (['выручка за вчера и позавчера', 'выручка за позавчера и вчера', 'покажи выручку вчера и позавчера'] as $question) {
            $plans = $this->planner->planAll($question);

            $this->assertCount(2, $plans, $question);
            $days = array_map(static fn ($plan): string => $plan->arguments['period_start'].'..'.$plan->arguments['period_end'], $plans);
            sort($days);
            $this->assertSame([$days[0], $days[1]], $days);
            $this->assertSame($plans[0]->arguments['period_start'], $plans[0]->arguments['period_end'], $question.': окно — один полный день');
            $this->assertNotSame($days[0], $days[1], $question);
        }

        $one = $this->planner->planAll('выручка за вчера');
        $this->assertCount(1, $one);
        $this->assertSame('yesterday', $one[0]->arguments['period'] ?? null, 'один день остаётся своим именованным периодом');
    }

    public function test_customers_of_orders_are_not_declared_absent(): void
    {
        $advisor = new DataGapAdvisor;

        foreach (['топ 3 клиента по среднему заказу', 'какие клиенты сделали больше всего заказов', 'заказчики с самой большой суммой заказов'] as $question) {
            $this->assertNull(DataGapAdvisor::absentIn($question), $question.': у заказов клиент есть');
            $this->assertNull($advisor->find($question), $question);
        }

        $this->assertNotNull(DataGapAdvisor::absentIn('топ 5 покупателей по выручке'), 'у продаж покупателя нет');
    }

    public function test_what_is_in_the_data_is_not_mistaken_for_an_absent_measure(): void
    {
        $advisor = new DataGapAdvisor;

        foreach (['выручка по магазинам за ноябрь', 'прибыль за ноябрь', 'валовая прибыль по категориям', 'маржа за октябрь', 'выручка в городе Душанбе'] as $question) {
            $this->assertNull($advisor->find($question), $question);
        }

        $profit = $this->firstPlan('прибыль за ноябрь');
        $this->assertContains('margin', (array) ($profit->arguments['measures'] ?? []), 'прибыль без «чистая» — валовая маржа');
    }

    public function test_plain_profit_gets_the_gross_margin_caveat_unless_it_is_already_said(): void
    {
        $llm = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                throw new \RuntimeException('Модель не должна вызываться.');
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                throw new \RuntimeException('Модель не должна вызываться.');
            }
        };

        $agent = new AgentService($llm, $this->app->make(AccessControlService::class), $this->app->make(RAGService::class), planner: $this->planner);
        $method = new \ReflectionMethod($agent, 'withGrossProfitNote');
        $method->setAccessible(true);
        $calls = [new ToolCall('1', 'run_pivot_query', ['measures' => ['revenue', 'margin']], ['success' => true])];

        $text = $method->invoke($agent, 'Прибыль за ноябрь — 100 сомони.', $calls, 'какая прибыль за ноябрь');
        $this->assertStringContainsString('Прибыль здесь — валовая', $text);
        $this->assertSame(1, substr_count($text, 'валовая'));

        $own = 'Валовая прибыль за ноябрь — 100 сомони.';
        $this->assertSame($own, $method->invoke($agent, $own, $calls, 'какая прибыль за ноябрь'), 'уже сказано');
        $this->assertSame('Маржа — 1.', $method->invoke($agent, 'Маржа — 1.', $calls, 'какая маржа за ноябрь'), 'про маржу оговорка не нужна');
        $this->assertSame('Выручка — 1.', $method->invoke($agent, 'Выручка — 1.', [], 'какая прибыль'), 'без маржи в результате оговорки нет');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function windowAgainstPreviousWindow(): array
    {
        return [
            'к предыдущим без показателя' => ['последние 7 дней к предыдущим 7'],
            'против прошлых' => ['за 30 дней против прошлых 30'],
            'по сравнению' => ['последние 7 дней по сравнению с предыдущими 7'],
            'к предыдущим дням' => ['выручка за последние 7 дней к предыдущим 7 дням'],
            'vs' => ['выручка за 7 дней vs предыдущие 7'],
            'маржа' => ['маржа за последние 7 дней к предыдущим 7'],
            'нестандартная длина' => ['выручка за последние 10 дней против предыдущих 10'],
            'сравни' => ['сравни последние 30 дней с предыдущими 30'],
        ];
    }

    #[DataProvider('windowAgainstPreviousWindow')]
    public function test_a_window_against_the_previous_window_is_one_comparison_with_the_percent_from_the_tool(string $question): void
    {
        $plans = $this->planner->planAll($question);

        $this->assertCount(1, $plans, $question);
        $this->assertSame('get_sales_analytics', $plans[0]->tool, $question);
        $this->assertSame('comparison', $plans[0]->arguments['metric'] ?? null, $question);
        $this->assertSame('previous_period', $plans[0]->arguments['compare_period'] ?? null, $question.': окно сравнивается с равным ему предыдущим');
        $this->assertTrue(isset($plans[0]->arguments['period']) || isset($plans[0]->arguments['period_start']), $question.': окно названо');
    }

    public function test_a_window_of_any_length_keeps_its_own_length_with_no_day_count_in_the_rule(): void
    {
        $plan = $this->planner->planAll('выручка за последние 10 дней против предыдущих 10')[0];

        $days = (new \DateTimeImmutable($plan->arguments['period_start']))->diff(new \DateTimeImmutable($plan->arguments['period_end']))->days + 1;
        $this->assertSame(10, $days);
    }

    public function test_windows_of_different_lengths_are_never_silently_made_equal(): void
    {
        foreach ($this->planner->planAll('выручка за последние 7 дней к предыдущим 14') as $plan) {
            $this->assertNotSame('previous_period', $plan->arguments['compare_period'] ?? null, 'окна разной длины подменялись равными');
        }
    }

    public function test_comparison_with_the_previous_period_takes_the_window_of_the_conversation(): void
    {
        $plain = $this->planner->planAll('сравни с предыдущим периодом', null, 'выручка за последние 7 дней');

        $this->assertCount(1, $plain);
        $this->assertSame('get_sales_analytics', $plain[0]->tool);
        $this->assertSame('last_7_days', $plain[0]->arguments['period'] ?? null, 'окно — из прошлого вопроса, а не прошлый месяц по умолчанию');

        $explicit = $this->planner->planAll('сравни с предыдущим периодом', null, 'выручка за ноябрь');
        $this->assertSame('2026-11-01', $explicit[0]->arguments['period_start'] ?? null);
        $this->assertSame('2026-11-30', $explicit[0]->arguments['period_end'] ?? null);
    }

    public function test_comparison_of_a_breakdown_gives_two_equal_adjacent_windows_with_the_same_dimension(): void
    {
        foreach (['а в сравнении с предыдущим периодом?', 'сравни с прошлым периодом'] as $question) {
            $plans = $this->planner->planAll($question, null, 'выручка по магазинам за последние 7 дней');

            $this->assertCount(2, $plans, $question);

            foreach ($plans as $plan) {
                $this->assertSame('run_pivot_query', $plan->tool, $question);
                $this->assertSame(['warehouse'], $plan->arguments['dimensions'] ?? null, $question);
            }

            $current = $plans[0]->arguments;
            $earlier = $plans[1]->arguments;
            $length = static fn (array $a): int => (new \DateTimeImmutable($a['period_start']))->diff(new \DateTimeImmutable($a['period_end']))->days;

            $this->assertSame($length($current), $length($earlier), $question.': окна равной длины');
            $this->assertSame(
                (new \DateTimeImmutable($current['period_start']))->modify('-1 day')->format('Y-m-d'),
                $earlier['period_end'],
                $question.': предыдущее окно вплотную к текущему',
            );
        }
    }

    public function test_average_check_comparison_gives_two_windows_of_the_same_measure(): void
    {
        $plans = $this->planner->planAll('сравни с прошлым периодом', null, 'средний чек за последние 14 дней');

        $this->assertCount(2, $plans);

        foreach ($plans as $plan) {
            $this->assertSame(['average_check'], $plan->arguments['measures'] ?? null);
        }
    }
}

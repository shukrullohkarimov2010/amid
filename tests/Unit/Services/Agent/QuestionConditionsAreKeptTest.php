<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use App\DTO\LLMResponse;
use App\Services\Agent\AgentService;
use App\Services\Agent\ClarificationBuilder;
use App\Services\Agent\ConstraintLedger;
use App\Services\Agent\QueryPlanner;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Условие вопроса либо попадает в выполненный запрос, либо вызывает вопрос человеку, но не пропадает молча.
 *
 * Проверяются приёмы, а не вопросы из списка: любой маркер исключения × любая форма названия × любой показатель; группы слов
 * в отрицании и в утверждении; английские формулировки; то, чего терять нельзя, и то, что условием не является.
 */
class QuestionConditionsAreKeptTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;

    private const STORES = [
        'Магазин Амид- 1 (Театр)', 'Магазин Амид- 2 (31 мкр.)', 'Магазин Амид- 3 (13 мкр.)', 'Магазин Амид- 4 (Шелкокомбинат)', 'Магазин Амид- 5 (19 мкр.)',
        'Магазин Амид- 7 (Ф1 Исфара1)', 'Магазин Амид-10 (Ф3 Истаравшан1)',
    ];

    private const CATEGORIES = [
        'Молоко пастеризованное', 'Йогурт питьевой', 'Кефир', 'Сметана, жирность 15%', 'Молочко для купания Для Малышей',
        'Шоколад молочный', 'Мясо говядина СП', 'Мясо баранина СП', 'Бакалея', 'Лапша быстрого приготовления',
        'картофель', 'морковь', 'Хлеб белый', 'Яблоко',
    ];

    private const DAIRY_SAMPLE = ['Молоко пастеризованное', 'Йогурт питьевой', 'Кефир', 'Сметана, жирность 15%'];

    private const STORE_FIVE = 'Магазин Амид- 5 (19 мкр.)';

    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 12:00:00');
        $this->planner = $this->plannerOn(warehouses: self::STORES, categories: self::CATEGORIES);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function plan(string $question): ?QueryPlan
    {
        return $this->planner->planAll($question)[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filtersOn(?QueryPlan $plan, string $column): array
    {
        return array_values(array_filter((array) ($plan?->arguments['filters'] ?? []), static fn (array $filter): bool => ($filter['column'] ?? null) === $column));
    }

    /**
     * @return list<string> значения отрицательного отбора по колонке
     */
    private function excluded(?QueryPlan $plan, string $column): array
    {
        $values = [];

        foreach ($this->filtersOn($plan, $column) as $filter) {
            if (in_array($filter['operator'] ?? null, ['not_in', 'ne'], true)) {
                array_push($values, ...array_map('strval', (array) $filter['value']));
            }
        }

        return $values;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function unresolved(string $question): array
    {
        return array_values(array_filter($this->planner->unmetExclusions($question), static fn (array $unmet): bool => $unmet['kind'] === 'unresolved'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function exclusionMarkers(): array
    {
        return [
            'кроме' => ['кроме', 'strong'],
            'исключая' => ['исключая', 'strong'],
            'за исключением' => ['за исключением', 'strong'],
            'не считая' => ['не считая', 'strong'],
            'без' => ['без', 'weak'],
            'не учитывая' => ['не учитывая', 'weak'],
            'помимо' => ['помимо', 'weak'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function storeFiveForms(): array
    {
        return [
            'голое число' => ['5'],
            'со знаком номера' => ['№5'],
            'магазин и число' => ['магазина 5'],
            'магазин со знаком' => ['магазин №5'],
            'бренд и число' => ['амид 5'],
            'через дефис' => ['Амид-5'],
            'порядковое' => ['5-го магазина'],
            'полное название' => ['Магазин Амид- 5 (19 мкр.)'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function measures(): array
    {
        return [
            'выручка' => ['выручка'],
            'маржа' => ['маржа'],
            'средний чек' => ['средний чек'],
            'количество чеков' => ['количество чеков'],
        ];
    }

    #[DataProvider('exclusionMarkers')]
    public function test_every_marker_excludes_a_store_in_every_form_for_every_measure(string $marker): void
    {
        foreach (self::storeFiveForms() as [$form]) {
            foreach (self::measures() as [$measure]) {
                $question = "{$measure} по всем магазинам {$marker} {$form} за ноябрь";
                $plan = $this->plan($question);

                $this->assertNotNull($plan, $question);
                $this->assertSame([self::STORE_FIVE], $this->excluded($plan, 'warehouse'), $question);
                $this->assertSame([], $this->unresolved($question), $question.': условие выполнено, спрашивать нечего');
                $this->assertSame('2026-11-01', $plan->arguments['period_start'] ?? null, $question.': период сохраняется');
            }
        }
    }

    public function test_a_store_number_is_a_store_wherever_the_question_talks_about_stores(): void
    {
        foreach ([
            'выручка магазинов кроме 5 за ноябрь',
            'выручка сети за ноябрь без 5 магазина',
            'покажи выручку каждого магазина за ноябрь, исключая 5',
            'выручка по складам за ноябрь кроме 5',
            'выручка за ноябрь по точкам без 5',
        ] as $question) {
            $plan = $this->plan($question);

            $this->assertNotNull($plan, $question);
            $this->assertSame([self::STORE_FIVE], $this->excluded($plan, 'warehouse'), $question);
        }
    }

    public function test_a_store_number_is_a_store_when_the_plan_breaks_down_by_stores(): void
    {
        // Слов о магазинах нет, но расчёт идёт по магазинам: число не может значить ничего другого.
        $question = 'выручка по магазинам за ноябрь без 5';
        $plan = $this->plan($question);

        $this->assertSame([self::STORE_FIVE], $this->excluded($plan, 'warehouse'), $question);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function storeComparisons(): array
    {
        return [
            'чем отличаются' => ['Чем отличаются магазины 3 и 4 за ноябрь: выручка, чеки, средний чек, маржа'],
            'сравни' => ['сравни выручку магазин 3 и 4 за ноябрь'],
            'против' => ['выручка магазин 3 против магазина 4 за ноябрь'],
            'номера перед словом' => ['выручка 3 и 4 магазины — что лучше за ноябрь'],
            'порядковые' => ['выручка 3-го и 4-го магазинов за ноябрь'],
            'после запятой' => ['выручка за ноябрь, 3 и 4 магазины'],
        ];
    }

    #[DataProvider('storeComparisons')]
    public function test_a_list_of_store_numbers_without_exclusion_words_selects_those_stores(string $question): void
    {
        $plan = $this->plan($question);
        $stores = [];

        foreach ($this->filtersOn($plan, 'warehouse') as $filter) {
            $this->assertContains($filter['operator'], ['in', 'eq'], $question.': это отбор, а не исключение');
            array_push($stores, ...array_map('strval', (array) $filter['value']));
        }

        $this->assertNotNull($plan, $question);
        $this->assertEqualsCanonicalizing(['Магазин Амид- 3 (13 мкр.)', 'Магазин Амид- 4 (Шелкокомбинат)'], $stores, $question);
        $this->assertSame([], $this->unresolved($question), $question.': перечень без слов исключения не потерянное условие');
    }

    public function test_numbers_that_only_count_things_do_not_select_stores(): void
    {
        foreach (['топ 5 магазинов по выручке за ноябрь', 'выручка за 3 и 4 дня', 'выручка за ноябрь по 3 магазинам'] as $question) {
            $this->assertSame([], $this->filtersOn($this->plan($question), 'warehouse'), $question);
        }
    }

    public function test_the_same_list_after_an_exclusion_word_is_still_an_exclusion(): void
    {
        foreach (['кроме 3 и 4', 'исключая магазины 3 и 4', 'без магазина 3 и 4', 'не считая 3-го и 4-го'] as $tail) {
            $question = "выручка по магазинам за ноябрь {$tail}";

            $this->assertEqualsCanonicalizing(['Магазин Амид- 3 (13 мкр.)', 'Магазин Амид- 4 (Шелкокомбинат)'], $this->excluded($this->plan($question), 'warehouse'), $question);
        }
    }

    public function test_several_numbers_are_excluded_together(): void
    {
        foreach (['кроме 5 и 7', 'без №5 и №7', 'исключая магазины 5, 7', 'не считая 5-го и 7-го'] as $tail) {
            $question = "выручка по магазинам за ноябрь {$tail}";
            $plan = $this->plan($question);

            $this->assertEqualsCanonicalizing([self::STORE_FIVE, 'Магазин Амид- 7 (Ф1 Исфара1)'], $this->excluded($plan, 'warehouse'), $question);
            $this->assertSame([], $this->unresolved($question), $question);
        }
    }

    public function test_a_number_nothing_explains_is_asked_about_and_never_dropped(): void
    {
        // Число без слов о магазинах и без разреза по ним: это может быть что угодно.
        $question = 'выручка за ноябрь кроме 5';
        $plan = $this->plan($question);

        $this->assertNotNull($plan);
        $this->assertSame([], $this->filtersOn($plan, 'warehouse'), 'магазин не выбран наугад');
        $this->assertSame([ConstraintLedger::AMBIGUOUS_NUMBER], array_column($this->unresolved($question), 'reason'));
        $this->assertStringContainsString('НЕ выполнено', (string) $plan->focus);
    }

    public function test_a_store_number_that_does_not_exist_is_asked_about(): void
    {
        $question = 'выручка по магазинам за ноябрь кроме 99';

        $this->assertSame([ConstraintLedger::UNKNOWN_NUMBER], array_column($this->unresolved($question), 'reason'));
    }

    public function test_a_known_number_does_not_hide_an_unknown_one(): void
    {
        $question = 'выручка по магазинам за ноябрь кроме 5 и 99';
        $plan = $this->plan($question);

        $this->assertSame([], $this->excluded($plan, 'warehouse'), 'половина условия не выполняется');
        $this->assertSame([ConstraintLedger::UNKNOWN_NUMBER], array_column($this->unresolved($question), 'reason'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dairyWords(): array
    {
        return [
            'молочка' => ['молочка'],
            'молочки' => ['молочки'],
            'молочку' => ['молочку'],
            'молочные продукты' => ['молочных продуктов'],
            'молочная продукция' => ['молочной продукции'],
        ];
    }

    #[DataProvider('exclusionMarkers')]
    public function test_a_group_word_excludes_the_set_of_categories_and_not_a_category_with_a_similar_name(string $marker): void
    {
        foreach (self::dairyWords() as [$words]) {
            foreach (self::measures() as [$measure]) {
                $question = "{$measure} за ноябрь {$marker} {$words}";

                // Разбор среднего чека — инструмент без отбора: исключение в нём невыполнимо и об этом спрашивается, а не молчится.
                if ($measure === 'средний чек') {
                    $this->assertNotNull($this->plan($question), $question);
                    $this->assertSame([ConstraintLedger::INAPPLICABLE], array_column($this->unresolved($question), 'reason'), $question);

                    continue;
                }

                $excluded = $this->excluded($this->plan($question), 'category');

                foreach (self::DAIRY_SAMPLE as $category) {
                    $this->assertContains($category, $excluded, $question);
                }

                $this->assertNotContains('Молочко для купания Для Малышей', $excluded, $question.': косметика не молочка');
                $this->assertNotContains('Шоколад молочный', $excluded, $question.': сладости не молочка');
                $this->assertSame([], $this->unresolved($question), $question);
            }
        }
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function otherGroups(): array
    {
        return [
            'овощи' => ['овощей', ['картофель', 'морковь']],
            'хлеб' => ['хлеба', ['Хлеб белый']],
            'фрукты' => ['фруктов', ['Яблоко']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('otherGroups')]
    public function test_other_groups_work_in_the_same_way(string $words, array $expected): void
    {
        foreach (['без', 'кроме', 'исключая'] as $marker) {
            $question = "выручка за ноябрь {$marker} {$words}";
            $excluded = $this->excluded($this->plan($question), 'category');

            foreach ($expected as $category) {
                $this->assertContains($category, $excluded, $question);
            }
        }
    }

    public function test_a_group_word_in_an_affirmative_question_selects_the_set_too(): void
    {
        foreach (['выручка по молочке за ноябрь', 'выручка молочной продукции за ноябрь', 'сколько продали молочки за ноябрь'] as $question) {
            $plan = $this->plan($question);
            $selected = [];

            foreach ($this->filtersOn($plan, 'category') as $filter) {
                if (in_array($filter['operator'] ?? null, ['in', 'eq'], true)) {
                    array_push($selected, ...array_map('strval', (array) $filter['value']));
                }
            }

            $this->assertNotNull($plan, $question);

            foreach (self::DAIRY_SAMPLE as $category) {
                $this->assertContains($category, $selected, $question);
            }

            $this->assertNotContains('Молочко для купания Для Малышей', $selected, $question);
        }
    }

    public function test_a_word_that_only_looks_like_part_of_a_long_name_is_asked_about(): void
    {
        foreach (['без лапши', 'кроме лапши', 'исключая лапшу'] as $tail) {
            $question = "выручка за ноябрь {$tail}";
            $plan = $this->plan($question);

            $this->assertNotNull($plan, $question);
            $this->assertSame([], $this->excluded($plan, 'category'), $question.': категория не исключена наугад');
            $this->assertSame([ConstraintLedger::DOUBTFUL], array_column($this->unresolved($question), 'reason'), $question);
            $this->assertSame([['Лапша быстрого приготовления']], array_column($this->unresolved($question), 'doubtful'), $question);
        }

        $named = 'выручка за ноябрь без лапши быстрого приготовления';
        $this->assertSame(['Лапша быстрого приготовления'], $this->excluded($this->plan($named), 'category'), 'названная целиком категория исключается');
    }

    public function test_several_category_names_written_out_are_excluded_together(): void
    {
        foreach ([
            'выручка за ноябрь без «Мясо говядина СП» и «Мясо баранина СП»',
            'выручка за ноябрь кроме категорий Мясо говядина СП, Мясо баранина СП',
            'выручка за ноябрь исключая «Мясо говядина СП» и Мясо баранина СП',
        ] as $question) {
            $plan = $this->plan($question);

            $this->assertEqualsCanonicalizing(['Мясо говядина СП', 'Мясо баранина СП'], $this->excluded($plan, 'category'), $question);
            $this->assertSame([], $this->unresolved($question), $question);
        }
    }

    public function test_a_list_through_commas_is_one_exclusion_and_never_a_selection(): void
    {
        // Всё после запятой читалось как часть основного вопроса: «кроме бакалеи, кефира» давало выручку одного кефира.
        foreach ([
            'выручка за ноябрь кроме бакалеи, кефира' => [[], ['Бакалея', 'Кефир']],
            'выручка за ноябрь без бакалеи, молочки и картофеля' => [[], ['Бакалея', 'Кефир', 'картофель']],
            'выручка по магазинам за ноябрь кроме магазина 5, Амид-7' => [[self::STORE_FIVE, 'Магазин Амид- 7 (Ф1 Исфара1)'], []],
            'выручка по магазинам за ноябрь без 1, 2, 3' => [['Магазин Амид- 1 (Театр)', 'Магазин Амид- 2 (31 мкр.)', 'Магазин Амид- 3 (13 мкр.)'], []],
        ] as $question => [$stores, $categories]) {
            $plan = $this->plan($question);

            $this->assertEqualsCanonicalizing($stores, $this->excluded($plan, 'warehouse'), $question);

            foreach ($categories as $category) {
                $this->assertContains($category, $this->excluded($plan, 'category'), $question);
            }

            $this->assertSame([], $this->unresolved($question), $question);

            foreach ($this->filtersOn($plan, 'category') as $filter) {
                $this->assertContains($filter['operator'], ['not_in', 'ne'], $question.': перечень после запятой не стал отбором «только это»');
            }
        }
    }

    public function test_a_clause_after_the_comma_is_not_swallowed_by_the_exclusion(): void
    {
        $question = 'выручка за ноябрь кроме бакалеи, покажи по магазинам';
        $plan = $this->plan($question);

        $this->assertSame(['Бакалея'], $this->excluded($plan, 'category'), $question);
        $this->assertSame(['warehouse'], $plan->arguments['dimensions'] ?? null, $question.': остальная часть вопроса разобрана как раньше');
    }

    public function test_an_unknown_name_in_a_list_is_asked_about_and_not_left_in_the_question(): void
    {
        foreach (['выручка за ноябрь кроме бакалеи, Лунатика', 'выручка за ноябрь без молочки, лунатика'] as $question) {
            $plan = $this->plan($question);

            $this->assertNotNull($plan, $question);
            $this->assertSame([ConstraintLedger::PARTIAL], array_column($this->unresolved($question), 'reason'), $question);
            $this->assertSame([['лунатика']], array_column($this->unresolved($question), 'leftover'), $question);
            $this->assertSame([], $this->filtersOn($plan, 'category'), $question.': ни положительного, ни отрицательного отбора наугад');
        }
    }

    public function test_the_nearest_categories_are_offered_first(): void
    {
        $categories = [...self::CATEGORIES, 'Мясной рулет из говядины', 'Мясной рулет из птицы'];
        $planner = $this->plannerOn(warehouses: self::STORES, categories: $categories);
        $builder = new ClarificationBuilder($planner, new FakeAssortment(categories: $categories, warehouses: self::STORES));
        $question = 'выручка за ноябрь кроме мяса';

        $planner->planAll($question);
        $unmet = array_values(array_filter($planner->unmetExclusions($question), static fn (array $item): bool => $item['kind'] === 'unresolved'))[0];
        $singles = array_values(array_filter($builder->exclusionOptions($unmet, $question), static fn (string $option): bool => substr_count($option, '«') === 1));

        $this->assertNotSame([], $singles);
        $this->assertStringContainsString('«Мясо ', $singles[0], 'сначала «Мясо …», а не «Мясной рулет»');
    }

    public function test_a_word_that_names_several_categories_is_asked_about(): void
    {
        $question = 'выручка за ноябрь кроме мяса';
        $plan = $this->plan($question);

        $this->assertNotNull($plan);
        $this->assertSame([], $this->excluded($plan, 'category'));
        $this->assertCount(1, $this->unresolved($question));
    }

    public function test_something_unknown_next_to_something_known_does_not_get_lost(): void
    {
        foreach (['кроме магазина 5 и Лунатика', 'без Магазин Амид- 5 (19 мкр.) и Лунатика', 'исключая молочку и Лунатика'] as $tail) {
            $question = "выручка за ноябрь {$tail}";
            $plan = $this->plan($question);

            $this->assertNotNull($plan, $question);
            $this->assertSame([], $this->excluded($plan, 'warehouse'), $question);
            $this->assertSame([], $this->excluded($plan, 'category'), $question);
            $this->assertSame([ConstraintLedger::PARTIAL], array_column($this->unresolved($question), 'reason'), $question);
            $this->assertSame([['лунатика']], array_column($this->unresolved($question), 'leftover'), $question);
        }
    }

    public function test_a_wholly_unknown_name_is_not_applied_and_not_silent(): void
    {
        foreach (['кроме Лунатика', 'исключая Лунатик', 'за исключением Лунатика'] as $tail) {
            $question = "выручка за ноябрь {$tail}";

            $this->assertSame([ConstraintLedger::UNKNOWN], array_column($this->unresolved($question), 'reason'), $question);
        }
    }

    public function test_phrases_that_are_not_exclusions_stay_ordinary_questions(): void
    {
        foreach ([
            'выручка за ноябрь без округления',
            'выручка по магазинам без учёта размера за ноябрь',
            'кроме того, покажи выручку за ноябрь',
            'выручка за ноябрь без 1 и 2 января',
            'выручка за ноябрь без 5 минут',
        ] as $question) {
            $this->assertSame([], $this->unresolved($question), $question);
            $this->assertSame([], $this->excluded($this->plan($question), 'warehouse'), $question);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function englishStoreFive(): array
    {
        return [
            'store N' => ['Revenue of store 5 for November'],
            'store #N' => ['revenue for store #5 in November'],
            'shop N' => ['What was the revenue of shop 5 for November?'],
            'branch no. N' => ['sales of branch no. 5 for November'],
            'store number N' => ['Revenue of store number 5 for November'],
        ];
    }

    #[DataProvider('englishStoreFive')]
    public function test_an_english_store_number_is_a_store(string $question): void
    {
        $plan = $this->plan($question);
        $stores = [];

        foreach ($this->filtersOn($plan, 'warehouse') as $filter) {
            array_push($stores, ...array_map('strval', (array) $filter['value']));
        }

        $this->assertNotNull($plan, $question);
        $this->assertSame([self::STORE_FIVE], $stores, $question);
        $this->assertSame('2026-11-01', $plan->arguments['period_start'] ?? null, $question);
    }

    public function test_english_exclusions_work_like_russian_ones(): void
    {
        foreach (['revenue of all stores except 5 for November', 'revenue excluding store 5 for November', 'revenue by store without store 5 for November'] as $question) {
            $this->assertSame([self::STORE_FIVE], $this->excluded($this->plan($question), 'warehouse'), $question);
        }

        $dairy = $this->excluded($this->plan('revenue for November without dairy'), 'category');

        foreach (self::DAIRY_SAMPLE as $category) {
            $this->assertContains($category, $dairy);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function whoQuestions(): array
    {
        return [
            'кому' => ['Кому сколько мы закупили за ноябрь — топ-10 поставщиков по сумме закупок'],
            'кого' => ['Кого мы закупали больше всего за ноябрь, топ 5 поставщиков по сумме закупок'],
            'у кого' => ['У кого мы закупили больше всего за ноябрь: топ-10 поставщиков по сумме закупок'],
            'кем' => ['Кем мы закупали больше всего за ноябрь, топ 3 поставщика по сумме закупок'],
        ];
    }

    #[DataProvider('whoQuestions')]
    public function test_a_question_word_about_somebody_is_not_a_product_name(string $question): void
    {
        $plan = $this->plan($question);

        $this->assertNotNull($plan, $question);
        $this->assertSame('purchases', $plan->arguments['table'] ?? null, $question);
        $this->assertSame(['supplier'], $plan->arguments['dimensions'] ?? null, $question);
        $this->assertSame([], $this->filtersOn($plan, 'product_name'), $question.': слово вопроса не стало названием товара');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function priceQuestionsWithASize(): array
    {
        return [
            'какая розничная цена' => ['Какая сейчас розничная цена на молоко Простоквашино 0,9 л?'],
            'какая цена' => ['Какая цена на молоко Простоквашино 0,9 л'],
            'сколько стоит' => ['Сколько стоит молоко Простоквашино 0,9 л?'],
            'цена на' => ['Цена на молоко Простоквашино 0,9 л'],
        ];
    }

    #[DataProvider('priceQuestionsWithASize')]
    public function test_a_price_question_with_a_pack_size_is_answered_with_the_price_list(string $question): void
    {
        $plan = $this->plan($question);

        $this->assertNotNull($plan, $question);
        $this->assertSame('run_pivot_query', $plan->tool, $question);
        $this->assertSame('nomenclature', $plan->arguments['table'] ?? null, $question.': цена берётся из справочника, а не выручкой по объёмам');
        $this->assertContains('average_price', (array) ($plan->arguments['measures'] ?? []), $question);
    }

    public function test_a_question_about_what_buyers_prefer_stays_an_attributes_question(): void
    {
        $plan = $this->plan('Какой объём упаковки покупают чаще');

        $this->assertSame('analyze_product_attributes', $plan?->tool);
    }

    public function test_the_answer_asks_instead_of_counting_without_the_condition(): void
    {
        $assortment = new FakeAssortment(categories: self::CATEGORIES, warehouses: self::STORES);
        $this->app->instance(KnowsTheAssortment::class, $assortment);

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
        $ask = new \ReflectionMethod($agent, 'unmetConditionAsk');
        $ask->setAccessible(true);

        $cases = [
            'выручка за ноябрь кроме 5' => ['«5»', 'выручка за ноябрь кроме магазина 5'],
            'выручка по магазинам за ноябрь кроме 99' => ['«99»', null],
            'выручка за ноябрь кроме лапши' => ['лапши', 'выручка за ноябрь кроме «Лапша быстрого приготовления»'],
            'выручка за ноябрь кроме мяса' => ['мяса', 'выручка за ноябрь кроме «Мясо говядина СП» и «Мясо баранина СП»'],
            'выручка за ноябрь кроме магазина 5 и Лунатика' => ['лунатика', 'выручка за ноябрь кроме магазина 5'],
            'выручка за ноябрь кроме магазина Лунатик и 7' => ['лунатик', 'выручка за ноябрь кроме Магазин Амид- 7 (Ф1 Исфара1)'],
            'средний чек за ноябрь без молочки' => ['без молочки', 'средний чек за ноябрь по магазинам без молочки'],
        ];

        foreach ($cases as $question => [$mention, $option]) {
            $plans = $this->planner->planAll($question);
            $answer = $ask->invoke($agent, $question, $plans, false);

            $this->assertNotNull($answer, $question);
            $this->assertStringContainsString($mention, mb_strtolower($answer['question']), $question);

            if ($option !== null) {
                $this->assertContains($option, $answer['options'], $question);
            }

            foreach ($answer['options'] as $candidate) {
                $this->assertSame([], $this->unresolved($candidate), 'вариант «'.$candidate.'» ведёт в тот же вопрос');
            }
        }

        foreach (['выручка по всем магазинам кроме 5 за ноябрь', 'выручка за ноябрь без молочки', 'выручка за ноябрь', 'выручка за ноябрь без округления'] as $question) {
            $this->assertNull($ask->invoke($agent, $question, $this->planner->planAll($question), false), $question.': спрашивать нечего');
        }
    }
}

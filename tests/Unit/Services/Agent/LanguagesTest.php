<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\LanguageDetector;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\QuestionLexicon;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\TypoCorrector;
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
 * Языки вопросов (волна 2, пункт B, решение D-003): русский, таджикский, английский.
 *
 * Вопрос на таджикском или английском даёт тот же план, что его русский эквивалент: словари `lang/tg/lexicon.php` и
 * `lang/en/lexicon.php` переводят слова в слова разбора. Названия товаров и магазинов не переводятся.
 *
 * Таджикские формулировки составлены без носителя языка и носителем не проверены.
 */
class LanguagesTest extends TestCase
{
    private QueryPlanner $planner;

    private TypoCorrector $typos;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 12:00:00');

        $assortment = new FakeAssortment;
        $this->typos = new TypoCorrector($assortment);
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

    /**
     * Те же шаги, что у вопроса в чате: исправление слов (там же перевод), потом разбор.
     *
     * @return list<array{tool: string, arguments: array<string, mixed>}>
     */
    private function plansOf(string $question): array
    {
        $text = $this->typos->correct($question)['text'];

        return array_map(
            static fn ($plan): array => ['tool' => $plan->tool, 'arguments' => $plan->arguments],
            $this->planner->planAll($text),
        );
    }

    /**
     * Русский вопрос, его английский и таджикский эквиваленты.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function equivalentQuestions(): array
    {
        return [
            'выручка за прошлый месяц' => ['выручка за прошлый месяц', 'revenue for last month', 'Даромад барои моҳи гузашта'],
            'по магазинам' => ['выручка по магазинам за прошлый месяц', 'show revenue by stores for last month', 'Даромад аз рӯи мағозаҳо барои моҳи гузашта'],
            'топ 5 товаров' => ['топ 5 товаров по выручке за последние 7 дней', 'top 5 products by revenue for the last 7 days', 'беҳтарин 5 маҳсулот аз рӯи даромад барои 7 рӯзи охир'],
            'маржа по категориям' => ['маржа по категориям за ноябрь', 'margin by categories in November', 'Маржа аз рӯи категорияҳо дар моҳи ноябр'],
            'средний чек' => ['средний чек за вчера', 'average check yesterday', 'Чеки миёна дирӯз'],
            'число чеков' => ['количество чеков за прошлый месяц', 'number of checks last month', 'Шумораи чекҳо барои моҳи гузашта'],
            'месяц и год' => ['выручка за октябрь 2025', 'revenue for October 2025', 'Даромади моҳи октябри соли 2025'],
            'сравнение' => ['сравни выручку за октябрь и ноябрь', 'compare revenue for October and November', 'Даромадро барои октябр ва ноябр муқоиса кунед'],
            '30 дней' => ['выручка за последние 30 дней', 'revenue for the last 30 days', 'Даромад барои 30 рӯзи охир'],
            'по дням' => ['выручка по дням за последние 14 дней', 'revenue by day for the last 14 days', 'Даромад аз рӯи рӯзҳо барои 14 рӯзи охир'],
            'топ 10 категорий' => ['топ 10 категорий по марже за прошлый квартал', 'top 10 categories by margin last quarter', 'беҳтарин 10 категорияҳо аз рӯи маржа барои семоҳаи гузашта'],
            'вчера и позавчера' => ['выручка за вчера и позавчера', 'revenue for yesterday and the day before yesterday', 'Даромад барои дирӯз ва парер'],
            'остатки' => ['остатки на складах', 'stock in warehouses', 'Боқимонда дар анборҳо'],
            'продажи за год' => ['выручка по категориям за этот год', 'sales by category this year', 'Фурӯш аз рӯи категорияҳо соли ҷорӣ'],
        ];
    }

    #[DataProvider('equivalentQuestions')]
    public function test_an_english_question_gives_the_plan_of_its_russian_equivalent(string $russian, string $english, string $tajik): void
    {
        $expected = $this->plansOf($russian);

        $this->assertNotEmpty($expected, 'У русского эквивалента должен быть план: '.$russian);
        $this->assertSame($expected, $this->plansOf($english), $english);
    }

    #[DataProvider('equivalentQuestions')]
    public function test_a_tajik_question_gives_the_plan_of_its_russian_equivalent(string $russian, string $english, string $tajik): void
    {
        $expected = $this->plansOf($russian);

        $this->assertNotEmpty($expected, 'У русского эквивалента должен быть план: '.$russian);
        $this->assertSame($expected, $this->plansOf($tajik), $tajik);
    }

    #[DataProvider('equivalentQuestions')]
    public function test_the_language_of_each_question_is_recognised(string $russian, string $english, string $tajik): void
    {
        $detector = new LanguageDetector;

        $this->assertSame('ru', $detector->detect($russian), $russian);
        $this->assertSame('en', $detector->detect($english), $english);
        $this->assertSame('tg', $detector->detect($tajik), $tajik);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ambiguousForTheDetector(): array
    {
        return [
            'название товара латиницей внутри русского' => ['сколько продано товара KOLA в сентябре', 'ru'],
            'одно латинское слово — марка' => ['KOLA', 'ru'],
            'транслит русского' => ['vyruchka za sentyabr', 'ru'],
            'русский с буквой ё' => ['Какая выручка за октябрь 2026 года, ёлки и соли тоже?', 'ru'],
            'пустая строка' => ['', 'ru'],
            'одни цифры' => ['2026', 'ru'],
            'таджикские слова без особых букв' => ['чанд аст', 'tg'],
            'особая буква решает сама' => ['мағоза', 'tg'],
            'смесь: английские слова в русском вопросе' => ['выручка по store за last month', 'ru'],
        ];
    }

    #[DataProvider('ambiguousForTheDetector')]
    public function test_a_doubtful_text_is_taken_for_russian_as_before(string $text, string $expected): void
    {
        $this->assertSame($expected, (new LanguageDetector)->detect($text), $text);
    }

    /**
     * Русские слова с теми же корнями, что у таджикских и английских правил, переводом не задеваются.
     *
     * @return array<string, array{string}>
     */
    public static function russianThatSharesRootsWithOtherLanguages(): array
    {
        return [
            ['молоко за октябрь'],
            ['выручка по категориям за март'],
            ['продажи за май 2026'],
            ['диаграмма по магазинам за прошлый месяц'],
            ['маржа по товарам за прошлый месяц'],
            ['товары и категории по магазинам'],
            ['остатки на складах по магазинам'],
            ['сравни выручку за октябрь и ноябрь'],
            ['топ 5 категорий по марже'],
            ['мол по категориям'],
            ['выручка в этом году по дням'],
        ];
    }

    #[DataProvider('russianThatSharesRootsWithOtherLanguages')]
    public function test_russian_text_is_left_exactly_as_written(string $question): void
    {
        $expanded = QuestionLexicon::expand($question);

        $this->assertSame($question, $expanded['text']);
        $this->assertSame([], $expanded['replacements']);
    }

    public function test_translating_a_question_is_silent_and_not_announced_as_a_typo_fix(): void
    {
        $this->assertSame([], QuestionLexicon::expand('revenue by stores last month')['replacements']);
        $this->assertSame([], QuestionLexicon::expand('Даромад аз рӯи мағозаҳо')['replacements']);
        $this->assertSame([], $this->typos->correct('revenue by stores last month')['corrections'] ?? []);
    }

    public function test_names_from_the_data_are_not_translated(): void
    {
        // Название товара латиницей и слова вокруг него: переводится только то, что словарь знает.
        $text = QuestionLexicon::expand('revenue of Head & Shoulders by stores last month')['text'];

        $this->assertStringContainsString('Head & Shoulders', $text);
        $this->assertStringContainsString('выручка', $text);
        $this->assertStringContainsString('по магазинам', $text);
    }

    public function test_an_english_modifier_before_a_measure_is_a_gap_not_a_product_filter(): void
    {
        foreach (['net revenue for November', 'revenue net for November'] as $question) {
            $this->assertNotNull(DataGapAdvisor::absentIn($question), $question);
        }

        $this->assertNotNull(DataGapAdvisor::absentIn('Даромади холис барои ноябр'));
        $this->assertSame([], $this->plansOf('net profit for November'), 'чистая прибыль — отсутствующий показатель, плана нет');
    }

    public function test_the_conversational_words_of_every_language_are_in_the_data(): void
    {
        foreach (['smalltalk_greeting' => ['hello', 'салом', 'здравствуйте'], 'smalltalk_thanks' => ['thank you', 'раҳмат'], 'smalltalk_ack' => ['got it', 'фаҳмидам']] as $group => $words) {
            $merged = QuestionLexicon::group($group);

            foreach (array_filter($words, static fn (string $word): bool => $word !== 'здравствуйте') as $word) {
                $this->assertContains($word, $merged, $group.': '.$word);
            }
        }
    }
}

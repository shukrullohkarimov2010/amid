<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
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
 * Периоды и сравнение на таджикском и английском (W2-LANG-1, W2-LANG-2): та же таблица «единица × последний / прошлый /
 * этот», что и по-русски, и база сравнения «предыдущий период». План не должен молча получать срок по умолчанию.
 *
 * Таджикские формулировки составлены без носителя языка и носителем не проверены.
 */
class LanguagePeriodsTest extends TestCase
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
     * @return array<string, array{0: string, 1: string}>
     */
    public static function tajikPeriods(): array
    {
        return [
            'average check, last week' => ['чеки миёна дар ҳафтаи охир', 'средний чек за последнюю неделю'],
            'previous week' => ['даромад барои ҳафтаи гузашта', 'выручка за прошлую неделю'],
            'current week' => ['даромад барои ҳафтаи равон', 'выручка за эту неделю'],
            'last quarter' => ['даромад барои чоряки охир', 'выручка за последний квартал'],
            'previous quarter' => ['даромад барои чоряки гузашта', 'выручка за прошлый квартал'],
            'previous year' => ['даромад барои соли гузашта', 'выручка за прошлый год'],
            'current year' => ['даромад барои соли равон', 'выручка за этот год'],
            'this year, one word' => ['даромад имсол', 'выручка за этот год'],
            'current month' => ['даромад барои моҳи равон', 'выручка за этот месяц'],
            'this month, with «ин»' => ['даромад дар ин моҳ', 'выручка за этот месяц'],
            'two weeks' => ['даромад барои 2 ҳафтаи охир', 'выручка за последние 2 недель'],
            'three months' => ['даромад барои 3 моҳи охир', 'выручка за последние 3 месяцев'],
            'thirty days' => ['даромад барои 30 рӯзи охир', 'выручка за последние 30 дней'],
            'named year' => ['даромад дар соли 2025', 'выручка за 2025 год'],
            'month with year is still a month' => ['Даромади моҳи октябри соли 2025', 'выручка за октябрь 2025'],
        ];
    }

    #[DataProvider('tajikPeriods')]
    public function test_a_tajik_period_reads_like_its_russian_twin(string $tajik, string $russian): void
    {
        $expected = $this->plansOf($russian);

        $this->assertNotSame([], $expected, 'русский эквивалент должен давать план: '.$russian);
        $this->assertSame($expected, $this->plansOf($tajik), $tajik);
    }

    public function test_the_tajik_week_is_not_silently_replaced_by_a_month(): void
    {
        $plans = $this->plansOf('чеки миёна дар ҳафтаи охир');

        $this->assertNotSame('last_month', $plans[0]['arguments']['period'] ?? null);
        $this->assertSame('last_7_days', $plans[0]['arguments']['period'] ?? null);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function englishPeriodsAndComparisons(): array
    {
        return [
            'last 2 weeks' => ['revenue for the last 2 weeks', 'выручка за последние 2 недель'],
            'last 3 months' => ['revenue for the last 3 months', 'выручка за последние 3 месяцев'],
            'past 2 years' => ['revenue over the past 2 years', 'выручка за последние 2 лет'],
            'this quarter' => ['revenue for this quarter', 'выручка за этот квартал'],
            'year to date' => ['revenue year to date', 'выручка за этот год'],
            'named year' => ['revenue in 2025', 'выручка за 2025 год'],
            'compare last 7 with previous 7' => ['compare the last 7 days with the previous 7', 'сравни последние 7 дней с предыдущими 7'],
            'compared to the previous 7 days' => ['revenue for the last 7 days compared to the previous 7 days', 'выручка за последние 7 дней в сравнении с предыдущими 7 днями'],
            'vs the previous period' => ['revenue last 7 days vs the previous period', 'выручка за последние 7 дней в сравнении с предыдущим периодом'],
            'against last month' => ['revenue for this month against last month', 'выручка за этот месяц в сравнении с прошлым месяцем'],
            'versus the previous week' => ['revenue this week versus the previous week', 'выручка за эту неделю в сравнении с прошлой неделей'],
            'compared with last year' => ['revenue this year compared with last year', 'выручка за этот год в сравнении с прошлым годом'],
            'vs last quarter' => ['revenue this quarter vs last quarter', 'выручка за этот квартал в сравнении с прошлым кварталом'],
            'than the month before' => ['revenue this month than the month before', 'выручка за этот месяц в сравнении с прошлым месяцем'],
            'same period last year' => ['revenue this month compared to the same period last year', 'выручка за этот месяц в сравнении с тем же периодом прошлого года'],
        ];
    }

    #[DataProvider('englishPeriodsAndComparisons')]
    public function test_an_english_period_or_comparison_reads_like_its_russian_twin(string $english, string $russian): void
    {
        $expected = $this->plansOf($russian);

        $this->assertNotSame([], $expected, 'русский эквивалент должен давать план: '.$russian);
        $this->assertSame($expected, $this->plansOf($english), $english);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function tajikComparisons(): array
    {
        return [
            'last 7 with previous 7' => ['7 рӯзи охирро бо 7 рӯзи пеш муқоиса кун', 'сравни последние 7 дней с предыдущими 7'],
            'previous 7 days' => ['даромад барои 7 рӯзи охир нисбат ба 7 рӯзи пеш', 'выручка за последние 7 дней в сравнении с предыдущими 7 днями'],
            'previous period' => ['даромад барои 7 рӯзи охир нисбат ба давраи пештара', 'выручка за последние 7 дней в сравнении с предыдущим периодом'],
            'month against previous month' => ['даромад барои моҳи равон нисбат ба моҳи гузашта', 'выручка за этот месяц в сравнении с прошлым месяцем'],
            'week against previous week' => ['даромад барои ҳафтаи равон дар муқоиса бо ҳафтаи гузашта', 'выручка за эту неделю в сравнении с прошлой неделей'],
            'year against previous year' => ['даромад барои соли равон нисбат ба соли гузашта', 'выручка за этот год в сравнении с прошлым годом'],
            'quarter against previous quarter' => ['даромад барои чоряки ҷорӣ нисбат ба чоряки гузашта', 'выручка за этот квартал в сравнении с прошлым кварталом'],
        ];
    }

    #[DataProvider('tajikComparisons')]
    public function test_a_tajik_comparison_reads_like_its_russian_twin(string $tajik, string $russian): void
    {
        $this->assertNotSame([], $this->plansOf($russian));
        $this->assertSame($this->plansOf($russian), $this->plansOf($tajik), $tajik);
    }

    public function test_the_english_connector_alone_does_not_become_a_product_filter(): void
    {
        $arguments = $this->plansOf('compare the last 7 days with the previous 7')[0]['arguments'] ?? [];

        $this->assertArrayNotHasKey('filters', $arguments, 'слова «with the previous 7» — база сравнения, а не товар');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function greetingBeforeAQuestion(): array
    {
        return [
            'en hello, comma' => ['hello, revenue for yesterday', 'выручка за вчера'],
            'en hi, no comma' => ['hi revenue for yesterday', 'выручка за вчера'],
            'en good morning' => ['good morning, revenue for yesterday', 'выручка за вчера'],
            'en hey' => ['hey! revenue for yesterday', 'выручка за вчера'],
            'en greetings' => ['greetings, revenue for yesterday', 'выручка за вчера'],
            'tg latin salom' => ['salom, даромад дирӯз', 'выручка за вчера'],
            'tg cyrillic салом' => ['салом, даромад дирӯз', 'выручка за вчера'],
            'tg assalomu alaykum' => ['assalomu alaykum, даромад дирӯз', 'выручка за вчера'],
            'tg ассалому алейкум' => ['ассалому алейкум, даромад дирӯз', 'выручка за вчера'],
            'tg рӯз ба хайр' => ['рӯз ба хайр, даромад дирӯз', 'выручка за вчера'],
            'tg шом ба хайр' => ['шом ба хайр, даромад дирӯз', 'выручка за вчера'],
        ];
    }

    #[DataProvider('greetingBeforeAQuestion')]
    public function test_a_greeting_before_a_question_is_dropped_and_never_becomes_a_filter(string $question, string $russian): void
    {
        $this->assertSame($russian, QuestionLexicon::expand($question)['text'], $question);

        $arguments = $this->plansOf($question)[0]['arguments'] ?? [];

        $this->assertArrayNotHasKey('filters', $arguments, 'приветствие не названием товара: '.$question);
        $this->assertSame($this->plansOf($russian), $this->plansOf($question), $question);
    }

    public function test_a_lone_greeting_is_left_for_the_conversational_layer(): void
    {
        foreach (['hello', 'Hello!', 'hi.', 'salom', 'салом', 'assalomu alaykum'] as $greeting) {
            $this->assertSame($greeting, QuestionLexicon::expand($greeting)['text'], $greeting);
        }
    }

    public function test_a_greeting_followed_by_what_can_you_do_leaves_only_the_question(): void
    {
        foreach ([
            'hello what can you do' => 'what can you do',
            'hi, what can you do' => 'what can you do',
            'salom, чӣ кор карда метавонӣ' => 'чӣ кор карда метавонӣ',
            'салом, чӣ кор карда метавонед' => 'чӣ кор карда метавонед',
            'ассалому алейкум, ту кистӣ' => 'ту кистӣ',
            'good evening, who are you' => 'who are you',
        ] as $question => $left) {
            $this->assertSame($left, QuestionLexicon::expand($question)['text'], $question);
            $this->assertContains($left, [...QuestionLexicon::group('smalltalk_who')], $question);
        }
    }
}

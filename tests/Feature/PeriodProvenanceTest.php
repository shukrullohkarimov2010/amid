<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\PeriodProvenance;
use App\Services\Analytics\PeriodResolver;
use DateTimeImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Происхождение периода: запрошенное окно, которого нет в данных, не подменяется молча ни для какого инструмента.
 *
 * Проверяется правило, а не конкретные даты: относительные окна («вчера», «последние N дней», «эта неделя») и явные даты
 * при разной границе данных и разном «сегодня». Окно вне данных даёт ответ с предложением, а не число за другой день;
 * окно частично в данных или сдвинутое к ним оговаривается первой строкой ответа.
 */
class PeriodProvenanceTest extends TestCase
{
    private const FIRST_DATE = '2026-09-07';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Витрина продаж с данными по заданную дату; последний день полон.
     */
    private function martLoadedThrough(string $last): void
    {
        $days = [];

        for ($offset = 41; $offset >= 0; $offset--) {
            $days[] = ['day' => (new DateTimeImmutable($last))->modify('-'.$offset.' days')->format('Y-m-d'), 'lines' => 1000, 'stores' => 20];
        }

        Http::fake(function (Request $request) use ($days, $last) {
            $sql = $request->body();

            return match (true) {
                str_contains($sql, 'AS first_date') => Http::response(json_encode(['first_date' => self::FIRST_DATE, 'last_date' => $last, 'rows' => 420000])),
                str_contains($sql, 'AS day, count() AS lines') => Http::response(implode("\n", array_map(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $days))),
                default => Http::response(''),
            };
        });
    }

    private function provenance(): PeriodProvenance
    {
        return new PeriodProvenance(app(PeriodResolver::class));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function plan(array $arguments, string $tool = 'run_pivot_query'): QueryPlan
    {
        return new QueryPlan($tool, ['measures' => ['revenue']] + $arguments, 'Считаю', 'тест');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function windowsBeyondTheData(): array
    {
        return [
            'вчера при отставании на неделю' => ['2026-12-18 12:00:00', '2026-12-10', 'yesterday', 'За «вчера» (17 декабря 2026) данных нет'],
            'сегодня при отставании на неделю' => ['2026-12-18 12:00:00', '2026-12-10', 'today', 'За «сегодня» (18 декабря 2026) данных нет'],
            'сегодня при отставании на сутки' => ['2026-12-11 09:00:00', '2026-12-10', 'today', 'За «сегодня» (11 декабря 2026) данных нет'],
            'эта неделя целиком позже данных' => ['2026-12-18 12:00:00', '2026-12-10', 'this_week', 'За «текущая неделя» (14 декабря 2026 — 18 декабря 2026) данных нет'],
            'последние 7 дней при отставании больше недели' => ['2026-12-20 12:00:00', '2026-12-10', 'last_7_days', 'За «последние 7 дней» (14 декабря 2026 — 20 декабря 2026) данных нет'],
        ];
    }

    #[DataProvider('windowsBeyondTheData')]
    public function test_a_window_after_the_loaded_data_is_offered_not_substituted(string $now, string $last, string $period, string $expected): void
    {
        Carbon::setTestNow($now);
        $this->martLoadedThrough($last);

        $answer = $this->provenance()->answerIfNothingToShow([$this->plan(['period' => $period])], 'выручка за период');

        $this->assertNotNull($answer, $period);
        $this->assertStringContainsString($expected, $answer['text']);
        $this->assertStringContainsString('последние данные — за 10 декабря 2026', $answer['text']);
        $this->assertStringContainsString('Показать', $answer['text']);
    }

    public function test_the_offer_is_a_question_the_planner_can_read_back(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $cases = [
            'Сколько чеков больше 1500 сомони было вчера в магазине 3?' => 'Сколько чеков больше 1500 сомони было 10 декабря 2026 в магазине 3?',
            'Какая выручка за вчера?' => 'Какая выручка за 10 декабря 2026?',
            'Выручка за сегодня по сети' => 'Выручка за 10 декабря 2026 по сети',
        ];

        foreach ($cases as $question => $expected) {
            $period = str_contains($question, 'сегодня') ? 'today' : 'yesterday';
            $answer = $this->provenance()->answerIfNothingToShow([$this->plan(['period' => $period])], $question);

            $this->assertSame([$expected], $answer['options'], $question);
        }
    }

    public function test_a_day_the_planner_already_turned_into_a_date_is_offered_the_same_way(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        // «Позавчера» разбор превращает в дату: слова в плане уже нет, остаётся вопрос.
        $answer = $this->provenance()->answerIfNothingToShow([$this->plan(['period_start' => '2026-12-16', 'period_end' => '2026-12-16'])], 'Выручка по сети за позавчера');

        $this->assertNotNull($answer);
        $this->assertStringContainsString('За 16 декабря 2026 данных нет', $answer['text']);
        $this->assertSame(['Выручка по сети за 10 декабря 2026'], $answer['options']);
    }

    public function test_a_sliding_window_is_offered_as_named_dates(): void
    {
        Carbon::setTestNow('2026-12-24 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $answer = $this->provenance()->answerIfNothingToShow([$this->plan(['period' => 'last_7_days'])], 'Какая выручка за последние 7 дней?');

        $this->assertNotNull($answer);
        $this->assertCount(1, $answer['options']);
        $this->assertStringContainsString('за период 4 декабря 2026 — 10 декабря 2026', $answer['options'][0]);
        $this->assertStringNotContainsString('последние 7 дней', $answer['options'][0]);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    public static function windowsThatHaveData(): array
    {
        return [
            'вчера при свежих данных' => ['2026-12-11 09:00:00', ['period' => 'yesterday']],
            'последние 30 дней с хвостом в данных' => ['2026-12-18 12:00:00', ['period' => 'last_30_days']],
            'последние 14 дней частично в данных' => ['2026-12-18 12:00:00', ['period_start' => '2026-12-05', 'period_end' => '2026-12-18']],
            'прошлый месяц' => ['2026-12-18 12:00:00', ['period' => 'last_month']],
            'явный месяц внутри данных' => ['2026-12-18 12:00:00', ['period_start' => '2026-11-01', 'period_end' => '2026-11-30']],
            'период до начала данных остаётся инструменту' => ['2026-12-18 12:00:00', ['period_start' => '2026-01-01', 'period_end' => '2026-01-31']],
            'текущий месяц частично в данных' => ['2026-12-18 12:00:00', ['period' => 'this_month']],
        ];
    }

    /**
     * @param  array<string, string>  $arguments
     */
    #[DataProvider('windowsThatHaveData')]
    public function test_a_window_with_data_is_calculated(string $now, array $arguments): void
    {
        Carbon::setTestNow($now);
        $this->martLoadedThrough('2026-12-10');

        $this->assertNull($this->provenance()->answerIfNothingToShow([$this->plan($arguments)], 'выручка'));
    }

    public function test_one_window_with_data_keeps_the_calculation_even_if_another_has_none(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $plans = [$this->plan(['period' => 'yesterday']), $this->plan(['period_start' => '2026-11-01', 'period_end' => '2026-11-30'])];

        $this->assertNull($this->provenance()->answerIfNothingToShow($plans, 'выручка вчера и за ноябрь'));
    }

    public function test_every_window_without_data_is_named_in_one_answer(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $plans = [$this->plan(['period' => 'yesterday']), $this->plan(['period' => 'this_week'])];
        $answer = $this->provenance()->answerIfNothingToShow($plans, 'Какая выручка была вчера и сколько продали на этой неделе?');

        $this->assertNotNull($answer);
        $this->assertStringContainsString('«вчера»', $answer['text']);
        $this->assertStringContainsString('«текущая неделя»', $answer['text']);
        $this->assertSame([], $answer['options'], 'для двух окон кнопки нет: одна подставляла бы окно вместо обоих');
    }

    public function test_a_period_that_has_not_come_yet_is_a_forecast_not_a_gap(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $answer = $this->provenance()->answerIfNothingToShow([$this->plan(['period_start' => '2027-01-01', 'period_end' => '2027-01-31'])], 'сколько будет выручка в январе');

        $this->assertNotNull($answer);
        $this->assertStringContainsString('Прогнозов я не строю', $answer['text']);
        $this->assertStringContainsString('7 сентября 2026', $answer['text']);
        $this->assertStringContainsString('10 декабря 2026', $answer['text']);
        $this->assertSame([], $answer['options']);
    }

    public function test_a_plan_without_a_named_period_is_left_alone(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $this->assertNull($this->provenance()->answerIfNothingToShow([$this->plan(['assumed_period' => true, 'period' => 'last_30_days'])], 'сколько продали'));
        $this->assertNull($this->provenance()->answerIfNothingToShow([$this->plan([])], 'сколько продали'));
    }

    public function test_any_sales_tool_is_checked_the_same_way(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        foreach (['get_sales_analytics', 'analyze_average_check', 'analyze_trend', 'show_receipt'] as $tool) {
            $answer = $this->provenance()->answerIfNothingToShow([new QueryPlan($tool, ['period' => 'yesterday'], 'Считаю', 'тест')], 'вчера');

            $this->assertNotNull($answer, $tool);
        }

        // Остатки и справочники периода не имеют: окно к ним не применяется.
        $this->assertNull($this->provenance()->answerIfNothingToShow([new QueryPlan('inventory_analytics', ['period' => 'yesterday'], 'Считаю', 'тест')], 'вчера'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string|null}>
     */
    public static function shiftedPeriods(): array
    {
        $base = ['start' => '2026-11-26', 'end' => '2026-12-09', 'label' => 'x', 'shifted' => true, 'requested_label' => 'последние 14 дней', 'requested_start' => '2026-12-05', 'requested_end' => '2026-12-18'];

        return [
            'сдвиг на девять дней' => [$base + ['shift_days' => 9, 'partial_days_excluded' => ['2026-12-10']], 'Запрошено:* последние 14 дней (5 декабря 2026 — 18 декабря 2026)'],
            'сдвиг без неполных дней' => [$base + ['shift_days' => 9, 'partial_days_excluded' => []], 'Данные загружены по 10 декабря 2026'],
            'один день сдвига — норма ночной загрузки' => [['shift_days' => 1, 'partial_days_excluded' => []] + $base, null],
            'окно не сдвигалось' => [['shifted' => false] + $base, null],
        ];
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function slidingLengths(): array
    {
        return [
            'две недели' => [14, '2026-11-26', '2026-12-09'],
            'три дня' => [3, '2026-12-07', '2026-12-09'],
            'сорок пять дней' => [45, '2026-10-26', '2026-12-09'],
        ];
    }

    #[DataProvider('slidingLengths')]
    public function test_a_sliding_window_of_any_length_that_arrived_as_dates_is_still_named_as_asked(int $days, string $start, string $end): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        // Окно пришло в результат явными датами: инструмент о подгонке не знает.
        $period = ['start' => $start, 'end' => $end, 'label' => 'x', 'shifted' => false, 'shift_days' => 0, 'partial_days_excluded' => []];
        $line = (new PeriodProvenance(app(PeriodResolver::class), 'ru', $days))->headlineForSliding($period, '2026-12-10');

        $this->assertNotNull($line);
        $this->assertStringContainsString('Запрошено:* последние '.$days, $line);
        $this->assertStringContainsString('(', $line);
        $this->assertStringContainsString('18 декабря 2026', $line, 'запрошенное окно кончается сегодня');
    }

    public function test_a_sliding_window_is_left_alone_when_nothing_was_substituted(): void
    {
        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        $period = ['start' => '2026-11-27', 'end' => '2026-12-10', 'label' => 'x', 'shifted' => false];
        $provenance = new PeriodProvenance(app(PeriodResolver::class), 'ru', 14);

        $this->assertNull($provenance->headlineForSliding($period, '2026-12-10'), 'отставание в сутки — норма ночной загрузки');
        $this->assertNull((new PeriodProvenance(app(PeriodResolver::class), 'ru', 7))->headlineForSliding($period, '2026-12-10'), 'длина окна не совпадает с названной');
        $this->assertNull((new PeriodProvenance(app(PeriodResolver::class)))->headlineForSliding($period, '2026-12-10'), 'длина в вопросе не названа');
    }

    public function test_a_sliding_window_of_any_length_beyond_the_data_is_offered(): void
    {
        Carbon::setTestNow('2026-12-24 12:00:00');
        $this->martLoadedThrough('2026-12-10');

        // «Последние 3 дня» при данных по 10 декабря: план несёт даты 8–10 декабря, а запрошено 22–24.
        $plan = $this->plan(['period_start' => '2026-12-08', 'period_end' => '2026-12-10']);
        $answer = (new PeriodProvenance(app(PeriodResolver::class), 'ru', 3))->answerIfNothingToShow([$plan], 'Какая выручка за последние 3 дня?');

        $this->assertNotNull($answer);
        $this->assertStringContainsString('«последние 3 дня» (22 декабря 2026 — 24 декабря 2026)', $answer['text']);
        $this->assertStringContainsString('за период 8 декабря 2026 — 10 декабря 2026', $answer['options'][0]);

        // Те же даты без слов о скользящем окне — обычный явный период внутри данных.
        $this->assertNull($this->provenance()->answerIfNothingToShow([$plan], 'Выручка с 8 по 10 декабря'));
    }

    public function test_a_default_window_is_not_presented_as_requested(): void
    {
        $period = ['start' => '2026-11-10', 'end' => '2026-12-09', 'label' => 'x', 'shifted' => true, 'shift_days' => 9, 'partial_days_excluded' => ['2026-12-10'],
            'requested_label' => 'последние 30 дней (период не был указан)', 'requested_start' => '2026-11-19', 'requested_end' => '2026-12-18'];

        $line = $this->provenance()->headline($period, '2026-12-10');

        $this->assertNotNull($line);
        $this->assertStringContainsString('Период не назван', $line);
        $this->assertSame($line, $this->provenance()->headline(['requested_label' => 'последние 30 дней'] + $period, '2026-12-10', true), 'флаг плана говорит то же, что подпись окна');
        $this->assertStringNotContainsString('Запрошено', $line);
        $this->assertStringContainsString('взят период 10 ноября 2026 — 9 декабря 2026', $line);
    }

    /**
     * @param  array<string, mixed>  $period
     */
    #[DataProvider('shiftedPeriods')]
    public function test_a_shifted_window_is_named_in_the_first_line(array $period, ?string $expected): void
    {
        $line = $this->provenance()->headline($period, '2026-12-10');

        if ($expected === null) {
            $this->assertNull($line);

            return;
        }

        $this->assertNotNull($line);
        $this->assertStringContainsString($expected, $line);
        $this->assertStringContainsString('показан период 26 ноября 2026 — 9 декабря 2026', $line);
    }
}

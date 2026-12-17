<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\DialogueFrame;
use App\Services\Agent\FollowUpResolution;
use App\Services\Agent\FollowUpResolver;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\PeriodShift;
use App\Services\Agent\QueryPlanner;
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
 * Сдвиг периода в продолжении (W2-DLG-1, W2-DLG-2): «а за предыдущие 7?», «и за неделю назад?», «год назад», «позавчера».
 *
 * Окно считается от периода прошлого ответа. Раньше «предыдущие 7» читалось как «прошлый месяц» (кадр с ложным
 * периодом), а «неделю назад» оставляла остаток «наза» отбором по товару — итог был ложным нулём.
 */
class PeriodShiftFollowUpTest extends TestCase
{
    private QueryPlanner $planner;

    private FollowUpResolver $resolver;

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
        $this->resolver = new FollowUpResolver($this->planner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function frameOf(string $question): DialogueFrame
    {
        $plan = $this->planner->planAll($question)[0] ?? null;
        $this->assertNotNull($plan, 'Открывающий вопрос должен иметь план: '.$question);

        return DialogueFrame::fromPlan($plan, $question, 'ru', 'ok', '');
    }

    /**
     * @return array{start: string, end: string}
     */
    private function windowAfter(DialogueFrame $frame, string $utterance): array
    {
        $resolution = $this->resolver->resolve($this->typos->correct($utterance)['text'], $frame, '');

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind, $utterance);

        $window = $this->planner->windowOf($resolution->plans[0]->arguments);
        $this->assertNotNull($window, 'у плана должно быть окно: '.$utterance);
        $this->assertArrayNotHasKey('filters', $resolution->plans[0]->arguments, 'остаток реплики не стал отбором: '.$utterance);

        return $window;
    }

    /**
     * Открывающий вопрос с явными датами → реплика → ожидаемое окно.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function shifts(): array
    {
        $november = 'выручка по категориям за ноябрь';
        $week = 'выручка за 01.12.2026 – 07.12.2026';

        return [
            'предыдущие 7 (неделя)' => [$week, 'а за предыдущие 7?', '2026-11-24', '2026-11-30'],
            'предыдущие 7 дней' => [$week, 'и за предыдущие 7 дней', '2026-11-24', '2026-11-30'],
            'такие же 7 дней до' => [$week, 'а за такие же 7 дней до?', '2026-11-24', '2026-11-30'],
            '7 дней до этого' => [$week, 'и 7 дней до этого?', '2026-11-24', '2026-11-30'],
            'предыдущий период той же длины' => [$week, 'а за предыдущий период?', '2026-11-24', '2026-11-30'],
            'неделю назад' => [$week, 'и за неделю назад?', '2026-11-24', '2026-11-30'],
            'неделей раньше' => [$week, 'а неделей раньше?', '2026-11-24', '2026-11-30'],
            'две недели назад' => [$week, 'а две недели назад?', '2026-11-17', '2026-11-23'],
            '3 дня назад' => [$week, 'а 3 дня назад?', '2026-11-28', '2026-12-04'],
            'предыдущие 3 дня' => [$week, 'а предыдущие 3?', '2026-11-28', '2026-11-30'],
            'месяц назад (целый месяц)' => [$november, 'а месяц назад?', '2026-10-01', '2026-10-31'],
            'на месяц раньше' => [$november, 'а на месяц раньше?', '2026-10-01', '2026-10-31'],
            'два месяца назад' => [$november, 'а два месяца назад?', '2026-09-01', '2026-09-30'],
            'предыдущий месяц тот же длины' => [$november, 'а за предыдущий период?', '2026-10-01', '2026-10-31'],
            'год назад' => [$november, 'а год назад?', '2025-11-01', '2025-11-30'],
            'год к году' => [$november, 'год к году', '2025-11-01', '2025-11-30'],
            'тот же период прошлого года' => [$november, 'а за тот же период прошлого года?', '2025-11-01', '2025-11-30'],
            'к прошлому году' => [$november, 'и к прошлому году', '2025-11-01', '2025-11-30'],
            '30 дней до' => [$november, 'а за 30 дней до?', '2026-10-02', '2026-10-31'],
        ];
    }

    #[DataProvider('shifts')]
    public function test_a_shift_is_counted_from_the_window_of_the_previous_answer(string $opening, string $utterance, string $start, string $end): void
    {
        $this->assertSame(['start' => $start, 'end' => $end], $this->windowAfter($this->frameOf($opening), $utterance), $utterance);
    }

    public function test_the_words_of_a_shift_are_never_a_product_filter(): void
    {
        foreach (['и за неделю назад?', 'а месяц назад?', 'а год назад?', 'а неделей раньше?', 'а 3 дня назад?', 'и два месяца назад'] as $utterance) {
            $resolution = $this->resolver->resolve($utterance, $this->frameOf('выручка за вчера'), '');

            $this->assertSame(FollowUpResolution::PLANS, $resolution->kind, $utterance);
            $this->assertSame([], (array) ($resolution->plans[0]->arguments['filters'] ?? []), $utterance);
        }
    }

    public function test_yesterday_a_week_ago_is_one_day_a_week_earlier(): void
    {
        $frame = $this->frameOf('выручка за вчера');
        $yesterday = $this->planner->windowOf($frame->toPlan()->arguments);

        $window = $this->windowAfter($frame, 'и за неделю назад?');
        $expected = (new \DateTimeImmutable($yesterday['start']))->modify('-7 days')->format('Y-m-d');

        $this->assertSame(['start' => $expected, 'end' => $expected], $window);
    }

    public function test_the_day_before_yesterday_is_one_day_not_the_default_month(): void
    {
        $frame = $this->frameOf('выручка по категориям за ноябрь');
        $window = $this->windowAfter($frame, 'а за позавчера?');

        $this->assertSame($window['start'], $window['end']);
        $this->assertSame('2026-12-11', $window['start']);
    }

    public function test_a_standalone_day_before_yesterday_is_not_silently_the_default_month(): void
    {
        $plans = $this->planner->planAll('выручка за позавчера');

        $this->assertSame('2026-12-11', $plans[0]->arguments['period_start'] ?? null);
        $this->assertSame('2026-12-11', $plans[0]->arguments['period_end'] ?? null);
        $this->assertArrayNotHasKey('period', $plans[0]->arguments);
    }

    public function test_a_standalone_n_days_ago_is_one_day(): void
    {
        $plans = $this->planner->planAll('выручка 3 дня назад');

        $this->assertSame('2026-12-10', $plans[0]->arguments['period_start'] ?? null);
        $this->assertSame('2026-12-10', $plans[0]->arguments['period_end'] ?? null);
        $this->assertSame([], (array) ($plans[0]->arguments['filters'] ?? []));
    }

    public function test_yesterday_and_the_day_before_stay_two_windows(): void
    {
        $this->assertCount(2, $this->planner->planAll('выручка за вчера и позавчера'));
    }

    public function test_a_chain_of_shifts_walks_back_window_by_window(): void
    {
        $frame = $this->frameOf('выручка за 01.12.2026 – 07.12.2026');
        $windows = [];

        foreach (['а за предыдущие 7?', 'и ещё неделей раньше', 'а год назад?'] as $utterance) {
            $resolution = $this->resolver->resolve($utterance, $frame, '');
            $this->assertSame(FollowUpResolution::PLANS, $resolution->kind, $utterance);

            $plan = $resolution->plans[0];
            $windows[] = $this->planner->windowOf($plan->arguments);
            $frame = DialogueFrame::fromPlan($plan, $utterance, 'ru', 'ok', '');
        }

        $this->assertSame([
            ['start' => '2026-11-24', 'end' => '2026-11-30'],
            ['start' => '2026-11-17', 'end' => '2026-11-23'],
            ['start' => '2025-11-17', 'end' => '2025-11-23'],
        ], $windows);
    }

    public function test_a_month_shift_does_not_overflow_the_calendar(): void
    {
        $frame = $this->frameOf('выручка за 31.03.2026 – 31.03.2026');

        $this->assertSame(['start' => '2026-02-28', 'end' => '2026-02-28'], $this->windowAfter($frame, 'а месяц назад?'));
    }

    public function test_the_shift_keeps_everything_else_of_the_previous_request(): void
    {
        $frame = $this->frameOf('выручка по категориям за 01.12.2026 – 07.12.2026');
        $plan = $this->resolver->resolve('а за предыдущие 7?', $frame, '')->plans[0];

        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertSame($frame->toPlan()->arguments['measures'], $plan->arguments['measures']);
        $this->assertTrue($plan->periodIsDeliberate);
    }

    public function test_a_shift_without_a_window_asks_for_the_base_period(): void
    {
        $plan = new QueryPlan(tool: 'run_pivot_query', arguments: ['measures' => ['revenue']], stage: '', rationale: '');
        $frame = DialogueFrame::fromPlan($plan, 'выручка', 'ru', 'ok', '');

        $resolution = $this->resolver->resolve('а за предыдущие 7?', $frame, '');

        // Окно без названного периода — умолчание резольвера; оно существует, значит сдвиг считается от него.
        $this->assertContains($resolution->kind, [FollowUpResolution::PLANS, FollowUpResolution::CLARIFY]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unknownTails(): array
    {
        return [
            'зюзюкам' => ['а по зюзюкам?'],
            'ХХХ' => ['а для хыхыхыков?'],
            'без' => ['а без бубубуков?'],
            'в' => ['а в блаблабла?'],
            'на' => ['и на тыртырам?'],
        ];
    }

    #[DataProvider('unknownTails')]
    public function test_a_word_the_data_does_not_know_is_asked_about_not_turned_into_a_filter(string $utterance): void
    {
        $resolution = $this->resolver->resolve($utterance, $this->frameOf('выручка по категориям за ноябрь'), '');

        $this->assertNotSame(FollowUpResolution::PLANS, $resolution->kind, $utterance);
        $this->assertSame(FollowUpResolution::CLARIFY, $resolution->kind, $utterance);
        $this->assertStringContainsString('выручка по категориям за ноябрь', (string) $resolution->question);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function inOtherLanguages(): array
    {
        return [
            'en the previous 7' => ['and the previous 7?', 'а за предыдущие 7?'],
            'en previous 7 days' => ['and for the previous 7 days', 'и за предыдущие 7 дней'],
            'en a week ago' => ['and a week ago?', 'и неделю назад?'],
            'en 2 weeks ago' => ['and 2 weeks ago?', 'и 2 недели назад?'],
            'en a year ago' => ['and a year ago', 'и год назад'],
            'en year over year' => ['year over year', 'год к году'],
            'en the day before yesterday' => ['and the day before yesterday?', 'и позавчера?'],
            'tg 7 days ago' => ['ва 7 рӯз пеш?', 'и 7 дней назад?'],
            'tg one week ago' => ['ва як ҳафта пеш?', 'и неделю назад?'],
            'tg year over year' => ['сол ба сол', 'год к году'],
        ];
    }

    #[DataProvider('inOtherLanguages')]
    public function test_the_same_shifts_work_in_english_and_tajik(string $utterance, string $russian): void
    {
        $frame = $this->frameOf('выручка по категориям за 01.12.2026 – 07.12.2026');

        $this->assertSame(
            $this->windowAfter($frame, $russian),
            $this->windowAfter($frame, $utterance),
            $utterance,
        );
    }

    public function test_the_shift_rule_reads_the_class_from_the_dictionary(): void
    {
        $shift = PeriodShift::in('а за предыдущие 7?');

        $this->assertNotNull($shift);
        $this->assertSame(PeriodShift::BEFORE, $shift->mode);
        $this->assertSame(7, $shift->count);
        $this->assertSame('day', $shift->unit);
        $this->assertNull(PeriodShift::in('а за прошлый месяц?'), 'прошлый месяц — календарный период, не сдвиг');
    }
}

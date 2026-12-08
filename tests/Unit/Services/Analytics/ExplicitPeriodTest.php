<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Период, названный в вопросе явно, обязан дойти до запроса как есть.
 *
 * Живой прогон показал четыре вида одной ошибки — ответ уверенный, число
 * настоящее, период чужой:
 *  - «за 2025 год» читалось как «последние 12 месяцев»;
 *  - «за первый квартал 2026» — как отбор товаров, название которых
 *    начинается на «первый»;
 *  - «в феврале 2025» — как февраль 2026;
 *  - «с 1 по 15 июня» — как весь июнь.
 */
class ExplicitPeriodTest extends TestCase
{
    private PeriodResolver $periods;

    protected function setUp(): void
    {
        parent::setUp();

        // Витрина загружена по 13 августа 2026: от этой даты считаются
        // вопросы, в которых год не назван.
        Carbon::setTestNow('2026-08-13');
        $this->periods = new PeriodResolver;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function namedSpans(): array
    {
        return [
            'год словом' => ['выручка за 2025 год', 'year', '2025-01-01', '2025-12-31'],
            'год с предлогом' => ['сколько заработали в 2025', 'year', '2025-01-01', '2025-12-31'],
            'год в предложном падеже' => ['как продавались напитки в 2024 году', 'year', '2024-01-01', '2024-12-31'],
            'квартал словом' => ['какая выручка за первый квартал 2026 года', 'quarter', '2026-01-01', '2026-03-31'],
            'квартал во втором падеже' => ['итоги третьего квартала 2025', 'quarter', '2025-07-01', '2025-09-30'],
            'квартал цифрой' => ['выручка во 2 квартале 2025', 'quarter', '2025-04-01', '2025-06-30'],
            'квартал римской цифрой' => ['динамика за IV квартал 2025', 'quarter', '2025-10-01', '2025-12-31'],
            'квартал латиницей' => ['Q3 2025 выручка', 'quarter', '2025-07-01', '2025-09-30'],
            'месяц с годом' => ['сколько выручки было в феврале 2025', 'month', '2025-02-01', '2025-02-28'],
            'високосный февраль' => ['выручка за февраль 2024', 'month', '2024-02-01', '2024-02-29'],
            'месяц с двузначным годом' => ['сумма продаж за июль 26 года', 'month', '2026-07-01', '2026-07-31'],
            'месяц числом' => ['какой товарооборот за 07.2026', 'month', '2026-07-01', '2026-07-31'],
            'диапазон словами' => ['выручка с 1 по 15 июня 2026', 'range', '2026-06-01', '2026-06-15'],
            'диапазон с двумя месяцами' => ['выручка с 20 июня по 5 июля 2026', 'range', '2026-06-20', '2026-07-05'],
            'диапазон числами' => ['продажи с 01.06.2026 по 15.06.2026', 'range', '2026-06-01', '2026-06-15'],
            'диапазон через дефис' => ['выручка за 01.07.2026-31.07.2026', 'range', '2026-07-01', '2026-07-31'],
            'диапазон ISO' => ['выручка 2026-06-01 — 2026-06-15', 'range', '2026-06-01', '2026-06-15'],
            'диапазон месяцев' => ['выручка с января по март 2026', 'range', '2026-01-01', '2026-03-31'],
            'диапазон лет' => ['выручка с 2024 по 2025 год', 'range', '2024-01-01', '2025-12-31'],
            'один день' => ['выручка за 12 августа 2026', 'day', '2026-08-12', '2026-08-12'],
            'один день числом' => ['что продали 05.07.2026', 'day', '2026-07-05', '2026-07-05'],
            'один день без года' => ['выручка за 5 июля', 'day', '2026-07-05', '2026-07-05'],
        ];
    }

    #[DataProvider('namedSpans')]
    public function test_a_named_span_keeps_its_own_boundaries(string $question, string $kind, string $start, string $end): void
    {
        $spans = $this->periods->explicitSpansIn($question);

        $this->assertCount(1, $spans, "Ожидался один отрезок в «{$question}».");
        $this->assertSame($kind, $spans[0]['kind']);
        $this->assertSame($start, $spans[0]['start']);
        $this->assertSame($end, $spans[0]['end']);
    }

    public function test_a_year_list_gives_one_span_per_year(): void
    {
        $spans = $this->periods->explicitSpansIn('сравни выручку 2024 и 2025 годов');

        $this->assertSame(
            [['2024-01-01', '2024-12-31'], ['2025-01-01', '2025-12-31']],
            array_map(static fn (array $s): array => [$s['start'], $s['end']], $spans),
        );
    }

    public function test_a_quarter_without_a_year_takes_the_latest_one_already_loaded(): void
    {
        // Витрина по 13 августа 2026: четвёртый квартал ещё не начался — берётся 2025-й.
        $spans = $this->periods->explicitSpansIn('выручка за четвёртый квартал');

        $this->assertSame('2025-10-01', $spans[0]['start']);
        $this->assertSame('2025-12-31', $spans[0]['end']);

        // А третий уже идёт: его начало не позже даты загрузки.
        $current = $this->periods->explicitSpansIn('выручка за третий квартал');

        $this->assertSame('2026-07-01', $current[0]['start']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notASpan(): array
    {
        return [
            'сумма в рублях' => ['товары дороже 2000 рублей'],
            'сумма после предлога' => ['что продали за 2500 руб'],
            'размер выборки' => ['покажи топ 2000 товаров'],
            'длина окна в кварталах' => ['динамика за 3 квартала'],
            'длина окна в месяцах' => ['выручка за 3 месяца'],
            'скользящее окно' => ['выручка за последние 90 дней'],
            'артикул' => ['остаток MILK-00011'],
            'без периода' => ['какая маржа по магазину'],
            'количество' => ['сколько было 12 позиций'],
        ];
    }

    #[DataProvider('notASpan')]
    public function test_an_ordinary_number_is_not_taken_for_a_period(string $question): void
    {
        $this->assertSame([], $this->periods->explicitSpansIn($question));
    }

    public function test_a_named_year_wins_over_the_latest_occurrence_of_a_month(): void
    {
        $months = $this->periods->monthsNamedIn('сколько выручки было в феврале 2025');

        $this->assertCount(1, $months);
        $this->assertSame('2025-02-01', $months[0]['start']);
        $this->assertSame('2025-02-28', $months[0]['end']);
    }

    public function test_a_month_without_a_year_still_takes_the_latest_occurrence(): void
    {
        $months = $this->periods->monthsNamedIn('сравни июль и август');

        $this->assertSame(['2026-07-01', '2026-08-01'], array_column($months, 'start'));
    }

    public function test_months_are_ordered_by_date_not_by_number(): void
    {
        // Декабрь 2025 раньше января 2026, хотя числом идёт позже.
        $months = $this->periods->monthsNamedIn('сравни декабрь 2025 и январь 2026');

        $this->assertSame(['2025-12-01', '2026-01-01'], array_column($months, 'start'));
    }

    public function test_a_day_inside_a_month_is_not_also_read_as_the_whole_month(): void
    {
        $this->assertSame([], $this->periods->monthsNamedIn('выручка за 12 августа 2026'));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function dates(): array
    {
        return [
            'тридцатое февраля' => ['выручка за 30 февраля 2025', '30 февраля 2025'],
            'двадцать девятое в невисокосном' => ['выручка за 29 февраля 2025', '29 февраля 2025'],
            'тридцать первое апреля' => ['продажи за 31 апреля 2026', '31 апреля 2026'],
            'числом' => ['продажи за 31.04.2026', '31.04.2026'],
            'двадцать девятое високосного' => ['выручка за 29 февраля 2024', null],
            'обычная дата' => ['выручка за 12 августа 2026', null],
            'без даты' => ['выручка за месяц', null],
        ];
    }

    #[DataProvider('dates')]
    public function test_an_impossible_date_is_named_back(string $question, ?string $expected): void
    {
        $this->assertSame($expected, PeriodResolver::impossibleDateIn($question));
    }
}

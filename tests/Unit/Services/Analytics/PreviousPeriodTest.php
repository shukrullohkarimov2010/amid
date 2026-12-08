<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\PeriodResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «Июль к июню» — это июль к июню, а не к тридцати одному дню до него.
 *
 * Предыдущий период считался как равный по длине отрезок вплотную к началу.
 * У июля 31 день, и базой сравнения выходило «31 мая — 30 июня»: цифра
 * роста вместо 7,2 % получалась 3,6 % — настоящая арифметика над другим
 * месяцем, и ни одна проверка чисел такой ответ не ловит.
 */
class PreviousPeriodTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function ranges(): array
    {
        return [
            'целый июль — июнь' => ['2026-07-01', '2026-07-31', '2026-06-01', '2026-06-30'],
            'целый март — февраль' => ['2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28'],
            'март високосного — февраль' => ['2024-03-01', '2024-03-31', '2024-02-01', '2024-02-29'],
            'январь — декабрь прошлого года' => ['2026-01-01', '2026-01-31', '2025-12-01', '2025-12-31'],
            'квартал — квартал' => ['2026-04-01', '2026-06-30', '2026-01-01', '2026-03-31'],
            'год — год' => ['2025-01-01', '2025-12-31', '2024-01-01', '2024-12-31'],
            'неполный месяц — та же длина' => ['2026-08-01', '2026-08-13', '2026-07-19', '2026-07-31'],
            'произвольный отрезок — та же длина' => ['2026-06-05', '2026-06-20', '2026-05-20', '2026-06-04'],
            'один день — предыдущий день' => ['2026-08-12', '2026-08-12', '2026-08-11', '2026-08-11'],
            'семь дней — семь дней' => ['2026-08-07', '2026-08-13', '2026-07-31', '2026-08-06'],
        ];
    }

    #[DataProvider('ranges')]
    public function test_the_previous_period_follows_the_calendar_for_whole_months(string $start, string $end, string $expectedStart, string $expectedEnd): void
    {
        $previous = PeriodResolver::previousRange($start, $end);

        $this->assertSame(['start' => $expectedStart, 'end' => $expectedEnd], $previous);
    }

    public function test_the_resolver_uses_the_same_rule(): void
    {
        $previous = (new PeriodResolver)->previousPeriod([
            'start' => '2026-07-01', 'end' => '2026-07-31', 'label' => 'июль', 'days' => 31,
        ]);

        $this->assertSame('2026-06-01', $previous['start']);
        $this->assertSame('2026-06-30', $previous['end']);
    }
}

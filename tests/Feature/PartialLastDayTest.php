<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Analytics\PeriodResolver;
use App\Services\Tools\AnomalyDetectionTool;
use App\Services\Tools\PivotQueryTool;
use DateTimeImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Недогруженный последний день витрины не считается полным.
 *
 * Выгрузка, остановленная посреди дня, оставляет «последним днём» его часть. Окно, закончившееся на нём,
 * занижает итог, а сравнение с предыдущим периодом даёт минус там, где на деле плюс. Класс ошибки не зависит
 * от конкретного дня: проверяется любой недогруженный хвост, любая длина окна и любой инструмент ряда.
 */
class PartialLastDayTest extends TestCase
{
    private const LAST_DATE = '2026-12-10';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Carbon::setTestNow('2026-12-13 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Витрина с шестью неделями продаж; у последнего дня объём — заданная доля нормы.
     */
    private function fakeMart(float $lastDayShare): void
    {
        $days = [];
        $series = [];

        for ($offset = 41; $offset >= 0; $offset--) {
            $date = (new DateTimeImmutable(self::LAST_DATE))->modify('-'.$offset.' days');
            $normal = 1000 + 100 * (int) $date->format('N');
            $lines = $offset === 0 ? (int) round($normal * $lastDayShare) : $normal;

            $days[] = ['day' => $date->format('Y-m-d'), 'lines' => $lines, 'stores' => 20];
            $series[] = ['bucket' => $date->format('Y-m-d'), 'value' => $lines * 10];
        }

        Http::fake(function (Request $request) use ($days, $series) {
            $sql = $request->body();

            return match (true) {
                str_contains($sql, 'AS first_date') => Http::response(json_encode(['first_date' => '2026-10-30', 'last_date' => self::LAST_DATE, 'rows' => 420000])),
                str_contains($sql, 'AS day, count() AS lines') => Http::response($this->rows($days)),
                str_contains($sql, 'AS bucket') => Http::response($this->rows($series)),
                str_contains($sql, 'sum(revenue)') => Http::response(json_encode(['revenue' => 5000.0])),
                default => Http::response(''),
            };
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function rows(array $rows): string
    {
        return implode("\n", array_map(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $rows));
    }

    public function test_a_rolling_window_ends_on_the_last_full_day(): void
    {
        $this->fakeMart(0.55);

        $period = app(PeriodResolver::class)->resolve('last_7_days');

        $this->assertSame('2026-12-09', $period['end']);
        $this->assertSame('2026-12-03', $period['start']);
        $this->assertSame(7, $period['days']);
        $this->assertSame([self::LAST_DATE], $period['partial_days_excluded']);
        $this->assertStringContainsString('неполный день '.self::LAST_DATE.' не учтён', $period['label']);
    }

    public function test_the_previous_window_is_taken_against_the_full_days(): void
    {
        $this->fakeMart(0.55);

        $period = app(PeriodResolver::class)->resolve('last_7_days');
        $previous = PeriodResolver::previousRange($period['start'], $period['end']);

        $this->assertSame('2026-11-26', $previous['start']);
        $this->assertSame('2026-12-02', $previous['end']);
    }

    public function test_a_full_last_day_stays_in_the_window(): void
    {
        $this->fakeMart(1.0);

        $period = app(PeriodResolver::class)->resolve('last_7_days');

        $this->assertSame(self::LAST_DATE, $period['end']);
        $this->assertArrayNotHasKey('partial_days_excluded', $period);
        $this->assertStringNotContainsString('не учтён', $period['label']);
    }

    public function test_a_day_that_is_only_a_little_low_is_still_full(): void
    {
        $this->fakeMart(0.9);

        $this->assertSame(self::LAST_DATE, app(PeriodResolver::class)->resolve('last_7_days')['end']);
    }

    public function test_a_single_day_window_is_not_swapped_for_the_day_before(): void
    {
        $this->fakeMart(0.55);

        $period = app(PeriodResolver::class)->resolve('today');

        // Спросили про день — отвечаем про него и говорим, что он неполон (provenance), а не подсовываем соседний.
        $this->assertSame(self::LAST_DATE, $period['start']);
        $this->assertSame(self::LAST_DATE, $period['end']);
    }

    public function test_a_calendar_window_is_cut_at_the_last_full_day(): void
    {
        $this->fakeMart(0.55);

        $period = app(PeriodResolver::class)->resolve('this_month');

        $this->assertSame('2026-12-01', $period['start']);
        $this->assertSame('2026-12-09', $period['end']);
        $this->assertSame([self::LAST_DATE], $period['partial_days_excluded']);
    }

    public function test_a_result_that_leaves_the_partial_day_out_says_so(): void
    {
        $this->fakeMart(0.55);

        $result = app(PivotQueryTool::class)->execute(['measures' => ['revenue'], 'period' => 'last_7_days']);

        $check = $result['provenance']['checks'][0];
        $this->assertSame('partial_last_day', $check['id']);
        $this->assertSame('pass', $check['status']);
        $this->assertSame('excluded', $check['handled']);
        $this->assertSame('2026-12-09', $result['provenance']['period']['complete_through']);
        $this->assertFalse($result['provenance']['period']['is_partial']);
    }

    public function test_a_result_that_includes_the_partial_day_flags_it(): void
    {
        $this->fakeMart(0.55);

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'],
            'period_start' => '2026-12-04',
            'period_end' => self::LAST_DATE,
        ]);

        $check = $result['provenance']['checks'][0];
        $this->assertSame('warn', $check['status']);
        $this->assertSame('flagged', $check['handled']);
        $this->assertTrue($result['provenance']['period']['is_partial']);
        $this->assertStringContainsString('неполно загруженный день', $check['detail']);
    }

    public function test_a_full_last_day_passes_the_check(): void
    {
        $this->fakeMart(1.0);

        $result = app(PivotQueryTool::class)->execute(['measures' => ['revenue'], 'period' => 'last_7_days']);

        $this->assertSame('pass', $result['provenance']['checks'][0]['status']);
        $this->assertSame('none', $result['provenance']['checks'][0]['handled']);
    }

    public function test_the_unloaded_day_is_not_an_anomaly(): void
    {
        $this->fakeMart(0.1);

        $result = app(AnomalyDetectionTool::class)->execute([
            'measure' => 'revenue',
            'grain' => 'day',
            'period_start' => '2026-10-30',
            'period_end' => self::LAST_DATE,
        ]);

        $this->assertTrue($result['success']);
        $this->assertContains(self::LAST_DATE, $result['data']['partial_periods']);

        $flagged = array_map(static fn (array $anomaly): string => substr((string) ($anomaly['period'] ?? ''), 0, 10), $result['data']['anomalies']);
        $this->assertNotContains(self::LAST_DATE, $flagged);

        $this->assertSame('excluded', $result['provenance']['checks'][0]['handled']);
    }

    public function test_when_completeness_cannot_be_measured_the_old_boundary_is_used(): void
    {
        Http::fake(function (Request $request) {
            return str_contains($request->body(), 'AS first_date')
                ? Http::response(json_encode(['first_date' => '2026-10-30', 'last_date' => self::LAST_DATE, 'rows' => 1]))
                : Http::response('');
        });

        $period = app(PeriodResolver::class)->resolve('last_7_days');

        $this->assertSame(self::LAST_DATE, $period['end']);
    }
}

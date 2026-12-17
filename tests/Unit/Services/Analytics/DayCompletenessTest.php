<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\DayCompleteness;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Критерий полноты дня: объём против медианы тех же дней недели, а не календарь и не час выгрузки.
 */
class DayCompletenessTest extends TestCase
{
    /**
     * @param  array<string, int>  $overrides  дата => число строк вместо нормы
     * @return list<array{date: string, lines: int, stores: int}>
     */
    private function weeks(string $last, int $days, array $overrides = [], int $stores = 20): array
    {
        $series = [];

        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $date = (new DateTimeImmutable($last))->modify('-'.$offset.' days');
            $key = $date->format('Y-m-d');
            // Воскресенье тяжелее вторника: норма зависит от дня недели.
            $normal = 1000 + 150 * (int) $date->format('N');

            $series[] = ['date' => $key, 'lines' => $overrides[$key] ?? $normal, 'stores' => $stores];
        }

        return $series;
    }

    public function test_a_complete_last_day_is_the_boundary(): void
    {
        $result = DayCompleteness::evaluate($this->weeks('2026-12-10', 42), 0.85);

        $this->assertSame('2026-12-10', $result['complete_through']);
        $this->assertSame([], $result['partial_days']);
        $this->assertTrue($result['judged']);
    }

    public function test_a_half_loaded_last_day_is_cut_off(): void
    {
        $result = DayCompleteness::evaluate($this->weeks('2026-12-10', 42, ['2026-12-10' => 600]), 0.85);

        $this->assertSame('2026-12-09', $result['complete_through']);
        $this->assertCount(1, $result['partial_days']);
        $this->assertSame('2026-12-10', $result['partial_days'][0]['date']);
        $this->assertSame(1600, $result['partial_days'][0]['expected_lines']);
    }

    public function test_several_unloaded_days_at_the_tail_are_all_cut_off(): void
    {
        $result = DayCompleteness::evaluate($this->weeks('2026-12-10', 42, ['2026-12-10' => 300, '2026-12-09' => 400]), 0.85);

        $this->assertSame('2026-12-08', $result['complete_through']);
        $this->assertSame(['2026-12-10', '2026-12-09'], array_column($result['partial_days'], 'date'));
    }

    public function test_the_weekday_decides_what_is_normal(): void
    {
        // Низкий день, стоящий не в хвосте, — праздник или закрытие, а не недогрузка: норма каждого дня берётся по его дню недели.
        $series = $this->weeks('2026-12-10', 42);
        $sunday = '2026-12-06';
        $series = array_map(static fn (array $day): array => $day['date'] === $sunday ? ['date' => $sunday, 'lines' => 400, 'stores' => 20] : $day, $series);

        $result = DayCompleteness::evaluate($series, 0.85);

        // Низкое воскресенье в середине истории — не хвост: граница остаётся на последнем дне.
        $this->assertSame('2026-12-10', $result['complete_through']);
    }

    public function test_the_store_count_also_counts(): void
    {
        $series = $this->weeks('2026-12-10', 42);
        $series[count($series) - 1]['stores'] = 9;

        $result = DayCompleteness::evaluate($series, 0.85);

        $this->assertSame('2026-12-09', $result['complete_through']);
    }

    public function test_with_too_little_history_the_day_is_not_judged(): void
    {
        $result = DayCompleteness::evaluate($this->weeks('2026-12-10', 9, ['2026-12-10' => 10]), 0.85);

        $this->assertSame('2026-12-10', $result['complete_through']);
        $this->assertFalse($result['judged']);
    }

    public function test_when_every_checked_day_is_unloaded_there_is_no_boundary(): void
    {
        $overrides = [];

        for ($offset = 0; $offset < 10; $offset++) {
            $overrides[(new DateTimeImmutable('2026-12-10'))->modify('-'.$offset.' days')->format('Y-m-d')] = 10;
        }

        $result = DayCompleteness::evaluate($this->weeks('2026-12-10', 60, $overrides), 0.85);

        $this->assertNull($result['complete_through']);
        $this->assertCount(10, $result['partial_days']);
    }

    public function test_the_threshold_is_a_setting(): void
    {
        $series = $this->weeks('2026-12-10', 42, ['2026-12-10' => 1000]);

        $this->assertSame('2026-12-09', DayCompleteness::evaluate($series, 0.85)['complete_through']);
        $this->assertSame('2026-12-10', DayCompleteness::evaluate($series, 0.5)['complete_through']);
    }

    public function test_an_empty_mart_has_no_boundary(): void
    {
        $result = DayCompleteness::evaluate([], 0.85);

        $this->assertNull($result['complete_through']);
        $this->assertNull($result['last_date']);
        $this->assertFalse($result['judged']);
    }
}

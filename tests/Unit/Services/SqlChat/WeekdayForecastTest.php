<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\WeekdayForecast;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class WeekdayForecastTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-22 10:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array<string, float>
     */
    private function history(string $from, string $through): array
    {
        $daily = [];

        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $through; $day = $day->addDay()) {
            $daily[$day->toDateString()] = $day->isWeekend() ? 130.0 : 100.0;
        }

        return $daily;
    }

    /**
     * Витрина отстаёт от календаря: прогноз от конца данных строится, даже если часть дней уже прошла.
     * Раньше на любой такой вопрос отвечали «укажите будущий период».
     */
    public function test_a_forecast_starts_from_the_end_of_data_even_when_the_data_lag_behind_today(): void
    {
        $result = WeekdayForecast::calculate($this->history('2026-09-12', '2026-12-10'), '2026-09-12', '2026-12-10', '2026-12-11', '2026-12-31', true);

        $this->assertNull($result['reason']);
        $this->assertEqualsWithDelta(15 * 100.0 + 6 * 130.0, $result['value'], 0.01);
    }

    public function test_a_period_inside_the_history_is_not_forecast(): void
    {
        $result = WeekdayForecast::calculate($this->history('2026-09-12', '2026-12-10'), '2026-09-12', '2026-12-10', '2026-12-05', '2026-12-31', true);

        $this->assertNull($result['value']);
        $this->assertSame('Для прогноза укажите будущий период после последнего дня истории.', $result['reason']);
    }
}

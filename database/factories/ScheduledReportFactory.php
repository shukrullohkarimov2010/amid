<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledReport>
 */
class ScheduledReportFactory extends Factory
{
    /**
     * Отчёт по умолчанию: «выручка по категориям за вчера», ежедневно в 08:00, оба канала.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Выручка по категориям за вчера',
            'spec' => [
                'tool' => 'run_pivot_query',
                'arguments' => [
                    'table' => 'sales',
                    'measures' => ['revenue'],
                    'dimensions' => ['category'],
                    'period' => 'yesterday',
                    'order_by' => 'revenue',
                    'order_direction' => 'desc',
                    'limit' => 20,
                ],
            ],
            'frequency' => ScheduledReport::FREQUENCY_DAILY,
            'run_time' => '08:00',
            'weekday' => null,
            'month_day' => null,
            'channels' => [AlertRule::CHANNEL_IN_APP, AlertRule::CHANNEL_MAIL],
            'is_active' => true,
            'last_run_at' => null,
        ];
    }

    public function weekly(int $weekday = 1, string $time = '08:00'): static
    {
        return $this->state(['frequency' => ScheduledReport::FREQUENCY_WEEKLY, 'weekday' => $weekday, 'run_time' => $time]);
    }

    public function monthly(int $day = 1, string $time = '08:00'): static
    {
        return $this->state(['frequency' => ScheduledReport::FREQUENCY_MONTHLY, 'month_day' => $day, 'run_time' => $time]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}

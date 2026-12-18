<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AlertRule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AlertRule>
 */
class AlertRuleFactory extends Factory
{
    /**
     * Правило по умолчанию: «выручка за вчера меньше 1000», проверка каждый час, оба канала.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Выручка за вчера ниже порога',
            'spec' => [
                'tool' => 'run_pivot_query',
                'arguments' => ['table' => 'sales', 'measures' => ['revenue'], 'period' => 'yesterday'],
            ],
            'measure' => 'revenue',
            'operator' => '<',
            'threshold' => 1000,
            'schedule_kind' => AlertRule::SCHEDULE_HOURLY,
            'schedule_time' => null,
            'channels' => [AlertRule::CHANNEL_IN_APP, AlertRule::CHANNEL_MAIL],
            'is_active' => true,
            'cooldown_minutes' => 60,
            'last_checked_at' => null,
            'last_state' => null,
        ];
    }

    public function daily(string $time = '09:00'): static
    {
        return $this->state(['schedule_kind' => AlertRule::SCHEDULE_DAILY, 'schedule_time' => $time]);
    }

    public function weekdays(string $time = '09:00'): static
    {
        return $this->state(['schedule_kind' => AlertRule::SCHEDULE_WEEKDAYS, 'schedule_time' => $time]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    /**
     * @param  list<string>  $channels
     */
    public function channels(array $channels): static
    {
        return $this->state(['channels' => $channels]);
    }
}

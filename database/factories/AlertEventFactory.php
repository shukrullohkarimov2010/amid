<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AlertEvent>
 */
class AlertEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rule_id' => AlertRule::factory(),
            'state' => 'triggered',
            'value' => 500.0,
            'message' => 'Выручка за вчера — 500, это меньше порога 1 000.',
            'data_stale' => false,
            'data_last_date' => null,
            'triggered_at' => now(),
            'read_at' => null,
            'mail_sent_at' => null,
            'mail_error' => null,
        ];
    }

    public function read(): static
    {
        return $this->state(['read_at' => now()]);
    }

    /**
     * Событие «проверить не удалось»: значения у него нет.
     */
    public function unverified(): static
    {
        return $this->state(['state' => 'unverified', 'value' => null, 'message' => 'Правило проверить не удалось: источник данных недоступен.']);
    }
}

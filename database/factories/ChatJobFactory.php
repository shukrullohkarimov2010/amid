<?php

namespace Database\Factories;

use App\Models\ChatJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChatJob>
 */
class ChatJobFactory extends Factory
{
    protected $model = ChatJob::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'query' => fake()->sentence(),
            'response' => fake()->paragraph(),
            'metadata' => null,
            'status' => 'completed',
            'error_message' => null,
            'position' => 0,
            'execution_time_ms' => fake()->numberBetween(100, 5000),
            'ip_address' => fake()->ipv4(),
            'user_agent' => fake()->userAgent(),
            'started_at' => now()->subSeconds(5),
            'completed_at' => now(),
        ];
    }

    public function queued(): static
    {
        return $this->state(fn (): array => [
            'status' => 'queued',
            'response' => null,
            'started_at' => null,
            'completed_at' => null,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => 'failed',
            'response' => null,
            'error_message' => fake()->sentence(),
            'completed_at' => now(),
        ]);
    }
}

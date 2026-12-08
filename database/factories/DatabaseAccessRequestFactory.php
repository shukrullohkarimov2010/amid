<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DatabaseAccessStatus;
use App\Models\DatabaseAccessRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DatabaseAccessRequest>
 */
final class DatabaseAccessRequestFactory extends Factory
{
    protected $model = DatabaseAccessRequest::class;

    public function definition(): array
    {
        return [
            'requester_id' => User::factory(),
            'db_driver' => 'mysql',
            'host' => 'db.example.test',
            'port' => 3306,
            'database' => 'exchange_db',
            'purpose' => $this->faker->sentence(),
            'status' => DatabaseAccessStatus::Pending,
            'expires_at' => now()->addDays(DatabaseAccessRequest::LIFETIME_DAYS),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (): array => ['status' => DatabaseAccessStatus::Pending]);
    }

    public function approved(): static
    {
        return $this->decided(DatabaseAccessStatus::Approved);
    }

    public function rejected(): static
    {
        return $this->decided(DatabaseAccessStatus::Rejected, 'Нет необходимости.');
    }

    public function revoked(): static
    {
        return $this->decided(DatabaseAccessStatus::Revoked);
    }

    public function cancelled(): static
    {
        return $this->state(fn (): array => ['status' => DatabaseAccessStatus::Cancelled]);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => [
            'status' => DatabaseAccessStatus::Expired,
            'expires_at' => now()->subDay(),
        ]);
    }

    /** Ждёт решения, но срок вышел, а пометить истёкшим ещё не успели. */
    public function overdue(): static
    {
        return $this->state(fn (): array => ['expires_at' => now()->subMinute()]);
    }

    private function decided(DatabaseAccessStatus $status, ?string $comment = null): static
    {
        return $this->state(fn (): array => [
            'status' => $status,
            'decided_by' => User::factory(),
            'decided_at' => now(),
            'decision_comment' => $comment,
        ]);
    }
}

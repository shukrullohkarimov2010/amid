<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Dashboard;
use App\Models\DashboardShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DashboardShare>
 */
class DashboardShareFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dashboard_id' => Dashboard::factory(),
            'user_id' => User::factory(),
            'role_name' => null,
            'can_edit' => false,
        ];
    }

    /**
     * Открыто всей роли, а не человеку.
     */
    public function forRole(string $role): static
    {
        return $this->state(['user_id' => null, 'role_name' => $role]);
    }

    public function editable(): static
    {
        return $this->state(['can_edit' => true]);
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\UserStoreScope;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserStoreScope>
 */
class UserStoreScopeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'scope_type' => UserStoreScope::TYPE_STORE,
            'scope_ref' => fake()->unique()->city(),
        ];
    }

    public function city(string $city): static
    {
        return $this->state(['scope_type' => UserStoreScope::TYPE_CITY, 'scope_ref' => $city]);
    }

    public function forStore(string $name): static
    {
        return $this->state(['scope_type' => UserStoreScope::TYPE_STORE, 'scope_ref' => $name]);
    }

    public function region(string $region): static
    {
        return $this->state(['scope_type' => UserStoreScope::TYPE_REGION, 'scope_ref' => $region]);
    }

    public function group(string $group): static
    {
        return $this->state(['scope_type' => UserStoreScope::TYPE_GROUP, 'scope_ref' => $group]);
    }

    public function network(): static
    {
        return $this->state(['scope_type' => UserStoreScope::TYPE_NETWORK, 'scope_ref' => '']);
    }
}

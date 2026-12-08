<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\UserCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserCategory>
 */
class UserCategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category' => fake()->unique()->word(),
        ];
    }
}

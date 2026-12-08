<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\RolePermissionCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RolePermissionCategory>
 */
class RolePermissionCategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'role_name' => 'category-manager',
            'permission' => 'module.analytics',
            'category' => fake()->unique()->word(),
        ];
    }
}

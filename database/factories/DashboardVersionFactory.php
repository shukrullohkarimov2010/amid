<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Dashboard;
use App\Models\DashboardVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DashboardVersion>
 */
class DashboardVersionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dashboard_id' => Dashboard::factory(),
            'number' => 1,
            'widgets' => [self::widget()],
            'note' => null,
            'created_by' => null,
        ];
    }

    /**
     * Спецификация виджета «выручка по категориям за 7 дней» в нормализованном виде.
     *
     * @return array<string, mixed>
     */
    public static function widget(string $title = 'Выручка по категориям'): array
    {
        return [
            'title' => $title,
            'tool' => 'run_pivot_query',
            'arguments' => [
                'table' => 'sales',
                'measures' => ['revenue'],
                'dimensions' => ['category'],
                'period' => 'last_7_days',
                'order_by' => 'revenue',
                'order_direction' => 'desc',
                'limit' => 10,
            ],
            'chart_type' => 'auto',
        ];
    }
}

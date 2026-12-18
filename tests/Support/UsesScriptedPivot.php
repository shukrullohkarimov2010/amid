<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Models\UserCategory;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\ToolRegistry;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Carbon;

/**
 * Общая обвязка тестов дашбордов, оповещений и отчётов: роли, пользователи, подставной инструмент вместо витрины.
 *
 * Витрина не подключается: вместо ClickHouse в контейнере стоит `SilentWarehouse`, вместо сводного запроса — `ScriptedPivotTool`.
 */
trait UsesScriptedPivot
{
    protected ScriptedPivotTool $tool;

    protected function prepareScriptedPivot(?callable $responder = null): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        Carbon::setTestNow('2026-12-18 10:30:00');
        config(['one-c.sqlserver.timezone' => 'UTC']);

        $this->app->instance(ClickHouseService::class, new SilentWarehouse);
        $this->useTool($responder ?? static fn (): array => ScriptedPivotTool::byCategory());
    }

    /**
     * Подставить инструмент, который отвечает функцией.
     *
     * @param  callable(array<string, mixed>, list<string>|null, ?User): array<string, mixed>  $responder
     */
    protected function useTool(callable $responder): ScriptedPivotTool
    {
        $this->tool = new ScriptedPivotTool($responder);
        $this->app->instance(ToolRegistry::class, ScriptedPivotTool::registry($this->tool));

        return $this->tool;
    }

    protected function releaseScriptedPivot(): void
    {
        Carbon::setTestNow();
    }

    /**
     * @param  string  ...$categories  закреплённые за пользователем категории (для менеджера категорий)
     */
    protected function userWithRole(string $role, string ...$categories): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        foreach ($categories as $category) {
            UserCategory::factory()->create(['user_id' => $user->getKey(), 'category' => $category]);
        }

        return $user;
    }
}

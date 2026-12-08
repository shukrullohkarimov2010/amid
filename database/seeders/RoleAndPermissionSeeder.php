<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\WorkspaceRole;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class RoleAndPermissionSeeder extends Seeder
{
    /**
     * Все права системы.
     *
     * Роль admin получает весь перечень целиком, остальные — только явно перечисленное в defaults(): новое право
     * достаётся администратору автоматически, а прочим ролям — только по осознанному решению.
     *
     * @return list<string>
     */
    public static function permissions(): array
    {
        return [
            'chat.query',
            'module.nomenclature',
            'module.analytics',
            'module.warehouse',
            'module.knowledge_base',
            'view_all_sales',
            'view_all_warehouses',
            // Без этого права пользователь видит данные только закреплённых за ним категорий (user_categories),
            // а без закреплённых — ничего. См. CategoryScope.
            'view_all_categories',
            'manage_documents',
            'manage_users',
            'view_analytics',
            'request_db_access',

            // Право на выдачу без урезания: полный список строк и все поля, которые пришли от источника.
            'data.unlimited',
        ];
    }

    /**
     * Права ролей по умолчанию. Менеджер категорий читает аналитику, но только по закреплённым категориям:
     * права view_all_categories у него нет.
     *
     * @return array<string, list<string>>
     */
    public static function defaults(): array
    {
        return [
            WorkspaceRole::Admin->value => self::permissions(),
            WorkspaceRole::CategoryManager->value => ['chat.query', 'module.analytics', 'module.nomenclature', 'module.warehouse', 'module.knowledge_base', 'view_all_warehouses', 'manage_documents', 'request_db_access'],
            WorkspaceRole::Client->value => ['chat.query', 'module.knowledge_base'],
            WorkspaceRole::Marketer->value => ['chat.query', 'module.analytics', 'module.knowledge_base', 'view_all_sales', 'view_all_categories', 'view_analytics', 'request_db_access'],
            WorkspaceRole::FinancialAnalyst->value => ['chat.query', 'module.analytics', 'module.knowledge_base', 'view_all_sales', 'view_all_categories', 'view_analytics', 'request_db_access'],
        ];
    }

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::permissions() as $permission) {
            Permission::findOrCreate($permission);
        }

        foreach (self::defaults() as $roleName => $granted) {
            $role = Role::findOrCreate($roleName);

            // Права ролей настраивает администратор на странице «Роли и права». Повторный запуск сидера
            // не должен затирать его выбор: перечень по умолчанию записывается только пустой роли,
            // а администратор всегда получает полный перечень.
            if ($roleName === WorkspaceRole::Admin->value || $role->permissions()->count() === 0) {
                $role->syncPermissions($granted);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}

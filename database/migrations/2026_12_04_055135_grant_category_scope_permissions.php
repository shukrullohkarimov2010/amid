<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Право «видеть все категории», право запроса подключения базы и аналитика для менеджера категорий.
     *
     * Роли заведены миграцией 2026_07_18_091558; здесь им добавляется только новое, ничего не отнимается.
     * Администратор, маркетолог и финансовый аналитик получают «видеть все категории», чтобы видеть данные,
     * как и раньше. Менеджер категорий получает модуль аналитики, но не это право: он видит только
     * закреплённые категории. Запрос подключения базы остаётся у тех, кто его подавал и раньше.
     * Роли, которых нет в базе, пропускаются; уже выданное повторно не записывается.
     */
    public function up(): void
    {
        $now = now();

        $viewAll = $this->permissionId('view_all_categories', $now);
        $analytics = $this->permissionId('module.analytics', $now);
        $requestDb = $this->permissionId('request_db_access', $now);

        foreach (['admin', 'marketer', 'financial-analyst'] as $roleName) {
            $this->grant($roleName, $viewAll);
        }

        $this->grant('category-manager', $analytics);

        foreach (['admin', 'category-manager', 'marketer', 'financial-analyst'] as $roleName) {
            $this->grant($roleName, $requestDb);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Возвращает только то, что добавлено здесь: менеджер теряет аналитику, новое право снимается со всех ролей.
     */
    public function down(): void
    {
        $requestDb = DB::table('permissions')->where('name', 'request_db_access')->where('guard_name', 'web')->value('id');
        $viewAll = DB::table('permissions')->where('name', 'view_all_categories')->where('guard_name', 'web')->value('id');
        $analytics = DB::table('permissions')->where('name', 'module.analytics')->where('guard_name', 'web')->value('id');
        $manager = DB::table('roles')->where('name', 'category-manager')->where('guard_name', 'web')->value('id');

        if ($requestDb !== null) {
            DB::table('role_has_permissions')->where('permission_id', $requestDb)->delete();
            DB::table('permissions')->where('id', $requestDb)->delete();
        }

        if ($viewAll !== null) {
            DB::table('role_has_permissions')->where('permission_id', $viewAll)->delete();
            DB::table('permissions')->where('id', $viewAll)->delete();
        }

        if ($manager !== null && $analytics !== null) {
            DB::table('role_has_permissions')->where('role_id', $manager)->where('permission_id', $analytics)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function permissionId(string $name, mixed $now): int
    {
        $existing = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');

        return $existing !== null
            ? (int) $existing
            : (int) DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
    }

    private function grant(string $roleName, int $permissionId): void
    {
        $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');

        if ($roleId === null) {
            return;
        }

        DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
    }
};

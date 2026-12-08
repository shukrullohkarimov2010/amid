<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $permissions = [
            'chat.query',
            'module.nomenclature',
            'module.analytics',
            'module.warehouse',
            'module.knowledge_base',
            'view_all_sales',
            'view_all_warehouses',
            'manage_documents',
            'manage_users',
            'view_analytics',
        ];
        $rolePermissions = [
            'admin' => $permissions,
            'category-manager' => ['chat.query', 'module.nomenclature', 'module.warehouse', 'module.knowledge_base', 'view_all_warehouses', 'manage_documents'],
            'client' => ['chat.query', 'module.knowledge_base'],
            'marketer' => ['chat.query', 'module.analytics', 'module.knowledge_base', 'view_all_sales', 'view_analytics'],
            'financial-analyst' => ['chat.query', 'module.analytics', 'module.knowledge_base', 'view_all_sales', 'view_analytics'],
        ];

        foreach ($permissions as $permission) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $permission,
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach (array_keys($rolePermissions) as $role) {
            DB::table('roles')->insertOrIgnore([
                'name' => $role,
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleIds = DB::table('roles')->whereIn('name', array_keys($rolePermissions))->pluck('id', 'name');
        $permissionIds = DB::table('permissions')->whereIn('name', $permissions)->pluck('id', 'name');

        foreach ($rolePermissions as $role => $grantedPermissions) {
            foreach ($grantedPermissions as $permission) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'role_id' => $roleIds[$role],
                    'permission_id' => $permissionIds[$permission],
                ]);
            }
        }

        $userModel = 'App\\Models\\User';
        $existingRoleMap = ['super-admin' => 'admin', 'manager' => 'category-manager'];
        foreach ($existingRoleMap as $legacyRole => $workspaceRole) {
            $legacyRoleId = DB::table('roles')->where('name', $legacyRole)->value('id');
            if ($legacyRoleId === null) {
                continue;
            }

            DB::table('model_has_roles')
                ->where('role_id', $legacyRoleId)
                ->where('model_type', $userModel)
                ->orderBy('model_id')
                ->each(function (object $assignment) use ($roleIds, $workspaceRole, $userModel): void {
                    DB::table('model_has_roles')->insertOrIgnore([
                        'role_id' => $roleIds[$workspaceRole],
                        'model_type' => $userModel,
                        'model_id' => $assignment->model_id,
                    ]);
                });
        }

        DB::table('users')
            ->whereNotIn('id', DB::table('model_has_roles')->where('model_type', $userModel)->select('model_id'))
            ->orderBy('id')
            ->each(function (object $user) use ($roleIds, $userModel): void {
                DB::table('model_has_roles')->insertOrIgnore([
                    'role_id' => $roleIds['client'],
                    'model_type' => $userModel,
                    'model_id' => $user->id,
                ]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Roles may already be assigned to users, so rollback intentionally preserves access data.
    }
};

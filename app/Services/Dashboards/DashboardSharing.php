<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Models\Dashboard;
use App\Models\DashboardShare;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Кому открыт дашборд: человеку или роли целиком, на просмотр или на правку.
 *
 * Открыть можно только то, что уже есть: несуществующая роль и сам владелец отклоняются. Повторное открытие тому же
 * получателю обновляет право (просмотр ↔ правка), а не добавляет вторую запись.
 */
final class DashboardSharing
{
    public function shareWithUser(Dashboard $dashboard, User $recipient, bool $canEdit): DashboardShare
    {
        if ($dashboard->isOwnedBy($recipient)) {
            throw new \InvalidArgumentException('Дашборд и так ваш: открывать его себе не нужно.');
        }

        return DashboardShare::query()->updateOrCreate(
            ['dashboard_id' => $dashboard->getKey(), 'user_id' => $recipient->getKey()],
            ['role_name' => null, 'can_edit' => $canEdit],
        );
    }

    public function shareWithRole(Dashboard $dashboard, string $roleName, bool $canEdit): DashboardShare
    {
        if (! Role::query()->where('name', $roleName)->exists()) {
            throw new \InvalidArgumentException('Такой роли нет.');
        }

        return DashboardShare::query()->updateOrCreate(
            ['dashboard_id' => $dashboard->getKey(), 'role_name' => $roleName],
            ['user_id' => null, 'can_edit' => $canEdit],
        );
    }

    public function revoke(DashboardShare $share): void
    {
        $share->delete();
    }

    /**
     * Уровень доступа пользователя: owner, edit, view или null (дашборд ему не открыт).
     *
     * Правка выигрывает у просмотра: открыт и лично на просмотр, и ролью на правку — значит, правка.
     */
    public function levelFor(Dashboard $dashboard, User $user): ?string
    {
        if ($dashboard->isOwnedBy($user)) {
            return 'owner';
        }

        $level = null;

        foreach ($dashboard->shares()->get() as $share) {
            if (! $share->concerns($user)) {
                continue;
            }

            if ($share->can_edit) {
                return 'edit';
            }

            $level = 'view';
        }

        return $level;
    }
}

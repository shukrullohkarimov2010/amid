<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Dashboard;
use App\Models\User;
use App\Services\Dashboards\DashboardSharing;
use Illuminate\Auth\Access\Response;

/**
 * Кто и что вправе делать с дашбордом.
 *
 * Чужой и недоступный дашборд неотличим от несуществующего: отказ на просмотр — 404, а не 403, и перебор
 * идентификаторов не сообщает даже о том, что дашборд есть. Тот, кому дашборд открыт только на просмотр, о нём знает,
 * поэтому правка и управление ему отвечают обычным отказом (403).
 *
 * Права на ДАННЫЕ отсюда не выдаются: открытый дашборд лишь показывает виджеты, а числа каждый раз считаются
 * по правам смотрящего.
 */
final class DashboardPolicy
{
    public function __construct(private readonly DashboardSharing $sharing) {}

    /** Открыть дашборд: владелец и те, кому он открыт лично или ролью. */
    public function view(User $user, Dashboard $dashboard): Response
    {
        return $this->sharing->levelFor($dashboard, $user) !== null ? Response::allow() : Response::denyAsNotFound();
    }

    /** Менять состав виджетов, возвращать старые версии: владелец и те, кому открыто на правку. */
    public function edit(User $user, Dashboard $dashboard): Response
    {
        $level = $this->sharing->levelFor($dashboard, $user);

        if ($level === null) {
            return Response::denyAsNotFound();
        }

        return in_array($level, ['owner', 'edit'], true)
            ? Response::allow()
            : Response::deny('Этот дашборд открыт вам только для просмотра.');
    }

    /** Переименовать, поделиться, удалить: только владелец. */
    public function manage(User $user, Dashboard $dashboard): Response
    {
        $level = $this->sharing->levelFor($dashboard, $user);

        if ($level === null) {
            return Response::denyAsNotFound();
        }

        return $level === 'owner' ? Response::allow() : Response::deny('Это действие доступно только владельцу дашборда.');
    }
}

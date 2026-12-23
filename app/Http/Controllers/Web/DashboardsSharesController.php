<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\DashboardShareRequest;
use App\Models\Dashboard;
use App\Models\DashboardShare;
use App\Models\User;
use App\Services\Dashboards\DashboardSharing;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/**
 * Кому открыт дашборд: человеку по точной почте или роли целиком. Управляет только владелец.
 *
 * Открытие даёт право видеть и (по желанию) править состав виджетов, но не данные: числа каждый раз считаются
 * по правам смотрящего, поэтому получатель с более узкой ролью увидит отказ или урезанный результат.
 */
final class DashboardsSharesController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly DashboardSharing $sharing) {}

    public function store(DashboardShareRequest $request, Dashboard $dashboard): RedirectResponse
    {
        $this->authorize('manage', $dashboard);

        $canEdit = $request->boolean('can_edit');

        try {
            if ($request->validated('type') === 'user') {
                $recipient = User::query()->where('email', trim((string) $request->validated('email')))->first();

                if ($recipient === null) {
                    throw new \InvalidArgumentException('Пользователь с такой почтой не найден.');
                }

                $this->sharing->shareWithUser($dashboard, $recipient, $canEdit);
                $who = $recipient->name;
            } else {
                $this->sharing->shareWithRole($dashboard, (string) $request->validated('role_name'), $canEdit);
                $who = 'роль «'.WorkspaceRole::titlesFor((string) $request->validated('role_name')).'»';
            }
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['share' => $e->getMessage()]);
        }

        return redirect()->route('dashboards.show', $dashboard)
            ->with('toast', 'Дашборд открыт: '.$who.' ('.($canEdit ? 'просмотр и правка' : 'только просмотр').').');
    }

    public function destroy(Dashboard $dashboard, DashboardShare $share): RedirectResponse
    {
        $this->authorize('manage', $dashboard);

        // Запись чужого дашборда по её номеру не удаляется: она должна принадлежать этому дашборду.
        abort_unless((int) $share->dashboard_id === (int) $dashboard->getKey(), 404);

        $this->sharing->revoke($share);

        return redirect()->route('dashboards.show', $dashboard)->with('toast', 'Доступ закрыт.');
    }
}

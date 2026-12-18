<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Dashboard;
use App\Models\DashboardVersion;
use App\Models\User;
use App\Services\Dashboards\DashboardSharing;
use App\Services\Dashboards\DashboardVersioner;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * История версий дашборда: список, просмотр старой версии (через show?version=N) и восстановление.
 *
 * Восстановление не отменяет историю, а дописывает её: состав старой версии становится новой (последней) версией.
 */
final class DashboardsVersionsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly DashboardVersioner $versioner,
        private readonly DashboardSharing $sharing,
    ) {}

    public function index(Request $request, Dashboard $dashboard): View
    {
        $this->authorize('view', $dashboard);

        /** @var User $user */
        $user = $request->user();
        $level = (string) $this->sharing->levelFor($dashboard, $user);

        return view('dashboards.versions', [
            'dashboard' => $dashboard,
            'versions' => $dashboard->versions()->with('author')->get(),
            'canRestore' => in_array($level, ['owner', 'edit'], true),
        ]);
    }

    public function restore(Request $request, Dashboard $dashboard, int $number): RedirectResponse
    {
        $this->authorize('edit', $dashboard);

        /** @var User $user */
        $user = $request->user();
        $version = DashboardVersion::query()
            ->where('dashboard_id', $dashboard->getKey())
            ->where('number', $number)
            ->firstOrFail();

        $restored = $this->versioner->restore($dashboard, $version, $user);

        $message = $restored->is($version)
            ? 'Эта версия и так текущая: ничего не изменилось.'
            : 'Версия '.$number.' восстановлена: создана версия '.$restored->number.'.';

        return redirect()->route('dashboards.show', $dashboard)->with('toast', $message);
    }
}

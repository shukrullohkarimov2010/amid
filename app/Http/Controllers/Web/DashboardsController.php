<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\DashboardRenameRequest;
use App\Http\Requests\DashboardStoreRequest;
use App\Models\Dashboard;
use App\Models\DashboardVersion;
use App\Models\User;
use App\Services\Dashboards\DashboardSharing;
use App\Services\Dashboards\DashboardVersioner;
use App\Services\Dashboards\MeasureCatalog;
use App\Services\Dashboards\WidgetSpec;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

/**
 * Постоянные дашборды: список, создание, просмотр, переименование, удаление.
 *
 * Чужой и недоступный дашборд отвечает 404 — как несуществующий (DashboardPolicy). Сами числа виджетов считает
 * DashboardsWidgetsController при открытии, по правам того, кто смотрит.
 */
final class DashboardsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly DashboardVersioner $versioner,
        private readonly DashboardSharing $sharing,
        private readonly MeasureCatalog $catalog,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $mine = Dashboard::query()
            ->where('user_id', $user->getKey())
            ->with('currentVersion')
            ->withCount('shares')
            ->orderByDesc('updated_at')
            ->get();

        $shared = Dashboard::query()
            ->accessibleTo($user)
            ->where('user_id', '!=', $user->getKey())
            ->with(['currentVersion', 'owner'])
            ->orderByDesc('updated_at')
            ->get()
            ->each(fn (Dashboard $dashboard) => $dashboard->setAttribute('access_level', $this->sharing->levelFor($dashboard, $user)));

        return view('dashboards.index', ['mine' => $mine, 'shared' => $shared]);
    }

    public function store(DashboardStoreRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $dashboard = $this->versioner->create($user, trim((string) $request->validated('title')), $request->validated('description'));

        return redirect()->route('dashboards.show', $dashboard)->with('toast', 'Дашборд создан. Добавьте первый виджет.');
    }

    public function show(Request $request, Dashboard $dashboard): View
    {
        $this->authorize('view', $dashboard);

        /** @var User $user */
        $user = $request->user();
        $current = $this->versioner->current($dashboard);
        $requested = $request->query('version');
        $version = $current;

        if ($requested !== null && ctype_digit((string) $requested)) {
            $version = DashboardVersion::query()
                ->where('dashboard_id', $dashboard->getKey())
                ->where('number', (int) $requested)
                ->firstOrFail();
        }

        $level = (string) $this->sharing->levelFor($dashboard, $user);
        $isCurrent = $version !== null && $current !== null && $version->is($current);
        $catalog = $this->catalog->measuresFor($user);

        return view('dashboards.show', [
            'dashboard' => $dashboard->loadMissing('owner'),
            'version' => $version,
            'isCurrent' => $isCurrent,
            'level' => $level,
            'canEdit' => in_array($level, ['owner', 'edit'], true) && $isCurrent,
            'isOwner' => $level === 'owner',
            'widgets' => array_values((array) ($version?->widgets ?? [])),
            'shares' => $level === 'owner' ? $dashboard->shares()->with('user')->get() : collect(),
            'measureCatalog' => $catalog,
            'dimensions' => collect(array_keys($catalog))->mapWithKeys(fn (string $table): array => [$table => $this->catalog->dimensionsFor($table)])->all(),
            'periods' => WidgetSpec::PERIOD_LABELS,
            'chartTypes' => WidgetSpec::CHART_LABELS,
            'roles' => Role::query()->orderBy('name')->pluck('name')->all(),
        ]);
    }

    public function update(DashboardRenameRequest $request, Dashboard $dashboard): RedirectResponse
    {
        $this->authorize('manage', $dashboard);

        $description = $request->validated('description');
        $dashboard->forceFill([
            'title' => trim((string) $request->validated('title')),
            'description' => is_string($description) && trim($description) !== '' ? trim($description) : null,
        ])->save();

        return redirect()->route('dashboards.show', $dashboard)->with('toast', 'Название сохранено.');
    }

    public function destroy(Dashboard $dashboard): RedirectResponse
    {
        $this->authorize('manage', $dashboard);

        $dashboard->delete();

        return redirect()->route('dashboards.index')->with('toast', 'Дашборд удалён вместе с историей версий.');
    }

    /**
     * Дашборды, в которые пользователь может добавить виджет (свои и открытые ему на правку): для кнопки «Сохранить в дашборд» в чате.
     */
    public function options(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $options = Dashboard::query()
            ->accessibleTo($user)
            ->orderByDesc('updated_at')
            ->get()
            ->filter(fn (Dashboard $dashboard): bool => in_array($this->sharing->levelFor($dashboard, $user), ['owner', 'edit'], true))
            ->map(fn (Dashboard $dashboard): array => [
                'id' => $dashboard->getKey(),
                'title' => $dashboard->title,
                'url' => route('dashboards.show', $dashboard),
            ])
            ->values();

        return response()->json(['dashboards' => $options]);
    }
}

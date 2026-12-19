<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Contracts\KnowsTheAssortment;
use App\Exceptions\DataSourceUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\DashboardRenameRequest;
use App\Http\Requests\DashboardStoreRequest;
use App\Models\Dashboard;
use App\Models\DashboardVersion;
use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\Dashboards\DashboardDesigner;
use App\Services\Dashboards\DashboardSharing;
use App\Services\Dashboards\DashboardVersioner;
use App\Services\Dashboards\MeasureCatalog;
use App\Services\Dashboards\PageFilters;
use App\Services\Dashboards\WidgetSpec;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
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
        private readonly DashboardDesigner $designer,
        private readonly PageFilters $pageFilters,
        private readonly KnowsTheAssortment $assortment,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $mine = Dashboard::query()
            ->where('user_id', $user->getKey())
            ->with('currentVersion')
            ->withCount([
                'shares',
                'shares as user_shares_count' => fn ($query) => $query->whereNotNull('user_id'),
                'shares as role_shares_count' => fn ($query) => $query->whereNotNull('role_name'),
            ])
            ->orderByDesc('updated_at')
            ->get()
            ->each(fn (Dashboard $dashboard) => $dashboard->setAttribute('access_level', 'owner'));

        $shared = Dashboard::query()
            ->accessibleTo($user)
            ->where('user_id', '!=', $user->getKey())
            ->with(['currentVersion', 'owner'])
            ->orderByDesc('updated_at')
            ->get()
            ->each(fn (Dashboard $dashboard) => $dashboard->setAttribute('access_level', $this->sharing->levelFor($dashboard, $user)));

        // Карточки идут одним списком, новые первыми; вкладки «Мои» и «Доступные мне» только фильтруют его.
        $items = $mine->concat($shared)->sortByDesc(fn (Dashboard $dashboard): int => (int) $dashboard->updated_at?->getTimestamp())->values();

        return view('dashboards.index', ['mine' => $mine, 'shared' => $shared, 'items' => $items]);
    }

    public function store(DashboardStoreRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $dashboard = $this->versioner->create($user, trim((string) $request->validated('title')), $request->validated('description'));

        return redirect()->route('dashboards.show', $dashboard)->with('toast', 'Дашборд создан. Добавьте первый виджет.');
    }

    /**
     * Собрать дашборд по описанию: модель предлагает состав, код проверяет и выполняет каждый виджет, в дашборд идёт то,
     * что прошло. Что отброшено или исправлено — показывается на странице дашборда, а не прячется.
     */
    public function design(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $description = (string) $request->validate(['description' => ['required', 'string', 'max:800']], [
            'description.required' => 'Опишите, что нужно увидеть в дашборде.',
            'description.max' => 'Описание слишком длинное: не больше 800 знаков.',
        ])['description'];

        try {
            $design = $this->designer->design($description, $user);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['description' => $e->getMessage()]);
        }

        $dashboard = $this->designer->create($design, $user);

        return redirect()->route('dashboards.show', $dashboard)
            ->with('toast', 'Дашборд собран: '.count($design->widgets).' '.self::widgetsWord(count($design->widgets)).'.')
            ->with('design_notes', $design->notes)
            ->with('design_source', $design->source);
    }

    /**
     * @param  callable(): array<int, mixed>  $source
     * @return list<string>
     */
    private function namesOf(callable $source): array
    {
        try {
            return array_values(array_filter($source(), 'is_string'));
        } catch (DataSourceUnavailableException) {
            return [];
        }
    }

    private static function widgetsWord(int $count): string
    {
        $last = $count % 10;
        $tens = $count % 100;

        return $tens >= 11 && $tens <= 14 ? 'виджетов' : match (true) {
            $last === 1 => 'виджет',
            $last >= 2 && $last <= 4 => 'виджета',
            default => 'виджетов',
        };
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
        $canEdit = in_array($level, ['owner', 'edit'], true) && $isCurrent;

        // Фильтры страницы: из адреса, ничего не сохраняют. Неверный фильтр не роняет страницу: ошибка над виджетами, виджеты — без него.
        $filters = ['period' => null, 'from' => null, 'to' => null, 'store' => null, 'category' => null];
        $filterError = null;

        try {
            $filters = $this->pageFilters->parse($request->query());
        } catch (\InvalidArgumentException $e) {
            $filterError = $e->getMessage();
        }

        $scope = AccessScope::forUser($user);

        return view('dashboards.show', [
            'dashboard' => $dashboard->loadMissing('owner'),
            'version' => $version,
            'isCurrent' => $isCurrent,
            'level' => $level,
            'canEdit' => $canEdit,
            'editing' => $canEdit && $request->query('mode') === 'edit',
            'pageFilters' => $filters,
            'filterQuery' => $this->pageFilters->query($filters),
            'filterTyped' => [
                'period' => (string) $request->query('period', ''),
                'from' => (string) $request->query('from', ''),
                'to' => (string) $request->query('to', ''),
                'store' => (string) $request->query('store', ''),
                'category' => (string) $request->query('category', ''),
            ],
            'filterError' => $filterError,
            // Подсказки полей — только то, что человеку открыто: ограниченной роли чужие названия не показываются.
            'storeNames' => $scope->stores ?? $this->namesOf(fn (): array => $this->assortment->warehouses()),
            'categoryNames' => $scope->categories ?? $this->namesOf(fn (): array => $this->assortment->categories()),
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

        // Переименование из списка возвращает в список, из самого дашборда — на его страницу.
        if ($request->input('from') === 'index') {
            return redirect()->route('dashboards.index')->with('toast', 'Название сохранено.');
        }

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
                'url' => route('dashboards.show', $dashboard, false),
            ])
            ->values();

        return response()->json(['dashboards' => $options]);
    }
}

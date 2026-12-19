<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Exceptions\UnknownFilterNameException;
use App\Http\Controllers\Controller;
use App\Http\Requests\DashboardWidgetSaveRequest;
use App\Http\Requests\DashboardWidgetStoreRequest;
use App\Models\Dashboard;
use App\Models\DashboardVersion;
use App\Models\User;
use App\Services\Dashboards\DashboardPresenter;
use App\Services\Dashboards\DashboardVersioner;
use App\Services\Dashboards\DashboardWidgetRenderer;
use App\Services\Dashboards\PageFilters;
use App\Services\Dashboards\QuerySpecBuilder;
use App\Services\Dashboards\SpecOutcome;
use App\Services\Dashboards\WidgetSpec;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Виджеты дашборда: пересчёт при открытии, добавление, удаление, порядок и «Сохранить в дашборд» из чата.
 *
 * Пересчёт идёт по ПРАВАМ СМОТРЯЩЕГО: роль и область по категориям и магазинам берутся у вошедшего пользователя, а не
 * у владельца дашборда. Изменения состава версий создают новую версию (DashboardVersioner).
 */
final class DashboardsWidgetsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly DashboardVersioner $versioner,
        private readonly DashboardWidgetRenderer $renderer,
        private readonly QuerySpecBuilder $specs,
        private readonly PageFilters $pageFilters,
    ) {}

    /**
     * Карточка одного виджета, посчитанная заново под правами смотрящего.
     *
     * Всегда 200: состояние («данные получены», «проверить не удалось», «данные вам не открыты») лежит в самой карточке,
     * а страница рисует каждый виджет отдельно — медленный расчёт одного не задерживает остальные.
     */
    public function show(Request $request, Dashboard $dashboard, int $index): JsonResponse
    {
        $this->authorize('view', $dashboard);

        /** @var User $user */
        $user = $request->user();
        $widgets = $this->widgetsOf($dashboard, $request->query('version'));

        if (! isset($widgets[$index])) {
            return response()->json(['message' => 'Такого виджета в дашборде нет.'], 404);
        }

        // Фильтры страницы (период, магазин, категория) накладываются на спецификацию перед расчётом и ничего не сохраняют.
        try {
            $filters = $this->pageFilters->parse($request->query());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $filtered = $this->pageFilters->apply($widgets[$index], $filters);

        try {
            $card = $this->renderer->render($filtered['spec'], $user, $index);
            $card['page_filters'] = ['applied' => $filtered['applied'], 'skipped' => $filtered['skipped']];
        } catch (\Throwable $e) {
            Log::error('Dashboard widget render failed', ['dashboard_id' => $dashboard->getKey(), 'index' => $index, 'error' => $e->getMessage()]);

            $card = [
                'index' => $index,
                'title' => (string) ($widgets[$index]['title'] ?? 'Виджет'),
                'status' => SpecOutcome::UNVERIFIED,
                'status_label' => SpecOutcome::labelOf(SpecOutcome::UNVERIFIED),
                'message' => 'Проверить не удалось: виджет не посчитался. Это не значит, что данных нет — попробуйте позже.',
                'widgets' => [],
                'table' => null,
                'notes' => [],
            ];
        }

        return response()->json($card)->header('Cache-Control', 'no-store');
    }

    public function store(DashboardWidgetStoreRequest $request, Dashboard $dashboard): RedirectResponse
    {
        $this->authorize('edit', $dashboard);

        /** @var User $user */
        $user = $request->user();

        try {
            $spec = $this->specs->build($request->validated(), $user);
            $this->versioner->addWidget($dashboard, $spec, $user);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([$e instanceof UnknownFilterNameException ? $e->field : 'widget' => $e->getMessage()]);
        }

        return redirect()->route('dashboards.show', $dashboard)->with('toast', 'Виджет добавлен: создана новая версия дашборда.');
    }

    public function destroy(Request $request, Dashboard $dashboard, int $index): RedirectResponse
    {
        $this->authorize('edit', $dashboard);

        /** @var User $user */
        $user = $request->user();

        try {
            $this->versioner->removeWidget($dashboard, $index, $user);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['widget' => $e->getMessage()]);
        }

        return redirect()->route('dashboards.show', $dashboard)->with('toast', 'Виджет убран: создана новая версия дашборда.');
    }

    public function move(Request $request, Dashboard $dashboard, int $index): RedirectResponse
    {
        $this->authorize('edit', $dashboard);

        $direction = $request->input('direction') === 'up' ? -1 : 1;

        /** @var User $user */
        $user = $request->user();

        try {
            $this->versioner->moveWidget($dashboard, $index, $direction, $user);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['widget' => $e->getMessage()]);
        }

        return redirect()->route('dashboards.show', $dashboard)->with('toast', 'Порядок виджетов изменён: создана новая версия.');
    }

    /**
     * «Сохранить в дашборд» из чата: добавить спецификацию виджета в свой дашборд (или в тот, что открыт на правку),
     * либо завести новый. Сохраняется запрос, а не картинка и не числа.
     */
    public function save(DashboardWidgetSaveRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();
        // План из чата несёт пометки вида ответа (период по умолчанию, перечень строкой): к числам они отношения не имеют.
        $data['widget']['arguments'] = WidgetSpec::withoutPresentationFlags((array) $data['widget']['arguments']);

        try {
            if (! empty($data['dashboard_id'])) {
                $dashboard = Dashboard::query()->accessibleTo($user)->findOrFail((int) $data['dashboard_id']);
                $this->authorize('edit', $dashboard);
                $version = $this->versioner->addWidget($dashboard, $data['widget'], $user);
            } else {
                $dashboard = $this->versioner->create($user, trim((string) $data['new_title']), null, [$data['widget']], DashboardPresenter::CHAT_NOTE);
                $version = $this->versioner->current($dashboard);
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'dashboard' => ['id' => $dashboard->getKey(), 'title' => $dashboard->title, 'url' => route('dashboards.show', $dashboard, false)],
            'version' => $version?->number,
            'widgets_count' => count((array) ($version?->widgets ?? [])),
        ], 201);
    }

    /**
     * Состав нужной версии: названной в запросе или текущей.
     *
     * @return list<array<string, mixed>>
     */
    private function widgetsOf(Dashboard $dashboard, mixed $requested): array
    {
        $version = $requested !== null && ctype_digit((string) $requested)
            ? DashboardVersion::query()->where('dashboard_id', $dashboard->getKey())->where('number', (int) $requested)->first()
            : $this->versioner->current($dashboard);

        return array_values((array) ($version?->widgets ?? []));
    }
}

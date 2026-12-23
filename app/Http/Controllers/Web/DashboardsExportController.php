<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Dashboard;
use App\Models\DashboardVersion;
use App\Models\User;
use App\Services\Dashboards\DashboardExporter;
use App\Services\Dashboards\DashboardVersioner;
use App\Services\Dashboards\PageFilters;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Выгрузка дашборда и его виджетов в Excel и CSV.
 *
 * Права те же, что у страницы: чужой и недоступный дашборд отвечает 404 (DashboardPolicy), а числа считаются заново по правам
 * СМОТРЯЩЕГО — в файл не попадает то, что ему не открыто. Файл — это результат расчёта на момент скачивания, не копия того,
 * что владелец видел раньше.
 */
final class DashboardsExportController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly DashboardVersioner $versioner,
        private readonly DashboardExporter $exporter,
        private readonly PageFilters $pageFilters,
    ) {}

    /**
     * Вся книга: лист «Сводка» и по листу на виджет.
     */
    public function dashboard(Request $request, Dashboard $dashboard): BinaryFileResponse
    {
        $this->authorize('view', $dashboard);

        /** @var User $user */
        $user = $request->user();
        // Книга считает каждый виджет заново, и на большом дашборде это дольше обычных 30 секунд. В консоли (тесты) предел не трогаем.
        if (PHP_SAPI !== 'cli') {
            set_time_limit(180);
        }

        $tables = [];

        $filters = $this->filtersOf($request);

        foreach ($this->widgetsOf($dashboard, $request->query('version')) as $index => $widget) {
            $tables[] = $this->tableOf($widget, $filters, $user, $index);
        }

        $path = $this->exporter->workbook($dashboard->title, $tables, $user);

        return response()->download($path, $this->fileName($dashboard->title, 'xlsx'))->deleteFileAfterSend(true);
    }

    /**
     * Один виджет: CSV (по умолчанию) или Excel.
     */
    public function widget(Request $request, Dashboard $dashboard, int $index): Response|BinaryFileResponse
    {
        $this->authorize('view', $dashboard);

        /** @var User $user */
        $user = $request->user();
        $widgets = $this->widgetsOf($dashboard, $request->query('version'));

        if (! isset($widgets[$index])) {
            abort(404, 'Такого виджета в дашборде нет.');
        }

        $table = $this->tableOf($widgets[$index], $this->filtersOf($request), $user, $index);
        $name = $dashboard->title.' — '.$table['title'];

        if ($request->query('format') === 'xlsx') {
            return response()->download($this->exporter->sheetFile($table), $this->fileName($name, 'xlsx'))->deleteFileAfterSend(true);
        }

        return response($this->exporter->csv($table), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$this->fileName($name, 'csv').'"',
        ]);
    }

    /**
     * Фильтры страницы из адреса: файл должен совпадать с тем, что человек видит на экране. Неверный фильтр — 422, а не файл «как будто без него».
     *
     * @return array{period: ?string, from: ?string, to: ?string, store: ?string, category: ?string}
     */
    private function filtersOf(Request $request): array
    {
        try {
            return $this->pageFilters->parse($request->query());
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  array{period: ?string, from: ?string, to: ?string, store: ?string, category: ?string}  $filters
     * @return array<string, mixed>
     */
    private function tableOf(array $widget, array $filters, User $user, int $index): array
    {
        $filtered = $this->pageFilters->apply($widget, $filters);
        $table = $this->exporter->table($filtered['spec'], $user, $index);
        $table['filters_note'] = $this->pageFilters->isEmpty($filters) ? null : 'Фильтры страницы — '.$this->pageFilters->describe($filters).($filtered['skipped'] === [] ? '' : '. Не применены к этому виджету: '.implode('; ', $filtered['skipped']));

        return $table;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function widgetsOf(Dashboard $dashboard, mixed $requested): array
    {
        $version = $requested !== null && ctype_digit((string) $requested)
            ? DashboardVersion::query()->where('dashboard_id', $dashboard->getKey())->where('number', (int) $requested)->first()
            : $this->versioner->current($dashboard);

        return array_values((array) ($version?->widgets ?? []));
    }

    private function fileName(string $title, string $extension): string
    {
        $slug = Str::slug(mb_substr($title, 0, 80), '-', 'ru');

        return ($slug === '' ? 'dashboard' : $slug).'-'.now()->companyTime()->format('Y-m-d').'.'.$extension;
    }
}

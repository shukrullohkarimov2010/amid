<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Exceptions\UnknownFilterNameException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ScheduledReportStoreRequest;
use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\User;
use App\Services\Alerts\Notices;
use App\Services\Alerts\ReportRunner;
use App\Services\Alerts\ScheduleSlots;
use App\Services\Dashboards\MeasureCatalog;
use App\Services\Dashboards\QuerySpecBuilder;
use App\Services\Dashboards\WidgetSpec;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Отчёты по расписанию: создание, просмотр запусков, включение и выключение, «выполнить сейчас», удаление. Только свои.
 */
final class ScheduledReportsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly MeasureCatalog $catalog,
        private readonly QuerySpecBuilder $specs,
        private readonly ReportRunner $runner,
    ) {}

    public function create(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $catalog = $this->catalog->measuresFor($user);

        return view('alerts.report-form', [
            'measureCatalog' => $catalog,
            'dimensions' => collect(array_keys($catalog))->mapWithKeys(fn (string $table): array => [$table => $this->catalog->dimensionsFor($table)])->all(),
            'periods' => WidgetSpec::PERIOD_LABELS,
            'timezone' => ScheduleSlots::timezoneTitle(),
        ]);
    }

    public function store(ScheduledReportStoreRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();

        try {
            $spec = $this->specs->build($data + ['title' => $data['name']], $user);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([$e instanceof UnknownFilterNameException ? $e->field : 'measures' => $e->getMessage()]);
        }

        $report = ScheduledReport::query()->create([
            'user_id' => $user->getKey(),
            'name' => trim($data['name']),
            'spec' => ['tool' => $spec['tool'], 'arguments' => $spec['arguments']],
            'frequency' => $data['frequency'],
            'run_time' => $data['run_time'],
            'weekday' => $data['frequency'] === ScheduledReport::FREQUENCY_WEEKLY ? (int) $data['weekday'] : null,
            'month_day' => $data['frequency'] === ScheduledReport::FREQUENCY_MONTHLY ? (int) $data['month_day'] : null,
            'channels' => array_values(array_unique($data['channels'])),
            'is_active' => true,
        ]);

        return redirect()->route('alerts.reports.show', $report)->with('toast', 'Отчёт создан. Первый запуск — по расписанию; можно выполнить его сразу.');
    }

    public function show(Request $request, ScheduledReport $report): View
    {
        $this->authorize('manage', $report);

        // Владелец открыл отчёт — уведомления о нём прочитаны.
        Notices::markReportSeen($report);

        $runs = $report->runs()->limit(15)->get();
        $selected = $request->query('run') !== null && ctype_digit((string) $request->query('run'))
            ? $runs->firstWhere('id', (int) $request->query('run'))
            : null;

        return view('alerts.report', [
            'report' => $report,
            'runs' => $runs,
            'selected' => $selected ?? $runs->first(fn (ScheduledReportRun $run): bool => in_array($run->status, [ScheduledReportRun::STATUS_OK, ScheduledReportRun::STATUS_EMPTY], true)) ?? $runs->first(),
        ]);
    }

    public function toggle(ScheduledReport $report): RedirectResponse
    {
        $this->authorize('manage', $report);

        $report->forceFill(['is_active' => ! $report->is_active])->save();

        return redirect()->route('alerts.index')->with('toast', $report->is_active ? 'Отчёт включён.' : 'Отчёт выключен.')->with('tab', 'reports');
    }

    /**
     * Присылать ли отчёт на почту владельца. Канал «в приложении» не пропадает: хотя бы один канал остаётся всегда.
     */
    public function toggleMail(ScheduledReport $report): RedirectResponse
    {
        $this->authorize('manage', $report);

        $channels = array_values((array) $report->channels);

        if ($report->sendsMail()) {
            $channels = array_values(array_diff($channels, [AlertRule::CHANNEL_MAIL]));
            $channels = $channels === [] ? [AlertRule::CHANNEL_IN_APP] : $channels;
            $toast = 'Письма больше не приходят: только в приложении.';
        } else {
            $channels = array_values(array_unique([...$channels, AlertRule::CHANNEL_MAIL]));
            $email = trim((string) $report->owner?->email);
            $toast = $email === '' ? 'Включено, но в учётной записи не указана почта — письмо отправить некуда.' : 'Теперь уведомления приходят и на почту '.$email.'.';
        }

        $report->forceFill(['channels' => $channels])->save();

        return redirect()->route('alerts.index')->with('toast', $toast)->with('tab', 'reports');
    }

    public function run(ScheduledReport $report): RedirectResponse
    {
        $this->authorize('manage', $report);

        $run = $this->runner->run($report);

        return redirect()->route('alerts.reports.show', ['report' => $report, 'run' => $run->getKey()])
            ->with('toast', 'Отчёт выполнен: '.mb_strtolower($run->statusLabel()).'.');
    }

    public function destroy(ScheduledReport $report): RedirectResponse
    {
        $this->authorize('manage', $report);

        $report->delete();

        return redirect()->route('alerts.index')->with('toast', 'Отчёт удалён вместе с историей запусков.')->with('tab', 'reports');
    }
}

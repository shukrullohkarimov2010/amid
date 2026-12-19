<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Mail\ScheduledReportMail;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Services\Dashboards\DashboardExporter;
use App\Services\Dashboards\ResultNotes;
use App\Services\Dashboards\ResultTable;
use App\Services\Dashboards\SpecOutcome;
use App\Services\Dashboards\WidgetSpec;
use App\Services\Dashboards\WidgetSpecRunner;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Отчёты по расписанию: выполнить запрос под правами владельца, сохранить результат запуска, отправить письмо.
 *
 * Отчёт выполнен (`last_run_at` ставится), когда витрина ответила: строки есть или за период их честно нет. Сбой
 * источника и закрытые данные запуск фиксируют, но отчёт не считают выполненным: его пробуют ещё раз, не больше
 * трёх раз за место расписания. Письмо о пустом отчёте уходит (пустота — ответ), о сбое — нет.
 */
final class ReportRunner
{
    /** Сколько строк результата хранится в запуске для показа в приложении и в письме. */
    public const SNAPSHOT_ROWS = 100;

    /** Сколько неудачных попыток отчёта допустимо в одно место расписания. */
    public const MAX_FAILED_ATTEMPTS = 3;

    /** Через сколько минут после неудачной попытки отчёт пробуют снова: планировщик приходит часто, а источник за пять минут не оживает. */
    public const RETRY_AFTER_MINUTES = 55;

    /** Сколько последних запусков отчёта хранится: старые стираются, чтобы таблицы результатов не копились годами. */
    public const KEEP_RUNS = 60;

    public function __construct(
        private readonly WidgetSpecRunner $runner,
        private readonly DashboardExporter $exporter,
    ) {}

    /**
     * @return array{ran: int, skipped: int, failed: int}
     */
    public function runDue(?CarbonInterface $now = null, ?int $reportId = null, bool $force = false): array
    {
        $now ??= now();
        $counts = ['ran' => 0, 'skipped' => 0, 'failed' => 0];

        $reports = ScheduledReport::query()
            ->where('is_active', true)
            ->when($reportId !== null, fn ($query) => $query->whereKey($reportId))
            ->with('owner')
            ->orderBy('id')
            ->get();

        foreach ($reports as $report) {
            if (! $force && ! $this->isDue($report, $now)) {
                $counts['skipped']++;

                continue;
            }

            try {
                // По расписанию — со словом на колокольчике; кнопка «выполнить сейчас» его не говорит: человек сам смотрит результат.
                $this->run($report, $now, notify: true);
                $counts['ran']++;
            } catch (\Throwable $e) {
                Log::error('Scheduled report crashed', ['report_id' => $report->getKey(), 'error' => $e->getMessage()]);
                $counts['failed']++;
            }
        }

        return $counts;
    }

    public function isDue(ScheduledReport $report, CarbonInterface $now): bool
    {
        $slot = ScheduleSlots::latestForReport($report, $now);

        if (! ScheduleSlots::isDue($slot, $report->last_run_at, $report->created_at)) {
            return false;
        }

        $attempts = ScheduledReportRun::query()
            ->where('report_id', $report->getKey())
            ->where('ran_at', '>=', $slot)
            ->whereIn('status', [ScheduledReportRun::STATUS_UNVERIFIED, ScheduledReportRun::STATUS_FORBIDDEN])
            ->orderByDesc('ran_at')
            ->get(['ran_at']);

        if ($attempts->count() >= self::MAX_FAILED_ATTEMPTS) {
            return false;
        }

        // Первая попытка — как только место расписания наступило; повтор после сбоя — не раньше чем через час после прошлой.
        return $attempts->isEmpty() || $attempts->first()->ran_at->lte($now->copy()->subMinutes(self::RETRY_AFTER_MINUTES));
    }

    /**
     * Выполнить отчёт один раз (по расписанию или кнопкой «выполнить сейчас»).
     *
     * `$notify` — сказать владельцу на колокольчике, если у отчёта включён канал «в приложении». Готовый отчёт и пустой
     * сообщаются каждый раз; сбой — один раз на место расписания, а не при каждой из трёх попыток.
     */
    public function run(ScheduledReport $report, ?CarbonInterface $now = null, bool $notify = false): ScheduledReportRun
    {
        $now ??= now();
        $outcome = $this->runner->run((array) $report->spec, $report->owner);
        $arguments = (array) ($report->spec['arguments'] ?? []);
        $data = $outcome->data();
        $notes = ResultNotes::describe($data);

        $status = match ($outcome->status) {
            SpecOutcome::OK => ScheduledReportRun::STATUS_OK,
            SpecOutcome::EMPTY => ScheduledReportRun::STATUS_EMPTY,
            SpecOutcome::FORBIDDEN => ScheduledReportRun::STATUS_FORBIDDEN,
            default => ScheduledReportRun::STATUS_UNVERIFIED,
        };

        $result = null;
        $rows = null;

        if ($status === ScheduledReportRun::STATUS_OK || $status === ScheduledReportRun::STATUS_EMPTY) {
            $table = $status === ScheduledReportRun::STATUS_OK
                ? ResultTable::fromData($data, self::SNAPSHOT_ROWS)
                : ['columns' => [], 'rows' => [], 'footer' => null, 'total_rows' => 0, 'truncated' => false];
            $rows = $table['total_rows'];
            $result = $table + [
                'title' => $report->name,
                'period' => WidgetSpec::periodLabel($arguments),
                'notes' => $notes['notes'],
                'stale' => $notes['stale'],
                'data_last_date' => $notes['last_date'],
                'method' => $status === ScheduledReportRun::STATUS_OK ? ResultNotes::method($arguments, $data, 'под правами владельца отчёта') : null,
                'message' => $status === ScheduledReportRun::STATUS_EMPTY ? $outcome->message : null,
                // Те же строки числами — для вложения CSV: в таблице письма числа записаны текстом («1 234,50»).
                'export' => $status === ScheduledReportRun::STATUS_OK ? $this->exporter->fromOutcome(['title' => $report->name, 'arguments' => $arguments], $outcome, 0, self::SNAPSHOT_ROWS) : null,
            ];
        }

        $attributes = [
            'report_id' => $report->getKey(),
            'ran_at' => $now,
            'status' => $status,
            'rows_count' => $rows,
            'result' => $result,
            'error' => $result === null ? mb_substr($outcome->message, 0, 500) : null,
        ];

        if ($notify && $report->showsInApp() && Notices::reportNoticesAvailable()) {
            $attributes['notify'] = $result !== null || ! $this->failedEarlierInSlot($report, $now);
        }

        $run = ScheduledReportRun::query()->create($attributes);

        if ($result !== null) {
            $report->forceFill(['last_run_at' => $now])->save();
            $this->deliver($report, $run);
        }

        $this->prune($report);

        return $run;
    }

    /**
     * Была ли в текущем месте расписания уже неудачная попытка: о сбое колокольчик говорит один раз.
     */
    private function failedEarlierInSlot(ScheduledReport $report, CarbonInterface $now): bool
    {
        return ScheduledReportRun::query()
            ->where('report_id', $report->getKey())
            ->where('ran_at', '>=', ScheduleSlots::latestForReport($report, $now))
            ->whereIn('status', [ScheduledReportRun::STATUS_UNVERIFIED, ScheduledReportRun::STATUS_FORBIDDEN])
            ->exists();
    }

    /**
     * Оставить последние запуски отчёта, остальные стереть.
     */
    private function prune(ScheduledReport $report): void
    {
        $oldestKept = ScheduledReportRun::query()
            ->where('report_id', $report->getKey())
            ->orderByDesc('id')
            ->skip(self::KEEP_RUNS - 1)
            ->take(1)
            ->value('id');

        if ($oldestKept !== null) {
            ScheduledReportRun::query()->where('report_id', $report->getKey())->where('id', '<', $oldestKept)->delete();
        }
    }

    /**
     * Письмо владельцу. Сбой отправки пишется в запуск и ничего не роняет.
     */
    private function deliver(ScheduledReport $report, ScheduledReportRun $run): void
    {
        if (! $report->sendsMail()) {
            return;
        }

        $owner = $report->owner;

        if ($owner === null || trim((string) $owner->email) === '') {
            $run->forceFill(['mail_error' => 'У владельца отчёта не указана почта.'])->save();

            return;
        }

        try {
            $run->setRelation('report', $report);
            Mail::to($owner)->send(new ScheduledReportMail($run));
            $run->forceFill(MailDelivery::works() ? ['mail_sent_at' => now(), 'mail_error' => null] : ['mail_error' => MailDelivery::NOT_CONFIGURED])->save();
        } catch (\Throwable $e) {
            Log::warning('Report mail was not sent', ['report_id' => $report->getKey(), 'error' => $e->getMessage()]);
            $run->forceFill(['mail_error' => mb_substr($e->getMessage() !== '' ? $e->getMessage() : $e::class, 0, 500)])->save();
        }
    }
}

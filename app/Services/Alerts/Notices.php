<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Models\AlertEvent;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Всё, о чём колокольчик говорит владельцу: события правил и готовые отчёты по расписанию.
 *
 * Уведомление об отчёте — это запуск по расписанию (`notify`), которого владелец ещё не видел (`read_at` пуст).
 * Пока миграция с этими колонками не выполнена, отчёты на колокольчике молчат, а страницы работают как прежде.
 */
final class Notices
{
    private static bool $available = false;

    /**
     * Есть ли в таблице запусков колонки уведомлений. Запоминается только «да»: после миграции работающий процесс
     * подхватит колонки сразу, а до неё лишний запрос к схеме стоит дешевле, чем упавшая страница.
     */
    public static function reportNoticesAvailable(): bool
    {
        if (self::$available) {
            return true;
        }

        try {
            self::$available = Schema::hasColumn('scheduled_report_runs', 'notify') && Schema::hasColumn('scheduled_report_runs', 'read_at');
        } catch (\Throwable) {
            self::$available = false;
        }

        return self::$available;
    }

    /**
     * Непрочитанные уведомления об отчётах пользователя. Только свои: отчёт строится под правами владельца.
     *
     * @return Builder<ScheduledReportRun>
     */
    public static function unreadReports(User $user): Builder
    {
        return ScheduledReportRun::query()->ofUser($user)->where('notify', true)->whereNull('read_at');
    }

    /**
     * Сколько всего непрочитанного: события правил и отчёты. Число на колокольчике и у пункта меню «Оповещения».
     * Любой сбой считает как ноль, а не роняет страницу, на которой есть шапка.
     */
    public static function unreadCountFor(?User $user): int
    {
        if ($user === null) {
            return 0;
        }

        $count = AlertEvent::unreadCountFor($user);

        if (! self::reportNoticesAvailable()) {
            return $count;
        }

        try {
            return $count + self::unreadReports($user)->count();
        } catch (\Throwable) {
            return $count;
        }
    }

    /**
     * Отметить прочитанными все непрочитанные уведомления одного отчёта: владелец открыл его страницу.
     */
    public static function markReportSeen(ScheduledReport $report): void
    {
        if (! self::reportNoticesAvailable()) {
            return;
        }

        ScheduledReportRun::query()->where('report_id', $report->getKey())->where('notify', true)->whereNull('read_at')->update(['read_at' => now()]);
    }

    /**
     * Отметить прочитанными все уведомления об отчётах пользователя.
     */
    public static function markAllReportsRead(User $user): void
    {
        if (self::reportNoticesAvailable()) {
            self::unreadReports($user)->update(['read_at' => now()]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Models\AlertRule;
use App\Models\ScheduledReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * «Когда должно было сработать в последний раз» — место в расписании, а не момент запуска.
 *
 * Расписание хранится как «каждый час», «в 09:00», «по будням в 09:00», «еженедельно по понедельникам»… Планировщик
 * приходит каждые 15 минут или час, поэтому решение «пора ли» принимается по ближайшему прошедшему месту
 * (`slot`): правило пора проверять, если это место позже последней проверки. Так запуск идемпотентен: повторный
 * вызов в тот же час ничего не делает, а пропущенное (сервер лежал) наверстывается один раз, а не пачкой.
 *
 * Время «09:00» — по часовому поясу бизнеса (настройка выгрузки 1С), а не по поясу сервера: пользователь пишет время
 * по своим часам.
 */
final class ScheduleSlots
{
    public static function timezone(): string
    {
        $zone = config('one-c.sqlserver.timezone');

        return is_string($zone) && $zone !== '' ? $zone : (string) config('app.timezone', 'UTC');
    }

    /**
     * Часовой пояс словами для экрана: «Душанбе». Служебное имя «Asia/Dushanbe» человеку не показывается.
     */
    public static function timezoneTitle(): string
    {
        return ['Asia/Dushanbe' => 'Душанбе', 'Asia/Tashkent' => 'Ташкент', 'Europe/Moscow' => 'Москва'][self::timezone()]
            ?? 'UTC'.CarbonImmutable::now(self::timezone())->format('P');
    }

    /**
     * Ближайшее прошедшее место расписания правила.
     */
    public static function latestForRule(AlertRule $rule, CarbonInterface $now): CarbonImmutable
    {
        $local = CarbonImmutable::instance($now)->setTimezone(self::timezone());

        if ($rule->schedule_kind === AlertRule::SCHEDULE_HOURLY) {
            return $local->startOfHour();
        }

        $slot = self::atTime($local, (string) ($rule->schedule_time ?? '00:00'));

        if ($slot->greaterThan($local)) {
            $slot = $slot->subDay();
        }

        if ($rule->schedule_kind === AlertRule::SCHEDULE_WEEKDAYS) {
            while ($slot->isWeekend()) {
                $slot = $slot->subDay();
            }
        }

        return $slot;
    }

    /**
     * Ближайшее прошедшее место расписания отчёта.
     */
    public static function latestForReport(ScheduledReport $report, CarbonInterface $now): CarbonImmutable
    {
        $local = CarbonImmutable::instance($now)->setTimezone(self::timezone());
        $time = (string) $report->run_time;

        if ($report->frequency === ScheduledReport::FREQUENCY_WEEKLY) {
            $weekday = max(1, min(7, (int) ($report->weekday ?? 1)));
            $slot = self::atTime($local->startOfWeek(CarbonInterface::MONDAY)->addDays($weekday - 1), $time);

            return $slot->greaterThan($local) ? $slot->subWeek() : $slot;
        }

        if ($report->frequency === ScheduledReport::FREQUENCY_MONTHLY) {
            $day = max(1, min(28, (int) ($report->month_day ?? 1)));
            $slot = self::atTime($local->startOfMonth()->addDays($day - 1), $time);

            return $slot->greaterThan($local) ? self::atTime($local->startOfMonth()->subMonthNoOverflow()->addDays($day - 1), $time) : $slot;
        }

        $slot = self::atTime($local, $time);

        return $slot->greaterThan($local) ? $slot->subDay() : $slot;
    }

    /**
     * Пора ли: место расписания позже последнего выполнения и позже создания записи (прошлое до создания не наверстывается).
     */
    public static function isDue(CarbonImmutable $slot, ?CarbonInterface $lastDone, ?CarbonInterface $createdAt): bool
    {
        if ($createdAt !== null && $slot->lessThanOrEqualTo($createdAt)) {
            return false;
        }

        return $lastDone === null || $slot->greaterThan($lastDone);
    }

    private static function atTime(CarbonImmutable $day, string $time): CarbonImmutable
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $matches) !== 1) {
            return $day->startOfDay();
        }

        return $day->setTime((int) $matches[1], (int) $matches[2]);
    }
}

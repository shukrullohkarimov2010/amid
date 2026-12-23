<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Alerts\ScheduleSlots;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Момент времени словами для карточек и таблиц: «Сегодня, 09:40», «Вчера, 17:30», «16 дек, 14:00».
 * Считается в часовом поясе компании, а не сервера: «сегодня» у владельца и у сервера должно совпадать.
 */
final class DateLabel
{
    private const MONTHS = [1 => 'янв', 2 => 'фев', 3 => 'мар', 4 => 'апр', 5 => 'мая', 6 => 'июн', 7 => 'июл', 8 => 'авг', 9 => 'сен', 10 => 'окт', 11 => 'ноя', 12 => 'дек'];

    /**
     * Начало сегодняшнего дня по часам компании — во времени сервера, чтобы отбирать им строки из базы.
     */
    public static function startOfToday(): Carbon
    {
        return Carbon::now(ScheduleSlots::timezone())->startOfDay()->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * Отметка, сохранённая по времени сервера без указания пояса («2026-12-22 11:18:33»), — по часам компании.
     */
    public static function stored(string $value): Carbon
    {
        return Carbon::parse($value, (string) config('app.timezone', 'UTC'))->setTimezone(ScheduleSlots::timezone());
    }

    /**
     * То же, но для середины строки: «сегодня 09:40», «вчера 17:30», «16 дек 14:00».
     */
    public static function inline(?DateTimeInterface $at): string
    {
        $label = self::moment($at);

        return mb_strtolower(mb_substr($label, 0, 1)).mb_substr(str_replace(', ', ' ', $label), 1);
    }

    public static function moment(?DateTimeInterface $at): string
    {
        if ($at === null) {
            return '—';
        }

        $timezone = ScheduleSlots::timezone();
        $moment = Carbon::instance($at)->timezone($timezone);
        $today = Carbon::now($timezone)->startOfDay();
        $time = $moment->format('H:i');

        return match (true) {
            $moment->isSameDay($today) => 'Сегодня, '.$time,
            $moment->isSameDay($today->copy()->subDay()) => 'Вчера, '.$time,
            default => $moment->day.' '.self::MONTHS[$moment->month].($moment->year === $today->year ? '' : ' '.$moment->year).', '.$time,
        };
    }
}

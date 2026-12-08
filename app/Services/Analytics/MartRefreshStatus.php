<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Throwable;

/**
 * Как обновляется витрина: включено ли автообновление, когда был последний успешный запуск
 * и не молчит ли планировщик.
 *
 * Автообновление (команда mart:refresh) запускает планировщик Laravel раз в пять минут. Если сам
 * планировщик не запущен (нет `schedule:run` раз в минуту), витрина тихо отстаёт, и по самой витрине
 * этого не заметить. Поэтому здесь сравнивается время последнего успешного запуска с порогом.
 */
final class MartRefreshStatus
{
    /** Как часто планировщик запускает обновление, минут (routes/console.php). */
    public const INTERVAL_MINUTES = 5;

    /** Сколько минут без успешного запуска считается молчанием планировщика. */
    public const STALE_AFTER_MINUTES = 15;

    public function __construct(private readonly MartOrigin $origin) {}

    /**
     * @return array{
     *     enabled: bool,
     *     days: int,
     *     interval_minutes: int,
     *     last: array{state: string, message: string, at: string}|null,
     *     last_success_at: string|null,
     *     next_expected_at: string|null,
     *     stale: bool
     * }
     */
    public function describe(): array
    {
        $enabled = (bool) config('one-c.auto_refresh', true);
        $last = MartRefresher::last();
        $lastSuccess = $last !== null && ($last['state'] ?? null) === 'done' && isset($last['at']) ? (string) $last['at'] : null;

        return [
            'enabled' => $enabled,
            'days' => max(1, (int) config('one-c.refresh_days', 2)),
            'interval_minutes' => self::INTERVAL_MINUTES,
            'last' => $last === null ? null : [
                'state' => (string) ($last['state'] ?? ''),
                'message' => (string) ($last['message'] ?? ''),
                'at' => (string) ($last['at'] ?? ''),
            ],
            'last_success_at' => $lastSuccess,
            'next_expected_at' => $enabled ? $this->nextSlot() : null,
            'stale' => $enabled && $this->isSilent($lastSuccess),
        ];
    }

    /**
     * Ближайшая отметка расписания: следующая «круглая» пятиминутка.
     */
    private function nextSlot(): string
    {
        $now = now();
        $minutes = self::INTERVAL_MINUTES - ($now->minute % self::INTERVAL_MINUTES);

        return $now->copy()->setSecond(0)->addMinutes($minutes)->toIso8601String();
    }

    /**
     * Молчит ли автообновление: нет успешного запуска за последние пятнадцать минут.
     *
     * Если запусков не было вовсе, отсчёт идёт от загрузки витрины: свежезагруженная витрина ещё
     * не успела ни разу обновиться, а давно загруженная без единого запуска — признак мёртвого планировщика.
     */
    private function isSilent(?string $lastSuccess): bool
    {
        $since = $lastSuccess;

        if ($since === null) {
            try {
                $since = $this->origin->recorded()['finished_at'] ?? null;
            } catch (Throwable) {
                $since = null;
            }
        }

        if ($since === null || $since === '') {
            return false;
        }

        try {
            return now()->diffInMinutes(now()->parse($since), true) > self::STALE_AFTER_MINUTES;
        } catch (Throwable) {
            return false;
        }
    }
}

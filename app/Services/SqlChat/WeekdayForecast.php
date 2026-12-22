<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use Carbon\CarbonImmutable;

/**
 * Оценка по дням недели. Для проверки отложенные дни не участвуют в обучении.
 * После проверки средние пересчитываются по всей истории.
 */
final class WeekdayForecast
{
    /**
     * @param  array<string,float>  $daily  дата => итог дня
     * @return array{value: ?float, error_pct: ?float, validation_days: int, reason: ?string, months: array<string,float>}
     */
    public static function calculate(array $daily, string $from, string $through, string $start, string $end, bool $complete): array
    {
        $result = ['value' => null, 'error_pct' => null, 'validation_days' => 0, 'reason' => null, 'months' => []];
        $first = CarbonImmutable::parse($from);
        $last = CarbonImmutable::parse($through);
        $target = CarbonImmutable::parse($start);
        $finish = CarbonImmutable::parse($end);
        ksort($daily);

        if (! $complete || count($daily) !== (int) $first->diffInDays($last) + 1
            || array_key_first($daily) !== $from || array_key_last($daily) !== $through) {
            return ['reason' => 'В истории есть пропуски или неполные дни. За эти дни нельзя подставлять нулевые продажи.'] + $result;
        }
        if (count($daily) < 28) {
            return ['reason' => 'Для проверки нужны хотя бы четыре полные недели наблюдений.'] + $result;
        }
        // Будущее отсчитывается от конца данных, а не от сегодня: при отстающей витрине прошедшие, но не загруженные дни тоже оценка.
        if ($start <= $through || $end < $start) {
            return ['reason' => 'Для прогноза укажите будущий период после последнего дня истории.'] + $result;
        }
        if ($finish > now()->addYear()->endOfMonth() || $last->diffInDays($target) > 366) {
            return ['reason' => 'Период слишком далёкий. Выберите более свежую историю или ближайшие двенадцать месяцев.'] + $result;
        }
        if (min($daily) < 0 || ! is_finite(array_sum($daily))) {
            return ['reason' => 'В ряду есть значения, для которых этот метод неприменим.'] + $result;
        }

        $holdout = min(28, 7 * intdiv(count($daily), 28));
        $test = array_slice($daily, -$holdout, null, true);
        $means = self::means(array_slice($daily, 0, -$holdout, true));
        $result['validation_days'] = $holdout;
        if (array_sum($test) <= 0 || array_sum($means) <= 0) {
            return ['reason' => 'Для проверки недостаточно ненулевых продаж.'] + $result;
        }
        $error = 0.0;
        foreach ($test as $date => $actual) {
            $error += abs($actual - $means[CarbonImmutable::parse($date)->dayOfWeekIso]);
        }
        $wape = 100 * $error / array_sum($test);
        $result['error_pct'] = round($wape, 2);
        if ($wape > (float) config('sqlchat.forecast_max_wape')) {
            return ['reason' => 'Ошибка на отложенных днях превышает допустимый порог.'] + $result;
        }

        $means = self::means($daily);
        for ($day = $target; $day <= $finish; $day = $day->addDay()) {
            $month = $day->format('Y-m');
            $result['months'][$month] = ($result['months'][$month] ?? 0.0) + $means[$day->dayOfWeekIso];
        }
        $result['value'] = round(array_sum($result['months']), 3);
        $result['months'] = array_map(static fn (float $value): float => round($value, 3), $result['months']);

        return $result;
    }

    /**
     * @param  array<string,float>  $daily
     * @return array<int,float>
     */
    private static function means(array $daily): array
    {
        $groups = [];
        foreach ($daily as $date => $value) {
            $groups[CarbonImmutable::parse($date)->dayOfWeekIso][] = $value;
        }

        return array_map(static fn (array $values): float => array_sum($values) / count($values), $groups);
    }
}

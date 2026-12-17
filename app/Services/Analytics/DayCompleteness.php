<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use DateTimeImmutable;

/**
 * Какие последние дни витрины загружены не полностью.
 *
 * Витрина наполняется выгрузкой, и крайний день нередко оказывается
 * срезом на момент загрузки: 122 тысячи строк вместо 210. `max(date)` такой
 * день полным не отличает, а сравнение «последние 7 дней к предыдущим 7» с ним
 * даёт минус вместо плюса. Критерий — не календарь и не час выгрузки, а
 * сам объём: день полон, если в нём строк и магазинов не меньше заданной доли
 * медианы тех же дней недели за предыдущие недели. День недели берётся
 * потому, что воскресенье и вторник честно отличаются в полтора раза.
 *
 * Судится только хвост: пустоватый день в середине истории — это праздник
 * или закрытие, а не недогруженная выгрузка, и он не отсекается.
 */
final class DayCompleteness
{
    /**
     * @param  list<array{date: string, lines: int, stores: int}>  $days  по одной записи на дату витрины
     * @param  float  $ratio  доля медианы, с которой день считается полным
     * @param  int  $weeks  сколько предыдущих недель даёт медиану того же дня недели
     * @param  int  $lookback  сколько последних дней проверяется
     * @return array{
     *     last_date: string|null,
     *     complete_through: string|null,
     *     partial_days: list<array{date: string, lines: int, stores: int, expected_lines: int, expected_stores: int, share: float}>,
     *     ratio: float,
     *     judged: bool
     * }
     */
    public static function evaluate(array $days, float $ratio, int $weeks = 4, int $lookback = 10): array
    {
        $byDate = [];

        foreach ($days as $day) {
            if (! isset($day['date']) || ! is_string($day['date'])) {
                continue;
            }

            $byDate[substr($day['date'], 0, 10)] = [
                'lines' => (int) ($day['lines'] ?? 0),
                'stores' => (int) ($day['stores'] ?? 0),
            ];
        }

        if ($byDate === []) {
            return ['last_date' => null, 'complete_through' => null, 'partial_days' => [], 'ratio' => $ratio, 'judged' => false];
        }

        ksort($byDate);
        $last = (string) array_key_last($byDate);
        $partial = [];
        $judged = false;

        for ($offset = 0; $offset < $lookback; $offset++) {
            $date = (new DateTimeImmutable($last))->modify('-'.$offset.' days')->format('Y-m-d');

            if (! isset($byDate[$date])) {
                continue;
            }

            $verdict = self::judge($date, $byDate, $ratio, $weeks);

            if ($verdict === null) {
                // Сравнить не с чем (мало прошлых недель): считать день неполным без оснований нельзя.
                return ['last_date' => $last, 'complete_through' => $date, 'partial_days' => $partial, 'ratio' => $ratio, 'judged' => $judged];
            }

            $judged = true;

            if ($verdict['complete']) {
                return ['last_date' => $last, 'complete_through' => $date, 'partial_days' => $partial, 'ratio' => $ratio, 'judged' => true];
            }

            $partial[] = [
                'date' => $date,
                'lines' => $byDate[$date]['lines'],
                'stores' => $byDate[$date]['stores'],
                'expected_lines' => $verdict['expected_lines'],
                'expected_stores' => $verdict['expected_stores'],
                'share' => $verdict['share'],
            ];
        }

        // Все проверяемые дни неполны: надёжной границы нет.
        return ['last_date' => $last, 'complete_through' => null, 'partial_days' => $partial, 'ratio' => $ratio, 'judged' => true];
    }

    /**
     * @param  array<string, array{lines: int, stores: int}>  $byDate
     * @return array{complete: bool, expected_lines: int, expected_stores: int, share: float}|null
     */
    private static function judge(string $date, array $byDate, float $ratio, int $weeks): ?array
    {
        $lines = [];
        $stores = [];

        for ($week = 1; $week <= $weeks; $week++) {
            $earlier = (new DateTimeImmutable($date))->modify('-'.($week * 7).' days')->format('Y-m-d');

            if (isset($byDate[$earlier])) {
                $lines[] = $byDate[$earlier]['lines'];
                $stores[] = $byDate[$earlier]['stores'];
            }
        }

        if (count($lines) < 2) {
            return null;
        }

        $expectedLines = (int) round(self::median($lines));
        $expectedStores = (int) round(self::median($stores));
        $today = $byDate[$date];

        $complete = $today['lines'] >= $ratio * $expectedLines && $today['stores'] >= $ratio * $expectedStores;

        return [
            'complete' => $complete,
            'expected_lines' => $expectedLines,
            'expected_stores' => $expectedStores,
            'share' => $expectedLines > 0 ? round($today['lines'] / $expectedLines, 4) : 1.0,
        ];
    }

    /**
     * @param  list<int>  $values
     */
    private static function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}

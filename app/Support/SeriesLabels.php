<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Подписи шагов ряда по-русски.
 *
 * Шаг определяется по всему ряду, а не по одной подписи: «2025-09-01» в ряду месяцев — это
 * «сентябрь 2025», в ряду дней — «01.09.2025». Одна подпись без ряда этого не говорит.
 */
final class SeriesLabels
{
    private const MONTHS = [
        1 => 'январь', 2 => 'февраль', 3 => 'март', 4 => 'апрель', 5 => 'май', 6 => 'июнь',
        7 => 'июль', 8 => 'август', 9 => 'сентябрь', 10 => 'октябрь', 11 => 'ноябрь', 12 => 'декабрь',
    ];

    /**
     * @param  array<int, mixed>  $series  все подписи ряда
     */
    public static function text(string $label, array $series): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $label, $m) !== 1) {
            return $label;
        }

        $parsed = [];

        foreach ($series as $item) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $item, $p) === 1) {
                $parsed[] = $p;
            }
        }

        if ($parsed === []) {
            return $label;
        }

        return match (true) {
            array_filter($parsed, static fn (array $p): bool => $p[2] !== '01' || $p[3] !== '01') === [] => $m[1],
            array_filter($parsed, static fn (array $p): bool => $p[3] !== '01') === [] => self::MONTHS[(int) $m[2]].' '.$m[1],
            default => $m[3].'.'.$m[2].'.'.$m[1],
        };
    }
}

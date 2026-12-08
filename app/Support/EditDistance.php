<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Расстояние Дамерау — Левенштейна по символам: перестановка соседних букв («нобярь») — одна правка.
 *
 * Встроенный levenshtein() считает байты, и в кириллице каждая буква — два байта.
 */
final class EditDistance
{
    public static function between(string $a, string $b): int
    {
        $left = mb_str_split($a);
        $right = mb_str_split($b);
        $rows = count($left);
        $columns = count($right);
        $d = [];

        for ($i = 0; $i <= $rows; $i++) {
            $d[$i][0] = $i;
        }

        for ($j = 0; $j <= $columns; $j++) {
            $d[0][$j] = $j;
        }

        for ($i = 1; $i <= $rows; $i++) {
            for ($j = 1; $j <= $columns; $j++) {
                $cost = $left[$i - 1] === $right[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);

                if ($i > 1 && $j > 1 && $left[$i - 1] === $right[$j - 2] && $left[$i - 2] === $right[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $d[$rows][$columns];
    }
}

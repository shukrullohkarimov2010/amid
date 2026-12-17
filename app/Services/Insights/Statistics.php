<?php

declare(strict_types=1);

namespace App\Services\Insights;

/**
 * Статистика движка причин: отличить изменение от обычного разброса.
 *
 * Две суммы за два периода всегда различаются; «причину» можно назвать у любого шума. Поэтому группа (магазин,
 * категория) называется причиной только если её суточный ряд за период отличается от ряда базы сильнее случайного
 * разброса. Здесь — t-статистика по суточным рядам (парная, если дни периодов одного дня недели; иначе Уэлча),
 * критическое значение с поправкой на число проверяемых групп и робастное сравнение с остальными группами.
 *
 * Всё считается без внешних пакетов: таблиц распределения нет, критическое значение — разложение Корниша — Фишера,
 * точное до долей процента при числе степеней свободы от четырёх.
 */
final class Statistics
{
    /** Меньше стольких степеней свободы критическое значение не определяется: вывод по такому числу дней не делается. */
    public const MIN_DEGREES_OF_FREEDOM = 3;

    /** Предел t при нулевом разбросе разностей: постоянное ненулевое смещение — «бесконечно значимо». */
    private const T_CAP = 1000.0;

    /**
     * @param  list<float>  $values
     */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        $sorted = array_values($values);
        sort($sorted);
        $count = count($sorted);
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? (float) $sorted[$middle] : ((float) $sorted[$middle - 1] + (float) $sorted[$middle]) / 2;
    }

    /**
     * Медиана абсолютных отклонений от медианы (MAD).
     *
     * @param  list<float>  $values
     */
    public static function medianAbsoluteDeviation(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        $median = self::median($values);

        return self::median(array_map(static fn (float $value): float => abs($value - $median), $values));
    }

    /**
     * Модифицированная z-оценка Иглевича — Хоаглина: насколько значение отличается от остальных, робастно к выбросам.
     *
     * @param  float  $spreadFloor  нижняя граница разброса: при одинаковых значениях у всех MAD = 0, и оценка была бы бесконечной
     */
    public static function modifiedZ(float $value, float $median, float $mad, float $spreadFloor): float
    {
        $spread = max($mad, $spreadFloor);

        return $spread <= 0.0 ? 0.0 : 0.6745 * ($value - $median) / $spread;
    }

    /**
     * Сравнение суточных рядов периода и базы.
     *
     * Парное, когда ряды одной длины и день к дню приходится на один день недели (сдвиг базы кратен семи): недельная
     * сезонность и общие для всех дней события сокращаются в разности. Иначе — Уэлча.
     *
     * @param  list<float>  $current
     * @param  list<float>  $basis
     * @return array{t: float, df: float, mean_difference: float, standard_error: float, paired: bool, days: int}
     */
    public static function compareSeries(array $current, array $basis, bool $paired): array
    {
        $current = array_values($current);
        $basis = array_values($basis);
        $paired = $paired && count($current) === count($basis);

        if ($paired) {
            $differences = [];

            foreach ($current as $index => $value) {
                $differences[] = $value - $basis[$index];
            }

            $count = count($differences);
            $mean = $count === 0 ? 0.0 : array_sum($differences) / $count;
            $deviation = self::deviation($differences);
            $error = $count === 0 ? 0.0 : $deviation / sqrt($count);

            return [
                't' => self::ratio($mean, $error),
                'df' => (float) max(0, $count - 1),
                'mean_difference' => $mean,
                'standard_error' => $error,
                'paired' => true,
                'days' => $count,
            ];
        }

        $currentCount = count($current);
        $basisCount = count($basis);
        $mean = ($currentCount === 0 ? 0.0 : array_sum($current) / $currentCount) - ($basisCount === 0 ? 0.0 : array_sum($basis) / $basisCount);
        $currentPart = $currentCount === 0 ? 0.0 : self::deviation($current) ** 2 / $currentCount;
        $basisPart = $basisCount === 0 ? 0.0 : self::deviation($basis) ** 2 / $basisCount;
        $error = sqrt($currentPart + $basisPart);

        $denominator = ($currentCount > 1 ? $currentPart ** 2 / ($currentCount - 1) : 0.0) + ($basisCount > 1 ? $basisPart ** 2 / ($basisCount - 1) : 0.0);
        $df = $denominator > 0.0 ? ($currentPart + $basisPart) ** 2 / $denominator : (float) max(0, min($currentCount, $basisCount) - 1);

        return [
            't' => self::ratio($mean, $error),
            'df' => $df,
            'mean_difference' => $mean,
            'standard_error' => $error,
            'paired' => false,
            'days' => min($currentCount, $basisCount),
        ];
    }

    /**
     * Критическое значение |t| (двустороннее) при вероятности ошибки alpha и числе степеней свободы df.
     *
     * Меньше MIN_DEGREES_OF_FREEDOM — бесконечность: значимость такого ряда не устанавливается.
     */
    public static function criticalT(float $alpha, float $df): float
    {
        if ($df < self::MIN_DEGREES_OF_FREEDOM) {
            return INF;
        }

        $alpha = min(0.5, max(1.0e-9, $alpha));
        $z = self::inverseNormal(1.0 - $alpha / 2);

        $g1 = ($z ** 3 + $z) / 4;
        $g2 = (5 * $z ** 5 + 16 * $z ** 3 + 3 * $z) / 96;
        $g3 = (3 * $z ** 7 + 19 * $z ** 5 + 17 * $z ** 3 - 15 * $z) / 384;

        return $z + $g1 / $df + $g2 / $df ** 2 + $g3 / $df ** 3;
    }

    /**
     * Обратная функция стандартного нормального распределения (алгоритм Эклама).
     */
    public static function inverseNormal(float $probability): float
    {
        $p = min(1.0 - 1.0e-12, max(1.0e-12, $probability));

        $a = [-3.969683028665376e+01, 2.209460984245205e+02, -2.759285104469687e+02, 1.383577518672690e+02, -3.066479806614716e+01, 2.506628277459239e+00];
        $b = [-5.447609879822406e+01, 1.615858368580409e+02, -1.556989798598866e+02, 6.680131188771972e+01, -1.328068155288572e+01];
        $c = [-7.784894002430293e-03, -3.223964580411365e-01, -2.400758277161838e+00, -2.549732539343734e+00, 4.374664141464968e+00, 2.938163982698783e+00];
        $d = [7.784695709041462e-03, 3.224671290700398e-01, 2.445134137142996e+00, 3.754408661907416e+00];
        $low = 0.02425;

        if ($p < $low) {
            $q = sqrt(-2 * log($p));

            return ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }

        if ($p > 1 - $low) {
            $q = sqrt(-2 * log(1 - $p));

            return -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }

        $q = $p - 0.5;
        $r = $q * $q;

        return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q
            / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
    }

    /**
     * Несмещённое стандартное отклонение (делитель n − 1); для менее чем двух значений — 0.
     *
     * @param  list<float>  $values
     */
    private static function deviation(array $values): float
    {
        $count = count($values);

        if ($count < 2) {
            return 0.0;
        }

        $mean = array_sum($values) / $count;
        $sum = 0.0;

        foreach ($values as $value) {
            $sum += ($value - $mean) ** 2;
        }

        return sqrt($sum / ($count - 1));
    }

    private static function ratio(float $mean, float $error): float
    {
        if ($error <= 0.0) {
            return abs($mean) < 1.0e-9 ? 0.0 : ($mean > 0 ? self::T_CAP : -self::T_CAP);
        }

        return max(-self::T_CAP, min(self::T_CAP, $mean / $error));
    }
}

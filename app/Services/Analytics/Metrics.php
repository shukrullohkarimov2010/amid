<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Производные показатели: доли, приросты, статистика.
 *
 * Вся арифметика ответа считается здесь, а не языковой моделью.
 * Модель складывает числа с ошибками и не отличает «рост в 40 раз»
 * от «роста с нуля», поэтому единственное её дело — описать словами
 * уже посчитанные значения.
 *
 * Отдельное правило: там, где показатель математически не определён,
 * возвращается null, а не 0 и не бесконечность. null отображается
 * агентом как «рассчитать невозможно», тогда как 0 был бы враньём.
 */
final class Metrics
{
    /**
     * Доля части от целого в процентах.
     */
    public static function share(float $part, float $total): ?float
    {
        if ($total == 0.0) {
            return null;
        }

        return self::round(100 * $part / $total, 2);
    }

    /**
     * Прирост в процентах относительно базы.
     *
     * При нулевой базе прирост не определён: «рост на 100%» с нуля
     * математически бессмыслен, и такие цифры особенно охотно
     * попадают в выводы вида «выручка выросла в бесконечность раз».
     */
    public static function growth(float $current, float $previous): ?float
    {
        if ($previous == 0.0) {
            return null;
        }

        return self::round(100 * ($current - $previous) / abs($previous), 2);
    }

    /**
     * Абсолютное изменение.
     */
    public static function delta(float $current, float $previous): float
    {
        return self::round($current - $previous, 2);
    }

    /**
     * Среднее арифметическое.
     *
     * @param  list<float>  $values
     */
    public static function mean(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        return self::round(array_sum($values) / count($values), 4);
    }

    /**
     * Стандартное отклонение выборки (несмещённая оценка, делитель n-1).
     *
     * Для одного наблюдения не определено — по одной точке разброс
     * оценить нельзя, и подставлять сюда ноль означало бы объявить
     * любое следующее значение аномалией.
     *
     * @param  list<float>  $values
     */
    public static function standardDeviation(array $values): ?float
    {
        $count = count($values);

        if ($count < 2) {
            return null;
        }

        $mean = array_sum($values) / $count;
        $sum = 0.0;

        foreach ($values as $value) {
            $sum += ($value - $mean) ** 2;
        }

        return self::round(sqrt($sum / ($count - 1)), 6);
    }

    /**
     * Коэффициент вариации в процентах — мера нестабильности ряда.
     * Используется в XYZ-анализе.
     *
     * @param  list<float>  $values
     */
    public static function coefficientOfVariation(array $values): ?float
    {
        $mean = self::mean($values);
        $deviation = self::standardDeviation($values);

        if ($mean === null || $deviation === null || $mean == 0.0) {
            return null;
        }

        return self::round(100 * $deviation / abs($mean), 2);
    }

    /**
     * Линейный тренд методом наименьших квадратов.
     *
     * Возвращает наклон (изменение показателя за один шаг ряда)
     * и точку пересечения. Прогноз намеренно не строится: экстраполяция
     * по продажам без учёта сезонности вводит в заблуждение,
     * а агент обязан опираться на факты, а не на догадки.
     *
     * @param  list<float>  $values
     * @return array{slope: float, intercept: float}|null
     */
    public static function linearTrend(array $values): ?array
    {
        $count = count($values);

        if ($count < 2) {
            return null;
        }

        $sumX = 0.0;
        $sumY = 0.0;
        $sumXy = 0.0;
        $sumXx = 0.0;

        foreach (array_values($values) as $index => $value) {
            $sumX += $index;
            $sumY += $value;
            $sumXy += $index * $value;
            $sumXx += $index * $index;
        }

        $denominator = ($count * $sumXx) - ($sumX * $sumX);

        if ($denominator == 0.0) {
            return null;
        }

        $slope = (($count * $sumXy) - ($sumX * $sumY)) / $denominator;

        return [
            'slope' => self::round($slope, 4),
            'intercept' => self::round(($sumY - ($slope * $sumX)) / $count, 4),
        ];
    }

    /**
     * Скользящее среднее.
     *
     * Точки, для которых окно неполное, получают null: сглаженное
     * значение по трём дням из семи — это не то же самое, что недельное
     * среднее, и выдавать его за него нельзя.
     *
     * @param  list<float>  $values
     * @return list<float|null>
     */
    public static function movingAverage(array $values, int $window): array
    {
        if ($window < 2) {
            return array_map(static fn (float $value): float => self::round($value, 2), $values);
        }

        $result = [];

        foreach (array_values($values) as $index => $ignored) {
            if ($index + 1 < $window) {
                $result[] = null;

                continue;
            }

            $slice = array_slice($values, $index + 1 - $window, $window);
            $result[] = self::round(array_sum($slice) / $window, 2);
        }

        return $result;
    }

    /**
     * Какую долю разброса значений объясняет разбиение на группы.
     *
     * Однофакторная дисперсионная модель: общая сумма квадратов
     * раскладывается на межгрупповую и внутригрупповую. Отношение первой
     * к общей — это η² («эта-квадрат»), доля объяснённого разброса.
     *
     * Нужна для ответа на вопрос «на что покупатель смотрит в первую
     * очередь»: если разбиение по объёму объясняет 40% разброса продаж,
     * а по вкусу 5%, различие между этими признаками уже не предмет
     * рассуждения, а измеренная величина. Без такой меры модель начинает
     * «объяснять» разницу, которой в данных нет.
     *
     * Вместе с η² возвращается ω² («омега-квадрат») — та же величина
     * с поправкой на число групп. Поправка принципиальна: η² механически
     * растёт при дроблении на мелкие группы, и признак с двадцатью
     * значениями по два товара всегда выглядел бы важнее признака
     * с двумя значениями по сто. ω² может уйти в минус — это означает
     * «связи не обнаружено», и такое значение обрезается нулём.
     *
     * @param  array<string, list<float>>  $groups  значения, разложенные по группам
     * @return array{eta_squared: float, omega_squared: float, groups: int, observations: int}|null
     */
    public static function varianceExplained(array $groups): ?array
    {
        $values = [];

        foreach ($groups as $groupValues) {
            foreach ($groupValues as $value) {
                $values[] = $value;
            }
        }

        $count = count($values);
        $groupCount = count(array_filter($groups, static fn (array $g): bool => $g !== []));

        // Одна группа не объясняет ничего, а по числу наблюдений, равному
        // числу групп, разброс внутри групп не оценивается вовсе.
        if ($groupCount < 2 || $count <= $groupCount) {
            return null;
        }

        $grandMean = array_sum($values) / $count;
        $totalSumOfSquares = 0.0;

        foreach ($values as $value) {
            $totalSumOfSquares += ($value - $grandMean) ** 2;
        }

        if ($totalSumOfSquares == 0.0) {
            // Все значения совпадают: объяснять нечего, и делить не на что.
            return null;
        }

        $betweenSumOfSquares = 0.0;

        foreach ($groups as $groupValues) {
            if ($groupValues === []) {
                continue;
            }

            $groupMean = array_sum($groupValues) / count($groupValues);
            $betweenSumOfSquares += count($groupValues) * (($groupMean - $grandMean) ** 2);
        }

        $withinMeanSquare = ($totalSumOfSquares - $betweenSumOfSquares) / ($count - $groupCount);

        $omega = ($betweenSumOfSquares - ($groupCount - 1) * $withinMeanSquare)
            / ($totalSumOfSquares + $withinMeanSquare);

        return [
            'eta_squared' => self::round(100 * $betweenSumOfSquares / $totalSumOfSquares, 2),
            'omega_squared' => self::round(100 * max(0.0, $omega), 2),
            'groups' => $groupCount,
            'observations' => $count,
        ];
    }

    /**
     * Квантиль с линейной интерполяцией между соседними значениями.
     *
     * Тот же способ, что у PERCENTILE.INC в электронных таблицах: читатель,
     * который сверит квартили на своём листе, получит те же числа.
     *
     * @param  list<float>  $values
     * @param  float  $fraction  доля от 0 до 1
     */
    public static function percentile(array $values, float $fraction): ?float
    {
        if ($values === [] || $fraction < 0.0 || $fraction > 1.0) {
            return null;
        }

        $sorted = array_map(static fn (mixed $value): float => (float) $value, array_values($values));
        sort($sorted);

        $position = $fraction * (count($sorted) - 1);
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        return self::round($sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($position - $lower), 4);
    }

    /**
     * Коэффициент корреляции Пирсона.
     *
     * Постоянный ряд не имеет разброса, и корреляция с ним не определена:
     * null, а не ноль — ноль означал бы «связи нет», а не «сказать нечего».
     *
     * @param  list<float>  $x
     * @param  list<float>  $y
     */
    public static function correlation(array $x, array $y): ?float
    {
        $count = count($x);

        if ($count < 3 || $count !== count($y)) {
            return null;
        }

        $meanX = array_sum($x) / $count;
        $meanY = array_sum($y) / $count;
        $covariance = 0.0;
        $varianceX = 0.0;
        $varianceY = 0.0;

        foreach (array_values($x) as $index => $value) {
            $dx = $value - $meanX;
            $dy = $y[$index] - $meanY;
            $covariance += $dx * $dy;
            $varianceX += $dx * $dx;
            $varianceY += $dy * $dy;
        }

        if ($varianceX == 0.0 || $varianceY == 0.0) {
            return null;
        }

        return self::round($covariance / sqrt($varianceX * $varianceY), 2);
    }

    /**
     * Z-оценка: на сколько стандартных отклонений значение отстоит
     * от среднего. Основа поиска аномалий.
     */
    public static function zScore(float $value, float $mean, float $standardDeviation): ?float
    {
        if ($standardDeviation == 0.0) {
            return null;
        }

        return self::round(($value - $mean) / $standardDeviation, 2);
    }

    /**
     * Округление с защитой от -0.0 и нечисловых значений,
     * которые ломают JSON-сериализацию результата инструмента.
     */
    public static function round(float $value, int $precision = 2): float
    {
        if (! is_finite($value)) {
            return 0.0;
        }

        $rounded = round($value, $precision);

        return $rounded == 0.0 ? 0.0 : $rounded;
    }
}

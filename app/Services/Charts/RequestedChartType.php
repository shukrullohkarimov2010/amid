<?php

declare(strict_types=1);

namespace App\Services\Charts;

/**
 * Тип графика, названный пользователем в вопросе, и можно ли его честно нарисовать на этих данных.
 *
 * Прежде просьба «круговой диаграммой» не читалась вовсе: рисовались горизонтальные столбцы,
 * а текст ответа утверждал «показана на круговой диаграмме». Теперь тип из вопроса применяется,
 * если данные его выдерживают, а если нет — ответ говорит, какой тип выбран и почему.
 */
final class RequestedChartType
{
    /**
     * Больше шести долей в круге неразличимы.
     *
     * Единственное место предела: выбор типа в ChartSpecBuilder и просьба из вопроса читают его здесь, а меню форм
     * на клиенте берёт его из `max_slices` виджета, которое ставит WidgetBuilder.
     */
    public const MAX_SLICES = 6;

    /** Семейства типов: «столбчатая» — это и вертикальные, и горизонтальные, и сгруппированные столбцы. */
    private const FAMILIES = [
        'pie' => ['pie'],
        'doughnut' => ['doughnut'],
        'polar-area' => ['polar-area'],
        'line' => ['line', 'area', 'stepped'],
        'bar' => ['bar', 'hbar', 'grouped-bar', 'stacked-bar', 'mixed-bar-line'],
    ];

    private const NAMES = [
        'pie' => 'круговая диаграмма',
        'doughnut' => 'кольцевая диаграмма',
        'polar-area' => 'полярная диаграмма',
        'line' => 'линейный график',
        'bar' => 'столбчатая диаграмма',
        'hbar' => 'горизонтальные столбцы',
        'grouped-bar' => 'сгруппированные столбцы',
        'stacked-bar' => 'столбцы с накоплением',
        'area' => 'график-область',
        'stepped' => 'ступенчатый график',
        'mixed-bar-line' => 'столбцы и линия',
    ];

    /**
     * @return 'pie'|'doughnut'|'polar-area'|'line'|'bar'|'hbar'|null
     */
    public static function fromQuestion(?string $question): ?string
    {
        if ($question === null || trim($question) === '') {
            return null;
        }

        $q = mb_strtolower($question);

        return match (true) {
            preg_match('/кольцев|пончик|бублик|donut|doughnut/u', $q) === 1 => 'doughnut',
            preg_match('/кругов|пирог|pie\b/u', $q) === 1 => 'pie',
            preg_match('/полярн/u', $q) === 1 => 'polar-area',
            preg_match('/горизонтальн\p{L}*\s+(?:столб|диаграмм|график|гистограмм)/u', $q) === 1 => 'hbar',
            preg_match('/линейн\p{L}*\s+(?:диаграмм|график)|в\s+виде\s+линии|линией/u', $q) === 1 => 'line',
            preg_match('/столбч|столбц|гистограмм|столбиков/u', $q) === 1 => 'bar',
            default => null,
        };
    }

    public static function nameOf(string $type): string
    {
        return self::NAMES[$type] ?? $type;
    }

    /** Относится ли фактический тип виджета к тому же семейству, что и запрошенный. */
    public static function satisfies(string $requested, string $actual): bool
    {
        if ($requested === 'hbar') {
            return $actual === 'hbar';
        }

        return in_array($actual, self::FAMILIES[$requested] ?? [$requested], true);
    }

    /** Тип виджета — график, а не карточка или таблица. */
    public static function isChart(string $type): bool
    {
        foreach (self::FAMILIES as $members) {
            if (in_array($type, $members, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Почему запрошенный тип нельзя нарисовать на этих данных, — либо null, если можно.
     *
     * @param  array<int, string>  $labels
     * @param  list<array<string, mixed>>  $datasets
     */
    public static function unfitReason(string $requested, array $labels, array $datasets, bool $labelIsTime): ?string
    {
        $points = count($labels);

        if (in_array($requested, ['pie', 'doughnut', 'polar-area'], true)) {
            if ($labelIsTime) {
                return 'это даты, а доля дня в периоде не показатель';
            }

            if ($points < 2) {
                return 'для круга нужно хотя бы две части';
            }

            if ($points > self::MAX_SLICES) {
                return sprintf('частей %d, а в круге больше %d неразличимы', $points, self::MAX_SLICES);
            }

            foreach ($datasets as $dataset) {
                foreach ($dataset['data'] ?? [] as $value) {
                    if ((float) $value < 0) {
                        return 'есть отрицательные значения, а доля не бывает отрицательной';
                    }
                }
            }

            return null;
        }

        if ($requested === 'line' && ! $labelIsTime) {
            return 'линия показывает изменение во времени, а здесь категории';
        }

        return null;
    }
}

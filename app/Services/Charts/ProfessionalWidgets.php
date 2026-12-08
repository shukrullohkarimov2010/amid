<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\Services\Analytics\Metrics;
use App\Support\Measures;
use App\Support\SeriesLabels;

/**
 * Профессиональные аналитические виджеты панели.
 *
 * Дополняют {@see InsightWidgets}: тот отвечает «как распределено» и «что
 * выбивается», этот — «против чего сравнивать», «куда идёт ряд» и «насколько
 * неравномерно». Набор подбирается по форме данных: для категорий одни
 * виджеты, для ряда во времени другие, и виджет, которому не хватает
 * наблюдений, не строится вовсе.
 *
 * Правила те же, что у соседа, и они не декоративные.
 *
 * Любое число считается здесь, в PHP, и уезжает в браузер готовым. Клиент
 * рисует и ничего не вычисляет: нарисованное число убедительнее любой фразы,
 * и появиться без проверки происхождения оно не вправе.
 *
 * Ничего не предсказывается. Линия тренда описывает то, что было, а не то,
 * что будет: экстраполяция продаж без учёта сезонности — это догадка,
 * оформленная как расчёт.
 *
 * Вывод о причинах не делается. Корреляция, отклонение и выброс сообщают
 * положение чисел друг относительно друга; «почему» — вопрос к данным.
 */
final class ProfessionalWidgets
{
    /** Ниже этого числа позиций сравнение со средним ничего не сообщает. */
    private const MIN_ITEMS_FOR_BENCHMARK = 5;

    /** Квартили по горстке значений — угадывание границ, а не измерение. */
    private const MIN_ITEMS_FOR_BOXPLOT = 8;

    /** Сколько позиций показывает сравнение со средним. */
    private const MAX_BENCHMARK_ITEMS = 8;

    /** Сколько позиций (верх и низ) показывает диаграмма отклонений. */
    private const MAX_DEVIATION_ITEMS = 10;

    /** Точек на кривой Лоренца: дальше линия не становится точнее. */
    private const MAX_LORENZ_POINTS = 40;

    /** Сколько ступеней разложения итога стоит до «Прочего». */
    private const MAX_WATERFALL_STEPS = 6;

    /** Границы групп A и B по накопленной доле, как у правила Парето. */
    private const ABC_A = 80.0;

    private const ABC_B = 95.0;

    /** Ряд короче этого не даёт ни сглаживания, ни тренда. */
    private const MIN_POINTS_FOR_SMOOTHING = 8;

    private const MIN_POINTS_FOR_TREND = 6;

    private const MIN_POINTS_FOR_GROWTH = 4;

    /** Меньше двух недель по дням — недельный ритм не отличить от случайности. */
    private const MIN_DAYS_FOR_WEEKDAYS = 14;

    /** Сколько показателей помещается в матрицу связей. */
    private const MAX_CORRELATION_MEASURES = 5;

    /** Сколько последних шагов показывают столбцы прироста. */
    private const MAX_GROWTH_BARS = 24;

    private const WEEKDAYS = ['Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];

    /**
     * Виджеты, которые выдерживают данный срез.
     *
     * @param  array<string, mixed>  $chart  описание графика от ChartSpecBuilder
     * @return list<array<string, mixed>>
     */
    public function build(array $chart, ?string $leading): array
    {
        if ($leading === null) {
            return [];
        }

        $values = $this->valuesOf($chart, $leading);

        if ($values === []) {
            return [];
        }

        $labels = array_map(static fn (mixed $label): string => (string) $label, $chart['labels']);
        $isTime = ($chart['label_is_time'] ?? false) === true;
        $additive = Measures::isAdditive($leading);
        $unit = Measures::isMoney($leading) ? 'money' : 'count';
        $title = Measures::title($leading);

        // Сравнения идут только по полным шагам ряда. Первый месяц окна «последний год» начинается
        // не первого числа, последний обрывается на дате выгрузки: «худший период» и «рост на 1 400 %»
        // по ним — число дней, а не продажи. На накопленном итоге и графике они остаются.
        $partial = $isTime ? array_values(array_filter((array) ($chart['partial_labels'] ?? []), 'is_string')) : [];
        $comparable = array_keys(array_filter($labels, static fn (string $label): bool => ! in_array($label, $partial, true)));
        $cLabels = $partial === [] ? $labels : array_values(array_intersect_key($labels, array_flip($comparable)));
        $cValues = $partial === [] ? $values : array_values(array_intersect_key($values, array_flip($comparable)));
        $withNote = static fn (?array $widget): ?array => $widget !== null && $partial !== []
            ? $widget + ['partial_note' => 'Неполные периоды не участвуют в сравнении: '.implode(', ', array_map(static fn (string $label): string => SeriesLabels::text($label, $labels), $partial)).' — в них не весь период.']
            : $widget;

        $common = [
            $this->statSummary($isTime ? $cLabels : $labels, $isTime ? $cValues : $values, $title, $unit, $additive),
            $this->correlation($chart),
        ];

        $specific = $isTime
            ? [
                $withNote($this->momentum($cLabels, $cValues, $title, $unit)),
                $withNote($this->extremes($cLabels, $cValues, $title, $unit)),
                $withNote($this->trendLine($cLabels, $cValues, $title, $unit)),
                $withNote($this->movingAverage($cLabels, $cValues, $title, $unit)),
                $withNote($this->growthBars($cLabels, $cValues, $title)),
                $additive ? $this->cumulative($labels, $values, $title, $unit) : null,
                // Средняя цена по дням недели — не показатель: цена не зависит от дня.
                $additive ? $this->weekdayProfile($labels, $values, $title, $unit) : null,
            ]
            : [
                $this->bullet($labels, $values, $title, $unit),
                $this->divergingBars($labels, $values, $title, $unit),
                $this->boxplot($labels, $values, $title, $unit),
                $additive ? $this->abcClasses($labels, $values, $title, $unit) : null,
                $additive ? $this->contributionWaterfall($labels, $values, $title, $unit) : null,
                $additive ? $this->lorenz($values, $title) : null,
            ];

        return array_values(array_filter([...$common, ...$specific]));
    }

    /**
     * Сводка: восемь чисел, которыми описывается любой ряд.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function statSummary(array $labels, array $values, string $title, string $unit, bool $additive): ?array
    {
        if (count($values) < 3) {
            return null;
        }

        $min = min($values);
        $max = max($values);

        return [
            'type' => 'stat-summary',
            'title' => 'Сводка: '.$title,
            'unit' => $unit,
            'count' => count($values),
            // Сумма цен — не показатель: складываются только накапливаемые величины.
            'sum' => $additive ? Metrics::round(array_sum($values), 2) : null,
            'mean' => $this->mean($values),
            'median' => $this->median($values),
            'min' => Metrics::round($min, 2),
            'max' => Metrics::round($max, 2),
            'min_label' => $labels[array_search($min, $values, true)] ?? '',
            'max_label' => $labels[array_search($max, $values, true)] ?? '',
            'deviation' => $this->rounded(Metrics::standardDeviation($values)),
            'variation_percent' => Metrics::coefficientOfVariation($values),
        ];
    }

    /**
     * Матрица связей: коэффициент Пирсона для каждой пары показателей.
     *
     * Показатели без разброса в матрицу не попадают — связь с постоянным
     * рядом не определена. Ранг тоже: это порядковый номер строки, а не
     * величина.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>|null
     */
    private function correlation(array $chart): ?array
    {
        if (count($chart['labels']) < 6) {
            return null;
        }

        $measures = [];

        foreach ($chart['datasets'] as $dataset) {
            if (in_array($dataset['label'], ['rank', 'position'], true)) {
                continue;
            }

            $data = array_map(static fn (mixed $value): float => (float) $value, $dataset['data']);

            if (Metrics::standardDeviation($data) === null || (float) Metrics::standardDeviation($data) === 0.0) {
                continue;
            }

            // Показатель, выраженный через уже взятый (отклонение от среднего,
            // отклонение в процентах, z-оценка), связан с ним на 1 по построению.
            // В матрице это ряд единиц, который читается как «всё связано со всем».
            if ($this->duplicatesAny($data, $measures)) {
                continue;
            }

            $measures[] = ['title' => Measures::title((string) $dataset['label']), 'data' => $data];

            if (count($measures) === self::MAX_CORRELATION_MEASURES) {
                break;
            }
        }

        if (count($measures) < 2) {
            return null;
        }

        $rows = [];
        $strongest = null;

        foreach ($measures as $i => $row) {
            $cells = [];

            foreach ($measures as $j => $column) {
                $r = $i === $j ? 1.0 : Metrics::correlation($row['data'], $column['data']);
                $cells[] = $r;

                if ($i < $j && $r !== null && ($strongest === null || abs($r) > abs($strongest['r']))) {
                    $strongest = ['a' => $row['title'], 'b' => $column['title'], 'r' => $r];
                }
            }

            $rows[] = $cells;
        }

        return [
            'type' => 'correlation',
            'title' => 'Связь показателей',
            'measures' => array_column($measures, 'title'),
            'matrix' => $rows,
            'strongest' => $strongest,
            'observations' => count($chart['labels']),
        ];
    }

    /**
     * Сравнение со средним и медианой: лидеры против «обычного» значения.
     *
     * Столбец без ориентира — просто длина; рядом со средним он становится
     * ответом на вопрос «а это много или мало».
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function bullet(array $labels, array $values, string $title, string $unit): ?array
    {
        if (count($values) < self::MIN_ITEMS_FOR_BENCHMARK || min($values) < 0 || max($values) <= 0) {
            return null;
        }

        $items = array_map(
            static fn (array $pair): array => ['label' => $pair[0], 'value' => Metrics::round($pair[1], 2)],
            array_slice($this->sortedPairs($labels, $values), 0, self::MAX_BENCHMARK_ITEMS),
        );

        return [
            'type' => 'bullet',
            'title' => 'Против среднего: '.$title,
            'unit' => $unit,
            'items' => $items,
            'mean' => $this->mean($values),
            'median' => $this->median($values),
            'items_count' => count($values),
        ];
    }

    /**
     * Отклонение от среднего в процентах: кто выше «обычного», а кто ниже.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function divergingBars(array $labels, array $values, string $title, string $unit): ?array
    {
        $mean = $this->mean($values);

        if (count($values) < 6 || $mean === null || $mean <= 0 || min($values) < 0) {
            return null;
        }

        $pairs = $this->sortedPairs($labels, $values);
        $half = intdiv(self::MAX_DEVIATION_ITEMS, 2);

        $shown = count($pairs) > self::MAX_DEVIATION_ITEMS
            ? [...array_slice($pairs, 0, $half), ...array_slice($pairs, -$half)]
            : $pairs;

        return [
            'type' => 'diverging-bar',
            'title' => 'Отклонение от среднего: '.$title,
            'unit' => $unit,
            'mean' => $mean,
            'items' => array_map(static fn (array $pair): array => [
                'label' => $pair[0],
                'value' => Metrics::round($pair[1], 2),
                'deviation_percent' => Metrics::growth($pair[1], $mean),
            ], $shown),
            'items_count' => count($values),
            'truncated' => count($pairs) > self::MAX_DEVIATION_ITEMS,
        ];
    }

    /**
     * «Ящик с усами»: квартили, границы обычного и то, что за ними.
     *
     * Границы усов — по правилу 1,5 межквартильного размаха. В отличие от
     * правила двух сигм оно не сдвигается самими выбросами: один гигант
     * не увеличивает «обычный» разброс настолько, чтобы спрятать себя.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function boxplot(array $labels, array $values, string $title, string $unit): ?array
    {
        if (count($values) < self::MIN_ITEMS_FOR_BOXPLOT) {
            return null;
        }

        $q1 = $this->rounded(Metrics::percentile($values, 0.25));
        $q3 = $this->rounded(Metrics::percentile($values, 0.75));

        if ($q1 === null || $q3 === null || $q3 <= $q1) {
            return null;
        }

        $range = $q3 - $q1;
        $lowFence = $q1 - 1.5 * $range;
        $highFence = $q3 + 1.5 * $range;

        $inside = array_values(array_filter(
            $values,
            static fn (float $value): bool => $value >= $lowFence && $value <= $highFence,
        ));

        $outside = [];

        foreach ($values as $index => $value) {
            if ($value < $lowFence || $value > $highFence) {
                $outside[] = ['label' => $labels[$index] ?? '', 'value' => Metrics::round($value, 2)];
            }
        }

        usort($outside, static fn (array $a, array $b): int => abs($b['value'] - $q3) <=> abs($a['value'] - $q3));

        return [
            'type' => 'boxplot',
            'title' => 'Разброс значений: '.$title,
            'unit' => $unit,
            'min' => Metrics::round(min($values), 2),
            'max' => Metrics::round(max($values), 2),
            'q1' => $q1,
            'median' => $this->median($values),
            'q3' => $q3,
            'whisker_low' => Metrics::round(min($inside), 2),
            'whisker_high' => Metrics::round(max($inside), 2),
            'outliers' => array_slice($outside, 0, 8),
            'outliers_count' => count($outside),
            'observations' => count($values),
        ];
    }

    /**
     * ABC-классы: сколько позиций в каждой группе и какую долю итога она даёт.
     *
     * Границы те же, что у правила Парето — 80 и 95 % накопленной доли,
     * — чтобы две карточки одной панели не расходились в том, где кончается
     * группа A.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function abcClasses(array $labels, array $values, string $title, string $unit): ?array
    {
        $positive = array_values(array_filter($values, static fn (float $value): bool => $value > 0));
        $total = array_sum($positive);

        if (count($positive) < self::MIN_ITEMS_FOR_BENCHMARK || $total <= 0) {
            return null;
        }

        rsort($positive);

        $buckets = ['A' => [], 'B' => [], 'C' => []];
        $running = 0.0;
        $current = 'A';

        foreach ($positive as $value) {
            $buckets[$current][] = $value;
            $running += $value;
            $cumulative = 100 * $running / $total;

            if ($current === 'A' && $cumulative >= self::ABC_A) {
                $current = 'B';
            } elseif ($current === 'B' && $cumulative >= self::ABC_B) {
                $current = 'C';
            }
        }

        $classes = [];

        foreach ($buckets as $name => $group) {
            if ($group === []) {
                continue;
            }

            $classes[] = [
                'class' => $name,
                'items' => count($group),
                'items_percent' => Metrics::share((float) count($group), (float) count($positive)),
                'share_percent' => Metrics::share(array_sum($group), $total),
                'value' => Metrics::round(array_sum($group), 2),
            ];
        }

        return [
            'type' => 'abc-classes',
            'title' => 'ABC-классы: '.$title,
            'unit' => $unit,
            'classes' => $classes,
            'items_count' => count($positive),
            'total' => Metrics::round($total, 2),
            'threshold_a' => self::ABC_A,
            'threshold_b' => self::ABC_B,
        ];
    }

    /**
     * Водопад: из каких позиций набирается итог.
     *
     * Каждая ступень начинается там, где закончилась предыдущая, и последняя
     * упирается в итог: читатель видит не только долю позиции, но и то,
     * сколько уже набрано без неё.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function contributionWaterfall(array $labels, array $values, string $title, string $unit): ?array
    {
        $pairs = array_values(array_filter(
            $this->sortedPairs($labels, $values),
            static fn (array $pair): bool => $pair[1] > 0,
        ));

        if (count($pairs) < 4) {
            return null;
        }

        $head = array_slice($pairs, 0, self::MAX_WATERFALL_STEPS);
        $tail = array_slice($pairs, self::MAX_WATERFALL_STEPS);
        $steps = [];
        $running = 0.0;

        foreach ($head as $pair) {
            $steps[] = ['label' => $pair[0], 'value' => $pair[1]];
        }

        if ($tail !== []) {
            $steps[] = [
                'label' => sprintf('Прочее (%d)', count($tail)),
                'value' => array_sum(array_map(static fn (array $pair): float => $pair[1], $tail)),
            ];
        }

        $total = array_sum(array_column($steps, 'value'));

        foreach ($steps as $index => $step) {
            $steps[$index] = [
                'label' => $step['label'],
                'value' => Metrics::round($step['value'], 2),
                'start' => Metrics::round($running, 2),
                'end' => Metrics::round($running + $step['value'], 2),
                'share_percent' => Metrics::share($step['value'], $total),
            ];
            $running += $step['value'];
        }

        return [
            'type' => 'contribution-waterfall',
            'title' => 'Из чего складывается итог: '.$title,
            'unit' => $unit,
            'steps' => $steps,
            'total' => Metrics::round($total, 2),
        ];
    }

    /**
     * Кривая Лоренца и коэффициент Джини: насколько неравномерен итог.
     *
     * Диагональ — идеальное равенство, все позиции дают одинаково. Чем
     * глубже прогиб кривой, тем больше итога держится на немногих.
     *
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function lorenz(array $values, string $title): ?array
    {
        $count = count($values);
        $total = array_sum($values);

        if ($count < self::MIN_ITEMS_FOR_BENCHMARK || min($values) < 0 || $total <= 0) {
            return null;
        }

        $sorted = $values;
        sort($sorted);

        $weighted = 0.0;
        $cumulative = [0.0];
        $running = 0.0;

        foreach ($sorted as $index => $value) {
            $weighted += ($index + 1) * $value;
            $running += $value;
            $cumulative[] = $running;
        }

        $gini = max(0.0, (2 * $weighted) / ($count * $total) - ($count + 1) / $count);

        // Лишние точки не делают линию точнее, но утяжеляют описание.
        $indices = $count <= self::MAX_LORENZ_POINTS
            ? range(0, $count)
            : array_values(array_unique(array_map(
                static fn (int $step): int => (int) round($step * $count / self::MAX_LORENZ_POINTS),
                range(0, self::MAX_LORENZ_POINTS),
            )));

        return [
            'type' => 'lorenz',
            'title' => 'Неравенство: '.$title,
            'points' => array_map(static fn (int $index): array => [
                'items_percent' => Metrics::round(100 * $index / $count, 2),
                'value_percent' => Metrics::round(100 * $cumulative[$index] / $total, 2),
            ], $indices),
            'gini' => Metrics::round($gini, 3),
            'items_count' => $count,
        ];
    }

    /**
     * Последнее значение против предыдущего и против обычного уровня.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function momentum(array $labels, array $values, string $title, string $unit): ?array
    {
        $count = count($values);

        if ($count < 3) {
            return null;
        }

        $last = $values[$count - 1];
        $previous = $values[$count - 2];
        $earlier = array_slice($values, 0, $count - 1);
        $baseline = (float) $this->mean($earlier);

        return [
            'type' => 'momentum',
            'title' => 'Последний период: '.$title,
            'unit' => $unit,
            'last' => ['label' => $labels[$count - 1] ?? '', 'value' => Metrics::round($last, 2)],
            'previous' => ['label' => $labels[$count - 2] ?? '', 'value' => Metrics::round($previous, 2)],
            'delta' => Metrics::delta($last, $previous),
            'growth_percent' => Metrics::growth($last, $previous),
            'baseline' => Metrics::round($baseline, 2),
            'baseline_periods' => count($earlier),
            'baseline_delta' => Metrics::delta($last, $baseline),
            'baseline_growth_percent' => Metrics::growth($last, $baseline),
        ];
    }

    /**
     * Лучший и худший периоды и положение относительно среднего.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function extremes(array $labels, array $values, string $title, string $unit): ?array
    {
        if (count($values) < 4) {
            return null;
        }

        $mean = (float) $this->mean($values);
        $max = max($values);
        $min = min($values);

        return [
            'type' => 'extremes',
            'title' => 'Лучший и худший периоды: '.$title,
            'unit' => $unit,
            'best' => [
                'label' => $labels[array_search($max, $values, true)] ?? '',
                'value' => Metrics::round($max, 2),
                'vs_mean_percent' => Metrics::growth($max, $mean),
            ],
            'worst' => [
                'label' => $labels[array_search($min, $values, true)] ?? '',
                'value' => Metrics::round($min, 2),
                'vs_mean_percent' => Metrics::growth($min, $mean),
            ],
            'mean' => Metrics::round($mean, 2),
            'above_mean' => count(array_filter($values, static fn (float $value): bool => $value > $mean)),
            'periods' => count($values),
        ];
    }

    /**
     * Линия тренда: наклон по методу наименьших квадратов и то, насколько ему
     * можно верить.
     *
     * Показывается прошлое, а не будущее: линия не продолжается за последнюю
     * точку. Доля объяснённого разброса (R²) стоит рядом с наклоном — без неё
     * прямая через шумный ряд выглядит закономерностью.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function trendLine(array $labels, array $values, string $title, string $unit): ?array
    {
        $count = count($values);
        $trend = Metrics::linearTrend($values);

        if ($count < self::MIN_POINTS_FOR_TREND || $trend === null) {
            return null;
        }

        $mean = array_sum($values) / $count;
        $fitted = [];
        $residual = 0.0;
        $total = 0.0;

        foreach ($values as $index => $value) {
            $line = $trend['intercept'] + $trend['slope'] * $index;
            $fitted[] = Metrics::round($line, 2);
            $residual += ($value - $line) ** 2;
            $total += ($value - $mean) ** 2;
        }

        if ($total == 0.0) {
            return null;
        }

        $rSquared = max(0.0, 1 - $residual / $total);
        $change = $trend['slope'] * ($count - 1);
        $relative = $mean != 0.0 ? abs($change) / abs($mean) * 100 : 0.0;
        $direction = $rSquared < 0.1 || $relative < 5 ? 'flat' : ($trend['slope'] > 0 ? 'up' : 'down');

        return [
            'type' => 'trend-line',
            'title' => 'Тренд: '.$title,
            'unit' => $unit,
            'labels' => $labels,
            'values' => array_map(static fn (float $value): float => Metrics::round($value, 2), $values),
            'fitted' => $fitted,
            'slope' => Metrics::round($trend['slope'], 2),
            'slope_percent' => Metrics::share($trend['slope'], $mean),
            'r_squared' => Metrics::round($rSquared, 2),
            'direction' => $direction,
            'points' => $count,
        ];
    }

    /**
     * Скользящее среднее поверх фактического ряда.
     *
     * Окно — одно и то же число точек с каждой стороны: для длинного ряда
     * по дням это неделя, для короткого — три шага. Точки с неполным окном
     * остаются пустыми, а не подменяются частичным средним.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function movingAverage(array $labels, array $values, string $title, string $unit): ?array
    {
        $count = count($values);

        if ($count < self::MIN_POINTS_FOR_SMOOTHING) {
            return null;
        }

        $window = $count >= 21 ? 7 : 3;

        return [
            'type' => 'moving-average',
            'title' => 'Сглаженный ряд: '.$title,
            'unit' => $unit,
            'labels' => $labels,
            'values' => array_map(static fn (float $value): float => Metrics::round($value, 2), $values),
            'average' => Metrics::movingAverage($values, $window),
            'window' => $window,
        ];
    }

    /**
     * Прирост к предыдущему шагу: столбцы вверх и вниз от нуля.
     *
     * Шаг от нулевой базы пропускается, а не рисуется бесконечным столбцом:
     * прирост от нуля не определён.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function growthBars(array $labels, array $values, string $title): ?array
    {
        if (count($values) < self::MIN_POINTS_FOR_GROWTH) {
            return null;
        }

        $items = [];

        for ($i = 1, $n = count($values); $i < $n; $i++) {
            $items[] = [
                'label' => $labels[$i] ?? '',
                'growth_percent' => Metrics::growth($values[$i], $values[$i - 1]),
            ];
        }

        $items = array_slice($items, -self::MAX_GROWTH_BARS);

        if (count(array_filter($items, static fn (array $item): bool => $item['growth_percent'] !== null)) < 3) {
            return null;
        }

        return [
            'type' => 'growth-bars',
            'title' => 'Прирост к предыдущему периоду: '.$title,
            'items' => $items,
        ];
    }

    /**
     * Накопленный итог: как набирается сумма к концу периода.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function cumulative(array $labels, array $values, string $title, string $unit): ?array
    {
        if (count($values) < 4 || min($values) < 0) {
            return null;
        }

        $running = 0.0;
        $cumulative = [];

        foreach ($values as $value) {
            $running += $value;
            $cumulative[] = Metrics::round($running, 2);
        }

        return [
            'type' => 'cumulative',
            'title' => 'Накопленный итог: '.$title,
            'unit' => $unit,
            'labels' => $labels,
            'values' => array_map(static fn (float $value): float => Metrics::round($value, 2), $values),
            'cumulative' => $cumulative,
            'total' => Metrics::round($running, 2),
        ];
    }

    /**
     * Профиль по дням недели: средний день понедельника, вторника и так далее.
     *
     * Строится только по рядам, где каждая дата — отдельный день и есть все
     * дни недели: по неделям или месяцам такого профиля не существует.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function weekdayProfile(array $labels, array $values, string $title, string $unit): ?array
    {
        if (count($values) < self::MIN_DAYS_FOR_WEEKDAYS) {
            return null;
        }

        $sums = array_fill(0, 7, 0.0);
        $counts = array_fill(0, 7, 0);
        $seen = [];

        foreach ($labels as $index => $label) {
            $date = substr($label, 0, 10);

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || isset($seen[$date])) {
                return null;
            }

            $seen[$date] = true;
            $weekday = (int) date('N', (int) strtotime($date)) - 1;
            $sums[$weekday] += $values[$index];
            $counts[$weekday]++;
        }

        if (count(array_filter($counts)) < 7) {
            return null;
        }

        $days = [];

        foreach ($sums as $weekday => $sum) {
            $days[] = [
                'weekday' => $weekday,
                'name' => self::WEEKDAYS[$weekday],
                'average' => Metrics::round($sum / $counts[$weekday], 2),
                'observations' => $counts[$weekday],
            ];
        }

        $averages = array_column($days, 'average');

        return [
            'type' => 'weekday-profile',
            'title' => 'По дням недели: '.$title,
            'unit' => $unit,
            'days' => $days,
            'best' => self::WEEKDAYS[array_search(max($averages), $averages, true)],
            'worst' => self::WEEKDAYS[array_search(min($averages), $averages, true)],
            'mean' => $this->mean($values),
        ];
    }

    /**
     * Совпадает ли ряд с одним из взятых с точностью до масштаба и сдвига.
     *
     * @param  list<float>  $data
     * @param  list<array{title: string, data: list<float>}>  $taken
     */
    private function duplicatesAny(array $data, array $taken): bool
    {
        foreach ($taken as $other) {
            $r = Metrics::correlation($data, $other['data']);

            if ($r !== null && abs($r) >= 1.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Пары «подпись, значение», отсортированные по убыванию.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return list<array{0: string, 1: float}>
     */
    private function sortedPairs(array $labels, array $values): array
    {
        $pairs = [];

        foreach ($values as $index => $value) {
            $pairs[] = [$labels[$index] ?? '', $value];
        }

        usort($pairs, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        return $pairs;
    }

    /**
     * @param  list<float>  $values
     */
    private function median(array $values): ?float
    {
        return $this->rounded(Metrics::percentile($values, 0.5));
    }

    /**
     * @param  list<float>  $values
     */
    private function mean(array $values): ?float
    {
        return $this->rounded(Metrics::mean($values));
    }

    /** Показанные числа — с двумя знаками, как у остальных карточек панели. */
    private function rounded(?float $value): ?float
    {
        return $value === null ? null : Metrics::round($value, 2);
    }

    /**
     * @param  array<string, mixed>  $chart
     * @return list<float>
     */
    private function valuesOf(array $chart, string $measure): array
    {
        foreach ($chart['datasets'] as $dataset) {
            if ($dataset['label'] === $measure) {
                return array_map(static fn (mixed $value): float => (float) $value, $dataset['data']);
            }
        }

        return [];
    }
}

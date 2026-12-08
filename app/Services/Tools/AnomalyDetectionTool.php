<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;

/**
 * Поиск отклонений, на которые стоит обратить внимание.
 *
 * Даёт агенту способность заметить проблему, о которой не спрашивали:
 * «выручка по складу Юг упала на 38% при среднем снижении 4%».
 *
 * Отклонение определяется статистически — через z-оценку относительно
 * самого ряда, а не по придуманному порогу «падение больше 20%».
 * Для стабильного ряда даже 10% — событие, для скачущего и 50% в пределах
 * нормы, и агент не должен объявлять шум проблемой.
 *
 * Инструмент только находит факты. Причины он не выдумывает: за объяснением
 * агент должен обратиться к explain_change.
 */
final class AnomalyDetectionTool extends AnalyticsBaseTool
{
    /**
     * Порог z-оценки, за которым значение считается отклонением.
     * 2σ примерно соответствует 5% наиболее необычных наблюдений.
     */
    private const DEFAULT_Z_THRESHOLD = 2.0;

    /**
     * Минимальная доля элемента в итоге, чтобы его отклонение
     * рассматривалось. Позиция с долей в сотые процента даёт
     * впечатляющие проценты роста и никакого смысла для бизнеса.
     */
    private const MIN_MATERIAL_SHARE = 1.0;

    /**
     * Ряд короче этого числа точек не даёт оценить норму:
     * по трём наблюдениям стандартное отклонение случайно.
     */
    private const MIN_POINTS = 5;

    private const MAX_ITEMS = 500;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'detect_anomalies',
            description: 'Найти статистически значимые отклонения: необычные периоды в динамике показателя '
                .'или товары, категории и склады, которые ведут себя не как остальные. '
                .'Отвечает на вопросы «что пошло не так», «есть ли аномалии», «где просадка». '
                .'Находит только факты отклонений; за причинами обращайся к explain_change.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'mode' => [
                        'type' => 'string',
                        'description' => 'time_series — необычные периоды в динамике; '
                            .'by_dimension — элементы, отклоняющиеся от общей тенденции. По умолчанию time_series.',
                        'enum' => ['time_series', 'by_dimension'],
                    ],
                    'measure' => [
                        'type' => 'string',
                        'description' => 'Показатель. По умолчанию revenue.',
                        'enum' => ['revenue', 'margin', 'quantity', 'orders_count', 'average_check'],
                    ],
                    'dimension' => [
                        'type' => 'string',
                        'description' => 'Разрез для режима by_dimension. По умолчанию category.',
                        'enum' => ['product_name', 'sku', 'category', 'warehouse'],
                    ],
                    'grain' => [
                        'type' => 'string',
                        'description' => 'Шаг ряда для режима time_series. По умолчанию day.',
                        'enum' => ['day', 'week', 'month'],
                    ],
                    'period' => ['type' => 'string', 'description' => 'Анализируемый период.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'sensitivity' => [
                        'type' => 'number',
                        'description' => 'Порог z-оценки: меньше — чувствительнее. По умолчанию 2.0.',
                        'minimum' => 1.0,
                        'maximum' => 4.0,
                    ],
                    'filters' => [
                        'type' => 'array',
                        'description' => 'Условия отбора, как в run_pivot_query.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'column' => ['type' => 'string'],
                                'operator' => ['type' => 'string', 'enum' => AnalyticsFilter::OPERATORS],
                                'value' => [],
                            ],
                            'required' => ['column', 'value'],
                        ],
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments): array {
            $table = AnalyticsSchema::TABLE_SALES;
            $mode = (string) ($arguments['mode'] ?? 'time_series');
            $measure = (string) ($arguments['measure'] ?? 'revenue');

            if (! in_array($mode, ['time_series', 'by_dimension'], true)) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    'режим должен быть time_series или by_dimension',
                );
            }

            if (! $this->schema->hasMeasure($table, $measure)) {
                throw InvalidAnalyticsQueryException::unknownMeasure(
                    $measure,
                    $table,
                    array_keys($this->schema->measures($table)),
                );
            }

            $threshold = $this->threshold($arguments['sensitivity'] ?? null);
            $period = $this->resolvePeriod($arguments);
            $filters = $this->buildFilters($arguments['filters'] ?? [], $table);

            $payload = $mode === 'by_dimension'
                ? $this->byDimension($table, $measure, $arguments, $period, $filters, $threshold)
                : $this->timeSeries($table, $measure, $arguments, $period, $filters, $threshold);

            // Сетевой ряд не видит магазин, который просел или вырос один: у сети в целом отклонений
            // нет, а у отдельной точки они есть. Поэтому рядом считается и уровень магазинов.
            if ($mode === 'time_series' && $filters === []) {
                $payload = $this->withStoreLevel($payload, $table, $measure, $period, $filters, $threshold);
            }

            return $this->success(
                ['mode' => $mode, 'measure' => $measure, 'z_threshold' => $threshold]
                    + $payload
                    + $this->sourceMeta($period),
                'Поиск отклонений завершён',
            );
        });
    }

    /**
     * Необычные точки во временном ряду.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>
     */
    private function timeSeries(
        string $table,
        string $measure,
        array $arguments,
        array $period,
        array $filters,
        float $threshold,
    ): array {
        $grain = (string) ($arguments['grain'] ?? 'day');

        if (! in_array($grain, ['day', 'week', 'month'], true)) {
            throw InvalidAnalyticsQueryException::unknownDimension($grain, $table, ['day', 'week', 'month']);
        }

        $rows = $this->fetch(sprintf(
            'SELECT %s AS bucket, %s AS value FROM %s WHERE %s GROUP BY bucket ORDER BY bucket ASC LIMIT %d',
            $this->schema->dimensionExpression($table, $grain),
            $this->schema->measureExpression($table, $measure),
            $this->schema->qualifiedName($table),
            $this->compiler->compileWhere($table, $period, $filters),
            self::MAX_ITEMS,
        ));

        $values = array_map(fn (array $r): float => $this->floatOrZero($r['value'] ?? null), $rows);
        $buckets = array_map(static fn (array $r): string => (string) ($r['bucket'] ?? ''), $rows);

        if (count($values) < self::MIN_POINTS) {
            return [
                'grain' => $grain,
                'points_analyzed' => count($values),
                'anomalies' => [],
                'conclusion' => sprintf(
                    'Точек в ряду: %d. Для статистической оценки нужно минимум %d — '
                        .'отклонения определить нельзя. Не выдавай отдельные значения за аномалии.',
                    count($values),
                    self::MIN_POINTS,
                ),
            ];
        }

        // Неполный крайний шаг (неделя, месяц с половиной данных) выглядит провалом, но это обрезок окна:
        // он не участвует ни в норме, ни в поиске отклонений, а в выводе назван.
        $partial = $this->partialEdges($buckets, $grain, $period);
        $comparableValues = [];

        foreach ($values as $index => $value) {
            if (! in_array($index, $partial, true)) {
                $comparableValues[$index] = $value;
            }
        }

        if (count($comparableValues) < self::MIN_POINTS) {
            return [
                'grain' => $grain,
                'points_analyzed' => count($comparableValues),
                'anomalies' => [],
                'partial_periods' => array_map(static fn (int $i): string => substr($buckets[$i], 0, 10), $partial),
                'conclusion' => sprintf(
                    'Полных шагов ряда: %d (крайние неполны и не сравниваются). Для статистической оценки нужно минимум %d — '
                        .'отклонения определить нельзя. Не выдавай отдельные значения за аномалии.',
                    count($comparableValues),
                    self::MIN_POINTS,
                ),
            ];
        }

        $mean = Metrics::mean(array_values($comparableValues));
        $deviation = Metrics::standardDeviation(array_values($comparableValues));

        if ($mean === null || $deviation === null || $deviation == 0.0) {
            return [
                'grain' => $grain,
                'points_analyzed' => count($comparableValues),
                'anomalies' => [],
                'conclusion' => 'Ряд не имеет разброса — все значения одинаковы, отклонений нет.',
            ];
        }

        $anomalies = [];

        foreach ($comparableValues as $index => $value) {
            $zScore = Metrics::zScore($value, $mean, $deviation);

            if ($zScore === null || abs($zScore) < $threshold) {
                continue;
            }

            $anomalies[] = [
                'period' => $buckets[$index],
                'value' => Metrics::round($value, 2),
                'expected' => Metrics::round($mean, 2),
                'deviation_absolute' => Metrics::delta($value, $mean),
                'deviation_percent' => Metrics::growth($value, $mean),
                'z_score' => $zScore,
                'direction' => $zScore > 0 ? 'необычно высокое значение' : 'необычно низкое значение',
            ];
        }

        usort($anomalies, static fn (array $a, array $b): int => abs($b['z_score']) <=> abs($a['z_score']));

        return [
            'grain' => $grain,
            'points_analyzed' => count($comparableValues),
            'baseline' => [
                'mean' => Metrics::round($mean, 2),
                'standard_deviation' => Metrics::round($deviation, 2),
                'volatility_percent' => Metrics::coefficientOfVariation(array_values($comparableValues)),
            ],
            'anomalies' => $anomalies,
            'partial_periods' => array_map(static fn (int $i): string => substr($buckets[$i], 0, 10), $partial),
            'conclusion' => ($anomalies === []
                ? sprintf(
                    'Отклонений за порогом %.1fσ не найдено: динамика в пределах обычного разброса. '
                        .'Это достоверный результат — не придумывай проблемы, которых нет.',
                    $threshold,
                )
                : sprintf(
                    'Найдено отклонений: %d из %d точек. Самое сильное — %s (%s, z=%s).',
                    count($anomalies),
                    count($comparableValues),
                    $anomalies[0]['period'],
                    $anomalies[0]['direction'],
                    $anomalies[0]['z_score'],
                ))
                .($partial === [] ? '' : sprintf(
                    ' Неполные шаги ряда (%s) содержат не весь шаг и в поиск не включены: их величина меньше '
                        .'из-за числа дней, а не из-за спада — не называй их аномалией.',
                    implode(', ', array_map(static fn (int $i): string => substr($buckets[$i], 0, 10), $partial)),
                )),
        ];
    }

    /**
     * Уровень магазинов рядом с сетевым рядом.
     *
     * @param  array<string, mixed>  $payload
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>
     */
    private function withStoreLevel(array $payload, string $table, string $measure, array $period, array $filters, float $threshold): array
    {
        $stores = $this->byDimension($table, $measure, ['dimension' => 'warehouse'], $period, $filters, $threshold);

        $payload['store_level'] = [
            'stores_analyzed' => $stores['items_analyzed'] ?? 0,
            'peer_average_growth_percent' => $stores['peer_average_growth_percent'] ?? null,
            'baseline_period' => $stores['baseline_period'] ?? null,
            'anomalies' => array_slice($stores['anomalies'], 0, 5),
        ];

        $payload['conclusion'] = ($payload['conclusion'] ?? '').sprintf(
            ' По магазинам (рост за период против предыдущего такого же): %s Сетевой ряд и магазины — два уровня: '
                .'скажи оба, отсутствие отклонений в сети не значит, что ни один магазин не просел.',
            (string) ($stores['conclusion'] ?? ''),
        );

        return $payload;
    }

    /**
     * Элементы, ведущие себя не как остальные.
     *
     * Сравнивается не абсолютный уровень, а темп изменения относительно
     * базового периода: склад может быть маленьким и при этом резко
     * просесть — именно это и требуется заметить.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>
     */
    private function byDimension(
        string $table,
        string $measure,
        array $arguments,
        array $period,
        array $filters,
        float $threshold,
    ): array {
        $dimension = (string) ($arguments['dimension'] ?? 'category');

        if (! in_array($dimension, ['product_name', 'sku', 'category', 'warehouse'], true)) {
            throw InvalidAnalyticsQueryException::unknownDimension(
                $dimension,
                $table,
                ['product_name', 'sku', 'category', 'warehouse'],
            );
        }

        $baseline = $this->periods->previousPeriod($period);

        $currentValues = $this->valuesByDimension($table, $dimension, $measure, $period, $filters);
        $baselineValues = $this->valuesByDimension($table, $dimension, $measure, $baseline, $filters);

        $currentTotal = array_sum($currentValues);
        $baselineTotal = array_sum($baselineValues);
        $overallGrowth = Metrics::growth($currentTotal, $baselineTotal);

        // Отбираем только существенные элементы: у мелочи проценты роста
        // огромны и бессмысленны, а в статистике они создают ложный разброс.
        $candidates = [];

        foreach ($currentValues as $item => $value) {
            $share = Metrics::share($value, $currentTotal);
            $baseValue = $baselineValues[$item] ?? 0.0;
            $growth = Metrics::growth($value, $baseValue);

            if ($share === null || $share < self::MIN_MATERIAL_SHARE || $growth === null) {
                continue;
            }

            $candidates[$item] = [
                'item' => $item,
                'current' => Metrics::round($value, 2),
                'baseline' => Metrics::round($baseValue, 2),
                'share_percent' => $share,
                'growth_percent' => $growth,
            ];
        }

        if (count($candidates) < self::MIN_POINTS) {
            return [
                'dimension' => $dimension,
                'items_analyzed' => count($candidates),
                'anomalies' => [],
                'conclusion' => sprintf(
                    'Значимых элементов: %d, для статистического сравнения нужно минимум %d. '
                        .'Отклонения определить нельзя.',
                    count($candidates),
                    self::MIN_POINTS,
                ),
            ];
        }

        $growths = array_values(array_map(
            static fn (array $item): float => (float) $item['growth_percent'],
            $candidates,
        ));

        $mean = Metrics::mean($growths);
        $deviation = Metrics::standardDeviation($growths);

        if ($mean === null || $deviation === null || $deviation == 0.0) {
            return [
                'dimension' => $dimension,
                'items_analyzed' => count($candidates),
                'anomalies' => [],
                'conclusion' => 'Все элементы изменились одинаково — выделяющихся нет.',
            ];
        }

        $anomalies = [];

        foreach ($candidates as $candidate) {
            $zScore = Metrics::zScore((float) $candidate['growth_percent'], $mean, $deviation);

            if ($zScore === null || abs($zScore) < $threshold) {
                continue;
            }

            $anomalies[] = $candidate + [
                'peer_average_growth_percent' => Metrics::round($mean, 2),
                'z_score' => $zScore,
                'direction' => $zScore > 0 ? 'растёт быстрее остальных' : 'падает сильнее остальных',
            ];
        }

        usort($anomalies, static fn (array $a, array $b): int => abs($b['z_score']) <=> abs($a['z_score']));

        return [
            'dimension' => $dimension,
            'baseline_period' => ['start' => $baseline['start'], 'end' => $baseline['end']],
            'items_analyzed' => count($candidates),
            'overall_growth_percent' => $overallGrowth,
            'peer_average_growth_percent' => Metrics::round($mean, 2),
            'anomalies' => $anomalies,
            'conclusion' => $anomalies === []
                ? sprintf(
                    'Элементов, выделяющихся за порогом %.1fσ, не найдено: все меняются сопоставимо. '
                        .'Это достоверный результат.',
                    $threshold,
                )
                : $this->dimensionVerdict($anomalies, count($candidates), Metrics::round($mean, 2)),
        ];
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, float>
     */
    private function valuesByDimension(
        string $table,
        string $dimension,
        string $measure,
        array $period,
        array $filters,
    ): array {
        $rows = $this->fetch(sprintf(
            'SELECT %s AS item, %s AS value FROM %s WHERE %s GROUP BY item LIMIT %d',
            $dimension,
            $this->schema->measureExpression($table, $measure),
            $this->schema->qualifiedName($table),
            $this->compiler->compileWhere($table, $period, $filters),
            self::MAX_ITEMS,
        ));

        $values = [];

        foreach ($rows as $row) {
            $item = (string) ($row['item'] ?? '');

            if ($item !== '') {
                $values[$item] = $this->floatOrZero($row['value'] ?? null);
            }
        }

        return $values;
    }

    private function threshold(mixed $raw): float
    {
        if (! is_numeric($raw)) {
            return self::DEFAULT_Z_THRESHOLD;
        }

        return max(1.0, min((float) $raw, 4.0));
    }

    /**
     * Вывод по разрезу: все выделяющиеся элементы с направлением, а не один «самый заметный».
     *
     * Спрашивают о падающих — и ответ про самый быстро растущий не отвечает на вопрос; поэтому
     * падающие и растущие названы отдельно, с числом тех и других.
     *
     * @param  list<array<string, mixed>>  $anomalies
     */
    private function dimensionVerdict(array $anomalies, int $analyzed, float $peerAverage): string
    {
        $falling = array_values(array_filter($anomalies, static fn (array $a): bool => $a['z_score'] < 0));
        $rising = array_values(array_filter($anomalies, static fn (array $a): bool => $a['z_score'] > 0));

        $list = static fn (array $items): string => implode('; ', array_map(
            static fn (array $a): string => sprintf('«%s» (%s%%)', $a['item'], $a['growth_percent']),
            array_slice($items, 0, 5),
        ));

        return sprintf(
            'Выделяющихся элементов: %d из %d (средний рост по остальным %s%%). Падают сильнее остальных: %s. '
                .'Растут быстрее остальных: %s. Названия и проценты бери только отсюда.',
            count($anomalies),
            $analyzed,
            $peerAverage,
            $falling === [] ? 'нет' : count($falling).' — '.$list($falling),
            $rising === [] ? 'нет' : count($rising).' — '.$list($rising),
        );
    }
}

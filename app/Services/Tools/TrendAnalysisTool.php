<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\SemanticLayer;

/**
 * Динамика показателя во времени: ряд значений, сглаживание, тренд.
 *
 * Отвечает на вопросы «как менялась выручка», «растём или падаем».
 * Наклон тренда, приросты и скользящее среднее считаются в PHP —
 * модели остаётся только описать результат словами.
 *
 * Прогноз сознательно не строится: линейная экстраполяция продаж
 * без учёта сезонности выглядит убедительно и почти всегда неверна,
 * а выдавать её за факт — та же галлюцинация, только в цифрах.
 */
final class TrendAnalysisTool extends AnalyticsBaseTool
{
    private const MAX_POINTS = 500;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'analyze_trend',
            description: 'Динамика показателя во времени с расчётом приростов, скользящего среднего '
                .'и направления тренда. Отвечает на вопросы «как менялась выручка по месяцам», '
                .'«растут ли продажи», «какой был лучший и худший период».',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'table' => [
                        'type' => 'string',
                        'description' => 'Таблица с датами. По умолчанию sales.',
                        'enum' => [AnalyticsSchema::TABLE_SALES, AnalyticsSchema::TABLE_ORDERS],
                    ],
                    'measure' => [
                        'type' => 'string',
                        'description' => 'Показатель: revenue, margin, quantity, orders_count, average_check и др.',
                    ],
                    'grain' => [
                        'type' => 'string',
                        'description' => 'Шаг ряда. По умолчанию month.',
                        'enum' => ['day', 'week', 'month', 'quarter', 'year'],
                    ],
                    'period' => [
                        'type' => 'string',
                        'description' => 'Именованный период анализа.',
                    ],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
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
                    'moving_average_window' => [
                        'type' => 'integer',
                        'description' => 'Окно скользящего среднего в точках ряда (например, 3 или 7).',
                        'minimum' => 2,
                        'maximum' => 30,
                    ],
                ],
                'required' => ['measure'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments): array {
            $table = (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES);
            $measure = (string) ($arguments['measure'] ?? '');
            $grain = (string) ($arguments['grain'] ?? 'month');

            if ($this->schema->dateColumn($table) === null) {
                throw InvalidAnalyticsQueryException::tableHasNoDate($table);
            }

            if (! in_array($grain, $this->schema->timeGrains(), true)) {
                throw InvalidAnalyticsQueryException::unknownDimension(
                    $grain,
                    $table,
                    $this->schema->timeGrains(),
                );
            }

            $period = $this->resolvePeriod($arguments);
            $filters = $this->buildFilters($arguments['filters'] ?? [], $table);
            $rows = $this->fetch($this->buildQuery($table, $measure, $grain, $period, $filters));

            $diagnosis = null;
            if ($rows === []) {
                [$diagnosis, $message] = $this->emptySelectionReason($table, $period, $filters);
                if ($diagnosis === 'inconsistent') {
                    return $this->error($message, 'tool_failed');
                }
            }
            $truncated = count($rows) > self::MAX_POINTS;
            $data = $this->analyze(array_slice($rows, 0, self::MAX_POINTS), $table, $measure, $grain, $arguments, $period);
            if ($diagnosis !== null) {
                $data['diagnosis'] = $diagnosis;
                $data['status'] = 'no_data';
                $data['conclusion'] = $message;
            } elseif ($truncated) {
                $data['truncated'] = true;
                $data['summary']['total'] = null;
                $data['conclusion'] = 'Показаны только первые '.self::MAX_POINTS.' точек. Расчёты относятся к показанной части ряда. '.$data['conclusion'];
            } elseif ($rows !== [] && ! (new SemanticLayer($this->schema))->isAdditive($table, $measure, [$grain])) {
                $totalRows = $this->fetch(sprintf('SELECT %s AS period_value FROM %s WHERE %s',
                    $this->schema->measureExpression($table, $measure), $this->schema->qualifiedName($table),
                    $this->compiler->compileWhere($table, $period, $filters)));
                $total = $this->nullableFloat($totalRows[0]['period_value'] ?? null);
                $data['summary']['total'] = $total === null ? null : Metrics::round($total, 2);
            }

            return $this->success(
                $data + $this->sourceMeta($period, table: $table),
                $message ?? 'Динамика показателя рассчитана',
            );
        });
    }

    /**
     * @param  list<AnalyticsFilter>  $filters
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function buildQuery(
        string $table,
        string $measure,
        string $grain,
        array $period,
        array $filters,
    ): string {
        return sprintf(
            'SELECT %s AS bucket, %s AS value FROM %s WHERE %s GROUP BY bucket ORDER BY bucket ASC LIMIT %d',
            $this->schema->dimensionExpression($table, $grain),
            $this->schema->measureExpression($table, $measure),
            $this->schema->qualifiedName($table),
            $this->compiler->compileWhere($table, $period, $filters),
            self::MAX_POINTS + 1,
        );
    }

    /**
     * Разбор ряда: приросты, сглаживание, экстремумы, наклон тренда.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function analyze(
        array $rows,
        string $table,
        string $measure,
        string $grain,
        array $arguments,
        array $period,
    ): array {
        $meta = $this->schema->measure($table, $measure);

        if ($rows === []) {
            return [
                'measure' => $measure,
                'measure_label' => $meta['label'],
                'unit' => $meta['unit'],
                'grain' => $grain,
                'points' => [],
            ];
        }

        $values = array_map(fn (array $row): ?float => $this->nullableFloat($row['value'] ?? null), $rows);
        $buckets = array_map(static fn (array $row): string => (string) ($row['bucket'] ?? ''), $rows);

        $window = isset($arguments['moving_average_window'])
            ? max(2, min((int) $arguments['moving_average_window'], 30))
            : null;

        $partial = $this->partialEdges($buckets, $grain, $period);
        $observed = array_filter($values, static fn (?float $value): bool => $value !== null);
        $comparable = array_values(array_diff(array_keys($observed), $partial));

        $points = [];

        foreach ($values as $index => $value) {
            $previous = in_array($index, $comparable, true) && in_array($index - 1, $comparable, true) ? $values[$index - 1] : null;
            $average = null;
            if ($window !== null && $index + 1 >= $window && ! array_diff(range($index + 1 - $window, $index), $comparable)) {
                $average = Metrics::round(array_sum(array_slice($values, $index + 1 - $window, $window)) / $window, 2);
            }

            $points[] = [
                'period' => $buckets[$index],
                'value' => $value === null ? null : Metrics::round($value, 2),
                'change_absolute' => $previous !== null ? Metrics::delta($value, $previous) : null,
                'change_percent' => $previous !== null ? Metrics::growth($value, $previous) : null,
                'moving_average' => $average,
            ];
        }

        // Крайние шаги ряда бывают неполными с обеих сторон.
        //
        // Окно «за последний год» начинается не первого числа, поэтому первый
        // месяц ряда содержит несколько дней, а последний обрывается на дате
        // выгрузки. Живой прогон дал ровно такой ответ: «худший месяц —
        // август (14 514 992,21)» — величина настоящая, вывод ложный: в этом
        // августе пять дней данных против тридцати одного у остальных.
        // Экстремумы считаются только по полным шагам.
        $comparableValues = array_map(static fn (int $i): float => $values[$i], $comparable);

        // Тренд, разброс и «с первого к последнему» — по полным шагам. Окно «август» по неделям
        // начинается с недели 27 июля (в ней два августовских дня) и кончается неделей 31 августа
        // (один день): «снижение на 62,6 %» и «худшая неделя — последняя» были числом дней, а не
        // спадом, и тенденцию «снижение» ряд из четырёх ровных недель не давал.
        $trend = count($comparableValues) >= 2 ? Metrics::linearTrend($comparableValues) : null;
        $firstComplete = $comparableValues[0] ?? null;
        $lastComplete = $comparableValues[count($comparableValues) - 1] ?? null;

        $maxIndex = $comparable === [] ? null : $comparable[(int) array_search(max($comparableValues), $comparableValues, true)];
        $minIndex = $comparable === [] ? null : $comparable[(int) array_search(min($comparableValues), $comparableValues, true)];

        return [
            'measure' => $measure,
            'measure_label' => $meta['label'],
            'unit' => $meta['unit'],
            'grain' => $grain,
            'points_count' => count($points),
            'points' => $points,
            'summary' => [
                'total' => $observed === [] ? null : Metrics::round(array_sum($observed), 2),
                // До копеек, как и соседние величины: среднее уходит модели
                // и пересказывается дословно — живой ответ сообщал «при
                // средней величине 102 769 917,0246 рублей в месяц».
                // Метрика считает с четырьмя знаками для статистики,
                // но в ответ идёт показанное значение.
                'average' => ($mean = Metrics::mean(array_values($observed))) === null
                    ? null
                    : Metrics::round($mean, 2),
                'first_value' => $firstComplete === null ? null : Metrics::round($firstComplete, 2),
                'last_value' => $lastComplete === null ? null : Metrics::round($lastComplete, 2),
                // Какие именно шаги сравниваются: окно «последние 12 месяцев» начинается и кончается неполными месяцами,
                // и «снижение на 3,15%» без названия шагов читалось как изменение за всё окно.
                'first_complete_period' => $firstComplete === null ? null : $this->readable($buckets[$comparable[0]], $grain),
                'last_complete_period' => $lastComplete === null ? null : $this->readable($buckets[$comparable[count($comparable) - 1]], $grain),
                'change_percent_first_to_last' => count($comparable) < 2 ? null : Metrics::growth($lastComplete, $firstComplete),
                'best_period' => $maxIndex === null ? null : ['period' => $buckets[$maxIndex], 'value' => Metrics::round($values[$maxIndex], 2)],
                'worst_period' => $minIndex === null ? null : ['period' => $buckets[$minIndex], 'value' => Metrics::round($values[$minIndex], 2)],
                // Неполные шаги названы поимённо: они остаются в ряду и на
                // графике — выбрасывать данные нельзя, — но из сравнения
                // «лучший и худший» исключены.
                'partial_periods' => array_map(static fn (int $i): string => $buckets[$i], $partial),
                'volatility_percent' => Metrics::coefficientOfVariation($comparableValues),
                'trend_slope_per_step' => $trend['slope'] ?? null,
                'trend_direction' => $this->direction($trend['slope'] ?? null, $comparableValues),
            ],
            'conclusion' => $this->conclusion($trend['slope'] ?? null, $comparableValues, $meta['label'])
                .$this->changeNote($buckets, $comparable, $comparableValues, $grain, $partial, count($values))
                .$this->partialNote($buckets, $partial)
                .($observed === $values ? '' : ' Для части шагов показатель не определён.')
                .$this->stepsNote($buckets, $values, $partial, $grain),
        ];
    }

    /**
     * Шаг ряда словами: «октябрь 2025» вместо «2025-10-01».
     */
    private function readable(string $bucket, string $grain): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $bucket, $m) !== 1) {
            return $bucket;
        }

        $months = [
            1 => 'январь', 2 => 'февраль', 3 => 'март', 4 => 'апрель', 5 => 'май', 6 => 'июнь',
            7 => 'июль', 8 => 'август', 9 => 'сентябрь', 10 => 'октябрь', 11 => 'ноябрь', 12 => 'декабрь',
        ];

        return match ($grain) {
            'month' => $months[(int) $m[2]].' '.$m[1],
            'quarter' => (intdiv((int) $m[2] - 1, 3) + 1).' кв. '.$m[1],
            'year' => $m[1],
            'week' => 'неделя с '.$m[3].'.'.$m[2].'.'.$m[1],
            default => $m[3].'.'.$m[2].'.'.$m[1],
        };
    }

    /**
     * Сколько изменилась величина между первым и последним ПОЛНЫМИ шагами — с названием обоих шагов.
     *
     * Ответ «выручка снизилась на 3,15%, в последнем месяце — 607 млн» не говорил, что это октябрь и август, а последний
     * месяц окна (сентябрь, неполный) стоит ещё правее. Последним полным шагом называется именно он.
     *
     * @param  list<string>  $buckets
     * @param  list<int>  $comparable  индексы полных шагов
     * @param  list<float>  $values  значения полных шагов
     * @param  list<int>  $partial  индексы неполных шагов
     */
    private function changeNote(array $buckets, array $comparable, array $values, string $grain, array $partial, int $total): string
    {
        if (count($values) < 2) {
            return '';
        }

        $first = $values[0];
        $last = $values[count($values) - 1];
        $growth = Metrics::growth($last, $first);

        if ($growth === null) {
            return '';
        }

        $format = static fn (float $v): string => number_format($v, 2, ',', ' ');
        $note = sprintf(
            ' Изменение считается между первым и последним полными шагами ряда (%s → %s): %s%% (%s → %s). Последний полный шаг — %s.',
            $this->readable($buckets[$comparable[0]], $grain),
            $this->readable($buckets[$comparable[count($comparable) - 1]], $grain),
            str_replace('.', ',', (string) $growth),
            $format($first),
            $format($last),
            $this->readable($buckets[$comparable[count($comparable) - 1]], $grain),
        );

        if (in_array($total - 1, $partial, true)) {
            $note .= sprintf(' Последний шаг окна (%s) неполный и в это сравнение не входит.', $this->readable($buckets[$total - 1], $grain));
        }

        return $note;
    }

    /**
     * Значение каждого шага ряда одной строкой, неполные — с пометкой.
     *
     * Ответ «выручка по месяцам за весь период» называл только полные месяцы, а начальный неполный (сентябрь
     * с 6-го числа) молча пропускал: он стоял в ряду, но в сравнение не входил, и модель выбросила его вовсе.
     * Неполный шаг называется со своей величиной и с оговоркой, что она неполная, но не пропадает.
     *
     * @param  list<string>  $buckets
     * @param  list<float|null>  $values
     * @param  list<int>  $partial
     */
    private function stepsNote(array $buckets, array $values, array $partial, string $grain): string
    {
        // До тридцати одного шага: ряд по дням за месяц называется целиком, как и остальные перечни по строкам.
        if (count($values) > 31) {
            return '';
        }

        $steps = [];

        foreach ($values as $index => $value) {
            $steps[] = sprintf(
                '%s — %s%s',
                $this->readable($buckets[$index], $grain),
                $value === null ? 'не определено' : number_format($value, 2, ',', ' '),
                in_array($index, $partial, true) ? ' (неполный)' : '',
            );
        }

        return ' Значения по шагам: '.implode('; ', $steps).'. Назови каждый шаг с его величиной, неполные — с оговоркой, а не пропусти их.';
    }

    /**
     * Оговорка о неполных шагах ряда — списком, а не по одному.
     *
     * @param  list<string>  $buckets
     * @param  list<int>  $partial
     */
    private function partialNote(array $buckets, array $partial): string
    {
        if ($partial === []) {
            return '';
        }

        $names = implode(', ', array_map(
            static fn (int $i): string => substr($buckets[$i], 0, 10),
            $partial,
        ));

        return sprintf(
            ' ВАЖНО: неполные шаги ряда (%s) содержат не весь шаг (неделю, месяц) — их величина меньше из-за '
                .'числа дней, а не из-за спада. В сравнение «лучший и худший период» они '
                .'не включены; не называй их провалом, минимумом или спадом и не строй на них '
                .'вывод о тенденции.',
            $names,
        );
    }

    /**
     * Направление тренда с порогом значимости.
     *
     * Наклон сравнивается со средним уровнем ряда: изменение на доли
     * процента от среднего — шум, а не рост, и называть его ростом
     * означало бы вводить пользователя в заблуждение.
     *
     * @param  list<float>  $values
     */
    private function direction(?float $slope, array $values): string
    {
        if ($slope === null) {
            return 'недостаточно точек для оценки тренда';
        }

        $mean = Metrics::mean($values);

        if ($mean === null || $mean == 0.0) {
            return 'оценить тренд невозможно: среднее значение равно нулю';
        }

        $relative = 100 * $slope / abs($mean);

        if (abs($relative) < 1.0) {
            return 'без выраженной динамики';
        }

        return $relative > 0 ? 'рост' : 'снижение';
    }

    /**
     * @param  list<float>  $values
     */
    private function conclusion(?float $slope, array $values, string $label): string
    {
        $direction = $this->direction($slope, $values);
        $volatility = Metrics::coefficientOfVariation($values);

        $stability = match (true) {
            $volatility === null => 'разброс оценить не удалось',
            $volatility < 10 => 'ряд стабильный',
            $volatility < 30 => 'ряд умеренно колеблется',
            default => 'ряд сильно колеблется',
        };

        return sprintf(
            '%s: %s, %s (коэффициент вариации %s). Все значения взяты из витрины, прогноз не строился.',
            $label,
            $direction,
            $stability,
            $volatility === null ? 'н/д' : $volatility.'%',
        );
    }
}

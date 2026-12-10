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
 * ABC- и XYZ-анализ ассортимента.
 *
 * ABC делит позиции по вкладу в показатель: A — первые 80% выручки,
 * B — следующие 15%, C — оставшиеся 5%. XYZ делит по стабильности спроса:
 * X — ровный спрос, Y — колеблющийся, Z — нерегулярный.
 *
 * Вместе они дают матрицу, по которой принимают решения о закупках:
 * AX держать всегда, CZ — кандидаты на вывод из ассортимента.
 *
 * Границы групп задаются явно и возвращаются в ответе, чтобы «группа A»
 * означала одно и то же во всех отчётах.
 */
final class AbcXyzAnalysisTool extends AnalyticsBaseTool
{
    private const ABC_A_THRESHOLD = 80.0;

    private const ABC_B_THRESHOLD = 95.0;

    /**
     * Границы коэффициента вариации для групп XYZ, в процентах.
     */
    private const XYZ_X_THRESHOLD = 10.0;

    private const XYZ_Y_THRESHOLD = 25.0;

    /** Сколько позиций возвращать в ответе. Границы групп от этого не зависят. */
    private const MAX_ITEMS = 500;

    /**
     * Предел на число классифицируемых позиций.
     *
     * Не рабочий режим, а защита от кардинальности: гипермаркет на девять
     * тысяч наименований проходит целиком. Достижение предела попадает
     * в ответ отдельным предупреждением. Прежние 20 000 были меньше проданного
     * за месяц (23 556 позиций): группа C и границы групп считались неверно.
     */
    private const MAX_CLASSIFIED = 100000;

    /**
     * Минимальное число периодов для оценки стабильности спроса.
     * По двум точкам коэффициент вариации не характеризует ряд.
     */
    private const MIN_PERIODS_FOR_XYZ = 3;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'abc_xyz_analysis',
            description: 'ABC-анализ (вклад позиций в выручку или маржу) и XYZ-анализ (стабильность спроса) '
                .'по товарам, категориям или складам. Отвечает на вопросы «какие товары дают основную выручку», '
                .'«что можно вывести из ассортимента», «какие позиции продаются стабильно».',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'dimension' => [
                        'type' => 'string',
                        'description' => 'По какому разрезу строить анализ. По умолчанию product_name.',
                        'enum' => ['product_name', 'sku', 'category', 'warehouse'],
                    ],
                    'measure' => [
                        'type' => 'string',
                        'description' => 'Показатель вклада. По умолчанию revenue.',
                        'enum' => ['revenue', 'margin', 'quantity'],
                    ],
                    'include_xyz' => [
                        'type' => 'boolean',
                        'description' => 'Считать ли XYZ-группы по стабильности спроса (по умолчанию да).',
                    ],
                    'xyz_grain' => [
                        'type' => 'string',
                        'description' => 'Шаг для оценки стабильности. По умолчанию month.',
                        'enum' => ['day', 'week', 'month'],
                    ],
                    'period' => ['type' => 'string', 'description' => 'Именованный период.'],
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
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько позиций вернуть в ответе (по умолчанию 50, максимум 500). '
                            .'Группы считаются по всему ассортименту независимо от этого числа.',
                        'minimum' => 1,
                        'maximum' => self::MAX_ITEMS,
                    ],
                    'sort_items' => [
                        'type' => 'string',
                        'description' => 'Чем упорядочить перечень позиций в ответе. contribution — по вкладу '
                            .'в показатель (по умолчанию); rhythm — по ровности спроса, от самых ровных '
                            .'к самым рваным. Бери rhythm, когда спрашивают, что продаётся стабильно, '
                            .'а что рывками: тогда ответ стоит первыми строками перечня.',
                        'enum' => ['contribution', 'rhythm'],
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
            $dimension = (string) ($arguments['dimension'] ?? 'product_name');
            $measure = (string) ($arguments['measure'] ?? 'revenue');
            $limit = max(1, min((int) ($arguments['limit'] ?? 50), self::MAX_ITEMS));

            if (! in_array($dimension, ['product_name', 'sku', 'category', 'warehouse'], true)) {
                throw InvalidAnalyticsQueryException::unknownDimension(
                    $dimension,
                    $table,
                    ['product_name', 'sku', 'category', 'warehouse'],
                );
            }

            if (! in_array($measure, ['revenue', 'margin', 'quantity'], true)) {
                throw InvalidAnalyticsQueryException::unknownMeasure(
                    $measure,
                    $table,
                    ['revenue', 'margin', 'quantity'],
                );
            }

            $period = $this->resolvePeriod($arguments);
            $filters = $this->buildFilters($arguments['filters'] ?? [], $table);
            $where = $this->compiler->compileWhere($table, $period, $filters);

            $classified = $this->classifyAbc($table, $dimension, $measure, $where);
            $items = $classified['items'];

            if ($items === []) {
                return $this->success([
                    'dimension' => $dimension,
                    'measure' => $measure,
                    'items' => [],
                    'conclusion' => 'За выбранный период продаж нет — анализ построить не на чем. '
                        .'Сообщи об отсутствии данных.',
                ] + $this->sourceMeta($period), 'Данных за период нет');
            }

            $includeXyz = ($arguments['include_xyz'] ?? true) !== false;
            $grain = $this->resolveGrain($arguments, $period);

            if ($includeXyz) {
                $items = $this->applyXyz($items, $table, $dimension, $measure, $grain, $where, $period);
            }

            // Вопрос о ровности спроса отвечается коротким набором.
            //
            // Замеры на живой qwen3.5:9b: результат в 3,3 КБ модель уже не
            // разбирает — на вопрос «кто продаётся ровно, а кто рывками» она
            // отвечала «такого признака в данных нет», хотя ответ лежал
            // в присланном перечне первой строкой и в выводе отдельной фразой.
            // Мешало не отсутствие ответа, а соседство: пороги, границы групп,
            // вклад, концентрация — всё то, о чём в этом вопросе не спрашивали.
            if ($includeXyz && ($arguments['sort_items'] ?? null) === 'rhythm') {
                return $this->success([
                    'dimension' => $dimension,
                    'measure_label' => $this->schema->measure($table, $measure)['label'],
                    'xyz_grain' => $grain,
                    'items_total' => count($items),
                    'items' => array_slice($this->orderItems($items, $arguments, $includeXyz), 0, $limit),
                    'conclusion' => 'Позиции ниже упорядочены по ровности спроса: чем меньше '
                        .'variation_percent, тем ровнее продажи.'
                        .$this->rhythmVerdict($items),
                ] + $this->sourceMeta($period), 'Ритм спроса рассчитан');
            }

            return $this->success([
                'dimension' => $dimension,
                'measure' => $measure,
                'measure_label' => $this->schema->measure($table, $measure)['label'],
                'unit' => $this->schema->measure($table, $measure)['unit'],
                'thresholds' => [
                    'abc' => [
                        'A' => 'накопленный вклад до '.self::ABC_A_THRESHOLD.'%',
                        'B' => 'от '.self::ABC_A_THRESHOLD.'% до '.self::ABC_B_THRESHOLD.'%',
                        'C' => 'свыше '.self::ABC_B_THRESHOLD.'%',
                    ],
                    'xyz' => $includeXyz ? [
                        'X' => 'коэффициент вариации до '.self::XYZ_X_THRESHOLD.'%',
                        'Y' => 'от '.self::XYZ_X_THRESHOLD.'% до '.self::XYZ_Y_THRESHOLD.'%',
                        'Z' => 'свыше '.self::XYZ_Y_THRESHOLD.'% либо продажи нерегулярны',
                    ] : null,
                ],
                'total_items' => count($items),
                'xyz_grain' => $includeXyz ? $grain : null,
                'coverage' => $classified['truncated']
                    ? sprintf(
                        'ВНИМАНИЕ: позиций больше %d, классифицированы только первые по величине. '
                            .'Границы групп посчитаны по ним, поэтому размер группы C занижен — '
                            .'скажи об этом в ответе и не называй точное число позиций к выводу.',
                        self::MAX_CLASSIFIED,
                    )
                    : 'Группы посчитаны по всему ассортименту за период, а не по верхушке рейтинга.',
                // Чего доля — обязано быть написано рядом с самой долей.
                // Живой ответ назвал share_percent «долей рынка»: число верное,
                // утверждение выдуманное — данных о рынке в системе нет вовсе.
                'share_meaning' => sprintf(
                    'share_percent — доля позиции в показателе «%s» ЭТОГО магазина за период. '
                        .'Это не доля рынка и не доля в отрасли: таких данных в системе нет. '
                        .'Так и называй её в ответе.',
                    $this->schema->measure($table, $measure)['label'],
                ),
                'group_summary' => $this->groupSummary($items, $includeXyz),
                'concentration' => $this->concentration($items),
                // Перечень упорядочен так, как спрашивали. Модель такого
                // размера отвечает по первым строкам присланного перечня:
                // на вопрос о ровности спроса она читала список, отсортированный
                // по выручке, и заключала, что признака регулярности в данных нет.
                'items' => array_slice($this->orderItems($items, $arguments, $includeXyz), 0, $limit),
                'items_shown' => min($limit, count($items)),
                'conclusion' => $this->conclusion(
                    $items,
                    $includeXyz,
                    $this->schema->measure($table, $measure)['unit'],
                    $this->schema->measure($table, $measure)['label'],
                ),
                'answer_guidance' => $this->answerGuidance(
                    $items,
                    $includeXyz,
                    $this->schema->measure($table, $measure)['label'],
                ),
            ] + $this->sourceMeta($period), 'ABC/XYZ-анализ построен');
        });
    }

    /**
     * Насколько показатель держится на узкой верхушке ассортимента.
     *
     * Вопрос «насколько выручка зависит от узкой группы товаров» прежде
     * уходил в обычный рейтинг, и модель считала концентрацию сама: брала
     * долю двух показанных строк — 5,34 % — и называла это сильной
     * зависимостью. Утверждение опровергало собственное число.
     *
     * Здесь доли считаются от долей ассортимента, а не от числа строк:
     * «первый процент наименований даёт треть выручки» сравнимо между
     * магазинами и не зависит от того, сколько строк попросили показать.
     *
     * @param  list<array<string, mixed>>  $items  отсортированы по убыванию
     * @return array<string, mixed>
     */
    private function concentration(array $items): array
    {
        $total = $this->sumOf($items);
        $count = count($items);

        if ($count === 0 || $total <= 0.0) {
            return [];
        }

        $shares = [];

        foreach ([1, 5, 10, 20] as $percent) {
            $take = max(1, (int) ceil($count * $percent / 100));
            $shares['top_'.$percent.'_percent_of_items'] = [
                'items' => $take,
                'share_percent' => Metrics::share($this->sumOf(array_slice($items, 0, $take)), $total),
            ];
        }

        // Сколько позиций набирают половину показателя — самая наглядная
        // мера зависимости: её можно назвать вслух одним числом.
        $half = 0;
        $running = 0.0;

        foreach ($items as $item) {
            $running += (float) ($item['value'] ?? 0);
            $half++;

            if ($running >= $total / 2) {
                break;
            }
        }

        return $shares + [
            'items_total' => $count,
            'items_for_half' => $half,
            'items_for_half_percent' => Metrics::share((float) $half, (float) $count),
        ];
    }

    /**
     * Разбить позиции на группы A, B и C по накопленному вкладу.
     *
     * Классификация идёт по всему ассортименту, а не по верхушке рейтинга.
     * Прежде здесь стоял `LIMIT 500` — тот же предел, что и у выдачи, — и
     * границы групп считались от суммы этих пятисот строк. На живом прогоне
     * это дало ответ «вывести 81 позицию группы C» при настоящей группе C
     * в 5240 позиций: «хвостом» объявлялись товары с 420-го по 500-е место
     * по обороту, то есть верхние пять процентов ассортимента. Ошибка не
     * выглядела ошибкой — доли складывались в сто процентов, вывод звучал
     * уверенно, и проверка чисел его пропускала: числа-то из витрины.
     *
     * Предел остался, но он теперь на два порядка выше выдачи и служит
     * защитой от кардинальности, а не рабочим режимом. Если он всё же
     * достигнут, об этом сказано в ответе: усечение, о котором не сказано,
     * — это и есть та самая ошибка.
     *
     * @return array{items: list<array<string, mixed>>, truncated: bool}
     */
    private function classifyAbc(string $table, string $dimension, string $measure, string $where): array
    {
        $sql = sprintf(
            'SELECT %s AS item, %s AS value FROM %s WHERE %s GROUP BY item HAVING value > 0 '
                .'ORDER BY value DESC LIMIT %d',
            $dimension,
            $this->schema->measureExpression($table, $measure),
            $this->schema->qualifiedName($table),
            $where,
            self::MAX_CLASSIFIED,
        );

        $rows = $this->fetch($sql);

        $values = array_map(fn (array $row): float => $this->floatOrZero($row['value'] ?? null), $rows);
        $total = array_sum($values);

        if ($total <= 0.0) {
            return ['items' => [], 'truncated' => false];
        }

        $items = [];
        $cumulative = 0.0;

        foreach ($rows as $index => $row) {
            $value = $values[$index];
            $cumulative += $value;
            $cumulativeShare = 100 * $cumulative / $total;

            $items[] = [
                'item' => (string) ($row['item'] ?? ''),
                'value' => Metrics::round($value, 2),
                'share_percent' => Metrics::share($value, $total),
                'cumulative_share_percent' => Metrics::round($cumulativeShare, 2),
                'abc_group' => $this->abcGroup($cumulativeShare),
                'rank' => $index + 1,
            ];
        }

        return ['items' => $items, 'truncated' => count($rows) >= self::MAX_CLASSIFIED];
    }

    private function abcGroup(float $cumulativeShare): string
    {
        return match (true) {
            $cumulativeShare <= self::ABC_A_THRESHOLD => 'A',
            $cumulativeShare <= self::ABC_B_THRESHOLD => 'B',
            default => 'C',
        };
    }

    /**
     * Добавить XYZ-группу по стабильности продаж во времени.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array<string, mixed>>
     */
    private function applyXyz(
        array $items,
        string $table,
        string $dimension,
        string $measure,
        string $grain,
        string $where,
        array $period,
    ): array {
        // Сколько всего периодов в интервале: позиция, продававшаяся
        // в 2 месяца из 12, нестабильна, даже если в эти два месяца
        // объём был одинаковым. Без добивки нулями она попала бы в X.
        $totalBuckets = $this->countBuckets($period, $grain);

        // Ряд «позиция × период» целиком в приложение не едет: на трёх месяцах реального ассортимента это 244 тысячи
        // строк при пределе ответа в 200 тысяч, и анализ падал с «витрина недоступна». Вместо ряда приходит по одной
        // строке на позицию — сумма значений, сумма квадратов и число периодов с продажами. Этого достаточно для
        // коэффициента вариации: периоды без продаж равны нулю и в обе суммы ничего не добавляют, а их число известно.
        $sql = sprintf(
            'SELECT item, sum(value) AS total, sum(value * value) AS squares, count() AS observed FROM ('
                .'SELECT %s AS item, %s AS bucket, %s AS value FROM %s WHERE %s GROUP BY item, bucket'
                .') GROUP BY item',
            $dimension,
            $this->schema->dimensionExpression($table, $grain),
            $this->schema->measureExpression($table, $measure),
            $this->schema->qualifiedName($table),
            $where,
        );

        $moments = [];

        foreach ($this->fetch($sql) as $row) {
            $moments[(string) ($row['item'] ?? '')] = [
                'total' => $this->floatOrZero($row['total'] ?? null),
                'squares' => $this->floatOrZero($row['squares'] ?? null),
                'observed' => (int) ($row['observed'] ?? 0),
            ];
        }

        foreach ($items as $index => $item) {
            $moment = $moments[$item['item']] ?? ['total' => 0.0, 'squares' => 0.0, 'observed' => 0];

            // Периодов с продажами не бывает больше, чем всего: страховка, если граница периода посчитана уже.
            $periods = max($totalBuckets, $moment['observed']);

            $variation = $periods >= self::MIN_PERIODS_FOR_XYZ
                ? $this->variationFromMoments($moment['total'], $moment['squares'], $periods)
                : null;

            $items[$index]['periods_with_sales'] = $moment['observed'];
            $items[$index]['periods_total'] = $periods;
            $items[$index]['variation_percent'] = $variation;
            $items[$index]['xyz_group'] = $this->xyzGroup($variation);
            $items[$index]['group'] = $item['abc_group'].$this->xyzGroup($variation);
        }

        return $items;
    }

    /**
     * Коэффициент вариации ряда из $periods значений по сумме значений и сумме их квадратов.
     *
     * Та же величина, что и Metrics::coefficientOfVariation: выборочное отклонение (делитель n − 1) к модулю среднего.
     * Периоды без продаж входят нулями, поэтому в суммах их нет, а в n они есть.
     */
    private function variationFromMoments(float $total, float $squares, int $periods): ?float
    {
        if ($periods < 2 || $total == 0.0) {
            return null;
        }

        $mean = $total / $periods;
        $sumOfSquaredDeviations = max(0.0, $squares - $total * $mean);
        $deviation = sqrt($sumOfSquaredDeviations / ($periods - 1));

        return Metrics::round(100 * $deviation / abs($mean), 2);
    }

    private function xyzGroup(?float $variation): string
    {
        // Неопределённый коэффициент означает, что ряд слишком короткий
        // для оценки. Такую позицию честнее отнести к нерегулярным,
        // чем объявить стабильной.
        if ($variation === null) {
            return 'Z';
        }

        return match (true) {
            $variation <= self::XYZ_X_THRESHOLD => 'X',
            $variation <= self::XYZ_Y_THRESHOLD => 'Y',
            default => 'Z',
        };
    }

    /**
     * Какой шаг брать для оценки стабильности спроса.
     *
     * Прежний безусловный `month` на девяноста днях давал четыре точки, и
     * коэффициент вариации на таком ряду не различал ничего: на живом прогоне
     * в Z попал весь ассортимент до единой позиции. Инструмент это замечал и
     * дописывал оговорку, но совет «начинать пересмотр с группы CZ» всё равно
     * оставался советом ни о чём — CZ совпадала с C.
     *
     * Шаг выбирается так, чтобы точек было около десяти-пятнадцати: этого
     * хватает, чтобы вариация отражала спрос, и мало, чтобы она не отражала
     * день недели. Явно заданный аргумент имеет преимущество — вызывающий
     * мог выбрать шаг осознанно.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function resolveGrain(array $arguments, array $period): string
    {
        $requested = $arguments['xyz_grain'] ?? null;

        if (is_string($requested) && in_array($requested, ['day', 'week', 'month'], true)) {
            return $requested;
        }

        return match (true) {
            $period['days'] <= 21 => 'day',
            $period['days'] <= 180 => 'week',
            default => 'month',
        };
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function countBuckets(array $period, string $grain): int
    {
        $start = new \DateTimeImmutable($period['start']);
        $end = new \DateTimeImmutable($period['end']);
        $days = $period['days'];

        return match ($grain) {
            'day' => $days,
            // Неделя в витрине начинается с понедельника, поэтому неполные недели по краям тоже считаются: 90 дней
            // с воскресенья по пятницу задевают 14 недель, а не 13.
            'week' => max(1, intdiv((int) $start->modify('monday this week')->diff($end->modify('monday this week'))->days, 7) + 1),
            default => max(1, (((int) $end->format('Y') - (int) $start->format('Y')) * 12)
                + ((int) $end->format('n') - (int) $start->format('n')) + 1),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, array{count: int, value: float, share_percent: float|null}>
     */
    private function groupSummary(array $items, bool $includeXyz): array
    {
        $total = array_sum(array_map(static fn (array $item): float => (float) $item['value'], $items));
        $key = $includeXyz ? 'group' : 'abc_group';
        $summary = [];

        foreach ($items as $item) {
            $group = (string) ($item[$key] ?? $item['abc_group']);

            $summary[$group] ??= ['count' => 0, 'value' => 0.0, 'share_percent' => null];
            $summary[$group]['count']++;
            $summary[$group]['value'] += (float) $item['value'];
        }

        foreach ($summary as $group => $data) {
            $summary[$group]['value'] = Metrics::round($data['value'], 2);
            $summary[$group]['share_percent'] = Metrics::share($data['value'], $total);
        }

        ksort($summary);

        return $summary;
    }

    /**
     * Вывод в виде действий, а не описания групп.
     *
     * Прежний текст перечислял, сколько позиций попало в какую группу, и
     * модель пересказывала это дословно: на вопрос «что можно улучшить
     * в магазине» приходил разбор устройства ABC/XYZ вместо ответа. Между тем
     * из тех же чисел следует решение, и посчитать его должно приложение —
     * сколько денег лежит в слабых позициях и сколько держится на сильных.
     *
     * Оговорка про неразличающий XYZ добавлена по живому прогону: на этих
     * данных все позиции попали в Z, и упоминание «нерегулярного спроса»
     * звучало как найденная особенность отдельной группы, хотя относится
     * ко всему ассортименту.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function conclusion(array $items, bool $includeXyz, string $unit = '', string $label = 'результата'): string
    {
        $groupA = array_filter($items, static fn (array $item): bool => $item['abc_group'] === 'A');
        $groupC = array_filter($items, static fn (array $item): bool => $item['abc_group'] === 'C');

        $conclusion = sprintf(
            'ЧТО ДЕРЖАТЬ: %d позиций группы A дают до %s%% показателя «%s» — из них нельзя '
                .'выпадать наличию. ЧТО ПЕРЕСМОТРЕТЬ: %d позиций группы C, вместе %s%s '
                .'(%s%% показателя «%s»). Всего позиций: %d.',
            count($groupA),
            self::ABC_A_THRESHOLD,
            $label,
            count($groupC),
            Metrics::round($this->sumOf($groupC), 2),
            $unit === '' ? '' : ' '.$unit,
            Metrics::share($this->sumOf($groupC), $this->sumOf($items)),
            $label,
            count($items),
        );

        if ($includeXyz) {
            $cz = array_filter($items, static fn (array $item): bool => ($item['group'] ?? '') === 'CZ');

            $conclusion .= sprintf(
                ' Из них %d позиций ещё и с нерегулярным спросом (группа CZ) — начинать пересмотр с них.',
                count($cz),
            );

        }

        // Принадлежность к группе называет приложение, а не модель.
        //
        // Прежде вывод сообщал только размеры групп, а перечень позиций лежал
        // отдельным полем — и живой ответ отнёс к группе C «Молочные продукты»
        // и «Кондитерские изделия», которые на деле входят в группу A: они
        // четвёртая и пятая по обороту. Числа в ответе были настоящие, ошибка
        // была в том, к чему они отнесены, и ни один рубеж её не ловит.
        //
        // Выбор строки из таблицы — как раз то, чего маленькая модель
        // не делает надёжно, поэтому строки названы здесь готовым текстом.
        $namesA = $this->namesOf($groupA, 3);
        $namesC = $this->namesOf($groupC, 3);

        if ($namesA !== '') {
            $conclusion .= sprintf(' В группе A: %s.', $namesA);
        }

        if ($namesC !== '') {
            $conclusion .= sprintf(' В группе C: %s.', $namesC);
        }

        // Ритм спроса — тоже готовым текстом. Вопрос «кто продаётся ровно,
        // а кто рывками» модель отвечала «в выводе нет признака регулярности»
        // и заодно называла группу A стабильной, хотя A — про вклад, а не
        // про ровность. Обе строки выбраны здесь, вместе с числом вариации.
        if ($includeXyz) {
            $conclusion .= $this->rhythmVerdict($items);
        }

        // Концентрация названа числом здесь же: считать её самостоятельно
        // модель пыталась и ошибалась — брала долю двух показанных строк
        // и называла пять процентов сильной зависимостью.
        $conc = $this->concentration($items);

        if ($conc !== []) {
            $conclusion .= sprintf(
                ' КОНЦЕНТРАЦИЯ: половину показателя «%s» набирают %d позиций из %d (%s%% ассортимента); '
                    .'первый процент наименований (%d позиций) даёт %s%%, первые 10%% — %s%%.',
                $label,
                $conc['items_for_half'],
                $conc['items_total'],
                $conc['items_for_half_percent'],
                $conc['top_1_percent_of_items']['items'],
                $conc['top_1_percent_of_items']['share_percent'],
                $conc['top_10_percent_of_items']['share_percent'],
            );
        }

        return $conclusion;
    }

    /**
     * Упорядочить перечень позиций под заданный вопрос.
     *
     * По умолчанию порядок прежний — по вкладу в показатель. Режим rhythm
     * ставит вперёд самые ровные, а следом самые рваные: спрошены как раз
     * они, и находиться они должны там, куда модель смотрит в первую очередь.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, mixed>>
     */
    private function orderItems(array $items, array $arguments, bool $includeXyz): array
    {
        if (! $includeXyz || ($arguments['sort_items'] ?? 'contribution') !== 'rhythm') {
            return $items;
        }

        $rated = $this->ratedByRhythm($items);

        if (count($rated) < 4) {
            return $items;
        }

        // Ровные и рваные идут вперемежку с обоих концов, чтобы обрезание
        // перечня по limit не отсекло одну из двух половин ответа.
        $steady = array_slice($rated, 0, 25);
        $erratic = array_reverse(array_slice($rated, -25));
        $shown = [];

        foreach (array_map(null, $steady, $erratic) as [$a, $b]) {
            if ($a !== null) {
                $shown[] = $a;
            }
            if ($b !== null) {
                $shown[] = $b;
            }
        }

        return $shown;
    }

    /**
     * Позиции, у которых ровность спроса вообще определена.
     *
     * Сравниваются только те, что продавались хотя бы в половине периодов:
     * позиция с одной продажей за квартал формально «ровная» — у неё нечему
     * колебаться, — и в ответе она выглядела бы образцом стабильности.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>> от самых ровных к самым рваным
     */
    private function ratedByRhythm(array $items): array
    {
        $rated = array_values(array_filter($items, static function (array $item): bool {
            $total = (int) ($item['periods_total'] ?? 0);

            return ($item['variation_percent'] ?? null) !== null
                && $total > 0
                && (int) ($item['periods_with_sales'] ?? 0) >= (int) ceil($total / 2);
        }));

        usort($rated, static fn (array $a, array $b): int => $a['variation_percent'] <=> $b['variation_percent']);

        return $rated;
    }

    /**
     * Самые ровные и самые рваные позиции — с числом вариации у каждой.
     *
     * Сравниваются только те, что продавались хотя бы в половине периодов:
     * позиция с одной продажей за квартал формально «ровная» — у неё нечему
     * колебаться, — и в ответе она выглядела бы образцом стабильности.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function rhythmVerdict(array $items): string
    {
        $rated = $this->ratedByRhythm($items);

        if (count($rated) < 4) {
            return '';
        }

        $line = static fn (array $item): string => sprintf(
            '«%s» (%s%%)',
            (string) ($item['item'] ?? ''),
            $item['variation_percent'],
        );

        $steady = array_map($line, array_slice($rated, 0, 3));
        $erratic = array_map($line, array_reverse(array_slice($rated, -3)));

        return sprintf(
            ' РИТМ СПРОСА (коэффициент вариации, меньше — ровнее): ровнее всего продаются %s; '
                .'рывками — %s. Группы A, B и C к ровности отношения не имеют: они про вклад '
                .'в показатель, ровность — это X, Y и Z.',
            implode(', ', $steady),
            implode(', ', $erratic),
        );
    }

    /**
     * Названия первых позиций группы — списком, готовым к переносу в ответ.
     *
     * @param  iterable<array<string, mixed>>  $items
     */
    private function namesOf(iterable $items, int $count): string
    {
        $names = [];

        foreach ($items as $item) {
            $names[] = '«'.((string) ($item['item'] ?? '')).'»';

            if (count($names) >= $count) {
                break;
            }
        }

        return $names === [] ? '' : implode(', ', $names);
    }

    /**
     * Указания модели держатся отдельно от фактов — их нельзя пересказывать
     * пользователю, а модель этого различия не делает. Разделение позволяет
     * снять указания из готового ответа дословно, тем же текстом, который
     * был отправлен, вместо ловли служебных фраз по списку слов.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function answerGuidance(array $items, bool $includeXyz, string $label): string
    {
        $parts = [sprintf(
            'Отвечай действиями по этим числам, а не пересказом устройства групп ABC и XYZ. '
                .'Считался показатель «%s» — им и называй его, другими показателями не подменяй.',
            $label,
        )];

        // Оговорка про неразличающий XYZ добавлена по живому прогону: на этих
        // данных почти все позиции попали в Z, и упоминание «нерегулярного
        // спроса» звучало как найденная особенность отдельной группы, хотя
        // относится ко всему ассортименту.
        if ($includeXyz && ! $this->xyzDiscriminates($items)) {
            // Оговорка касается ГРУПП, а не самой вариации.
            //
            // Прежняя редакция запрещала строить вывод на XYZ вообще — и на
            // вопрос «кто продаётся ровно, а кто рывками» модель отвечала
            // «такого признака в данных нет», хотя коэффициент вариации есть
            // у каждой позиции и крайние из них названы в выводе поимённо.
            // Запрет должен закрывать ложное обобщение, а не сам показатель.
            $parts[] = 'Буква XYZ здесь почти у всех одна и та же, поэтому принадлежность к группе '
                .'за особенность отдельного товара не выдавай. Сам коэффициент вариации при этом '
                .'различает позиции: если спрашивают про ровность спроса, отвечай названными '
                .'в выводе крайними позициями и их процентами, а не буквой группы.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param  iterable<array<string, mixed>>  $items
     */
    private function sumOf(iterable $items): float
    {
        $sum = 0.0;

        foreach ($items as $item) {
            $sum += (float) ($item['value'] ?? 0.0);
        }

        return $sum;
    }

    /**
     * Различает ли XYZ хоть что-нибудь на этих данных.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function xyzDiscriminates(array $items): bool
    {
        if ($items === []) {
            return false;
        }

        $counts = [];

        foreach ($items as $item) {
            $group = (string) ($item['xyz_group'] ?? '');
            $counts[$group] = ($counts[$group] ?? 0) + 1;
        }

        // Девять десятых в одной группе — признак того, что мера ничего
        // не разделяет, а не того, что весь ассортимент такой.
        return max($counts) < count($items) * 0.9;
    }
}

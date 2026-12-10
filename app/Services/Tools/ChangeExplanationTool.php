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
 * Объяснение изменения показателя: за счёт чего он вырос или упал.
 *
 * Это то, ради чего аналитику вообще спрашивают. Вопрос «почему упала
 * выручка» требует разложить изменение на составляющие и назвать
 * конкретные позиции, а не пересказать две цифры.
 *
 * Считаются две вещи:
 *
 * 1. Раскладка «цена — объём — структура» (price/volume/mix) по продолжающим
 *    продаваться позициям плюс вклад новых и выбывших. Сумма всех эффектов
 *    тождественно равна общему изменению, и это проверяется в коде:
 *    если сходимость нарушена, инструмент честно сообщает об этом,
 *    а не выдаёт правдоподобную, но неверную раскладку.
 *
 * 2. Рейтинг позиций по вкладу в изменение — кто именно потянул вниз.
 *
 * Языковая модель к этим числам не прикасается: её дело — облечь готовый
 * результат в слова.
 */
final class ChangeExplanationTool extends AnalyticsBaseTool
{
    /**
     * Предел на число сопоставляемых элементов разреза.
     *
     * Защита от кардинальности, а не рабочий режим: ассортимент гипермаркета
     * в десять тысяч наименований проходит целиком. Итог считается по тому,
     * что попало в выборку, поэтому предел обязан быть заведомо выше числа
     * элементов — иначе он тихо превращается в ошибку в самом итоге.
     */
    private const MAX_ITEMS = 50000;

    /**
     * Допустимое расхождение при сверке раскладки с общим изменением, в рублях.
     * Нужен только для компенсации округлений при работе с плавающей точкой.
     */
    private const RECONCILIATION_TOLERANCE = 0.5;

    /**
     * Какую долю итога базового периода должна составлять позиция, чтобы войти в рейтинг по проценту.
     */
    private const RATE_FLOOR_SHARE = 0.0002;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'explain_change',
            description: 'Объяснить, почему показатель изменился между периодами: раскладка на эффекты '
                .'цены, объёма и структуры продаж, вклад новых и выбывших позиций, рейтинг конкретных '
                .'товаров или категорий по вкладу в изменение. Отвечает на вопросы «почему упала выручка», '
                .'«что дало рост», «кто главный виновник снижения маржи».',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'measure' => [
                        'type' => 'string',
                        'description' => 'Показатель. По умолчанию revenue. Раскладка цена/объём/структура '
                            .'считается только для revenue.',
                        'enum' => ['revenue', 'margin', 'quantity'],
                    ],
                    'dimension' => [
                        'type' => 'string',
                        'description' => 'В разрезе чего искать причины. По умолчанию product_name.',
                        'enum' => ['product_name', 'sku', 'category', 'warehouse'],
                    ],
                    'period' => ['type' => 'string', 'description' => 'Анализируемый период.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'baseline_start' => ['type' => 'string', 'description' => 'Начало периода, С КОТОРЫМ сравнивают, ГГГГ-ММ-ДД (вместо compare_to).'],
                    'baseline_end' => ['type' => 'string', 'description' => 'Конец периода, с которым сравнивают, ГГГГ-ММ-ДД.'],
                    'compare_to' => [
                        'type' => 'string',
                        'description' => 'С чем сравнивать. По умолчанию previous_period.',
                        'enum' => ['previous_period', 'same_period_last_year'],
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
                    'among_top' => [
                        'type' => 'integer',
                        'description' => 'Сравнивать только столько первых позиций разреза по показателю за анализируемый период («какая из этих пяти выросла»).',
                        'minimum' => 2,
                        'maximum' => 50,
                    ],
                    'list_changes' => [
                        'type' => 'string',
                        'description' => 'Перечислить все выросшие (up), все упавшие (down) или все позиции (all): «у каких магазинов упала выручка».',
                        'enum' => ['up', 'down', 'all'],
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько позиций показать в рейтингах роста и падения (по умолчанию 10).',
                        'minimum' => 1,
                        'maximum' => 50,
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
            $measure = (string) ($arguments['measure'] ?? 'revenue');
            $dimension = (string) ($arguments['dimension'] ?? 'product_name');
            $limit = max(1, min((int) ($arguments['limit'] ?? 10), 50));

            if (! in_array($measure, ['revenue', 'margin', 'quantity'], true)) {
                throw InvalidAnalyticsQueryException::unknownMeasure($measure, $table, ['revenue', 'margin', 'quantity']);
            }

            if (! in_array($dimension, ['product_name', 'sku', 'category', 'warehouse'], true)) {
                throw InvalidAnalyticsQueryException::unknownDimension(
                    $dimension,
                    $table,
                    ['product_name', 'sku', 'category', 'warehouse'],
                );
            }

            $current = $this->resolvePeriod($arguments);
            // Названный спрашивающим период сравнения: «сентябрь против августа» — это август,
            // а не «предыдущие N дней», которые для неполного месяца приходятся на другие числа.
            $baselineNamed = $this->stringOrNull($arguments['baseline_start'] ?? null) !== null
                && $this->stringOrNull($arguments['baseline_end'] ?? null) !== null;

            $baseline = match (true) {
                $baselineNamed => $this->periods->resolve(
                    null,
                    $this->stringOrNull($arguments['baseline_start'] ?? null),
                    $this->stringOrNull($arguments['baseline_end'] ?? null),
                ),
                ($arguments['compare_to'] ?? 'previous_period') === 'same_period_last_year' => $this->periods->samePeriodLastYear($current),
                default => $this->periods->previousPeriod($current),
            };

            $filters = $this->buildFilters($arguments['filters'] ?? [], $table);

            $currentRows = $this->aggregate($table, $dimension, $current, $filters);
            $baselineRows = $this->aggregate($table, $dimension, $baseline, $filters);

            if ($currentRows === [] && $baselineRows === []) {
                return $this->success([
                    'measure' => $measure,
                    'dimension' => $dimension,
                    'conclusion' => 'Ни в одном из периодов продаж нет — объяснять нечего. '
                        .'Сообщи пользователю об отсутствии данных.',
                ] + $this->sourceMeta($current), 'Данных за оба периода нет');
            }

            $amongTop = max(0, min((int) ($arguments['among_top'] ?? 0), 50));

            if ($amongTop > 0) {
                uasort($currentRows, static fn (array $a, array $b): int => $b[$measure] <=> $a[$measure]);
                $currentRows = array_slice($currentRows, 0, $amongTop, true);
                $baselineRows = array_intersect_key($baselineRows, $currentRows);
            }

            $comparison = $this->compare($currentRows, $baselineRows, $measure);
            $rates = $this->rateRankings($comparison, $limit);
            $listed = $this->listedChanges($comparison, (string) ($arguments['list_changes'] ?? ''), $current, $baseline, $dimension, $limit, $rates);

            return $this->success(($listed === null ? [] : ['answer_appendix' => $listed]) + [
                'measure' => $measure,
                'measure_label' => $this->schema->measure($table, $measure)['label'],
                'unit' => $this->schema->measure($table, $measure)['unit'],
                'dimension' => $dimension,
                'current_period' => $this->periodInfo($current),
                'baseline_period' => $this->periodInfo($baseline),
                'totals' => $comparison['totals'],
                // «Во сколько раз A больше B» — отношение считает инструмент: модель вычитала и сравнивала в уме и писала
                // «август больше января» при 607 против 684 млн.
                'ratio_text' => $this->ratioText($comparison['totals'], $this->schema->measure($table, $measure)['label'], $current, $baseline),
                'coverage' => max(count($currentRows), count($baselineRows)) >= self::MAX_ITEMS
                    ? sprintf(
                        'ВНИМАНИЕ: элементов разреза больше %d, сопоставлены не все. Итог изменения '
                            .'занижен — назови его приблизительным и не выдавай за полную величину.',
                        self::MAX_ITEMS,
                    )
                    : 'Итог посчитан по всем элементам разреза за оба периода.',
                'decomposition' => $measure === 'revenue'
                    ? $this->decompose($currentRows, $baselineRows, $comparison['totals']['change_absolute'])
                    : null,
                'top_growth_drivers' => array_slice($comparison['growth'], 0, $limit),
                'top_decline_drivers' => array_slice($comparison['decline'], 0, $limit),
            ] + $rates + [
                'conclusion' => $amongTop > 0
                    ? $this->amongTopConclusion($comparison, $amongTop)
                    : $this->conclusion($comparison, $measure, $dimension, $limit),
            ] + $this->withComparisonNote($this->sourceMeta($current), $current, $baseline, $baselineNamed), 'Изменение разложено на составляющие');
        });
    }

    /**
     * Рейтинги по темпу изменения — в процентах, а не в рублях.
     *
     * «Быстрее всего растёт» спрашивает про проценты, а рейтинг вкладов сортирует рубли: модель собирала процентный рейтинг
     * из пятнадцати строк вкладов сама и пропускала позиции (в ответе «быстрее всех» стояло +171%, когда в тех же строках было +450%).
     * Позиции с малой базой дают огромные проценты от копеек, поэтому в рейтинг входят только те, чья величина в базовом периоде
     * не меньше доли от итога базового периода — порог назван в ответе.
     *
     * @param  array{totals: array<string, mixed>, growth: list<array<string, mixed>>, decline: list<array<string, mixed>>}  $comparison
     * @return array<string, mixed>
     */
    private function rateRankings(array $comparison, int $limit): array
    {
        $floor = round(max(0.0, (float) $comparison['totals']['baseline']) * self::RATE_FLOOR_SHARE, 2);

        $eligible = static fn (array $item): bool => $item['change_percent'] !== null && (float) $item['baseline'] > 0.0 && (float) $item['baseline'] >= $floor;

        $growth = array_values(array_filter($comparison['growth'], $eligible));
        $decline = array_values(array_filter($comparison['decline'], $eligible));

        usort($growth, static fn (array $a, array $b): int => $b['change_percent'] <=> $a['change_percent']);
        usort($decline, static fn (array $a, array $b): int => $a['change_percent'] <=> $b['change_percent']);

        return [
            'top_growth_rates' => array_slice($growth, 0, $limit),
            'top_decline_rates' => array_slice($decline, 0, $limit),
            'rate_floor' => [
                'baseline_min' => $floor,
                'note' => sprintf(
                    'В рейтинги по проценту (top_growth_rates, top_decline_rates) входят только позиции, у которых в базовом периоде было не меньше %s: рост от малой базы даёт огромные проценты и ничего не говорит о размере. Этот порог назови в ответе, если приводишь проценты.',
                    number_format($floor, 2, ',', ' '),
                ),
            ],
        ];
    }

    /**
     * «Какая из них выросла больше всего»: ответ — названная позиция, а не изменение их суммы.
     *
     * Общий вывод начинался с итога («показатель снизился»), и ответом становилось «не вырос, а снизился».
     *
     * @param  array{totals: array<string, mixed>, growth: list<array<string, mixed>>, decline: list<array<string, mixed>>}  $comparison
     */
    private function amongTopConclusion(array $comparison, int $amongTop): string
    {
        $describe = static fn (array $item): string => sprintf(
            '«%s» (%s%s%s)',
            $item['item'],
            $item['change_absolute'] > 0 ? '+' : '',
            number_format((float) $item['change_absolute'], 2, ',', ' '),
            $item['change_percent'] === null ? '' : ', '.($item['change_absolute'] > 0 ? '+' : '').str_replace('.', ',', (string) $item['change_percent']).'%',
        );
        $growth = $comparison['growth'][0] ?? null;
        $decline = $comparison['decline'][0] ?? null;

        return trim(sprintf(
            'Среди первых %d позиций за анализируемый период %s%s Выросли: %d, снизились: %d.',
            $amongTop,
            $growth === null ? 'ни одна не выросла.' : 'больше всего выросла '.$describe($growth).'.',
            $decline === null ? '' : ' Сильнее всего снизилась '.$describe($decline).'.',
            count($comparison['growth']),
            count($comparison['decline']),
        ));
    }

    /**
     * Полный перечень изменений: на «у каких магазинов упала выручка» модель называла три из шестнадцати.
     *
     * @param  array{totals: array<string, mixed>, growth: list<array<string, mixed>>, decline: list<array<string, mixed>>}  $comparison
     * @param  array{start: string, end: string, label: string, days: int}  $current
     * @param  array{start: string, end: string, label: string, days: int}  $baseline
     * @param  array<string, mixed>  $rates  рейтинги по проценту (rateRankings)
     */
    private function listedChanges(array $comparison, string $which, array $current, array $baseline, string $dimension, int $limit = 10, array $rates = []): ?string
    {
        $items = match ($which) {
            'up' => $comparison['growth'],
            'down' => $comparison['decline'],
            'all' => [...$comparison['growth'], ...array_reverse($comparison['decline'])],
            // Верх рейтинга длиной в названное число: «какие 5 товаров выросли сильнее всего» называли тремя.
            'top_up' => array_slice($comparison['growth'], 0, $limit),
            'top_down' => array_slice($comparison['decline'], 0, $limit),
            'top_rate_up' => (array) ($rates['top_growth_rates'] ?? []),
            'top_rate_down' => (array) ($rates['top_decline_rates'] ?? []),
            default => null,
        };

        if ($items === null) {
            return null;
        }

        $span = static fn (array $period): string => date('d.m', (int) strtotime($period['start'])).'–'.date('d.m.Y', (int) strtotime($period['end']));
        $money = static fn (float $value): string => number_format($value, 2, ',', ' ');
        $what = match ($dimension) {
            'warehouse' => 'магазинов',
            'category' => 'категорий',
            default => 'позиций',
        };
        $floor = $this->money((float) ($rates['rate_floor']['baseline_min'] ?? 0));
        $title = str_starts_with($which, 'top_')
            ? sprintf(
                '*%s (%d)* (%s → %s)%s',
                match ($which) {
                    'top_up' => 'Сильнее всего выросли, по сумме изменения',
                    'top_down' => 'Сильнее всего снизились, по сумме изменения',
                    'top_rate_up' => 'Быстрее всего выросли, по проценту',
                    default => 'Быстрее всего снизились, по проценту',
                },
                count($items),
                $span($baseline),
                $span($current),
                str_starts_with($which, 'top_rate') ? sprintf('; в рейтинг входят позиции, у которых в базовом периоде было не меньше %s', $floor) : '',
            )
            : sprintf(
                '*%s %s: %d* (%s → %s)',
                match ($which) {
                    'up' => 'Выросло',
                    'down' => 'Снизилось',
                    default => 'Изменение',
                },
                $what,
                count($items),
                $span($baseline),
                $span($current),
            );

        $lines = array_map(static fn (array $item): string => sprintf(
            '- %s: %s → %s (%s%s%s)',
            $item['item'],
            $money((float) $item['baseline']),
            $money((float) $item['current']),
            $item['change_absolute'] > 0 ? '+' : '',
            $money((float) $item['change_absolute']),
            $item['change_percent'] === null ? '' : ', '.($item['change_absolute'] > 0 ? '+' : '').str_replace('.', ',', (string) $item['change_percent']).'%',
        ), array_slice($items, 0, 30));

        if (count($items) > 30) {
            $lines[] = 'и ещё '.(count($items) - 30);
        }

        return implode("\n", [$title, ...$lines]);
    }

    /**
     * Отношение первого периода ко второму готовой фразой.
     *
     * @param  array<string, mixed>  $totals
     * @param  array{start: string, end: string, label: string, days: int}  $current
     * @param  array{start: string, end: string, label: string, days: int}  $baseline
     */
    private function ratioText(array $totals, string $label, array $current, array $baseline): ?string
    {
        $first = (float) ($totals['current'] ?? 0);
        $second = (float) ($totals['baseline'] ?? 0);

        if ($second <= 0.0) {
            return null;
        }

        $ratio = $first / $second;

        return sprintf(
            '%s первого периода (%s — %s) составляет %s от второго (%s — %s): %s.',
            $label,
            date('d.m.Y', (int) strtotime($current['start'])),
            date('d.m.Y', (int) strtotime($current['end'])),
            number_format($ratio, 2, ',', ' '),
            date('d.m.Y', (int) strtotime($baseline['start'])),
            date('d.m.Y', (int) strtotime($baseline['end'])),
            $ratio >= 1 ? 'первый период БОЛЬШЕ второго в '.number_format($ratio, 2, ',', ' ').' раза' : 'первый период МЕНЬШЕ второго, а не больше',
        );
    }

    /**
     * Оговорка о том, какие именно периоды сравнивались.
     *
     * Периоды сравнения, названные вопросом, могут быть короче календарных месяцев (неполный
     * сентябрь против первых 28 дней августа). Читатель обязан увидеть, что сравнение идёт
     * по одинаковым отрезкам: приложение дописывает это само, а не просит об этом модель.
     *
     * @param  array<string, mixed>  $meta
     * @param  array{start: string, end: string, label: string, days: int}  $current
     * @param  array{start: string, end: string, label: string, days: int}  $baseline
     * @return array<string, mixed>
     */
    private function withComparisonNote(array $meta, array $current, array $baseline, bool $baselineNamed): array
    {
        // База сравнения называется всегда. Когда её не назвали в вопросе («какие товары растут»), это предыдущий отрезок такой же
        // длины, а не календарный месяц: «рост за 1–28 сентября» читался как рост к августу целиком.
        $note = sprintf(
            'Сравниваются периоды: %s и %s%s.',
            date('d.m.Y', (int) strtotime($current['start'])).' – '.date('d.m.Y', (int) strtotime($current['end'])),
            date('d.m.Y', (int) strtotime($baseline['start'])).' – '.date('d.m.Y', (int) strtotime($baseline['end'])),
            $baselineNamed ? '' : sprintf(' (предыдущий отрезок такой же длины, %d дн.)', $current['days']),
        );

        $meta['period_warning'] = trim(((string) ($meta['period_warning'] ?? '')).' '.$note);

        return $meta;
    }

    /**
     * Собрать выручку, количество и маржу по каждому элементу разреза.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, array{revenue: float, quantity: float, margin: float}>
     */
    private function aggregate(string $table, string $dimension, array $period, array $filters): array
    {
        // Порядок задан явно, а предел поднят на порядок выше реального
        // ассортимента. Прежний `LIMIT 2000` без сортировки брал произвольные
        // две тысячи групп, и от них же считался итог: на живом прогоне
        // инструмент объявил «выручка выросла на 750 430 (2,82%)», тогда как
        // июль к июню дал +7 315 538 (+7,23%). Разложение при этом сходилось
        // с собственным усечённым итогом и рапортовало reconciled: true —
        // самопроверка подтверждала число, ошибочное вчетверо.
        // Псевдонимы агрегатов не повторяют имён колонок. Повтор здесь стоит
        // дорого вдвойне: ORDER BY по такому псевдониму ClickHouse разбирает
        // как сортировку по колонке и отвечает ILLEGAL_AGGREGATION, а клиент
        // превращает эту ошибку в пустой результат — запрос «отрабатывает»
        // и молчит. Ровно на это и поставлен сторож в AnalyticsQueryShapeTest.
        $sql = sprintf(
            'SELECT %s AS item, sum(revenue) AS rev_sum, sum(quantity) AS qty_sum, sum(margin) AS mrg_sum '
                .'FROM %s WHERE %s GROUP BY item ORDER BY rev_sum DESC LIMIT %d',
            $dimension,
            $this->schema->qualifiedName($table),
            $this->compiler->compileWhere($table, $period, $filters),
            self::MAX_ITEMS,
        );

        $aggregated = [];

        foreach ($this->fetch($sql) as $row) {
            $item = (string) ($row['item'] ?? '');

            // Продажи без названия категории входят в итог: пропуск давал «+1,99%» вместо «+2,01%».
            if ($item === '') {
                $item = $dimension === 'category' ? 'Без категории' : 'Без названия';
            }

            $aggregated[$item] = [
                'revenue' => $this->floatOrZero($row['rev_sum'] ?? null),
                'quantity' => $this->floatOrZero($row['qty_sum'] ?? null),
                'margin' => $this->floatOrZero($row['mrg_sum'] ?? null),
            ];
        }

        return $aggregated;
    }

    /**
     * Сопоставить периоды и отранжировать вклад каждого элемента.
     *
     * @param  array<string, array{revenue: float, quantity: float, margin: float}>  $current
     * @param  array<string, array{revenue: float, quantity: float, margin: float}>  $baseline
     * @return array{totals: array<string, mixed>, growth: list<array<string, mixed>>, decline: list<array<string, mixed>>}
     */
    private function compare(array $current, array $baseline, string $measure): array
    {
        $currentTotal = array_sum(array_column($current, $measure));
        $baselineTotal = array_sum(array_column($baseline, $measure));
        $totalChange = $currentTotal - $baselineTotal;

        $items = [];

        foreach (array_unique([...array_keys($current), ...array_keys($baseline)]) as $item) {
            $currentValue = $current[$item][$measure] ?? 0.0;
            $baselineValue = $baseline[$item][$measure] ?? 0.0;
            $change = $currentValue - $baselineValue;

            if (abs($change) < 0.005) {
                continue;
            }

            $items[] = [
                'item' => $item,
                'current' => Metrics::round($currentValue, 2),
                'baseline' => Metrics::round($baselineValue, 2),
                'change_absolute' => Metrics::round($change, 2),
                'change_percent' => Metrics::growth($currentValue, $baselineValue),
                // Вклад в общее изменение: показывает, какую часть падения
                // объясняет именно эта позиция.
                'contribution_percent' => Metrics::share($change, $totalChange),
                'status' => match (true) {
                    $baselineValue == 0.0 => 'новая позиция',
                    $currentValue == 0.0 => 'выбыла из продаж',
                    default => $change > 0 ? 'рост' : 'снижение',
                },
            ];
        }

        usort($items, static fn (array $a, array $b): int => $b['change_absolute'] <=> $a['change_absolute']);

        $growth = array_values(array_filter($items, static fn (array $i): bool => $i['change_absolute'] > 0));
        $decline = array_values(array_filter($items, static fn (array $i): bool => $i['change_absolute'] < 0));

        // Падения сортируются от самого большого по модулю.
        usort($decline, static fn (array $a, array $b): int => $a['change_absolute'] <=> $b['change_absolute']);

        return [
            'totals' => [
                'current' => Metrics::round($currentTotal, 2),
                'baseline' => Metrics::round($baselineTotal, 2),
                'change_absolute' => Metrics::round($totalChange, 2),
                'change_percent' => Metrics::growth($currentTotal, $baselineTotal),
                'items_current' => count($current),
                'items_baseline' => count($baseline),
            ],
            'growth' => $growth,
            'decline' => $decline,
        ];
    }

    /**
     * Раскладка изменения выручки на эффекты цены, объёма и структуры.
     *
     * По продолжающим продаваться позициям:
     *   эффект цены     = (Ц₁ − Ц₀) × К₀
     *   эффект объёма   = (К₁ − К₀) × Ц₀
     *   эффект структуры = (Ц₁ − Ц₀) × (К₁ − К₀)
     *
     * Сумма трёх эффектов тождественно равна Ц₁К₁ − Ц₀К₀, поэтому вместе
     * с вкладом новых и выбывших позиций раскладка обязана сойтись
     * с общим изменением. Сходимость проверяется явно.
     *
     * @param  array<string, array{revenue: float, quantity: float, margin: float}>  $current
     * @param  array<string, array{revenue: float, quantity: float, margin: float}>  $baseline
     * @return array<string, mixed>
     */
    private function decompose(array $current, array $baseline, float $totalChange): array
    {
        $priceEffect = 0.0;
        $volumeEffect = 0.0;
        $mixEffect = 0.0;
        $newEffect = 0.0;
        $lostEffect = 0.0;
        $notComparable = 0;

        foreach (array_unique([...array_keys($current), ...array_keys($baseline)]) as $item) {
            $currentItem = $current[$item] ?? null;
            $baselineItem = $baseline[$item] ?? null;

            if ($baselineItem === null) {
                $newEffect += $currentItem['revenue'];

                continue;
            }

            if ($currentItem === null) {
                $lostEffect -= $baselineItem['revenue'];

                continue;
            }

            // Без количества цену вычислить нельзя (деление на ноль).
            // Такие позиции относим к неразложимым и учитываем целиком,
            // чтобы раскладка всё равно сошлась с общим изменением.
            if ($currentItem['quantity'] == 0.0 || $baselineItem['quantity'] == 0.0) {
                $notComparable++;
                $newEffect += $currentItem['revenue'] - $baselineItem['revenue'];

                continue;
            }

            $currentPrice = $currentItem['revenue'] / $currentItem['quantity'];
            $baselinePrice = $baselineItem['revenue'] / $baselineItem['quantity'];
            $priceDelta = $currentPrice - $baselinePrice;
            $quantityDelta = $currentItem['quantity'] - $baselineItem['quantity'];

            $priceEffect += $priceDelta * $baselineItem['quantity'];
            $volumeEffect += $quantityDelta * $baselinePrice;
            $mixEffect += $priceDelta * $quantityDelta;
        }

        $sum = $priceEffect + $volumeEffect + $mixEffect + $newEffect + $lostEffect;
        $reconciled = abs($sum - $totalChange) <= self::RECONCILIATION_TOLERANCE;

        return [
            'price_effect' => Metrics::round($priceEffect, 2),
            'volume_effect' => Metrics::round($volumeEffect, 2),
            'mix_effect' => Metrics::round($mixEffect, 2),
            'new_items_effect' => Metrics::round($newEffect, 2),
            'lost_items_effect' => Metrics::round($lostEffect, 2),
            'effects_sum' => Metrics::round($sum, 2),
            'total_change' => Metrics::round($totalChange, 2),
            'reconciled' => $reconciled,
            // Все пять составляющих одной строкой: по частям (цена, новые, структура) модель теряла объём и выбывшие позиции.
            'breakdown_text' => $reconciled
                ? sprintf(
                    'Изменение %s складывается из пяти составляющих: цена %s; объём %s; структура %s; новые позиции %s; выбывшие позиции %s.',
                    $this->signed($totalChange),
                    $this->signed($priceEffect),
                    $this->signed($volumeEffect),
                    $this->signed($mixEffect),
                    $this->signed($newEffect),
                    $this->signed($lostEffect),
                )
                : null,
            'not_comparable_items' => $notComparable,
            'interpretation' => $reconciled
                ? 'Эффект цены — изменение средней цены при прежних объёмах. Эффект объёма — изменение '
                    .'количества при прежних ценах. Эффект структуры — их совместное влияние. '
                    .'Сумма эффектов сходится с общим изменением.'
                : 'ВНИМАНИЕ: раскладка не сошлась с общим изменением. Не приводи её пользователю как точную, '
                    .'ограничься общими цифрами изменения.',
        ];
    }

    private function money(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }

    private function signed(float $value): string
    {
        $rounded = Metrics::round($value, 2);

        return ($rounded > 0 ? '+' : ($rounded < 0 ? '−' : '')).number_format(abs($rounded), 2, ',', ' ');
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function periodInfo(array $period): array
    {
        return [
            'start' => $period['start'],
            'end' => $period['end'],
            'label' => $period['label'],
            'days' => $period['days'],
        ];
    }

    /**
     * @param  array{totals: array<string, mixed>, growth: list<array<string, mixed>>, decline: list<array<string, mixed>>}  $comparison
     */
    private function conclusion(array $comparison, string $measure, string $dimension, int $limit): string
    {
        $totals = $comparison['totals'];
        $change = (float) $totals['change_absolute'];
        $percent = $totals['change_percent'];

        $direction = match (true) {
            $change > 0 => 'вырос',
            $change < 0 => 'снизился',
            default => 'не изменился',
        };

        $conclusion = sprintf(
            'Показатель %s %s на %s (%s) относительно базового периода.',
            $measure,
            $direction,
            number_format(abs($change), 2, ',', ' '),
            $percent === null ? 'база равна нулю, процент не определён' : $percent.'%',
        );

        $topDecline = $comparison['decline'][0] ?? null;
        $topGrowth = $comparison['growth'][0] ?? null;

        if ($topDecline !== null) {
            $conclusion .= sprintf(
                ' Наибольшее снижение — «%s» (%s, вклад в изменение %s).',
                $topDecline['item'],
                number_format((float) $topDecline['change_absolute'], 2, ',', ' '),
                $topDecline['contribution_percent'] === null
                    ? 'не определён'
                    : $topDecline['contribution_percent'].'%',
            );
        }

        if ($topGrowth !== null) {
            $conclusion .= sprintf(
                ' Наибольший рост — «%s» (+%s).',
                $topGrowth['item'],
                number_format((float) $topGrowth['change_absolute'], 2, ',', ' '),
            );
        }

        return $conclusion.sprintf(' Разрез анализа: %s, показано до %d позиций в каждом рейтинге.', $dimension, $limit);
    }
}

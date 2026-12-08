<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Analytics\Metrics;
use App\Support\Currency;
use App\Support\Measures;

/**
 * Виджеты, привязанные к теме запроса.
 *
 * Остальные разборы панели строятся по форме данных: «есть ряд — рисуем
 * тренд». Здесь наоборот: форма подходит виджету только потому, что
 * инструмент отвечает на конкретный вопрос. Матрица ABC × XYZ существует
 * там, где есть ABC/XYZ-разбор; шкала «доля вернувшихся» — там, где инструмент
 * прямо назвал такую долю; таблица причин — там, где у недобора есть причина.
 * Виджет, чья тема не совпала с вопросом, — шум, а не анализ, поэтому по
 * умолчанию ничего не строится, а каждая ветка проверяет и форму, и смысл.
 *
 * Правила те же, что у соседних классов: число считается здесь и уезжает
 * в браузер готовым; клиент рисует и ничего не выводит сам. Названия и
 * подписи — тоже отсюда: клиент их не переводит.
 */
final class TopicWidgets
{
    /** Сколько шкал долей показывается: больше трёх читается как таблица. */
    private const MAX_PERCENT_GAUGES = 3;

    /** До скольких точек ряд считается коротким: значок сравнивает его первую и последнюю точки. */
    private const SHORT_SERIES = 12;

    /** Сколько строк несёт таблица позиций. */
    private const TABLE_ROWS = 10;

    /** Сколько столбцов вклада показывает водопад. */
    private const MAX_WATERFALL_STEPS = 12;

    /** Сколько пузырей ещё различимы. */
    private const MAX_BUBBLES = 60;

    private const ABC = ['A', 'B', 'C'];

    private const XYZ = ['X', 'Y', 'Z'];

    /** Блоки результата, где инструменты складывают готовые доли. */
    private const PERCENT_BLOCKS = ['customers', 'totals'];

    /** Блоки-списки: если все пусты, инструмент ничего не нашёл. */
    private const LIST_KEYS = ['rows', 'items', 'statuses', 'risen', 'list'];

    /**
     * Виджеты по форме и смыслу результата инструмента.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return list<array<string, mixed>>
     */
    public function fromToolCalls(array $toolCalls): array
    {
        $widgets = [];

        foreach ($toolCalls as $call) {
            $data = is_array($call->result) && ($call->result['success'] ?? false) === true
                ? ($call->result['data'] ?? null)
                : null;

            if (! is_array($data)) {
                continue;
            }

            array_push(
                $widgets,
                ...$this->sharePercents($data),
                ...$this->customerFunnel($data),
                ...$this->abcMatrix($data),
                ...$this->causes($data),
            );
        }

        return $widgets;
    }

    /**
     * Пустое состояние: инструмент отработал, но показывать нечего.
     *
     * Строится только тогда, когда панель осталась пустой, — решает вызывающий.
     * Без него ответ на вопрос о периоде без данных выходил без единой
     * карточки, и было непонятно, «не нарисовалось» это или «нечего рисовать».
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return list<array<string, mixed>>
     */
    public function emptyState(array $toolCalls): array
    {
        foreach (array_reverse($toolCalls) as $call) {
            $data = is_array($call->result) && ($call->result['success'] ?? false) === true
                ? ($call->result['data'] ?? null)
                : null;

            if (! is_array($data)) {
                continue;
            }

            $lastDate = $this->dateLabel($data['data_last_available_date'] ?? null);

            if (($data['no_data_for_period'] ?? false) === true) {
                $requested = is_string($data['requested_period'] ?? null)
                    ? preg_replace_callback(
                        '/(\d{4})-(\d{2})-(\d{2})/',
                        static fn (array $m): string => $m[3].'.'.$m[2].'.'.$m[1],
                        $data['requested_period'],
                    )
                    : null;

                return [[
                    'type' => 'empty',
                    'title' => 'Нет данных за период',
                    'caption' => $requested !== null
                        ? sprintf('За период «%s» в витрине данных нет.', $requested)
                        : 'За запрошенный период в витрине данных нет.',
                    'hint' => $lastDate !== null ? 'Данные в витрине есть по '.$lastDate.'.' : null,
                ]];
            }

            $seen = false;

            foreach (self::LIST_KEYS as $key) {
                if (! array_key_exists($key, $data) || ! is_array($data[$key])) {
                    continue;
                }

                $seen = true;

                if ($data[$key] !== []) {
                    return [];
                }
            }

            if ($seen) {
                $period = is_array($data['period'] ?? null) ? ($data['period']['label'] ?? null) : null;

                return [[
                    'type' => 'empty',
                    'title' => 'Ничего не найдено',
                    'caption' => 'По заданным условиям данных не нашлось.',
                    'hint' => is_string($period) && $period !== '' ? 'Период: '.$period.'.' : null,
                ]];
            }

            return [];
        }

        return [];
    }

    /**
     * Доли, которые инструмент назвал сам: вернувшиеся клиенты, неликвид.
     *
     * Только поля вида «…_share_percent» со значением от 0 до 100: рост
     * в процентах бывает и за сотню, и отрицательным, а шкала с заливкой
     * «120 %» врёт о том, что заполнено.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function sharePercents(array $data): array
    {
        $found = [];

        foreach (self::PERCENT_BLOCKS as $block) {
            if (! is_array($data[$block] ?? null)) {
                continue;
            }

            foreach ($data[$block] as $key => $value) {
                if (is_string($key) && str_ends_with($key, '_share_percent') && $key !== 'share_percent'
                    // Без русской подписи шкала вышла бы с латинским заголовком.
                    && Measures::title($key) !== $key
                    && is_numeric($value) && $value >= 0 && $value <= 100) {
                    $found[$key] = (float) $value;
                }
            }
        }

        $widgets = [];

        foreach (array_slice($found, 0, self::MAX_PERCENT_GAUGES, true) as $key => $value) {
            $widgets[] = [
                // Первая шкала — полукруг: главная доля ответа. Остальные —
                // полосы, они компактнее и читаются столбиком под ней.
                'type' => $widgets === [] ? 'gauge' : 'progress',
                'title' => Measures::title($key),
                'value' => Metrics::round($value, 2),
                'max' => 100,
                'unit' => 'percent',
            ];
        }

        return $widgets;
    }

    /**
     * Воронка клиентов: сколько из всех вернулось.
     *
     * Две ступени, а не три: «не ушли» не вложено во «вернулись» — эти
     * группы пересекаются, и воронка из них сообщала бы то, чего в данных нет.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function customerFunnel(array $data): array
    {
        $customers = $data['customers'] ?? null;

        if (! is_array($customers) || ! is_numeric($customers['total'] ?? null) || ! is_numeric($customers['returned'] ?? null)) {
            return [];
        }

        $total = (float) $customers['total'];
        $returned = (float) $customers['returned'];

        if ($total <= 0 || $returned > $total) {
            return [];
        }

        return [[
            'type' => 'funnel',
            'title' => 'Возврат клиентов',
            'stages' => [
                ['label' => 'Клиентов в периоде', 'value' => (int) $total, 'share_of_first_percent' => 100.0],
                ['label' => 'Заказали повторно', 'value' => (int) $returned, 'share_of_first_percent' => Metrics::share($returned, $total)],
            ],
        ]];
    }

    /**
     * Матрица ABC × XYZ и сводка по группам.
     *
     * Читается как карта ассортимента: AX — крупные и стабильные, CZ —
     * мелкие и нестабильные. Числа — те, что посчитал инструмент по всем
     * позициям, а не по показанной пятидесятке.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function abcMatrix(array $data): array
    {
        $summary = $data['group_summary'] ?? null;

        if (! is_array($summary) || $summary === []) {
            return [];
        }

        $money = isset(Currency::SYMBOLS[strtoupper((string) ($data['unit'] ?? ''))]);
        $rows = [];
        $table = [];
        $totalCount = 0;
        $totalValue = 0.0;
        $totalShare = 0.0;

        foreach (self::ABC as $abc) {
            $values = [];
            $hints = [];

            foreach (self::XYZ as $xyz) {
                $cell = $summary[$abc.$xyz] ?? null;
                $count = is_array($cell) ? (int) ($cell['count'] ?? 0) : 0;
                $values[] = $count;
                $hints[] = is_array($cell)
                    ? sprintf(
                        '%s: %d поз. · %s%% итога',
                        $abc.$xyz,
                        $count,
                        number_format((float) ($cell['share_percent'] ?? 0), 2, ',', "\u{00A0}"),
                    )
                    : $abc.$xyz;

                if (is_array($cell)) {
                    $table[] = [
                        'group' => $abc.$xyz,
                        'count' => $count,
                        'value' => Metrics::round((float) ($cell['value'] ?? 0), 2),
                        'share_percent' => Metrics::round((float) ($cell['share_percent'] ?? 0), 2),
                    ];
                    $totalCount += $count;
                    $totalValue += (float) ($cell['value'] ?? 0);
                    $totalShare += (float) ($cell['share_percent'] ?? 0);
                }
            }

            $rows[] = ['label' => $abc, 'values' => $values, 'hints' => $hints];
        }

        if ($table === []) {
            return [];
        }

        return [
            [
                'type' => 'heatmap',
                'title' => 'Карта ассортимента: ABC × XYZ',
                'columns' => self::XYZ,
                'rows' => $rows,
                'unit' => 'count',
                'note' => 'Строки — вклад в итог (A — крупнейшие), столбцы — стабильность спроса (X — стабильный, Z — нестабильный). В клетке — число позиций; доля итога — в подсказке.',
            ],
            [
                'type' => 'summary-table',
                'title' => 'Сводка по группам',
                'columns' => ['group', 'count', 'value', 'share_percent'],
                'column_titles' => [
                    'group' => Measures::title('group'),
                    'count' => 'Позиций',
                    'value' => Measures::title('value'),
                    'share_percent' => 'Доля итога, %',
                ],
                'units' => ['value' => $money ? 'money' : 'count', 'share_percent' => 'percent'],
                'rows' => $table,
                'footer' => [
                    'group' => 'Итого',
                    'count' => $totalCount,
                    'value' => Metrics::round($totalValue, 2),
                    'share_percent' => Metrics::round($totalShare, 2),
                ],
            ],
        ];
    }

    /**
     * Причины недобора: сводка по причинам и таблица позиций с действием.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function causes(array $data): array
    {
        $byCause = $data['by_cause'] ?? null;
        $rows = $data['rows'] ?? null;

        if (! is_array($byCause) || $byCause === [] || ! is_array($rows) || $rows === []) {
            return [];
        }

        $summary = array_map(static fn (array $row): array => [
            'cause' => (string) ($row['cause'] ?? ''),
            'action' => (string) ($row['action'] ?? ''),
            'positions' => (int) ($row['positions'] ?? 0),
            'shortfall' => Metrics::round((float) ($row['shortfall'] ?? 0), 2),
        ], array_values(array_filter($byCause, 'is_array')));

        $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];
        $columns = array_values(array_filter(
            ['product_name', 'warehouse', 'shortfall', 'cause', 'action'],
            static fn (string $column): bool => array_key_exists($column, array_values($rows)[0]),
        ));

        $detail = array_map(static function (array $row) use ($columns): array {
            $out = [];

            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                $out[$column] = is_numeric($value) ? Metrics::round((float) $value, 2) : (string) $value;
            }

            return $out;
        }, array_slice(array_values(array_filter($rows, 'is_array')), 0, self::TABLE_ROWS));

        return [
            [
                'type' => 'summary-table',
                'title' => 'Недобор по причинам',
                'columns' => ['cause', 'action', 'positions', 'shortfall'],
                'column_titles' => [
                    'cause' => Measures::title('cause'),
                    'action' => Measures::title('action'),
                    'positions' => Measures::title('positions'),
                    'shortfall' => Measures::title('shortfall'),
                ],
                'units' => ['shortfall' => 'money'],
                'rows' => $summary,
                'footer' => isset($totals['shortfall_total'])
                    ? [
                        'cause' => 'Итого',
                        'action' => '',
                        'positions' => (int) ($totals['positions'] ?? array_sum(array_column($summary, 'positions'))),
                        'shortfall' => Metrics::round((float) $totals['shortfall_total'], 2),
                    ]
                    : null,
            ],
            [
                'type' => 'table',
                'title' => 'Где недобор и что делать',
                'columns' => $columns,
                'column_titles' => array_combine($columns, array_map(static fn (string $c): string => Measures::title($c), $columns)),
                'units' => ['shortfall' => 'money'],
                'rows' => $detail,
                'footer' => null,
            ],
        ];
    }

    /**
     * Виджеты по срезу, которые зависят от смысла показателей, а не от формы ряда.
     *
     * @param  array<string, mixed>  $chart
     * @return list<array<string, mixed>>
     */
    public function fromChart(array $chart, ?string $leading): array
    {
        return array_values(array_filter([
            $this->trendBadge($chart, $leading),
            $this->signedWaterfall($chart),
            $this->bubble($chart),
        ]));
    }

    /**
     * Значок динамики: на сколько последнее значение отличается от первого.
     *
     * Только для складываемых показателей во времени и от ненулевой базы:
     * рост «с нуля» не определён, а цена или остаток «выросли на 40 %»
     * читаются как итог, которого там нет.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>|null
     */
    private function trendBadge(array $chart, ?string $leading): ?array
    {
        if ($leading === null || ($chart['label_is_time'] ?? false) !== true || ! Measures::isAdditive($leading)) {
            return null;
        }

        $values = $this->valuesOf($chart, $leading);

        if (count($values) < 3) {
            return null;
        }

        $count = count($values);
        $from = substr((string) $chart['labels'][0], 0, 10);
        $to = substr((string) $chart['labels'][$count - 1], 0, 10);

        // Длинный ряд (по дням, неделям) сравнивает не две отдельные точки, а две
        // половины периода. Значок «последний день к первому» назвал рост года
        // «снижением на 11 %»: в этот день выручка была ниже, чем в первый, — а за
        // тот же год она выросла на 5 % к предыдущему и ровно на столько же
        // отличались две половины. Один день не описывает период, поэтому точки
        // сравниваются только в коротком ряду (месяцы, кварталы).
        if ($count > self::SHORT_SERIES) {
            $half = intdiv($count, 2);
            $before = array_sum(array_slice($values, 0, $half));
            $after = array_sum(array_slice($values, $count - $half));
            $growth = Metrics::growth($after, $before);
            $title = 'Вторая половина периода к первой: ';
            $caption = sprintf('с %s по %s: вторая половина к первой', $from, $to);
        } else {
            $growth = Metrics::growth($values[$count - 1], $values[0]);
            $title = 'За весь период: ';
            $caption = sprintf('с %s по %s', $from, $to);
        }

        if ($growth === null) {
            return null;
        }

        return [
            'type' => 'trend-badge',
            'title' => $title.Measures::title($leading),
            'value' => $growth,
            'delta' => $growth,
            'unit' => 'percent',
            'caption' => $caption,
        ];
    }

    /**
     * Вклад со знаком: что тянет итог вверх, а что вниз.
     *
     * Строится по показателю, у которого есть и плюс, и минус, — отклонение
     * от ожидания, изменение цены. Столбцы диаграммы отклонений тут не
     * годятся: она считает от среднего и отказывается от отрицательных
     * значений.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>|null
     */
    private function signedWaterfall(array $chart): ?array
    {
        foreach ($chart['datasets'] as $dataset) {
            $values = array_map(static fn (mixed $value): float => (float) $value, $dataset['data']);

            if (count($values) < 3 || min($values) >= 0 || max($values) <= 0) {
                continue;
            }

            $isTime = ($chart['label_is_time'] ?? false) === true;
            $steps = [];

            foreach ($values as $index => $value) {
                $steps[] = ['label' => (string) ($chart['labels'][$index] ?? ''), 'value' => Metrics::round($value, 2), 'position' => $index];
            }

            if (count($steps) > self::MAX_WATERFALL_STEPS) {
                usort($steps, static fn (array $a, array $b): int => abs($b['value']) <=> abs($a['value']));
                $steps = array_slice($steps, 0, self::MAX_WATERFALL_STEPS);
            }

            // Ряд во времени читается по порядку дат; категории — по силе вклада.
            usort($steps, $isTime
                ? static fn (array $a, array $b): int => $a['position'] <=> $b['position']
                : static fn (array $a, array $b): int => abs($b['value']) <=> abs($a['value']));

            return [
                'type' => 'waterfall',
                'title' => ($isTime ? 'Отклонения по периодам: ' : 'Вклад по позициям: ').Measures::title((string) $dataset['label']),
                'unit' => ($dataset['unit'] ?? 'count') === 'money' ? 'money' : 'count',
                'steps' => array_map(static fn (array $step): array => ['label' => $step['label'], 'value' => $step['value']], $steps),
                'net' => Metrics::round(array_sum($values), 2),
                'positive' => count(array_filter($values, static fn (float $value): bool => $value > 0)),
                'negative' => count(array_filter($values, static fn (float $value): bool => $value < 0)),
                'items_count' => count($values),
            ];
        }

        return null;
    }

    /**
     * Пузырьковая диаграмма: три показателя разом — по осям и размером.
     *
     * Строится, когда у среза три независимых показателя и позиции, а не даты.
     * Показатель, выраженный через другой, независимым не считается: он
     * дал бы диагональ, а не картину.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>|null
     */
    private function bubble(array $chart): ?array
    {
        if (($chart['label_is_time'] ?? false) === true || count($chart['labels']) < 6) {
            return null;
        }

        $picked = [];

        foreach ($chart['datasets'] as $dataset) {
            if (in_array($dataset['label'], ['rank', 'position'], true)) {
                continue;
            }

            $data = array_map(static fn (mixed $value): float => (float) $value, $dataset['data']);
            $spread = Metrics::standardDeviation($data);

            if ($spread === null || $spread == 0.0) {
                continue;
            }

            $duplicate = false;

            foreach ($picked as $other) {
                $r = Metrics::correlation($data, $other['data']);
                $duplicate = $duplicate || ($r !== null && abs($r) >= 1.0);
            }

            if (! $duplicate) {
                $picked[] = ['label' => (string) $dataset['label'], 'unit' => $dataset['unit'] ?? 'count', 'data' => $data];
            }

            if (count($picked) === 3) {
                break;
            }
        }

        // Размер пузыря — площадь, и отрицательной она не бывает.
        if (count($picked) < 3 || min($picked[2]['data']) < 0) {
            return null;
        }

        [$x, $y, $size] = $picked;
        $points = [];

        foreach ($chart['labels'] as $index => $label) {
            $points[] = [
                'label' => (string) $label,
                'x' => Metrics::round($x['data'][$index], 2),
                'y' => Metrics::round($y['data'][$index], 2),
                'size' => Metrics::round($size['data'][$index], 2),
            ];
        }

        usort($points, static fn (array $a, array $b): int => $b['size'] <=> $a['size']);

        return [
            'type' => 'bubble',
            'title' => sprintf('Пузырьки: %s, %s, размер — %s', Measures::title($x['label']), Measures::title($y['label']), Measures::title($size['label'])),
            'points' => array_slice($points, 0, self::MAX_BUBBLES),
            'x_label' => Measures::title($x['label']),
            'y_label' => Measures::title($y['label']),
            'size_label' => Measures::title($size['label']),
            'x_unit' => $x['unit'],
            'y_unit' => $y['unit'],
            'size_unit' => $size['unit'],
            'items_count' => count($points),
        ];
    }

    private function dateLabel(mixed $date): ?string
    {
        if (! is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m) !== 1) {
            return null;
        }

        return $m[3].'.'.$m[2].'.'.$m[1];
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

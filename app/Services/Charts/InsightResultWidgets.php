<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\Support\Currency;
use App\Support\Measures;

/**
 * Виджеты результата движка причин (`insight.result/1`, контракт C7; виджеты — C9).
 *
 * Единственный источник — готовый результат движка: ни одно число не считается заново и не берётся из текста модели.
 * Из результата переносятся его собственные числа (итог, база, изменение, вклады, эффекты, значимость), а производными
 * здесь бывают только две суммы для сверки моста: сумма ступеней и «не объяснено» — разница между изменением итога и
 * суммой ступеней, если она больше допуска сверки (`reconciliation.tolerance`).
 *
 * Выдаёт:
 *  - `kpi-delta` — итог периода, изменение к базе, пометка неполного периода и оговорки по данным;
 *  - `bridge-waterfall` — мост «база → вклады → период» для разложения «цена/объём/структура» и для вкладов магазинов
 *    и категорий (топ-10 + «остальные» одной ступенью); сумма ступеней сверена с изменением итога, расхождение названо;
 *  - `finding-card` — находка: класс словами (факт / гипотеза / проверить вне данных), числа, значимость, что внутри;
 *  - `recommendation-card` — рекомендация со всеми семью обязательными полями; неполная не показывается.
 *
 * Мост «движок → событие SSE → панель» — зона Агента №1: он вызывает {@see self::build()} по результату движка.
 */
final class InsightResultWidgets
{
    /** Названия факторов разложения; ключи — закрытый список контракта C7. Неизвестный фактор подписывается своим кодом. */
    private const FACTOR_LABELS = [
        'price' => 'Цена',
        'volume' => 'Объём',
        'mix' => 'Структура ассортимента',
        'new_items' => 'Новые позиции',
        'lost_items' => 'Выбывшие позиции',
    ];

    private const CLASS_LABELS = [
        'fact' => 'Факт',
        'hypothesis' => 'Гипотеза',
        'unverifiable' => 'Проверить вне данных',
    ];

    private const KIND_LABELS = [
        'group_change' => 'Изменение в группе',
        'systemic_change' => 'Изменение по всем группам',
        'total_change' => 'Изменение итога',
        'concentrated_in_day' => 'Изменение в один день',
        'price_volume_mix' => 'Цена, объём, структура',
        'new_store' => 'Открытие магазина внутри периода',
        'data_artifact' => 'Проблема в данных',
        'root_cause' => 'Причина вне данных',
    ];

    private const CONFIDENCE_LABELS = ['high' => 'высокая', 'medium' => 'средняя', 'low' => 'низкая'];

    private const ROLE_TITLES = ['store' => 'магазинов', 'category' => 'категорий'];

    /** Сколько драйверов находки и позиций внутри драйвера показывает карточка; остальное — числом «ещё N». */
    private const MAX_DRIVERS = 3;

    private const MAX_DRIVER_ITEMS = 2;

    private const DEFAULT_TOLERANCE = 0.5;

    private const REQUIRED_RECOMMENDATION_FIELDS = ['action', 'finding_id', 'evidence', 'effect', 'confidence', 'how_to_verify', 'priority'];

    /**
     * @param  array<string, mixed>  $result  insight.result/1
     * @return list<array<string, mixed>>
     */
    public function build(array $result): array
    {
        if (($result['schema'] ?? null) !== 'insight.result/1') {
            return [];
        }

        $totals = is_array($result['totals'] ?? null) ? $result['totals'] : [];

        if (! is_numeric($totals['current'] ?? null)) {
            return [$this->empty($result)];
        }

        $context = $this->context($result);
        $widgets = [$this->kpiDelta($result, $context)];

        $factors = $this->factorBridge($result, $context);

        if ($factors !== null) {
            $widgets[] = $factors;
        }

        foreach ((array) ($result['findings'] ?? []) as $finding) {
            if (is_array($finding)) {
                $widgets[] = $this->findingCard($finding, $result, $context);
            }
        }

        foreach ((array) ($result['recommendations'] ?? []) as $recommendation) {
            $card = is_array($recommendation) ? $this->recommendationCard($recommendation, $result, $context) : null;

            if ($card !== null) {
                $widgets[] = $card;
            }
        }

        foreach (array_keys(self::ROLE_TITLES) as $role) {
            $bridge = $this->contributionBridge($result, $context, $role);

            if ($bridge !== null) {
                $widgets[] = $bridge;
            }
        }

        return array_map(fn (array $widget): array => $this->rounded($widget), $widgets);
    }

    /**
     * Числа результата движка приходят с четырьмя знаками; на экране нужны две. Это округление вида, а не пересчёт:
     * отклонение от результата не больше половины сотой.
     *
     * @param  array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    private function rounded(array $widget): array
    {
        foreach ($widget as $key => $value) {
            if (is_float($value)) {
                $widget[$key] = round($value, 2);
            } elseif (is_array($value)) {
                $widget[$key] = $this->rounded($value);
            }
        }

        return $widget;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{unit: string, currency: string, metric: string, metric_label: string, tolerance: float, notes: list<string>}
     */
    private function context(array $result): array
    {
        $metric = is_array($result['metric'] ?? null) ? $result['metric'] : [];
        $id = (string) ($metric['id'] ?? '');
        $reconciliation = is_array($result['reconciliation'] ?? null) ? $result['reconciliation'] : [];

        return [
            'unit' => Measures::isMoney($id) ? 'money' : 'count',
            'currency' => Currency::connectedSymbol(),
            'metric' => $id,
            'metric_label' => (string) ($metric['label'] ?? $id),
            'tolerance' => is_numeric($reconciliation['tolerance'] ?? null) ? (float) $reconciliation['tolerance'] : self::DEFAULT_TOLERANCE,
            'notes' => $this->conclusionNotes($result),
        ];
    }

    /**
     * Почему выводы не выше гипотезы: непройденная блокирующая проверка данных и несошедшаяся сверка называются словами,
     * с числами и текстами проверки из самого результата.
     *
     * @param  array<string, mixed>  $result
     * @return list<string>
     */
    private function conclusionNotes(array $result): array
    {
        $notes = [];

        foreach ((array) ($result['data_checks'] ?? []) as $check) {
            if (is_array($check) && ($check['blocks_conclusion'] ?? false) === true && ($check['status'] ?? null) === 'fail' && is_string($check['detail'] ?? null)) {
                $notes[] = $check['detail'];
            }
        }

        $reconciliation = is_array($result['reconciliation'] ?? null) ? $result['reconciliation'] : [];

        if (($reconciliation['ok'] ?? true) === false) {
            $notes[] = 'Сверка по разрезам не сошлась: сумма частей '.$this->plain($reconciliation['sum_of_parts'] ?? null).' против итога '.$this->plain($reconciliation['total'] ?? null).'.';
        }

        return $notes;
    }

    /**
     * Нет итога (нет продаж, источник не ответил, окно короче минимума): вместо карточки чисел — честная пустая карточка.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function empty(array $result): array
    {
        $hint = array_values(array_filter(array_map(static fn (mixed $line): ?string => is_string($line) ? $line : null, (array) ($result['next_checks'] ?? []))));

        return [
            'type' => 'empty',
            'title' => 'Разбор изменения',
            'caption' => is_string($result['summary'] ?? null) && $result['summary'] !== '' ? $result['summary'] : 'Для разбора недостаточно данных.',
            'hint' => $hint === [] ? null : implode(' ', $hint),
            'status' => $result['status'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function kpiDelta(array $result, array $context): array
    {
        $totals = (array) $result['totals'];
        $period = is_array($result['period'] ?? null) ? $result['period'] : [];
        $basis = is_array($result['basis'] ?? null) ? $result['basis'] : [];
        $normalized = ($basis['normalized_by'] ?? null) !== null;
        $coverage = is_array($result['coverage'] ?? null) ? $result['coverage'] : [];

        $notes = [];
        $excluded = array_values(array_filter(array_map(static fn (mixed $day): ?string => is_string($day) ? $day : (is_array($day) && is_string($day['date'] ?? null) ? $day['date'] : null), (array) ($period['partial_days_excluded'] ?? []))));

        if (($period['is_partial'] ?? false) === true || $excluded !== []) {
            $notes[] = 'Период неполный'.($excluded === [] ? '' : ': не вошли неполно загруженные дни — '.implode(', ', $excluded)).(is_string($period['complete_through'] ?? null) ? '; последний полный день данных — '.$period['complete_through'] : '').'.';
        }

        foreach ((array) ($result['caveats'] ?? []) as $caveat) {
            if (is_string($caveat) && $caveat !== '') {
                $notes[] = $caveat;
            }
        }

        if (($coverage['truncated'] ?? false) === true) {
            $notRead = array_values(array_filter(array_map(static fn (mixed $line): ?string => is_string($line) ? $line : null, (array) ($coverage['not_checked'] ?? []))));
            $notes[] = 'Часть разрезов не проверена (бюджет разбора исчерпан)'.($notRead === [] ? '.' : ': '.implode('; ', $notRead).'.');
        }

        $nextChecks = array_values(array_filter(array_map(static fn (mixed $line): ?string => is_string($line) ? $line : null, (array) ($result['next_checks'] ?? []))));

        return [
            'type' => 'kpi-delta',
            'title' => $context['metric_label'].': '.(string) ($period['label'] ?? 'период'),
            'value' => (float) $totals['current'],
            'unit' => $context['unit'],
            'currency' => $context['currency'],
            'delta' => is_numeric($totals['delta'] ?? null) ? (float) $totals['delta'] : null,
            'delta_percent' => is_numeric($totals['delta_percent'] ?? null) ? (float) $totals['delta_percent'] : null,
            'basis_value' => is_numeric($totals['basis'] ?? null) ? (float) $totals['basis'] : null,
            'basis_label' => is_string($basis['label'] ?? null) ? $basis['label'] : null,
            'basis_normalized' => $normalized,
            'caption' => 'к базе'.(is_string($basis['label'] ?? null) ? ' «'.$basis['label'].'»' : '').($normalized ? ' (приведена к длине периода)' : ''),
            'significant' => ($totals['significant'] ?? null) === true ? true : (($totals['significant'] ?? null) === false ? false : null),
            'is_partial' => ($period['is_partial'] ?? false) === true,
            'partial_note' => $notes === [] ? null : implode(' ', $notes),
            'next_checks' => $nextChecks,
        ];
    }

    /**
     * Мост «цена / объём / структура / новые / выбывшие»: база, затем эффекты, затем период. Только если движок
     * вернул разложение (оно есть лишь при сошедшейся сверке и только для выручки).
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function factorBridge(array $result, array $context): ?array
    {
        $parts = array_values(array_filter((array) ($result['decomposition'] ?? []), static fn (mixed $part): bool => is_array($part) && is_numeric($part['effect'] ?? null)));

        if ($parts === []) {
            return null;
        }

        $steps = array_map(static fn (array $part): array => [
            'label' => self::FACTOR_LABELS[(string) ($part['factor'] ?? '')] ?? (string) ($part['factor'] ?? ''),
            'factor' => (string) ($part['factor'] ?? ''),
            'value' => (float) $part['effect'],
            'share_percent' => is_numeric($part['share_percent'] ?? null) ? (float) $part['share_percent'] : null,
        ], $parts);

        return $this->bridge($result, $context, 'factors', 'Из чего сложилось изменение: '.mb_strtolower($context['metric_label']), $steps, null);
    }

    /**
     * Мост вкладов магазинов или категорий: топ-10 и «остальные» одной ступенью (агрегат, не отбрасывание).
     * Только если показатель складывается по этому разрезу — признак из семантического слоя лежит в `metric.additive`.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function contributionBridge(array $result, array $context, string $role): ?array
    {
        $block = $result['contributions'][$role] ?? null;
        $additive = $result['metric']['additive'][$role] ?? null;

        if (! is_array($block) || ! is_array($block['groups'] ?? null) || $block['groups'] === [] || $additive !== true) {
            return null;
        }

        $steps = [];

        foreach ($block['groups'] as $group) {
            if (is_array($group) && is_numeric($group['delta'] ?? null)) {
                $steps[] = [
                    'label' => (string) ($group['group'] ?? ''),
                    'value' => (float) $group['delta'],
                    'share_percent' => is_numeric($group['share_of_change_percent'] ?? null) ? (float) $group['share_of_change_percent'] : null,
                    'status' => is_string($group['status'] ?? null) ? $group['status'] : null,
                ];
            }
        }

        $rest = is_array($block['rest'] ?? null) ? $block['rest'] : null;
        $restSummary = null;

        if ($rest !== null && is_numeric($rest['delta'] ?? null)) {
            $restSummary = ['groups' => (int) ($rest['groups'] ?? 0), 'value' => (float) $rest['delta']];
        }

        $title = 'Вклад '.self::ROLE_TITLES[$role].' в изменение: '.mb_strtolower($context['metric_label']);

        return $this->bridge($result, $context, $role, $title, $steps, $restSummary) + ['groups_total' => is_numeric($block['groups_total'] ?? null) ? (int) $block['groups_total'] : null];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $steps
     * @param  array{groups: int, value: float}|null  $rest
     * @return array<string, mixed>
     */
    private function bridge(array $result, array $context, string $kind, string $title, array $steps, ?array $rest): array
    {
        $totals = (array) $result['totals'];
        $start = is_numeric($totals['basis'] ?? null) ? (float) $totals['basis'] : 0.0;
        $end = (float) $totals['current'];
        $delta = is_numeric($totals['delta'] ?? null) ? (float) $totals['delta'] : $end - $start;

        $shown = array_sum(array_column($steps, 'value')) + ($rest['value'] ?? 0.0);
        $gap = $delta - $shown;
        $unexplained = abs($gap) > $context['tolerance'] ? $gap : null;
        $basis = is_array($result['basis'] ?? null) ? $result['basis'] : [];

        return [
            'type' => 'bridge-waterfall',
            'kind' => $kind,
            'title' => $title,
            'unit' => $context['unit'],
            'currency' => $context['currency'],
            'start' => ['label' => 'База'.(is_string($basis['label'] ?? null) ? ': '.$basis['label'] : ''), 'value' => $start],
            'steps' => $steps,
            'rest' => $rest === null ? null : ['label' => sprintf('Остальные (%d)', $rest['groups']), 'groups' => $rest['groups'], 'value' => $rest['value']],
            'unexplained' => $unexplained === null ? null : ['label' => 'Не объяснено', 'value' => $unexplained],
            'end' => ['label' => 'Период', 'value' => $end],
            'check' => [
                'sum_of_steps' => $shown,
                'delta' => $delta,
                'diff' => $gap,
                'tolerance' => $context['tolerance'],
                'ok' => $unexplained === null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $finding
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function findingCard(array $finding, array $result, array $context): array
    {
        $class = (string) ($finding['class'] ?? 'hypothesis');
        $kind = (string) ($finding['kind'] ?? '');
        $magnitude = is_array($finding['magnitude'] ?? null) ? $finding['magnitude'] : null;
        $unit = $context['unit'];
        $numbers = [];

        if ($magnitude !== null) {
            foreach ([['current', 'Период', $unit], ['basis', 'База', $unit], ['delta', 'Изменение', $unit], ['delta_percent', 'Изменение, %', 'percent'], ['share_of_change_percent', 'Доля изменения итога, %', 'percent']] as [$key, $label, $numberUnit]) {
                if (is_numeric($magnitude[$key] ?? null)) {
                    $numbers[] = ['key' => $key, 'label' => $label, 'value' => (float) $magnitude[$key], 'unit' => $numberUnit];
                }
            }
        }

        $significance = is_array($finding['significance'] ?? null) ? array_filter($finding['significance'], 'is_numeric') : null;
        $drivers = [];
        $allDrivers = array_values(array_filter((array) ($finding['drivers'] ?? []), 'is_array'));

        foreach (array_slice($allDrivers, 0, self::MAX_DRIVERS) as $driver) {
            $items = array_values(array_filter((array) ($driver['items'] ?? []), 'is_array'));
            $drivers[] = [
                'role' => (string) ($driver['role'] ?? ''),
                'label' => (string) ($driver['value'] ?? ''),
                'delta' => is_numeric($driver['delta'] ?? null) ? (float) $driver['delta'] : null,
                'share_of_change_percent' => is_numeric($driver['share_of_change_percent'] ?? null) ? (float) $driver['share_of_change_percent'] : null,
                'items' => array_map(static fn (array $item): array => [
                    'label' => (string) ($item['value'] ?? ''),
                    'delta' => is_numeric($item['delta'] ?? null) ? (float) $item['delta'] : null,
                    'share_of_change_percent' => is_numeric($item['share_of_change_percent'] ?? null) ? (float) $item['share_of_change_percent'] : null,
                ], array_slice($items, 0, self::MAX_DRIVER_ITEMS)),
            ];
        }

        $evidence = [];

        foreach (array_values(array_filter((array) ($finding['evidence'] ?? []), 'is_array')) as $line) {
            $evidence[] = $this->evidenceLine($line);
        }

        $how = is_array($finding['how_computed'] ?? null) ? $finding['how_computed'] : [];
        $subject = is_array($finding['subject'] ?? null) ? $finding['subject'] : null;

        return [
            'type' => 'finding-card',
            'id' => (string) ($finding['id'] ?? ''),
            'title' => self::KIND_LABELS[$kind] ?? $kind,
            'class' => $class,
            'class_label' => self::CLASS_LABELS[$class] ?? $class,
            'kind' => $kind,
            'statement' => (string) ($finding['statement'] ?? ''),
            'confidence' => (string) ($finding['confidence'] ?? ''),
            'confidence_label' => self::CONFIDENCE_LABELS[(string) ($finding['confidence'] ?? '')] ?? null,
            'subject' => $subject === null ? null : ['role' => (string) ($subject['role'] ?? ''), 'value' => (string) ($subject['value'] ?? '')],
            'direction' => is_string($finding['direction'] ?? null) ? $finding['direction'] : null,
            'numbers' => $numbers,
            'unit' => $unit,
            'currency' => $context['currency'],
            'significance' => $significance === null || $significance === [] ? null : $significance,
            'drivers' => $drivers,
            'drivers_more' => max(0, count($allDrivers) - self::MAX_DRIVERS),
            'drivers_reconciled' => is_bool($finding['drivers_reconciled'] ?? null) ? $finding['drivers_reconciled'] : null,
            'rest' => is_array($finding['rest'] ?? null) && is_numeric($finding['rest']['delta'] ?? null)
                ? ['groups' => (int) ($finding['rest']['groups'] ?? 0), 'delta' => (float) $finding['rest']['delta']]
                : null,
            'evidence' => $evidence,
            'caveats' => $class === 'fact' ? [] : $context['notes'],
            'how_computed' => [
                'period' => is_array($how['period'] ?? null) ? $how['period'] : null,
                'basis' => is_array($how['basis'] ?? null) ? $how['basis'] : null,
                'filters' => is_array($how['filters'] ?? null) ? $how['filters'] : [],
                'query_ids' => array_values(array_filter((array) ($how['query_ids'] ?? []), 'is_string')),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function evidenceLine(array $line): array
    {
        return [
            'label' => (string) ($line['label'] ?? ''),
            'value' => is_numeric($line['value'] ?? null) ? (float) $line['value'] : null,
            'rows' => is_numeric($line['rows'] ?? null) ? (int) $line['rows'] : null,
            'table' => is_string($line['table'] ?? null) ? $line['table'] : null,
            'query_id' => is_string($line['query_id'] ?? null) ? $line['query_id'] : null,
        ];
    }

    /**
     * Карточка рекомендации. Рекомендации без любого из семи обязательных полей (контракт C7) валидатор движка уже
     * отбросил; здесь вторая страховка: неполная карточка читалась бы как готовый совет, поэтому её нет.
     *
     * @param  array<string, mixed>  $recommendation
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function recommendationCard(array $recommendation, array $result, array $context): ?array
    {
        foreach (self::REQUIRED_RECOMMENDATION_FIELDS as $field) {
            if (! array_key_exists($field, $recommendation) || $recommendation[$field] === '' || (is_array($recommendation[$field]) && $field === 'evidence' && $recommendation[$field] === [])) {
                return null;
            }
        }

        $effect = is_array($recommendation['effect']) ? $recommendation['effect'] : null;
        $verify = is_array($recommendation['how_to_verify']) ? $recommendation['how_to_verify'] : [];
        $findingClass = null;

        foreach ((array) ($result['findings'] ?? []) as $finding) {
            if (is_array($finding) && ($finding['id'] ?? null) === $recommendation['finding_id']) {
                $findingClass = (string) ($finding['class'] ?? '');
            }
        }

        $metricId = (string) ($verify['metric'] ?? '');

        return [
            'type' => 'recommendation-card',
            'title' => 'Рекомендация'.(is_numeric($recommendation['priority']) ? ' №'.(int) $recommendation['priority'] : ''),
            'action' => (string) $recommendation['action'],
            'finding_id' => (string) $recommendation['finding_id'],
            'finding_class_label' => $findingClass === null ? null : (self::CLASS_LABELS[$findingClass] ?? $findingClass),
            'evidence' => array_map(fn (array $line): array => $this->evidenceLine($line), array_values(array_filter((array) $recommendation['evidence'], 'is_array'))),
            'effect' => $effect === null ? null : [
                'formula' => (string) ($effect['formula'] ?? ''),
                'assumptions' => array_values(array_filter((array) ($effect['assumptions'] ?? []), 'is_string')),
                'low' => is_numeric($effect['low'] ?? null) ? (float) $effect['low'] : null,
                'high' => is_numeric($effect['high'] ?? null) ? (float) $effect['high'] : null,
            ],
            'confidence' => (string) $recommendation['confidence'],
            'confidence_label' => self::CONFIDENCE_LABELS[(string) $recommendation['confidence']] ?? null,
            'how_to_verify' => [
                'metric' => $metricId,
                'metric_label' => $metricId === $context['metric'] ? $context['metric_label'] : $metricId,
                'within_days' => is_numeric($verify['within_days'] ?? null) ? (int) $verify['within_days'] : null,
            ],
            'priority' => is_numeric($recommendation['priority']) ? (int) $recommendation['priority'] : null,
            'unit' => $context['unit'],
            'currency' => $context['currency'],
        ];
    }

    private function plain(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 2, ',', ' ') : 'не определено';
    }
}

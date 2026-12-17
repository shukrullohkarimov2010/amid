<?php

declare(strict_types=1);

namespace App\Services\Insights\Steps;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Insights\AnalysisContext;
use App\Services\Insights\BudgetExhaustedException;
use App\Services\Insights\Data\InsightQuery;
use App\Services\Insights\Presentation;

/**
 * Иерархический спуск с бюджетом: магазин и категория → категории внутри выделившихся магазинов (магазины внутри
 * категорий) → товары в самых весомых ячейках, плюс форма во времени.
 *
 * Первый уровень — один запрос на разрез: суточные значения по группам за оба окна. Из него берётся всё: итог, вклады,
 * значимость по суточным рядам, сравнение с остальными группами. Дальше спуск идёт только в выделившиеся группы
 * (`GroupAnalyzer`): в «ничего не выделилось» спускаться некуда, и шум не получает «причин» на нижних уровнях,
 * где суточных рядов уже нет.
 *
 * Условие «спуск не выходит за права» не проверяется кодом отбора: каждый запрос источника несёт область доступа в SQL
 * (единая точка `QueryCompiler::compileWhere`), а спуск только сужает отбор.
 */
final class DrillDown implements InsightStep
{
    private const ROLE_LABELS = ['store' => 'магазин', 'category' => 'категория', 'item' => 'товар'];

    public function id(): string
    {
        return 'drill_down';
    }

    public function run(AnalysisContext $context): void
    {
        if ($context->halted()) {
            return;
        }

        $windows = $context->windows();
        $analyzer = new GroupAnalyzer($context);

        try {
            $rows = $context->source->dailySeries(new InsightQuery('series_store', $context->request->metric, ['store'], $windows, $context->request->restrict));
            $context->cuts['store'] = $analyzer->analyze($rows, array_keys($context->newStores), role: 'store')
                + ['query_id' => $context->pool->lastId(), 'rows_returned' => count($rows)];
        } catch (BudgetExhaustedException) {
            $context->notChecked('разрез «магазин» на первом уровне: исчерпан бюджет анализа');
        }

        $this->categoryCut($context, $analyzer);

        if ($context->cuts === []) {
            $context->halt('budget_exhausted', 'Бюджет анализа исчерпан до первого результата: ничего не проверено.');

            return;
        }

        $primary = $context->cuts['store'] ?? $context->cuts['category'];
        $total = $primary['total'];

        if ($total['current'] == 0.0 && $total['basis'] == 0.0) {
            $context->halt('no_data', 'В анализируемом периоде и в базе сравнения продаж по этому отбору нет: объяснять нечего.');

            return;
        }

        $context->totals = [
            'current' => $total['current'],
            'basis' => $total['basis'],
            'basis_raw' => $total['basis_raw'],
            'delta' => $total['delta'],
            'delta_percent' => $total['delta_percent'],
            'significant' => $total['significant'],
            'testable' => $total['testable'],
            't' => $total['t'],
            'df' => $total['df'],
            'critical_t' => is_finite($total['critical_t']) ? $total['critical_t'] : null,
            'paired' => $total['paired'],
            'days' => (int) $context->request->current['days'],
        ];

        $this->reconcile($context);

        if (! $total['testable']) {
            $context->emptyReason = isset($context->cuts['store']) ? 'window_too_short' : 'budget_exhausted';
            $context->haltText = null;
        }

        $this->findings($context);
        $this->timing($context, $total);
    }

    /**
     * Разрез по категориям. Категорий в витрине сотни и тысячи, поэтому суточные ряды берутся не у всех: сначала суммы
     * окон по всем категориям (вклады и сверка с магазинами нуждаются в каждой), затем ряды только у весомых, которые
     * вообще могут быть названы причиной. Итог периода для проверки значимости берётся из разреза по магазинам.
     */
    private function categoryCut(AnalysisContext $context, GroupAnalyzer $analyzer): void
    {
        $windows = $context->windows();

        try {
            $totals = $context->source->windowTotals(new InsightQuery('totals_category', $context->request->metric, ['category'], $windows, $context->request->restrict));
        } catch (BudgetExhaustedException) {
            $context->notChecked('разрез «категория» на первом уровне: исчерпан бюджет анализа');

            return;
        }

        $totalsQuery = $context->pool->lastId();
        $storeTotal = $context->cuts['store']['total'] ?? null;
        $scale = $context->scale();

        if ($storeTotal === null) {
            // Без итога периода из суточных рядов проверять значимость нечем: остаются суммы, и вывод не выше гипотезы.
            $context->cuts['category'] = $analyzer->analyze([], [], $totals, $this->sumsOnly($context, $totals, $scale), 'category')
                + ['query_id' => $totalsQuery, 'rows_returned' => count($totals)];

            return;
        }

        $candidates = $analyzer->candidates($totals, $storeTotal, 'category');
        $rows = [];

        if ($candidates !== []) {
            try {
                $rows = $context->source->dailySeries(new InsightQuery('series_category', $context->request->metric, ['category'], $windows, array_merge($context->request->restrict, ['category' => array_map('strval', $candidates)])));
            } catch (BudgetExhaustedException) {
                $context->notChecked('значимость по категориям (суточные ряды весомых категорий): исчерпан бюджет анализа');
            }
        }

        $context->cuts['category'] = $analyzer->analyze($rows, [], $totals, $storeTotal, 'category')
            + ['query_id' => $totalsQuery, 'rows_returned' => count($totals), 'series_query_id' => $rows === [] ? null : $context->pool->lastId(), 'series_candidates' => count($candidates)];
    }

    /**
     * Итог периода только по суммам (без суточных рядов): значимость не оценивается.
     *
     * @param  list<array{group: list<string>, current: float, basis: float}>  $totals
     * @return array<string, mixed>
     */
    private function sumsOnly(AnalysisContext $context, array $totals, float $scale): array
    {
        $current = array_sum(array_column($totals, 'current'));
        $basis = array_sum(array_column($totals, 'basis'));
        $currentDays = count($context->daysOf($context->windows()['current']));
        $basisDays = count($context->daysOf($context->windows()['basis']));

        return [
            'daily_current' => array_fill(0, $currentDays, $currentDays > 0 ? $current / $currentDays : 0.0),
            'daily_basis' => array_fill(0, $basisDays, $basisDays > 0 ? $basis / $basisDays : 0.0),
            'untestable' => true,
        ];
    }

    /**
     * Сверка итога с независимым разрезом: сумма вкладов магазинов и сумма вкладов категорий — одно число.
     */
    private function reconcile(AnalysisContext $context): void
    {
        $tolerance = (float) data_get($context->settings, 'reconciliation_tolerance', 0.5);
        $store = $context->cuts['store']['total']['delta'] ?? null;
        $category = $context->cuts['category']['total']['delta'] ?? null;

        if ($store === null || $category === null) {
            return;
        }

        $parts = array_sum(array_column($context->cuts['category']['groups'], 'delta'));
        $headline = array_sum(array_column($context->cuts['store']['groups'], 'delta'));

        $context->reconciliations[] = [
            'cut' => 'category_vs_store',
            'sum_of_parts' => $parts,
            'total' => $headline,
            'diff' => $parts - $headline,
            'ok' => abs($parts - $headline) <= $tolerance,
        ];
    }

    private function findings(AnalysisContext $context): void
    {
        $cuts = $context->cuts;
        $delta = (float) $context->totals['delta'];
        $flagged = [];

        foreach (['store', 'category'] as $role) {
            foreach ($cuts[$role]['groups'] ?? [] as $group) {
                if ($group['flagged']) {
                    $flagged[$role][] = $group;
                }
            }
        }

        $storeDrivers = [];
        $categoryDrivers = [];

        if (isset($flagged['store'])) {
            $storeDrivers = $this->drillInto($context, 'store', 'category', $flagged['store']);
        }

        if (isset($flagged['category'])) {
            $categoryDrivers = $this->drillInto($context, 'category', 'store', $flagged['category']);
        }

        $items = $this->itemsInCells($context, $storeDrivers, $categoryDrivers);

        foreach (['store' => $storeDrivers, 'category' => $categoryDrivers] as $role => $drivers) {
            foreach ($flagged[$role] ?? [] as $group) {
                $context->addFinding($this->groupFinding($context, $role, $group, $drivers[$group['group']] ?? null, $items));
            }
        }

        // Открытые внутри окна магазины: их вклад — открытие, а не рост сети; называется отдельно, в причины не идёт.
        foreach ($cuts['store']['groups'] ?? [] as $group) {
            if ($group['status'] === 'new_store' && $group['material']) {
                $context->addFinding($this->newStoreFinding($context, $group));
            }
        }

        $storeCut = $cuts['store'] ?? null;
        $sameSign = $storeCut === null ? null : GroupAnalyzer::sameSignShare($storeCut['groups'], $delta);
        $peers = $storeCut['peers'] ?? null;
        $categoryExplains = false;

        foreach ($flagged['category'] ?? [] as $group) {
            if ($delta != 0.0 && ($group['delta'] > 0) === ($delta > 0) && abs($group['delta']) / abs($delta) >= 0.5) {
                $categoryExplains = true;
            }
        }

        $systemic = $context->totals['significant']
            && ! $categoryExplains
            && $sameSign !== null
            && $peers !== null
            && $peers['applied']
            && $sameSign >= (float) $context->setting('systemic_share', 0.75);

        if ($systemic) {
            $context->addFinding($this->systemicFinding($context, (float) $sameSign, (float) $peers['median_change_percent']));
        } elseif ($context->totals['significant'] && $flagged === [] && ! $this->explainedByNewStores($context)) {
            $context->addFinding($this->notLocalizedFinding($context));
        }

        $context->totals['same_sign_share'] = $sameSign;
        $context->totals['median_change_percent'] = $peers['applied'] ?? false ? $peers['median_change_percent'] : null;

        if (array_filter($context->findings, static fn (array $finding): bool => in_array($finding['class'], ['fact', 'hypothesis'], true) && $finding['kind'] !== 'data_artifact') !== []) {
            $context->addFinding($this->rootCauseFinding($context));
        }
    }

    /**
     * Спуск на второй уровень: внутри выделившихся групп — какие группы другого разреза дали изменение.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, array{children: int, same_sign: int, drivers: list<array<string, mixed>>, rest: array<string, mixed>, reconciled: bool, query_id: string}> родитель => разбор
     */
    private function drillInto(AnalysisContext $context, string $parentRole, string $childRole, array $groups): array
    {
        if ($context->budget->maxDepth < 2) {
            return [];
        }

        $selected = $context->budget->groupsToDescendInto(array_column($groups, 'delta', 'group'));

        if ($selected === []) {
            return [];
        }

        $restrict = array_merge($context->request->restrict, [$parentRole => $selected]);

        try {
            $rows = $context->source->windowTotals(new InsightQuery(
                'drill_'.$parentRole.'_'.$childRole,
                $context->request->metric,
                [$parentRole, $childRole],
                $context->windows(),
                $restrict,
            ));
        } catch (BudgetExhaustedException) {
            $context->notChecked(sprintf('спуск «%s → %s»: исчерпан бюджет анализа', self::ROLE_LABELS[$parentRole], self::ROLE_LABELS[$childRole]));

            return [];
        }

        $queryId = $context->pool->lastId();
        $scale = $context->scale();
        $tolerance = (float) data_get($context->settings, 'reconciliation_tolerance', 0.5);
        $byParent = [];

        foreach ($rows as $row) {
            $byParent[$row['group'][0]][] = ['child' => $row['group'][1], 'delta' => $row['current'] - $row['basis'] * $scale, 'current' => $row['current'], 'basis' => $row['basis'] * $scale];
        }

        $result = [];

        foreach ($groups as $group) {
            $parent = (string) $group['group'];

            if (! isset($byParent[$parent])) {
                continue;
            }

            $children = $byParent[$parent];
            $parentDelta = array_sum(array_column($children, 'delta'));
            $sameSign = array_values(array_filter($children, static fn (array $child): bool => $child['delta'] != 0.0 && ($child['delta'] > 0) === ($parentDelta > 0)));
            $pick = $context->budget->groupsToDescendInto(array_column($sameSign, 'delta', 'child'));

            $drivers = [];

            foreach ($sameSign as $child) {
                if (in_array($child['child'], $pick, true)) {
                    $drivers[] = [
                        'role' => $childRole,
                        'value' => $child['child'],
                        'delta' => $child['delta'],
                        'delta_percent' => $child['basis'] != 0.0 ? $child['delta'] / $child['basis'] * 100 : null,
                        'share_of_change_percent' => $parentDelta != 0.0 ? $child['delta'] / $parentDelta * 100 : null,
                    ];
                }
            }

            usort($drivers, static fn (array $a, array $b): int => abs($b['delta']) <=> abs($a['delta']));

            $listed = array_sum(array_column($drivers, 'delta'));

            $result[$parent] = [
                'children' => count($children),
                'same_sign' => count($sameSign),
                'drivers' => $drivers,
                'rest' => ['delta' => $parentDelta - $listed, 'groups' => count($children) - count($drivers)],
                'reconciled' => abs($parentDelta - (float) $group['delta']) <= $tolerance,
                'query_id' => $queryId,
            ];
        }

        return $result;
    }

    /**
     * Спуск на третий уровень: товары в самых весомых ячейках «магазин × категория».
     *
     * @param  array<string, array<string, mixed>>  $storeDrivers
     * @param  array<string, array<string, mixed>>  $categoryDrivers
     * @return array<string, list<array<string, mixed>>> ключ ячейки «магазин|категория» => товары
     */
    private function itemsInCells(AnalysisContext $context, array $storeDrivers, array $categoryDrivers): array
    {
        if ($context->budget->maxDepth < 3 || ($storeDrivers === [] && $categoryDrivers === [])) {
            return [];
        }

        $cells = [];

        foreach ($storeDrivers as $store => $detail) {
            foreach ($detail['drivers'] as $driver) {
                $cells[$store.'|'.$driver['value']] = ['store' => (string) $store, 'category' => (string) $driver['value'], 'weight' => abs((float) $driver['delta'])];
            }
        }

        foreach ($categoryDrivers as $category => $detail) {
            foreach ($detail['drivers'] as $driver) {
                $cells[$driver['value'].'|'.$category] ??= ['store' => (string) $driver['value'], 'category' => (string) $category, 'weight' => abs((float) $driver['delta'])];
            }
        }

        uasort($cells, static fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);
        $cells = array_slice($cells, 0, $context->budget->groupsPerLevel, true);

        try {
            $rows = $context->source->windowTotals(new InsightQuery(
                'drill_cells_items',
                $context->request->metric,
                ['store', 'category', 'item'],
                $context->windows(),
                $context->request->restrict,
                array_map(static fn (array $cell): array => ['store' => $cell['store'], 'category' => $cell['category']], array_values($cells)),
                min(400, 60 * count($cells)),
            ));
        } catch (BudgetExhaustedException) {
            $context->notChecked('спуск до товаров: исчерпан бюджет анализа');

            return [];
        }

        $scale = $context->scale();
        $byCell = [];

        foreach ($rows as $row) {
            $byCell[$row['group'][0].'|'.$row['group'][1]][] = ['item' => $row['group'][2], 'delta' => $row['current'] - $row['basis'] * $scale];
        }

        $result = [];

        foreach ($byCell as $key => $items) {
            $cellDelta = array_sum(array_column($items, 'delta'));
            $sameSign = array_values(array_filter($items, static fn (array $item): bool => $item['delta'] != 0.0 && ($item['delta'] > 0) === ($cellDelta > 0)));
            usort($sameSign, static fn (array $a, array $b): int => abs($b['delta']) <=> abs($a['delta']));
            $top = array_slice($sameSign, 0, 5);

            $result[$key] = array_map(static fn (array $item): array => [
                'role' => 'item',
                'value' => $item['item'],
                'delta' => $item['delta'],
                'share_of_change_percent' => $cellDelta != 0.0 ? $item['delta'] / $cellDelta * 100 : null,
            ], $top);
        }

        return $result;
    }

    /**
     * Находка про группу: числа, значимость, из чего складывается, откуда посчитано.
     *
     * @param  array<string, mixed>  $group
     * @param  array<string, mixed>|null  $detail
     * @param  array<string, list<array<string, mixed>>>  $items
     * @return array<string, mixed>
     */
    private function groupFinding(AnalysisContext $context, string $role, array $group, ?array $detail, array $items): array
    {
        $schema = $context->schema;
        $metric = $context->request->metric;
        $label = mb_strtolower((string) $schema->measure(AnalyticsSchema::TABLE_SALES, $metric)['label']);
        $direction = $group['delta'] < 0 ? 'down' : 'up';
        $peers = $context->cuts['store']['peers'] ?? ['applied' => false];

        $drivers = $detail['drivers'] ?? [];

        foreach ($drivers as $index => $driver) {
            $key = $role === 'store' ? $group['group'].'|'.$driver['value'] : $driver['value'].'|'.$group['group'];

            if (isset($items[$key])) {
                $drivers[$index]['items'] = $items[$key];
            }
        }

        $statement = sprintf(
            '%s «%s»: %s %s (%s) к базе%s%s.%s',
            mb_convert_case(self::ROLE_LABELS[$role], MB_CASE_TITLE),
            $group['group'],
            $label,
            $group['status'] === 'stopped' ? 'в периоде нулевая, в базе была '.Presentation::amount($schema, $metric, (float) $group['basis']) : Presentation::amount($schema, $metric, (float) $group['delta'], true),
            Presentation::percent($group['delta_percent']),
            $group['share_of_change_percent'] === null ? '' : sprintf('; это %s изменения итога', Presentation::percent((float) $group['share_of_change_percent'], false)),
            $role === 'store' && ($peers['applied'] ?? false) ? sprintf(', тогда как медиана изменения остальных магазинов %s', Presentation::percent((float) $peers['median_change_percent'])) : '',
            $this->spreadSentence($context, $role, $detail) ?? $this->driversSentence($context, $drivers),
        );

        return [
            'id' => $context->nextFindingId(),
            'class' => $this->classFor($context),
            'kind' => 'group_change',
            'statement' => $statement,
            'confidence' => abs($group['t']) >= 1.5 * $group['critical_t'] ? 'high' : 'medium',
            'subject' => ['role' => $role, 'value' => (string) $group['group']],
            'direction' => $direction,
            'magnitude' => [
                'current' => $group['current'],
                'basis' => $group['basis'],
                'delta' => $group['delta'],
                'delta_percent' => $group['delta_percent'],
                'share_of_change_percent' => $group['share_of_change_percent'],
            ],
            'significance' => ['t' => $group['t'], 'df' => $group['df'], 'critical_t' => $group['critical_t'], 'peer_z' => $group['peer_z']],
            'drivers' => $drivers,
            'rest' => $detail['rest'] ?? null,
            'drivers_reconciled' => $detail['reconciled'] ?? null,
            'evidence' => $this->evidence($context, $role, (float) $group['delta'], $context->cuts[$role]['query_id'] ?? '', (int) ($context->cuts[$role]['rows_returned'] ?? 0), (string) $group['group']),
            'how_computed' => $this->howComputed($context, array_values(array_filter([$context->cuts[$role]['query_id'] ?? '', $context->cuts[$role]['series_query_id'] ?? '', $detail['query_id'] ?? '']))),
        ];
    }

    /**
     * Изменение группы не локальное: почти все группы другого разреза внутри неё сдвинулись в ту же сторону. Тогда
     * «основной вклад — три магазина» было бы неправдой: вклад у всех примерно равный.
     *
     * @param  array<string, mixed>|null  $detail
     */
    private function spreadSentence(AnalysisContext $context, string $role, ?array $detail): ?string
    {
        $children = (int) ($detail['children'] ?? 0);

        if ($children < 5 || (int) $detail['same_sign'] / $children < (float) $context->setting('systemic_share', 0.75)) {
            return null;
        }

        return sprintf(' Изменение не локальное: у %d из %d %s показатель сдвинулся в ту же сторону.', (int) $detail['same_sign'], $children, $role === 'store' ? 'категорий' : 'магазинов');
    }

    /**
     * @param  list<array<string, mixed>>  $drivers
     */
    private function driversSentence(AnalysisContext $context, array $drivers): string
    {
        if ($drivers === []) {
            return '';
        }

        $parts = [];

        foreach (array_slice($drivers, 0, 3) as $driver) {
            $part = sprintf('%s «%s» (%s, %s изменения)', self::ROLE_LABELS[$driver['role']], $driver['value'], Presentation::amount($context->schema, $context->request->metric, (float) $driver['delta'], true), Presentation::percent($driver['share_of_change_percent'] === null ? null : (float) $driver['share_of_change_percent'], false));

            if (! empty($driver['items'])) {
                $names = array_map(static fn (array $item): string => '«'.$item['value'].'»', array_slice($driver['items'], 0, 3));
                $part .= '; больше всего — '.implode(', ', $names);
            }

            $parts[] = $part;
        }

        return ' Основной вклад: '.implode('; ', $parts).'.';
    }

    /**
     * @return array<string, mixed>
     */
    private function newStoreFinding(AnalysisContext $context, array $group): array
    {
        $info = $context->newStores[$group['group']] ?? ['first_sale' => '', 'days' => 0];

        return [
            'id' => $context->nextFindingId(),
            'class' => $this->classFor($context),
            'kind' => 'new_store',
            'statement' => sprintf(
                'Магазин «%s» открыт недавно (первая продажа %s): его вклад %s в изменение — открытие, а не рост или падение сети; в причины он не включён.',
                $group['group'],
                $info['first_sale'],
                Presentation::amount($context->schema, $context->request->metric, (float) $group['delta'], true),
            ),
            'confidence' => 'high',
            'subject' => ['role' => 'store', 'value' => (string) $group['group']],
            'direction' => $group['delta'] < 0 ? 'down' : 'up',
            'magnitude' => ['current' => $group['current'], 'basis' => $group['basis'], 'delta' => $group['delta'], 'delta_percent' => null, 'share_of_change_percent' => $group['share_of_change_percent']],
            'significance' => null,
            'evidence' => $this->evidence($context, 'store', (float) $group['delta'], $context->cuts['store']['query_id'] ?? '', (int) ($context->cuts['store']['rows_returned'] ?? 0), (string) $group['group']),
            'how_computed' => $this->howComputed($context, [$context->cuts['store']['query_id'] ?? '']),
        ];
    }

    /**
     * Изменение общесетевое: подавляющее большинство магазинов сдвинулось в ту же сторону.
     *
     * @return array<string, mixed>
     */
    private function systemicFinding(AnalysisContext $context, float $sameSign, float $median): array
    {
        $totals = $context->totals;
        $direction = $totals['delta'] < 0 ? 'down' : 'up';

        return [
            'id' => $context->nextFindingId(),
            'class' => 'hypothesis',
            'kind' => 'systemic_change',
            'statement' => sprintf(
                'Изменение общесетевое, а не одного магазина: у %s магазинов показатель сдвинулся в ту же сторону, что и итог (%s), медиана изменения магазина %s. Причину стоит искать в том, что действует на всю сеть: спрос, цены, ассортимент, календарь, акции.',
                Presentation::percent($sameSign * 100, false),
                Presentation::percent($totals['delta_percent']),
                Presentation::percent($median),
            ),
            'confidence' => 'medium',
            'subject' => ['role' => 'network', 'value' => ''],
            'direction' => $direction,
            'magnitude' => ['current' => $totals['current'], 'basis' => $totals['basis'], 'delta' => $totals['delta'], 'delta_percent' => $totals['delta_percent'], 'share_of_change_percent' => 100.0],
            'significance' => ['t' => $totals['t'], 'df' => $totals['df'], 'critical_t' => $totals['critical_t'], 'peer_z' => null],
            'systemic' => ['same_sign_share' => $sameSign, 'median_change_percent' => $median],
            'evidence' => $this->evidence($context, 'network', (float) $totals['delta'], $context->cuts['store']['query_id'] ?? '', (int) ($context->cuts['store']['rows_returned'] ?? 0), null),
            'how_computed' => $this->howComputed($context, [$context->cuts['store']['query_id'] ?? '']),
        ];
    }

    /**
     * Изменение итога в основном — открытие магазинов внутри окна: «размазанным по группам» его называть нельзя.
     */
    private function explainedByNewStores(AnalysisContext $context): bool
    {
        $delta = (float) $context->totals['delta'];

        if ($delta == 0.0) {
            return false;
        }

        $opened = 0.0;

        foreach ($context->cuts['store']['groups'] ?? [] as $group) {
            if ($group['status'] === 'new_store' && $group['material']) {
                $opened += (float) $group['delta'];
            }
        }

        return $opened / $delta >= 0.5;
    }

    /**
     * Итог изменился значимо, но ни магазин, ни категория по отдельности не выделяются: изменение размазано.
     *
     * @return array<string, mixed>
     */
    private function notLocalizedFinding(AnalysisContext $context): array
    {
        $totals = $context->totals;

        return [
            'id' => $context->nextFindingId(),
            'class' => $this->classFor($context),
            'kind' => 'total_change',
            'statement' => sprintf(
                'Итог изменился значимо (%s, %s), но ни один магазин и ни одна категория по отдельности не выделяются: изменение распределено по многим группам.',
                Presentation::amount($context->schema, $context->request->metric, (float) $totals['delta'], true),
                Presentation::percent($totals['delta_percent']),
            ),
            'confidence' => 'medium',
            'subject' => ['role' => 'network', 'value' => ''],
            'direction' => $totals['delta'] < 0 ? 'down' : 'up',
            'magnitude' => ['current' => $totals['current'], 'basis' => $totals['basis'], 'delta' => $totals['delta'], 'delta_percent' => $totals['delta_percent'], 'share_of_change_percent' => 100.0],
            'significance' => ['t' => $totals['t'], 'df' => $totals['df'], 'critical_t' => $totals['critical_t'], 'peer_z' => null],
            'evidence' => $this->evidence($context, 'network', (float) $totals['delta'], $context->cuts['store']['query_id'] ?? '', (int) ($context->cuts['store']['rows_returned'] ?? 0), null),
            'how_computed' => $this->howComputed($context, [$context->cuts['store']['query_id'] ?? '']),
        ];
    }

    /**
     * То, что данные витрины не покажут: причина внутри магазина или вовне.
     *
     * @return array<string, mixed>
     */
    private function rootCauseFinding(AnalysisContext $context): array
    {
        return [
            'id' => $context->nextFindingId(),
            'class' => 'unverifiable',
            'kind' => 'root_cause',
            'statement' => 'Почему это произошло — перебой с поставкой, ремонт или режим работы, акция, действия конкурентов, персонал — в данных витрины нет: проверить это можно только вне данных, у магазина и по поставкам.',
            'confidence' => 'low',
            'subject' => null,
            'direction' => null,
            'magnitude' => null,
            'significance' => null,
            'evidence' => [],
            'how_computed' => $this->howComputed($context, []),
        ];
    }

    /**
     * Форма во времени: изменение, почти целиком пришедшееся на один день, — разовое событие или артефакт, а не тенденция.
     *
     * @param  array<string, mixed>  $total
     */
    private function timing(AnalysisContext $context, array $total): void
    {
        $delta = (float) $total['delta'];
        $days = $context->daysOf($context->windows()['current']);
        $scale = $context->scale();

        if (! $total['testable'] || $delta == 0.0 || ! $total['paired']) {
            return;
        }

        $daily = [];

        foreach ($total['daily_current'] as $index => $value) {
            $daily[$days[$index]] = $value - ($total['daily_basis'][$index] ?? 0.0) * $scale;
        }

        $sameSign = array_filter($daily, static fn (float $value): bool => ($value > 0) === ($delta > 0) && $value != 0.0);

        if ($sameSign === []) {
            return;
        }

        arsort($sameSign);
        $sameSign = $delta < 0 ? array_reverse($sameSign, true) : $sameSign;
        $date = (string) array_key_first($sameSign);
        $share = $daily[$date] / $delta;

        $context->timing = ['largest_day' => $date, 'largest_day_share' => $share, 'days' => count($daily)];

        $worthIt = $context->totals['significant'] || array_filter($context->findings, static fn (array $finding): bool => $finding['kind'] === 'group_change') !== [];

        if ($share >= 0.5 && $worthIt) {
            $context->addFinding([
                'id' => $context->nextFindingId(),
                'class' => $this->classFor($context),
                'kind' => 'concentrated_in_day',
                'statement' => sprintf(
                    'Около %s изменения итога приходится на один день — %s (%s против того же дня базы): это разовое событие или артефакт данных, а не устойчивая тенденция.',
                    Presentation::percent($share * 100, false),
                    $date,
                    Presentation::amount($context->schema, $context->request->metric, $daily[$date], true),
                ),
                'confidence' => 'medium',
                'subject' => ['role' => 'day', 'value' => $date],
                'direction' => $delta < 0 ? 'down' : 'up',
                'magnitude' => ['current' => null, 'basis' => null, 'delta' => $daily[$date], 'delta_percent' => null, 'share_of_change_percent' => $share * 100],
                'significance' => null,
                'evidence' => $this->evidence($context, 'day', $daily[$date], $context->cuts['store']['query_id'] ?? ($context->cuts['category']['query_id'] ?? ''), (int) ($context->cuts['store']['rows_returned'] ?? 0), $date),
                'how_computed' => $this->howComputed($context, [$context->cuts['store']['query_id'] ?? ($context->cuts['category']['query_id'] ?? '')]),
            ]);
        }
    }

    /**
     * Класс находки по числам: факт — только если сверка сошлась и ни одна блокирующая проверка не провалена (C7).
     */
    private function classFor(AnalysisContext $context): string
    {
        return $context->blockedBy === [] && $context->reconciled() ? 'fact' : 'hypothesis';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function evidence(AnalysisContext $context, string $role, float $value, string $queryId, int $rows, ?string $subject): array
    {
        return [[
            'query_id' => $queryId,
            'table' => AnalyticsSchema::TABLE_SALES,
            'filters' => $this->filterDescription($context, $role === 'network' || $role === 'day' ? null : $role, $subject),
            'rows' => $rows,
            'value' => $value,
            'label' => 'изменение к базе',
        ]];
    }

    /**
     * @param  list<string>  $queryIds
     * @return array<string, mixed>
     */
    private function howComputed(AnalysisContext $context, array $queryIds): array
    {
        return [
            'period' => ['start' => $context->request->current['start'], 'end' => $context->request->current['end']],
            'basis' => ['type' => $context->basis['type'], 'start' => $context->basis['start'], 'end' => $context->basis['end']],
            'filters' => $this->filterDescription($context, null, null),
            'query_ids' => array_values(array_unique($queryIds)),
        ];
    }

    /**
     * @return list<array{role: string, values: list<string>}>
     */
    private function filterDescription(AnalysisContext $context, ?string $role, ?string $subject): array
    {
        $filters = [];

        foreach ($context->request->restrict as $restrictedRole => $values) {
            $filters[] = ['role' => $restrictedRole, 'values' => array_values($values)];
        }

        if ($role !== null && $subject !== null) {
            $filters[] = ['role' => $role, 'values' => [$subject]];
        }

        return $filters;
    }
}

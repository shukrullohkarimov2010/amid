<?php

declare(strict_types=1);

namespace App\Services\Insights\Steps;

use App\Services\Analytics\Metrics;
use App\Services\Insights\AnalysisContext;
use App\Services\Insights\Statistics;

/**
 * Разбор одного разреза первого уровня: чем каждая группа отличается от своей базы и от остальных групп.
 *
 * Группа попадает в «выделяющиеся» (`flagged`), только когда выполнены все четыре условия сразу:
 *  1. её суточный ряд за период отличается от ряда базы сильнее случайного разброса (t против критического значения
 *     с поправкой на число проверяемых групп);
 *  2. она весома: её изменение — не меньше заданной доли итога базы;
 *  3. её изменение отличается от изменения остальных групп (медиана и MAD): когда меняются все, это общая причина,
 *     а не причина группы;
 *  4. это не группа без базы (новая) и не магазин, открытый внутри окна.
 *
 * Любое из условий в отдельности объясняет шум: вторая группа из двадцати всегда «самая упавшая».
 */
final class GroupAnalyzer
{
    public function __construct(private readonly AnalysisContext $context) {}

    /**
     * Разбор разреза. Обычно из суточных рядов всех групп. Когда групп сотни (категории), ряды берутся только для
     * кандидатов, а суммы по всем группам даёт отдельный запрос: суммы нужны для вкладов и сверки, ряды — для значимости.
     *
     * @param  list<array{group: list<string>, day: string, value: float}>  $rows  суточные значения по группам за оба окна
     * @param  list<string>  $newGroups  группы без полной истории (магазины, открытые внутри окна)
     * @param  list<array{group: list<string>, current: float, basis: float}>|null  $groupTotals  суммы окон по ВСЕМ группам, если ряды есть не у всех
     * @param  array<string, mixed>|null  $totalOverride  итог периода из другого разреза (его суточные ряды) — когда рядов по всем группам нет
     * @param  string  $role  роль разреза: у каждой свой порог весомости (`store`, `category`)
     * @return array{
     *     groups: list<array<string, mixed>>,
     *     total: array<string, mixed>,
     *     peers: array<string, mixed>,
     *     tested: int,
     *     testable: bool
     * }
     */
    public function analyze(array $rows, array $newGroups = [], ?array $groupTotals = null, ?array $totalOverride = null, string $role = 'store'): array
    {
        $context = $this->context;
        $windows = $context->windows();
        $currentDays = $context->daysOf($windows['current']);
        $basisDays = $context->daysOf($windows['basis']);
        $currentIndex = array_flip($currentDays);
        $basisIndex = array_flip($basisDays);
        $paired = $context->paired();
        $scale = $context->scale();

        $series = [];
        $totalCurrent = array_fill(0, count($currentDays), 0.0);
        $totalBasis = array_fill(0, count($basisDays), 0.0);

        foreach ($rows as $row) {
            $group = (string) ($row['group'][0] ?? '');
            $series[$group] ??= ['current' => array_fill(0, count($currentDays), 0.0), 'basis' => array_fill(0, count($basisDays), 0.0)];

            if (isset($currentIndex[$row['day']])) {
                $series[$group]['current'][$currentIndex[$row['day']]] += $row['value'];
                $totalCurrent[$currentIndex[$row['day']]] += $row['value'];
            }

            if (isset($basisIndex[$row['day']])) {
                $series[$group]['basis'][$basisIndex[$row['day']]] += $row['value'];
                $totalBasis[$basisIndex[$row['day']]] += $row['value'];
            }
        }

        $minDays = max(2, (int) $context->setting('min_days', 5));
        $testable = min(count($currentDays), count($basisDays)) >= $minDays;
        $alpha = (float) $context->setting('alpha_total', $context->setting('alpha', 0.01));
        $alphaGroup = (float) $context->setting('alpha_group', $context->setting('alpha', 0.01));

        if ($totalOverride !== null) {
            $totalCurrent = $totalOverride['daily_current'];
            $totalBasis = $totalOverride['daily_basis'];
            $testable = $testable && ! ($totalOverride['untestable'] ?? false);
        }

        $currentSum = array_sum($totalCurrent);
        $basisSum = array_sum($totalBasis) * $scale;
        $delta = $currentSum - $basisSum;
        $totalTest = Statistics::compareSeries($totalCurrent, $totalBasis, $paired);
        $totalCritical = $testable ? Statistics::criticalT($alpha, $totalTest['df']) : INF;
        $totalPercent = Metrics::growth($currentSum, $basisSum);
        $minDelta = (float) $context->setting('min_delta_percent', 1.0);

        $total = [
            'current' => $currentSum,
            'basis' => $basisSum,
            'basis_raw' => array_sum($totalBasis),
            'delta' => $delta,
            'delta_percent' => $totalPercent,
            't' => $totalTest['t'],
            'df' => $totalTest['df'],
            'critical_t' => $totalCritical,
            'testable' => $testable,
            'paired' => $totalTest['paired'],
            'significant' => $testable && abs($totalTest['t']) >= $totalCritical && $totalPercent !== null && abs($totalPercent) >= $minDelta,
            'daily_current' => $totalCurrent,
            'daily_basis' => $totalBasis,
        ];

        $reference = abs($basisSum) > 0.0 ? abs($basisSum) : abs($currentSum);
        $materiality = $this->materialityShare($role) * $reference;
        $eligibleFrom = (float) $context->setting('eligible_base_share', 0.005) * $reference;
        $newLookup = array_flip($newGroups);

        // Суммы по группам: из рядов либо из отдельного запроса сумм (когда рядов нет у всех групп).
        $sums = [];

        if ($groupTotals !== null) {
            foreach ($groupTotals as $row) {
                $name = (string) ($row['group'][0] ?? '');
                $sums[$name] = ['current' => $row['current'], 'basis' => $row['basis']];
            }
        } else {
            foreach ($series as $name => $values) {
                $sums[(string) $name] = ['current' => array_sum($values['current']), 'basis' => array_sum($values['basis'])];
            }
        }

        $groups = [];

        foreach ($sums as $name => $sum) {
            $current = (float) $sum['current'];
            $basis = (float) $sum['basis'] * $scale;

            if ($current == 0.0 && $basis == 0.0) {
                continue;
            }

            $isNew = isset($newLookup[$name]);

            $groups[] = [
                'group' => (string) $name,
                'current' => $current,
                'basis' => $basis,
                'delta' => $current - $basis,
                'delta_percent' => Metrics::growth($current, $basis),
                'share_of_change_percent' => $delta != 0.0 ? ($current - $basis) / $delta * 100 : null,
                'basis_share_percent' => $basisSum != 0.0 ? $basis / $basisSum * 100 : null,
                't' => 0.0,
                'df' => 0.0,
                'critical_t' => INF,
                'statistically_significant' => false,
                'material' => abs($current - $basis) >= $materiality && $materiality > 0.0,
                'eligible' => max(abs($basis), $basis == 0.0 ? abs($current) : 0.0) >= $eligibleFrom,
                'status' => match (true) {
                    $isNew => 'new_store',
                    $basis == 0.0 => 'new',
                    $current == 0.0 => 'stopped',
                    default => 'changed',
                },
                'peer_z' => null,
                'peer_ok' => true,
                'flagged' => false,
            ];
        }

        // Семейство проверок — группы, у которых есть заметная доля базы: сотни мелких категорий причиной не станут, и
        // поправка на их число лишала бы значимости настоящий вклад. Отбор идёт по размеру базы, а не по изменению или
        // значимости, поэтому шум периода его не подгоняет.
        $family = count(array_filter($groups, static fn (array $group): bool => $group['eligible']));
        $groupAlpha = $context->setting('correction', 'bonferroni') === 'bonferroni' ? $alphaGroup / max(1, $family) : $alphaGroup;

        foreach ($groups as $index => $group) {
            if (! $group['material'] || ! $group['eligible'] || ! isset($series[$group['group']])) {
                continue;
            }

            $test = Statistics::compareSeries($series[$group['group']]['current'], $series[$group['group']]['basis'], $paired);
            $critical = $testable ? Statistics::criticalT($groupAlpha, $test['df']) : INF;

            $groups[$index]['t'] = $test['t'];
            $groups[$index]['df'] = $test['df'];
            $groups[$index]['critical_t'] = $critical;
            $groups[$index]['statistically_significant'] = $testable && abs($test['t']) >= $critical;
        }

        $tested = $family;
        $peers = $this->peers($groups);

        foreach ($groups as &$group) {
            if ($group['status'] === 'changed' && $peers['applied']) {
                $z = Statistics::modifiedZ((float) $group['delta_percent'], $peers['median_change_percent'], $peers['mad'], $peers['spread_floor']);
                $group['peer_z'] = $z;
                $group['peer_ok'] = abs($z) >= $peers['threshold'];
            }

            $group['flagged'] = $group['statistically_significant'] && $group['material'] && $group['peer_ok'] && $group['status'] !== 'new_store';
        }

        unset($group);

        usort($groups, static fn (array $a, array $b): int => abs($b['delta']) <=> abs($a['delta']));

        return ['groups' => $groups, 'total' => $total, 'peers' => $peers, 'tested' => $tested, 'testable' => $testable];
    }

    /**
     * Доля итога базы, с которой изменение группы весомо: у каждой роли свой порог (категорий много, каждая мелкая).
     */
    private function materialityShare(string $role): float
    {
        $setting = $this->context->setting('min_share_of_basis', 0.01);

        return (float) (is_array($setting) ? ($setting[$role] ?? $setting['store'] ?? 0.01) : $setting);
    }

    /**
     * Группы, у которых стоит брать суточные ряды: заметная доля базы и весомое изменение. Остальные ряда не получат —
     * ни назвать их причиной, ни проверить значимость всё равно нельзя.
     *
     * @param  list<array{group: list<string>, current: float, basis: float}>  $totals  суммы окон по всем группам
     * @param  array<string, mixed>  $total  итог периода (`basis`, `current`)
     * @return list<string>
     */
    public function candidates(array $totals, array $total, string $role, int $limit = 60): array
    {
        $scale = $this->context->scale();
        $reference = abs((float) $total['basis']) > 0.0 ? abs((float) $total['basis']) : abs((float) $total['current']);
        $materiality = $this->materialityShare($role) * $reference;
        $eligibleFrom = (float) $this->context->setting('eligible_base_share', 0.005) * $reference;
        $heavy = [];

        foreach ($totals as $row) {
            $basis = (float) $row['basis'] * $scale;
            $delta = (float) $row['current'] - $basis;

            if (abs($delta) >= $materiality && max(abs($basis), $basis == 0.0 ? abs((float) $row['current']) : 0.0) >= $eligibleFrom) {
                $heavy[(string) $row['group'][0]] = abs($delta);
            }
        }

        arsort($heavy);

        return array_map('strval', array_slice(array_keys($heavy), 0, $limit));
    }

    /**
     * Остальные группы как фон: медиана и разброс изменений в процентах; доля групп, изменившихся в сторону итога.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, mixed>
     */
    private function peers(array $groups): array
    {
        $changes = [];
        $counted = 0;

        foreach ($groups as $group) {
            if ($group['status'] !== 'changed' || $group['delta_percent'] === null) {
                continue;
            }

            $changes[] = (float) $group['delta_percent'];
            $counted++;
        }

        $minPeers = (int) $this->context->setting('min_peers', 5);
        $median = Statistics::median($changes);
        $mad = Statistics::medianAbsoluteDeviation($changes);

        return [
            'count' => $counted,
            'applied' => $counted >= $minPeers,
            'median_change_percent' => $median,
            'mad' => $mad,
            'spread_floor' => (float) $this->context->setting('min_peer_spread_percent', 1.0),
            'threshold' => (float) $this->context->setting('peer_modified_z', 3.5),
        ];
    }

    /**
     * Доля групп, изменившихся в ту же сторону, что и итог (только группы с базой, не новые).
     *
     * @param  list<array<string, mixed>>  $groups
     */
    public static function sameSignShare(array $groups, float $totalDelta): ?float
    {
        if ($totalDelta == 0.0) {
            return null;
        }

        $counted = 0;
        $same = 0;

        foreach ($groups as $group) {
            if ($group['status'] !== 'changed') {
                continue;
            }

            $counted++;

            if (($group['delta'] > 0) === ($totalDelta > 0) && $group['delta'] != 0.0) {
                $same++;
            }
        }

        return $counted === 0 ? null : $same / $counted;
    }
}

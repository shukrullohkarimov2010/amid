<?php

declare(strict_types=1);

namespace App\Services\Insights\Steps;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PriceVolumeMix;
use App\Services\Insights\AnalysisContext;
use App\Services\Insights\BudgetExhaustedException;
use App\Services\Insights\Data\InsightQuery;
use App\Services\Insights\Presentation;

/**
 * Раскладка изменения выручки на эффекты цены, объёма и структуры.
 *
 * Формула — общая с `explain_change` (`PriceVolumeMix`): она уже сверяет сумму эффектов с общим изменением. Сверка
 * здесь строже: итог, с которым сходится раскладка, — итог разреза по магазинам, посчитанный отдельным запросом. Не
 * сошлось — раскладка в находку не идёт и всё, что опиралось на разрезы, опускается до гипотезы: два независимых
 * разреза одного итога разошлись, значит, что-то в данных не так.
 *
 * Раскладка определена для выручки; по другим показателям шаг не работает и не притворяется, что работает.
 */
final class PriceVolumeMixStep implements InsightStep
{
    private const FACTORS = [
        'price_effect' => ['price', 'эффект цены'],
        'volume_effect' => ['volume', 'эффект объёма'],
        'mix_effect' => ['mix', 'эффект структуры'],
        'new_items_effect' => ['new_items', 'новые позиции'],
        'lost_items_effect' => ['lost_items', 'выбывшие позиции'],
    ];

    public function id(): string
    {
        return 'price_volume_mix';
    }

    public function run(AnalysisContext $context): void
    {
        if ($context->halted() || $context->totals === [] || $context->request->metric !== 'revenue') {
            return;
        }

        try {
            $rows = $context->source->itemSums(new InsightQuery('price_volume_mix', 'revenue', ['item'], $context->windows(), $context->request->restrict));
        } catch (BudgetExhaustedException) {
            $context->notChecked('раскладка на цену, объём и структуру: исчерпан бюджет анализа');

            return;
        }

        $queryId = $context->pool->lastId();
        $scale = $context->scale();
        $current = [];
        $baseline = [];

        foreach ($rows as $row) {
            if ($row['current_rows'] > 0) {
                $current[$row['item']] = ['revenue' => $row['current_revenue'], 'quantity' => $row['current_quantity']];
            }

            if ($row['basis_rows'] > 0) {
                $baseline[$row['item']] = ['revenue' => $row['basis_revenue'] * $scale, 'quantity' => $row['basis_quantity'] * $scale];
            }
        }

        $tolerance = (float) data_get($context->settings, 'reconciliation_tolerance', PriceVolumeMix::RECONCILIATION_TOLERANCE);
        $total = (float) $context->totals['delta'];
        $result = PriceVolumeMix::decompose($current, $baseline, $total, $tolerance);

        $context->decompositionDetail = $result + ['query_id' => $queryId, 'items' => count($rows)];
        $context->reconciliations[] = [
            'cut' => 'price_volume_mix',
            'sum_of_parts' => (float) $result['effects_sum'],
            'total' => $total,
            'diff' => (float) $result['effects_sum'] - $total,
            'ok' => (bool) $result['reconciled'],
        ];

        if (! $result['reconciled']) {
            return;
        }

        foreach (self::FACTORS as $key => [$factor]) {
            $effect = (float) $result[$key];
            $context->decomposition[] = ['factor' => $factor, 'effect' => $effect, 'share_percent' => $total != 0.0 ? $effect / $total * 100 : null];
        }

        $this->finding($context, $result, $total, $queryId);
    }

    /**
     * Находка: главный из пяти эффектов, если изменение значимо и эффект объясняет заметную его часть.
     *
     * @param  array<string, mixed>  $result
     */
    private function finding(AnalysisContext $context, array $result, float $total, string $queryId): void
    {
        if (! $context->totals['significant'] || $total == 0.0) {
            return;
        }

        $largestKey = null;
        $largest = 0.0;

        foreach (array_keys(self::FACTORS) as $key) {
            if (abs((float) $result[$key]) > abs($largest)) {
                $largest = (float) $result[$key];
                $largestKey = $key;
            }
        }

        if ($largestKey === null || abs($largest / $total) < 0.3) {
            return;
        }

        $schema = $context->schema;
        $part = static fn (string $key): string => Presentation::amount($schema, 'revenue', (float) $result[$key], true);

        $context->addFinding([
            'id' => $context->nextFindingId(),
            'class' => $context->blockedBy === [] && $context->reconciled() ? 'fact' : 'hypothesis',
            'kind' => 'price_volume_mix',
            'statement' => sprintf(
                'Раскладка «цена — объём — структура» сходится с итогом (%s): цена %s; объём %s; структура %s; новые позиции %s; выбывшие позиции %s. Главный вклад — %s (%s изменения).',
                Presentation::amount($schema, 'revenue', $total, true),
                $part('price_effect'),
                $part('volume_effect'),
                $part('mix_effect'),
                $part('new_items_effect'),
                $part('lost_items_effect'),
                self::FACTORS[$largestKey][1],
                Presentation::percent($largest / $total * 100, false),
            ),
            'confidence' => 'medium',
            'subject' => ['role' => 'factor', 'value' => self::FACTORS[$largestKey][0]],
            'direction' => $largest < 0 ? 'down' : 'up',
            'magnitude' => ['current' => null, 'basis' => null, 'delta' => $largest, 'delta_percent' => null, 'share_of_change_percent' => $largest / $total * 100],
            'significance' => null,
            'evidence' => [[
                'query_id' => $queryId,
                'table' => AnalyticsSchema::TABLE_SALES,
                'filters' => array_map(static fn (string $role): array => ['role' => $role, 'values' => array_values($context->request->restrict[$role])], array_keys($context->request->restrict)),
                'rows' => (int) ($context->decompositionDetail['items'] ?? 0),
                'value' => $largest,
                'label' => self::FACTORS[$largestKey][1],
            ]],
            'how_computed' => [
                'period' => ['start' => $context->request->current['start'], 'end' => $context->request->current['end']],
                'basis' => ['type' => $context->basis['type'], 'start' => $context->basis['start'], 'end' => $context->basis['end']],
                'filters' => array_map(static fn (string $role): array => ['role' => $role, 'values' => array_values($context->request->restrict[$role])], array_keys($context->request->restrict)),
                'query_ids' => [$queryId],
            ],
        ]);
    }
}

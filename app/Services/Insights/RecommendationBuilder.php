<?php

declare(strict_types=1);

namespace App\Services\Insights;

use App\Services\Analytics\AnalyticsSchema;

/**
 * Рекомендации из находок: только там, где есть числа, на которые опереться.
 *
 * Рекомендация вырастает из находки класса `fact` или `hypothesis` и берёт её числа как основание. Эффект считается
 * только там, где у него есть формула из данных: возврат потерянного группой к уровню базы — вилка от половины до
 * всей потери, допущения названы. Где формулы нет (причину надо ещё выяснить), эффект — `null`: числа эффекта нет, и
 * выдумывать его не нужно. Что не прошло проверку полей — отбрасывает `RecommendationValidator`.
 */
final class RecommendationBuilder
{
    /**
     * @param  list<array<string, mixed>>  $findings
     * @return list<array<string, mixed>>
     */
    public function build(AnalysisContext $context, array $findings): array
    {
        $candidates = [];

        foreach ($findings as $finding) {
            $candidate = match ($finding['kind'] ?? '') {
                'group_change' => $this->forGroup($context, $finding),
                'systemic_change' => $this->forSystemic($context, $finding),
                'price_volume_mix' => $this->forPrice($context, $finding),
                default => null,
            };

            if ($candidate !== null) {
                $candidates[] = $candidate;
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $b['_weight'] <=> $a['_weight']);

        $priority = 0;

        return array_map(static function (array $candidate) use (&$priority): array {
            unset($candidate['_weight']);
            $candidate['priority'] = ++$priority;

            return $candidate;
        }, $candidates);
    }

    /**
     * @param  array<string, mixed>  $finding
     * @return array<string, mixed>|null
     */
    private function forGroup(AnalysisContext $context, array $finding): ?array
    {
        $subject = (array) ($finding['subject'] ?? []);
        $role = (string) ($subject['role'] ?? '');
        $name = (string) ($subject['value'] ?? '');
        $delta = (float) ($finding['magnitude']['delta'] ?? 0);
        $down = $delta < 0;
        $where = $role === 'store' ? 'магазине' : 'категории';
        $drivers = array_map(static fn (array $driver): string => '«'.$driver['value'].'»', array_slice((array) ($finding['drivers'] ?? []), 0, 3));
        $driverText = $drivers === [] ? '' : ' (основной вклад: '.implode(', ', $drivers).')';

        $action = $down
            ? sprintf('Выяснить с руководителем и в данных (наличие товара, режим работы, цены), почему в %s «%s» %s ниже, чем в базовом периоде%s, и вернуть уровень базы.', $where, $name, $this->metricLabel($context), $driverText)
            : sprintf('Выяснить, что дало рост в %s «%s»%s, и применить это в других.', $where, $name, $driverText);

        return [
            'action' => $action,
            'finding_id' => $finding['id'],
            'evidence' => $this->evidence($finding),
            'effect' => $down ? $this->recovery($context, abs($delta)) : null,
            'confidence' => $this->confidence($finding),
            'how_to_verify' => $this->verify($context),
            'priority' => 0,
            '_weight' => abs((float) ($finding['magnitude']['share_of_change_percent'] ?? 0)),
        ];
    }

    /**
     * @param  array<string, mixed>  $finding
     * @return array<string, mixed>
     */
    private function forSystemic(AnalysisContext $context, array $finding): array
    {
        return [
            'action' => 'Проверить то, что действует на всю сеть сразу: цены и скидки, ассортимент и наличие, календарь и сезонность, акции. Причина не в одном магазине — искать её по магазинам бесполезно.',
            'finding_id' => $finding['id'],
            'evidence' => $this->evidence($finding),
            'effect' => null,
            'confidence' => 'low',
            'how_to_verify' => $this->verify($context),
            'priority' => 0,
            '_weight' => abs((float) ($finding['magnitude']['share_of_change_percent'] ?? 0)) / 2,
        ];
    }

    /**
     * @param  array<string, mixed>  $finding
     * @return array<string, mixed>|null
     */
    private function forPrice(AnalysisContext $context, array $finding): ?array
    {
        if (($finding['subject']['value'] ?? '') !== 'price' || (float) ($finding['magnitude']['delta'] ?? 0) >= 0) {
            return null;
        }

        return [
            'action' => 'Проверить изменение цен и скидок по позициям: основная часть снижения выручки — эффект цены (средняя цена продолжающих продаваться позиций стала ниже при прежних объёмах).',
            'finding_id' => $finding['id'],
            'evidence' => $this->evidence($finding),
            'effect' => null,
            'confidence' => $this->confidence($finding),
            'how_to_verify' => $this->verify($context),
            'priority' => 0,
            '_weight' => abs((float) ($finding['magnitude']['share_of_change_percent'] ?? 0)) / 2,
        ];
    }

    /**
     * @param  array<string, mixed>  $finding
     * @return list<array<string, mixed>>
     */
    private function evidence(array $finding): array
    {
        $evidence = (array) ($finding['evidence'] ?? []);

        foreach ((array) ($finding['drivers'] ?? []) as $driver) {
            $evidence[] = ['query_id' => $finding['how_computed']['query_ids'][1] ?? ($finding['how_computed']['query_ids'][0] ?? ''), 'table' => AnalyticsSchema::TABLE_SALES, 'filters' => [], 'rows' => 0, 'value' => (float) $driver['delta'], 'label' => $driver['role'].' «'.$driver['value'].'»'];
        }

        return $evidence;
    }

    /**
     * Потерянное группой — вилка от половины до всей потери: вернуть всё вряд ли получится, ничего — тоже.
     *
     * @return array{formula: string, assumptions: list<string>, low: float, high: float}
     */
    private function recovery(AnalysisContext $context, float $loss): array
    {
        return [
            'formula' => 'потеря группы = значение базы − значение периода (по группе); вилка: от 50 % до 100 % потери за окно анализа',
            'assumptions' => [
                'причина снижения устранима и носит локальный характер',
                'спрос и цены остаются на уровне базового периода',
                sprintf('оценка на длину окна анализа (%d дн.), без переноса на следующие периоды', (int) $context->request->current['days']),
            ],
            'low' => round($loss * 0.5, 2),
            'high' => round($loss, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function confidence(array $finding): string
    {
        $confidence = (string) ($finding['confidence'] ?? 'low');

        // Гипотеза не бывает увереннее «средней».
        return ($finding['class'] ?? '') === 'hypothesis' && $confidence === 'high' ? 'medium' : $confidence;
    }

    /**
     * @return array{metric: string, within_days: int}
     */
    private function verify(AnalysisContext $context): array
    {
        return ['metric' => $context->request->metric, 'within_days' => max(1, (int) $context->request->current['days'])];
    }

    private function metricLabel(AnalysisContext $context): string
    {
        return mb_strtolower((string) $context->schema->measure(AnalyticsSchema::TABLE_SALES, $context->request->metric)['label']);
    }
}

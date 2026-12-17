<?php

declare(strict_types=1);

namespace App\Services\Insights\Steps;

use App\Services\Analytics\PeriodResolver;
use App\Services\Insights\AnalysisContext;
use App\Services\Insights\InsightRequest;

/**
 * Выбор базы сравнения.
 *
 * «Упала» всегда «относительно чего». База по умолчанию — предыдущий период, вплотную к началу анализируемого;
 * названная в вопросе («против августа») берётся как есть. Остальные основания перечисляются с пометкой, доступны ли они
 * в данных: тот же период прошлого года — если выгрузка начиналась не позже; соседние магазины (медиана по сети) —
 * внутри спуска, когда групп достаточно; план — если он появится в данных (пока показатель `plan_fact` в слое `absent`).
 *
 * Если база целиком лежит раньше первой загруженной даты, сравнивать не с чем: анализ останавливается с причиной,
 * а не сравнивает с нулём. Если база покрыта частично — это названо проверкой `basis_coverage`.
 */
final class ChooseBasis implements InsightStep
{
    public function id(): string
    {
        return 'choose_basis';
    }

    public function run(AnalysisContext $context): void
    {
        $request = $context->request;
        $current = $request->current;

        $first = $context->freshness->probe()['sales_first_date'] ?? null;
        $first = is_string($first) && $first !== '' ? substr($first, 0, 10) : null;

        $type = $request->baseline !== null ? InsightRequest::BASIS_NAMED : ($request->basisType ?? InsightRequest::BASIS_PRIOR);

        $ranges = [
            InsightRequest::BASIS_PRIOR => $this->priorPeriod($current),
            InsightRequest::BASIS_LAST_YEAR => $context->periods->samePeriodLastYear($current),
        ];

        if ($request->baseline !== null) {
            $ranges[InsightRequest::BASIS_NAMED] = $request->baseline;
        }

        if (! isset($ranges[$type])) {
            $type = InsightRequest::BASIS_PRIOR;
        }

        $context->basis = $this->describe($type, $ranges[$type], $current, $first);

        foreach ($ranges as $other => $range) {
            if ($other !== $type && $other !== InsightRequest::BASIS_NAMED) {
                $context->alternatives[] = $this->describe($other, $range, $current, $first);
            }
        }

        $context->alternatives[] = [
            'type' => 'network_median',
            'available' => null,
            'note' => 'Сравнение с остальными магазинами (медиана изменения по сети) считается внутри спуска, когда магазинов достаточно.',
        ];

        $plan = $context->layer->absentMeasures()['plan_fact'] ?? null;
        $context->alternatives[] = [
            'type' => 'plan',
            'available' => false,
            'note' => is_array($plan) ? (string) ($plan['answer_policy'] ?? 'В данных нет плана.') : 'В данных нет плана.',
        ];

        if ($context->basis['coverage'] === 'none') {
            $context->halt(
                'no_basis_data',
                sprintf(
                    'База сравнения (%s – %s) лежит раньше первой загруженной даты (%s): сравнивать не с чем, и это не нулевые продажи базы.',
                    $context->basis['start'],
                    $context->basis['end'],
                    $first ?? 'неизвестна',
                ),
            );
        }
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $current
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function priorPeriod(array $current): array
    {
        $range = PeriodResolver::previousRange($current['start'], $current['end']);
        $days = (int) (new \DateTimeImmutable($range['start']))->diff(new \DateTimeImmutable($range['end']))->days + 1;

        return ['start' => $range['start'], 'end' => $range['end'], 'label' => 'предыдущий период', 'days' => $days];
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $range
     * @param  array{start: string, end: string, label: string, days: int}  $current
     * @return array<string, mixed>
     */
    private function describe(string $type, array $range, array $current, ?string $first): array
    {
        $coverage = match (true) {
            $first === null => 'unknown',
            $range['end'] < $first => 'none',
            $range['start'] < $first => 'partial',
            default => 'full',
        };

        return [
            'type' => $type,
            'start' => $range['start'],
            'end' => $range['end'],
            'days' => (int) $range['days'],
            'label' => (string) ($range['label'] ?? ''),
            // Базы разной длины сравниваются по среднему за день: итоги приводятся к длине периода.
            'normalized_by' => (int) $range['days'] === (int) $current['days'] ? 'none' : 'per_day',
            'coverage' => $coverage,
            'available' => in_array($coverage, ['full', 'partial', 'unknown'], true),
        ];
    }
}

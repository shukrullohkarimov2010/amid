<?php

declare(strict_types=1);

namespace App\Services\Insights;

use App\DTO\Analytics\AnalyticsFilter;

/**
 * Вопрос движку причин: какой показатель, за какой период, в каких границах.
 *
 * Период приходит уже разобранным `PeriodResolver`: окно подогнано под загруженные данные, неполный последний день
 * исключён, и признаки подгонки доезжают до результата. Права пользователя сюда не входят — они действуют из
 * `AccessScope::active()`: запрос не может их расширить.
 */
final class InsightRequest
{
    public const BASIS_PRIOR = 'prior_period';

    public const BASIS_LAST_YEAR = 'same_period_last_year';

    public const BASIS_NAMED = 'named';

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $current  анализируемый период
     * @param  array{start: string, end: string, label: string, days: int}|null  $baseline  база, названная вопросом («против августа»)
     * @param  array<string, list<string>>  $restrict  сужение вопроса по ролям разрезов: `store`, `category`, `item`
     * @param  list<AnalyticsFilter>  $filters  отбор вопроса по столбцам схемы
     */
    public function __construct(
        public readonly string $metric,
        public readonly array $current,
        public readonly ?array $baseline = null,
        public readonly ?string $basisType = null,
        public readonly array $restrict = [],
        public readonly array $filters = [],
    ) {}

    /**
     * Что определяет результат: входит в ключ кэша вместе с областью доступа и водяным знаком витрины.
     *
     * @return array<string, mixed>
     */
    public function fingerprint(): array
    {
        return [
            'metric' => $this->metric,
            'current' => [$this->current['start'], $this->current['end']],
            'baseline' => $this->baseline === null ? null : [$this->baseline['start'], $this->baseline['end']],
            'basis_type' => $this->basisType,
            'restrict' => $this->restrict,
            'filters' => array_map(static fn (AnalyticsFilter $filter): string => $filter->column.':'.$filter->operator.':'.json_encode($filter->values, JSON_UNESCAPED_UNICODE), $this->filters),
        ];
    }
}

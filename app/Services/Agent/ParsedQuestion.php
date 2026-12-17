<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\QueryPlan;

/**
 * Разобранный вопрос: что просили, а не какие числа получили.
 *
 * Состояние диалога хранит именно запрос (показатели, разрезы, отбор, период), а не данные: следующая реплика
 * («а в прошлом месяце?», «теперь по категориям») меняет названное, остальное берёт отсюда. Права в запросе не
 * записаны: область доступа при наследовании берётся заново у нынешнего пользователя, а `scopeHash` лишь говорит,
 * для какой области запрос был построен.
 *
 * Поля — по `docs/ai-modernization/CONTRACTS.md` C5.
 */
final readonly class ParsedQuestion
{
    /**
     * @param  list<string>  $metrics  коды показателей
     * @param  list<string>  $dimensions  разрезы
     * @param  list<array<string, mixed>>  $filters  отбор: {column, operator, value}
     * @param  list<array<string, mixed>>  $exclusions  исключения: те же отборы с оператором not_in
     * @param  array<string, string>|null  $period  `period` либо `period_start` и `period_end`
     * @param  array<string, mixed>|null  $comparison  сравнение: {kind, compare_period}
     * @param  array{by: string, direction: string}|null  $order  сортировка
     * @param  list<string>  $references  ссылки на строки прошлого результата
     * @param  list<string>  $needs  флаги: причина, визуализация, рекомендация
     * @param  list<string>  $assumptions  допущения
     * @param  list<string>  $ambiguities  неразрешённые неоднозначности
     */
    public function __construct(
        public string $tool,
        public string $language = 'ru',
        public string $intent = 'data',
        public array $metrics = [],
        public array $dimensions = [],
        public array $filters = [],
        public array $exclusions = [],
        public ?array $period = null,
        public ?array $comparison = null,
        public ?array $order = null,
        public ?int $limit = null,
        public ?string $view = null,
        public array $references = [],
        public array $needs = [],
        public array $assumptions = [],
        public array $ambiguities = [],
        public string $status = 'ok',
        public string $scopeHash = '',
    ) {}

    /**
     * Разобранный вопрос по готовому плану.
     */
    public static function fromPlan(QueryPlan $plan, string $language = 'ru', string $status = 'ok', string $scopeHash = ''): self
    {
        $arguments = $plan->arguments;
        $filters = [];
        $exclusions = [];

        foreach ((array) ($arguments['filters'] ?? []) as $filter) {
            if (! is_array($filter)) {
                continue;
            }

            if (($filter['operator'] ?? null) === 'not_in') {
                $exclusions[] = $filter;
            } else {
                $filters[] = $filter;
            }
        }

        $period = array_filter(
            array_intersect_key($arguments, array_flip(['period', 'period_start', 'period_end'])),
            static fn (mixed $value): bool => is_string($value) && $value !== '',
        );

        $comparison = isset($arguments['compare_period'])
            ? ['kind' => (string) $arguments['compare_period']]
            : null;

        $order = isset($arguments['order_by'])
            ? ['by' => (string) $arguments['order_by'], 'direction' => (string) ($arguments['order_direction'] ?? 'desc')]
            : null;

        return new self(
            tool: $plan->tool,
            language: $language,
            metrics: array_values(array_map('strval', (array) ($arguments['measures'] ?? (isset($arguments['metric']) ? [$arguments['metric']] : [])))),
            dimensions: array_values(array_map('strval', (array) ($arguments['dimensions'] ?? []))),
            filters: $filters,
            exclusions: $exclusions,
            period: $period === [] ? null : $period,
            comparison: $comparison,
            order: $order,
            limit: isset($arguments['limit']) ? (int) $arguments['limit'] : null,
            status: $status,
            scopeHash: $scopeHash,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (! isset($data['tool']) || ! is_string($data['tool']) || $data['tool'] === '') {
            return null;
        }

        return new self(
            tool: $data['tool'],
            language: (string) ($data['language'] ?? 'ru'),
            intent: (string) ($data['intent'] ?? 'data'),
            metrics: array_values(array_map('strval', (array) ($data['metrics'] ?? []))),
            dimensions: array_values(array_map('strval', (array) ($data['dimensions'] ?? []))),
            filters: array_values(array_filter((array) ($data['filters'] ?? []), 'is_array')),
            exclusions: array_values(array_filter((array) ($data['exclusions'] ?? []), 'is_array')),
            period: is_array($data['period'] ?? null) ? array_map('strval', $data['period']) : null,
            comparison: is_array($data['comparison'] ?? null) ? $data['comparison'] : null,
            order: is_array($data['order'] ?? null) && isset($data['order']['by']) ? ['by' => (string) $data['order']['by'], 'direction' => (string) ($data['order']['direction'] ?? 'desc')] : null,
            limit: isset($data['limit']) ? (int) $data['limit'] : null,
            view: isset($data['view']) ? (string) $data['view'] : null,
            references: array_values(array_map('strval', (array) ($data['references'] ?? []))),
            needs: array_values(array_map('strval', (array) ($data['needs'] ?? []))),
            assumptions: array_values(array_map('strval', (array) ($data['assumptions'] ?? []))),
            ambiguities: array_values(array_map('strval', (array) ($data['ambiguities'] ?? []))),
            status: (string) ($data['status'] ?? 'ok'),
            scopeHash: (string) ($data['scopeHash'] ?? ''),
        );
    }
}

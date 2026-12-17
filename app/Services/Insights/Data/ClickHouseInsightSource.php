<?php

declare(strict_types=1);

namespace App\Services\Insights\Data;

use App\DTO\Analytics\AnalyticsFilter;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\QueryCompiler;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;
use App\Services\Insights\QueryPool;

/**
 * Источник движка причин: продажи витрины.
 *
 * Условия строит единственный компилятор (`QueryCompiler::compileWhere`): область доступа пользователя — по
 * категориям и по магазинам — стоит в каждом запросе, а `ClickHouseService::readQuery` перед отправкой проверяет её
 * наличие. Спуск по иерархии сужает отбор ячейками и списками значений, но шире области выйти не может.
 *
 * Показатель берётся из схемы: годится сумма (`sum(…)` без деления) — только такие вклады групп складываются в итог.
 * Столбцы разрезов — из слоя: магазин из `access.store_columns` (тот же столбец, по которому ставятся права), остальные
 * из `insights.dimensions`. Названий магазинов, категорий и таблиц здесь нет.
 */
final class ClickHouseInsightSource implements InsightDataSource
{
    /**
     * @param  list<AnalyticsFilter>  $filters  отбор вопроса (например, «в категории …»)
     */
    public function __construct(
        private readonly AnalyticsSchema $schema,
        private readonly QueryCompiler $compiler,
        private readonly QueryPool $pool,
        private readonly array $filters = [],
    ) {}

    public function dailySeries(InsightQuery $query): array
    {
        $groups = $this->groupSelects($query->groupBy);
        $dateColumn = $this->dateColumn();

        $sql = sprintf(
            'SELECT %s%s toString(toDate(%s)) AS bucket_day, sum(%s) AS metric_value FROM %s WHERE %s AND (%s) %s GROUP BY %s%s bucket_day ORDER BY bucket_day',
            $groups['select'],
            $groups['select'] === '' ? '' : ',',
            $dateColumn,
            $this->metricInner($query->metric),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, null, $this->filters),
            $this->anyWindow($query),
            $this->narrowing($query),
            $groups['aliases'],
            $groups['aliases'] === '' ? '' : ',',
        );

        $rows = [];

        foreach ($this->pool->read($sql, $query->purpose) as $row) {
            $rows[] = [
                'group' => $this->groupOf($row, count($query->groupBy)),
                'day' => substr((string) ($row['bucket_day'] ?? ''), 0, 10),
                'value' => (float) ($row['metric_value'] ?? 0),
            ];
        }

        return $rows;
    }

    public function windowTotals(InsightQuery $query): array
    {
        if ($query->groupBy === []) {
            throw InvalidAnalyticsQueryException::unknownDimension('', AnalyticsSchema::TABLE_SALES, array_keys((array) config('semantic-layer.insights.dimensions', [])));
        }

        $groups = $this->groupSelects($query->groupBy);
        $inner = $this->metricInner($query->metric);

        $sql = sprintf(
            'SELECT %s%s sumIf(%s, %s) AS current_value, sumIf(%s, %s) AS basis_value FROM %s WHERE %s AND (%s) %s GROUP BY %s%s',
            $groups['select'],
            $groups['select'] === '' ? '' : ',',
            $inner,
            $this->windowCondition($query->windows['current']),
            $inner,
            $this->windowCondition($query->windows['basis']),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, null, $this->filters),
            $this->anyWindow($query),
            $this->narrowing($query),
            $groups['aliases'],
            ' HAVING current_value != 0 OR basis_value != 0 ORDER BY abs(current_value - basis_value) DESC'.($query->limit > 0 ? ' LIMIT '.$query->limit : ''),
        );

        $rows = [];

        foreach ($this->pool->read($sql, $query->purpose) as $row) {
            $rows[] = [
                'group' => $this->groupOf($row, count($query->groupBy)),
                'current' => (float) ($row['current_value'] ?? 0),
                'basis' => (float) ($row['basis_value'] ?? 0),
            ];
        }

        return $rows;
    }

    public function itemSums(InsightQuery $query): array
    {
        $item = $this->expression('item');
        $revenue = $this->metricInner('revenue');
        $quantity = $this->metricInner('quantity');
        $current = $this->windowCondition($query->windows['current']);
        $basis = $this->windowCondition($query->windows['basis']);

        $sql = sprintf(
            'SELECT if(%1$s = \'\', %2$s, %1$s) AS grp_item, sumIf(%3$s, %5$s) AS current_revenue, sumIf(%4$s, %5$s) AS current_quantity, '
                .'sumIf(%3$s, %6$s) AS basis_revenue, sumIf(%4$s, %6$s) AS basis_quantity, countIf(%5$s) AS current_rows, countIf(%6$s) AS basis_rows '
                .'FROM %7$s WHERE %8$s AND (%9$s) %10$s GROUP BY grp_item',
            $item,
            SqlEscaper::literal(InsightDataSource::BLANK),
            $revenue,
            $quantity,
            $current,
            $basis,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, null, $this->filters),
            $this->anyWindow($query),
            $this->narrowing($query),
        );

        $rows = [];

        foreach ($this->pool->read($sql, $query->purpose) as $row) {
            $rows[] = [
                'item' => (string) ($row['grp_item'] ?? ''),
                'current_revenue' => (float) ($row['current_revenue'] ?? 0),
                'current_quantity' => (float) ($row['current_quantity'] ?? 0),
                'basis_revenue' => (float) ($row['basis_revenue'] ?? 0),
                'basis_quantity' => (float) ($row['basis_quantity'] ?? 0),
                'current_rows' => (int) ($row['current_rows'] ?? 0),
                'basis_rows' => (int) ($row['basis_rows'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Показатель — сумма по строкам: `sum(<выражение>)`. Отношения и счётчики уникальных не складываются по группам.
     */
    private function metricInner(string $metric): string
    {
        $expression = $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, $metric);

        if (preg_match('/^sum\((.+)\)$/s', $expression, $match) !== 1 || str_contains($expression, '/')) {
            throw InvalidAnalyticsQueryException::unknownMeasure(
                $metric,
                AnalyticsSchema::TABLE_SALES,
                array_values((array) config('semantic-layer.insights.metrics', [])),
            );
        }

        return $match[1];
    }

    private function dateColumn(): string
    {
        $column = $this->schema->dateColumn(AnalyticsSchema::TABLE_SALES);

        if ($column === null) {
            throw InvalidAnalyticsQueryException::tableHasNoDate(AnalyticsSchema::TABLE_SALES);
        }

        return $column;
    }

    /**
     * @param  array{start: string, end: string}  $window
     */
    private function windowCondition(array $window): string
    {
        return '('.$this->compiler->periodCondition(AnalyticsSchema::TABLE_SALES, ['start' => $window['start'], 'end' => $window['end'], 'label' => '', 'days' => 1]).')';
    }

    private function anyWindow(InsightQuery $query): string
    {
        return $this->windowCondition($query->windows['current']).' OR '.$this->windowCondition($query->windows['basis']);
    }

    /**
     * Выражение роли разреза: магазин — столбец магазина прав доступа, остальные — столбец слоя.
     */
    private function expression(string $role): string
    {
        $table = AnalyticsSchema::TABLE_SALES;
        $column = $role === 'store'
            ? (AccessScope::storeColumns($table, $this->schema)[0] ?? null)
            : ((array) config('semantic-layer.insights.dimensions', []))[$role] ?? null;

        if (! is_string($column) || $column === '') {
            throw InvalidAnalyticsQueryException::unknownDimension($role, $table, array_keys($this->schema->dimensions($table)));
        }

        return $this->schema->dimensionExpression($table, $column);
    }

    /**
     * @param  list<string>  $roles
     * @return array{select: string, aliases: string}
     */
    private function groupSelects(array $roles): array
    {
        $selects = [];
        $aliases = [];

        foreach ($roles as $index => $role) {
            $expression = $this->expression($role);
            $selects[] = sprintf('if(%1$s = \'\', %2$s, %1$s) AS grp_%3$d', $expression, SqlEscaper::literal(InsightDataSource::BLANK), $index);
            $aliases[] = 'grp_'.$index;
        }

        return ['select' => implode(', ', $selects), 'aliases' => implode(', ', $aliases)];
    }

    /**
     * Дополнительное сужение: списки значений и ячейки спуска. Подпись «(не задано)» — снова пустая строка.
     */
    private function narrowing(InsightQuery $query): string
    {
        $conditions = [];

        foreach ($query->restrict as $role => $values) {
            $conditions[] = $this->expression($role).' IN ('.implode(', ', array_map($this->literalOf(...), $values === [] ? [''] : $values)).')';
        }

        if ($query->cells !== []) {
            $cells = [];

            foreach ($query->cells as $cell) {
                $parts = [];

                foreach ($cell as $role => $value) {
                    $parts[] = $this->expression($role).' = '.$this->literalOf($value);
                }

                $cells[] = '('.implode(' AND ', $parts).')';
            }

            $conditions[] = '('.implode(' OR ', $cells).')';
        }

        return $conditions === [] ? '' : 'AND '.implode(' AND ', $conditions);
    }

    private function literalOf(string $value): string
    {
        return SqlEscaper::literal($value === InsightDataSource::BLANK ? '' : $value);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function groupOf(array $row, int $width): array
    {
        $group = [];

        for ($index = 0; $index < $width; $index++) {
            $group[] = (string) ($row['grp_'.$index] ?? '');
        }

        return $group;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use InvalidArgumentException;

/**
 * Независимый эталонный расчёт: спецификация -> собственный SQL -> числа.
 *
 * Не использует QueryCompiler, PivotQueryTool и прочие инструменты приложения. Спецификация описывает
 * вопрос на языке данных (показатель, период, отборы, разрез, порядок), а SQL собирается здесь заново.
 *
 * @phpstan-type Spec array{
 *     measure: string,
 *     period?: array{start: string, end: string}|null,
 *     where?: list<array{col: string, op: string, val: string|list<string>}>,
 *     group?: string|null,
 *     order?: string|null,
 *     limit?: int|null
 * }
 */
final class ReferenceCalculator
{
    /** @var array<string, array{table: string, expr: string, requires: list<string>, kind: string, names: array<string, list<string>>, by: array<string, string>, store_column: ?string}> */
    private array $measures;

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    public function __construct(private readonly WarehouseReader $warehouse)
    {
        $this->measures = MeasureCatalog::measures();
    }

    public function warehouse(): WarehouseReader
    {
        return $this->warehouse;
    }

    /**
     * Посчитать эталон по спецификации.
     *
     * @param  array<string, mixed>  $spec
     * @return array{rows: list<array{label: ?string, name: ?string, value: float}>, total: float, sql: string, row_count: int}
     */
    public function run(array $spec): array
    {
        $sql = $this->sql($spec);

        if (isset($this->cache['run'][$sql])) {
            return $this->cache['run'][$sql];
        }

        $rows = $this->warehouse->select($sql);
        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                'label' => isset($row['label']) ? (string) $row['label'] : null,
                'name' => isset($row['name']) ? (string) $row['name'] : null,
                'value' => round((float) $row['value'], 4),
            ];
        }

        $total = $this->total($spec);

        return $this->cache['run'][$sql] = ['rows' => $result, 'total' => $total, 'sql' => $sql, 'row_count' => count($result)];
    }

    /**
     * Значение показателя без разреза (для долей и итогов).
     *
     * @param  array<string, mixed>  $spec
     */
    public function scalar(array $spec): float
    {
        unset($spec['group'], $spec['order'], $spec['limit']);
        $sql = $this->sql($spec);

        if (isset($this->cache['scalar'][$sql])) {
            return $this->cache['scalar'][$sql];
        }

        $rows = $this->warehouse->select($sql);

        return $this->cache['scalar'][$sql] = round((float) ($rows[0]['value'] ?? 0), 4);
    }

    /**
     * Итог по всей выборке без разреза и без ограничения числа строк.
     *
     * @param  array<string, mixed>  $spec
     */
    private function total(array $spec): float
    {
        if (empty($spec['group'])) {
            return 0.0;
        }

        return $this->scalar($spec);
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public function sql(array $spec): string
    {
        $measure = $this->measures[(string) ($spec['measure'] ?? '')] ?? throw new InvalidArgumentException('Неизвестный показатель эталона: '.($spec['measure'] ?? '?'));
        $table = $measure['table'];
        $conditions = [];

        if (! empty($spec['period'])) {
            $conditions[] = sprintf("date >= toDate('%s') AND date <= toDate('%s')", $spec['period']['start'], $spec['period']['end']);
        }

        foreach ((array) ($spec['where'] ?? []) as $where) {
            $conditions[] = $this->condition($where);
        }

        $select = 'round('.$measure['expr'].', 4) AS value';
        $group = $spec['group'] ?? null;
        $tail = '';

        if ($group !== null) {
            // Несколько разрезов через запятую — одно сочетание: «магазин / категория».
            $parts = array_map('trim', explode(',', (string) $group));
            $label = count($parts) > 1
                ? 'concat('.implode(", ' / ', ", array_map(fn (string $part): string => 'toString('.$this->labelExpression($part).')', $parts)).')'
                : $this->labelExpression((string) $group);
            $select = $label.' AS label, '.($group === 'sku' ? 'any(product_name) AS name, ' : '').$select;
            $tail = ' GROUP BY label';
            $direction = strtoupper((string) ($spec['order'] ?? '')) === 'ASC' ? 'ASC' : 'DESC';
            $isTime = in_array($group, array_keys(MeasureCatalog::timeGrains()), true);
            $tail .= $isTime && empty($spec['order']) ? ' ORDER BY label ASC' : " ORDER BY value {$direction}, label ASC";

            if (! empty($spec['limit'])) {
                $tail .= ' LIMIT '.(int) $spec['limit'];
            }
        }

        return 'SELECT '.$select.' FROM `'.$table.'`'
            .($conditions === [] ? '' : ' WHERE '.implode(' AND ', $conditions))
            .$tail;
    }

    private function labelExpression(string $group): string
    {
        $grains = MeasureCatalog::timeGrains();

        if (isset($grains[$group])) {
            return $grains[$group];
        }

        if ($group === 'product_name') {
            return 'product_name';
        }

        if (! preg_match('/^[a-z_]+$/', $group)) {
            throw new InvalidArgumentException('Недопустимый столбец разреза: '.$group);
        }

        return $group;
    }

    /**
     * @param  array{col: string, op: string, val: string|list<string>}  $where
     */
    private function condition(array $where): string
    {
        if (! preg_match('/^[a-z_]+$/', $where['col'])) {
            throw new InvalidArgumentException('Недопустимый столбец отбора: '.$where['col']);
        }

        $column = $where['col'];
        $values = (array) $where['val'];

        return match ($where['op']) {
            '=' => "{$column} = ".EvalWarehouse::literal((string) $values[0]),
            '!=' => "{$column} != ".EvalWarehouse::literal((string) $values[0]),
            'in' => "{$column} IN (".implode(', ', array_map(static fn ($v): string => EvalWarehouse::literal((string) $v), $values)).')',
            'not_in' => "{$column} NOT IN (".implode(', ', array_map(static fn ($v): string => EvalWarehouse::literal((string) $v), $values)).')',
            default => throw new InvalidArgumentException('Неизвестный оператор отбора: '.$where['op']),
        };
    }
}

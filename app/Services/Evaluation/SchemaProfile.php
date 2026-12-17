<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

/**
 * Профиль витрины: что в ней фактически лежит.
 *
 * Читает метаданные ClickHouse (таблицы, столбцы, типы) и снимает с данных размеры справочников,
 * границы периода и заполненность измерений. Из профиля генератор сценариев берёт всё, что нельзя
 * зашить в код: список магазинов, категорий, товаров, поставщиков, доступные месяцы, число магазинов.
 * Когда витрина пополняется, профиль меняется сам, и набор вопросов растёт вместе с ней.
 */
final class SchemaProfile
{
    /**
     * @param  array<string, array<string, string>>  $columns  таблица => [столбец => тип]
     * @param  array<string, array{rows: int, first: ?string, last: ?string}>  $tables  размеры и границы дат
     * @param  array<string, array<string, array{distinct: int, filled: float}>>  $dimensions  таблица => столбец => заполненность
     * @param  array<string, list<array{value: string, revenue: float}>>  $entities  вид сущности => значения по убыванию выручки
     */
    public function __construct(
        public readonly string $database,
        public readonly array $columns,
        public readonly array $tables,
        public readonly array $dimensions,
        public readonly array $entities,
        public readonly string $firstDay,
        public readonly string $lastDay,
    ) {}

    /**
     * Столбцы-измерения (текстовые) факт-таблицы, у которых данные реально заполнены.
     *
     * @return list<string>
     */
    public function filledDimensions(string $table, int $minDistinct = 2): array
    {
        $result = [];

        foreach ($this->dimensions[$table] ?? [] as $column => $info) {
            if ($info['distinct'] >= $minDistinct && $info['filled'] > 0.5) {
                $result[] = $column;
            }
        }

        return $result;
    }

    public function hasColumn(string $table, string $column, ?string $typePrefix = null): bool
    {
        $type = $this->columns[$table][$column] ?? null;

        if ($type === null) {
            return false;
        }

        return $typePrefix === null || str_contains($type, $typePrefix);
    }

    /**
     * Факт-таблицы: те, где есть столбец date и хотя бы один числовой столбец.
     *
     * @return list<string>
     */
    public function factTables(): array
    {
        $result = [];

        foreach ($this->columns as $table => $columns) {
            if (! isset($columns['date'])) {
                continue;
            }

            foreach ($columns as $type) {
                if (str_contains($type, 'Float') || str_contains($type, 'Int')) {
                    $result[] = $table;

                    break;
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'database' => $this->database,
            'first_day' => $this->firstDay,
            'last_day' => $this->lastDay,
            'tables' => $this->tables,
            'columns' => $this->columns,
            'dimensions' => $this->dimensions,
            'entity_counts' => array_map('count', $this->entities),
        ];
    }

    /**
     * Снять профиль с живой витрины (только чтение).
     */
    public static function capture(WarehouseReader $warehouse): self
    {
        $database = $warehouse->database();
        $columns = [];

        foreach ($warehouse->select(
            'SELECT table, name, type FROM system.columns WHERE database = '.EvalWarehouse::literal($database).' ORDER BY table, position'
        ) as $row) {
            $table = (string) $row['table'];

            // Резервные копии прошлой загрузки (_prev) не отдельные источники.
            if (str_ends_with($table, '_prev')) {
                continue;
            }

            $columns[$table][(string) $row['name']] = (string) $row['type'];
        }

        $tables = [];

        foreach ($warehouse->select(
            'SELECT name, total_rows FROM system.tables WHERE database = '.EvalWarehouse::literal($database)
        ) as $row) {
            if (isset($columns[(string) $row['name']])) {
                $tables[(string) $row['name']] = ['rows' => (int) $row['total_rows'], 'first' => null, 'last' => null];
            }
        }

        $dimensions = [];

        foreach ($columns as $table => $tableColumns) {
            if (($tables[$table]['rows'] ?? 0) === 0) {
                continue;
            }

            if (isset($tableColumns['date'])) {
                $range = $warehouse->select("SELECT toString(min(date)) AS a, toString(max(date)) AS b FROM `{$table}`")[0] ?? [];
                $tables[$table]['first'] = isset($range['a']) ? (string) $range['a'] : null;
                $tables[$table]['last'] = isset($range['b']) ? (string) $range['b'] : null;
            }

            $textColumns = array_keys(array_filter($tableColumns, static fn (string $type): bool => str_starts_with($type, 'String') || str_starts_with($type, 'Nullable(String')));

            if ($textColumns === [] || $tables[$table]['rows'] > 30_000_000) {
                continue;
            }

            // Заполненность считается по выборке, чтобы профиль снимался быстро и на больших таблицах.
            $parts = [];

            foreach ($textColumns as $column) {
                $parts[] = "uniqExact(`{$column}`) AS `d_{$column}`, countIf(`{$column}` != '' AND `{$column}` IS NOT NULL) / count() AS `f_{$column}`";
            }

            $stats = $warehouse->select('SELECT '.implode(', ', $parts)." FROM `{$table}`")[0] ?? [];

            foreach ($textColumns as $column) {
                $dimensions[$table][$column] = [
                    'distinct' => (int) ($stats["d_{$column}"] ?? 0),
                    'filled' => round((float) ($stats["f_{$column}"] ?? 0), 4),
                ];
            }
        }

        $entities = [];

        if (isset($columns['sales']['warehouse'], $columns['sales']['revenue'])) {
            $entities['store'] = self::entityList($warehouse->select(
                "SELECT warehouse AS value, sum(revenue) AS revenue FROM sales WHERE warehouse != '' GROUP BY warehouse ORDER BY revenue DESC, value"
            ));
        }

        if (isset($columns['sales']['category'])) {
            $entities['category'] = self::entityList($warehouse->select(
                "SELECT category AS value, sum(revenue) AS revenue FROM sales WHERE category != '' GROUP BY category ORDER BY revenue DESC, value LIMIT 400"
            ));
        }

        if (isset($columns['sales']['product_name'])) {
            $entities['product'] = self::entityList($warehouse->select(
                "SELECT product_name AS value, sum(revenue) AS revenue FROM sales WHERE product_name != '' GROUP BY product_name ORDER BY revenue DESC, value LIMIT 400"
            ));
        }

        if (isset($columns['purchases']['supplier'], $columns['purchases']['amount'])) {
            $entities['supplier'] = self::entityList($warehouse->select(
                "SELECT supplier AS value, sum(amount) AS revenue FROM purchases WHERE supplier != '' GROUP BY supplier ORDER BY revenue DESC, value LIMIT 400"
            ));
        }

        $first = (string) ($tables['sales']['first'] ?? '');
        $last = (string) ($tables['sales']['last'] ?? '');

        return new self($database, $columns, $tables, $dimensions, $entities, $first, $last);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{value: string, revenue: float}>
     */
    private static function entityList(array $rows): array
    {
        return array_map(static fn (array $row): array => ['value' => (string) $row['value'], 'revenue' => (float) $row['revenue']], $rows);
    }
}

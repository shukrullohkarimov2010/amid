<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Data\ClickHouseService;

/**
 * ClickHouse для тестов загрузки: принимает строки в памяти и отвечает на сверочные запросы.
 *
 * Настоящую витрину тест не трогает. Вставленные строки копятся по таблицам,
 * а запрос `SELECT count() AS n, sum(`x`) AS s1 ... [WHERE date = 'd']` считается
 * по ним — так проверяется вся цепочка «прочитано → отправлено → сверено», а не
 * только то, что метод вызвали. Понимает и то, чем пользуется замена витрины:
 * теневые таблицы, сброс партиции дня, обмен и переименование таблиц.
 */
final class FakeClickHouseWarehouse extends ClickHouseService
{
    /** @var array<string, list<array<string, mixed>>> */
    public array $tables = [];

    /** @var list<string> */
    public array $commands = [];

    /** Если задано, сверочный запрос без отбора по дню отвечает этим числом строк — имитация потери данных. */
    public ?int $lieAboutCount = null;

    /** @var list<string> партиции, заменённые операцией REPLACE PARTITION, — в порядке замены */
    public array $replacedPartitions = [];

    /** Сколько раз подряд вставка в sales_new молча теряет по одной строке (имитация сбоя записи). */
    public int $loseRowOnInsert = 0;

    protected function writesAllowed(): bool
    {
        return true;
    }

    public function command(string $sql): array
    {
        $this->commands[] = $sql;

        if (preg_match('/^\s*DROP TABLE IF EXISTS \S+\.(\w+)/i', $sql, $m) === 1) {
            unset($this->tables[$m[1]]);

            return [];
        }

        if (preg_match('/^\s*CREATE TABLE (IF NOT EXISTS )?\S+\.(\w+)/i', $sql, $m) === 1) {
            if ($m[1] === '' || ! isset($this->tables[$m[2]])) {
                $this->tables[$m[2]] = [];
            }

            return [];
        }

        if (preg_match('/^\s*EXISTS TABLE \S+\.(\w+)/i', $sql, $m) === 1) {
            return [['result' => isset($this->tables[$m[1]]) ? 1 : 0]];
        }

        if (preg_match('/^\s*EXCHANGE TABLES \S+\.(\w+) AND \S+\.(\w+)/i', $sql, $m) === 1) {
            [$this->tables[$m[1]], $this->tables[$m[2]]] = [$this->tables[$m[2]] ?? [], $this->tables[$m[1]] ?? []];

            return [];
        }

        if (preg_match('/^\s*RENAME TABLE \S+\.(\w+) TO \S+\.(\w+)/i', $sql, $m) === 1) {
            $this->tables[$m[2]] = $this->tables[$m[1]] ?? [];
            unset($this->tables[$m[1]]);

            return [];
        }

        if (preg_match('/^\s*ALTER TABLE \S+\.(\w+) REPLACE PARTITION (\d{8}) FROM \S+\.(\w+)/i', $sql, $m) === 1) {
            $this->replacedPartitions[] = $m[2];
            $day = $m[2];
            $sameDay = static fn (array $row): bool => str_replace('-', '', (string) ($row['date'] ?? '')) === $day;

            $this->tables[$m[1]] = array_values([
                ...array_filter($this->tables[$m[1]] ?? [], static fn (array $row): bool => ! $sameDay($row)),
                ...array_filter($this->tables[$m[3]] ?? [], $sameDay),
            ]);

            return [];
        }

        if (preg_match('/^\s*ALTER TABLE \S+\.(\w+) DROP PARTITION (\d{8})/i', $sql, $m) === 1) {
            $this->tables[$m[1]] = array_values(array_filter(
                $this->tables[$m[1]] ?? [],
                static fn (array $row): bool => str_replace('-', '', (string) ($row['date'] ?? '')) !== $m[2],
            ));

            return [];
        }

        if (preg_match('/^\s*SELECT date, (.+?) FROM \S+\.(\w+) WHERE date >= \'([^\']+)\' AND date <= \'([^\']+)\' GROUP BY date\s*$/is', $sql, $m) === 1) {
            $byDate = [];

            foreach ($this->tables[$m[2]] ?? [] as $row) {
                $date = (string) ($row['date'] ?? '');

                if ($date >= $m[3] && $date <= $m[4]) {
                    $byDate[$date][] = $row;
                }
            }

            $result = [];

            foreach ($byDate as $date => $rows) {
                $result[] = ['date' => $date, ...$this->aggregate($m[1], $rows, false)];
            }

            return $result;
        }

        if (preg_match('/^\s*SELECT (.+?) FROM \S+\.(\w+)(?:\s+FINAL)?(?:\s+WHERE date = \'([^\']+)\')?\s*$/is', $sql, $m) === 1) {
            $rows = $this->tables[$m[2]] ?? [];
            $byDay = ($m[3] ?? '') !== '';

            if ($byDay) {
                $rows = array_values(array_filter($rows, static fn (array $row): bool => ($row['date'] ?? null) === $m[3]));
            }

            return [$this->aggregate($m[1], $rows, ! $byDay)];
        }

        return [];
    }

    public function insertTsv(string $table, array $columns, iterable $rows, int $batch = 100000): int
    {
        $count = 0;

        foreach ($rows as $row) {
            if (in_array($table, ['sales_new', 'sales_stage'], true) && $this->loseRowOnInsert > 0) {
                $this->loseRowOnInsert--;

                continue;
            }

            $named = [];

            foreach ($columns as $index => $column) {
                $named[$column] = array_key_exists($column, $row) ? $row[$column] : ($row[$index] ?? null);
            }

            $this->tables[$table][] = $named;
            $count++;
        }

        return $count;
    }

    public function insertTsvLines(string $table, array $columns, iterable $lines, int $batch = 100000): int
    {
        $rows = [];

        foreach ($lines as $line) {
            $cells = explode("\t", $line);
            $row = [];

            foreach ($columns as $index => $column) {
                $row[$column] = $this->decode($column, $cells[$index] ?? '\\N');
            }

            $rows[] = $row;
        }

        return $this->insertTsv($table, $columns, $rows, $batch);
    }

    /** Значение из строки вставки обратно в тип столбца: числа — числами, остальное — текстом. */
    private function decode(string $column, string $cell): mixed
    {
        if ($cell === '\\N') {
            return null;
        }

        if (in_array($column, ['quantity', 'revenue', 'cost', 'margin'], true)) {
            return (float) $cell;
        }

        if ($column === 'line_id') {
            return (int) $cell;
        }

        return strtr($cell, ['\\\\' => '\\', '\\t' => "\t", '\\n' => "\n", '\\r' => "\r"]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int|float>
     */
    private function aggregate(string $select, array $rows, bool $mayLie): array
    {
        $result = [];

        foreach (preg_split('/,\s*(?=(?:count|sum)\()/i', $select) ?: [] as $part) {
            if (preg_match('/^count\(\)\s+AS\s+(\w+)$/i', trim($part), $m) === 1) {
                $result[$m[1]] = $mayLie && $this->lieAboutCount !== null ? $this->lieAboutCount : count($rows);
            } elseif (preg_match('/^sum\(`(\w+)`\)\s+AS\s+(\w+)$/i', trim($part), $m) === 1) {
                $result[$m[2]] = array_sum(array_map(static fn (array $row): float => (float) ($row[$m[1]] ?? 0), $rows));
            }
        }

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\ReadsExchangeSchema;
use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
use Generator;

/**
 * Обменная база для тестов выгрузки: таблицы в памяти, запросы разбираются по образцу.
 *
 * Понимает ровно те запросы, что строит загрузчик витрины (MartLoader), и
 * возвращает то же, что вернула бы настоящая база: этого достаточно, чтобы
 * проверить правило «в витрине оказывается всё, что было в источнике».
 */
final class FakeExchangeRows implements ReadsExchangeSchema, StreamsExchangeRows
{
    /** @var array<string, list<array<string, mixed>>> */
    public array $tables = [];

    /** Сколько раз читался каждый день продаж: докачка не должна читать сверенное заново. */
    /** @var array<string, int> */
    public array $streamedDays = [];

    /** День, на чтении которого источник «падает» (обрыв соединения). */
    public ?string $failOnDay = null;

    /** @var (callable(string): void)|null */
    public $onStream = null;

    /** Размер пачки в тесте мал: проверяется, что пачки склеиваются без потерь. */
    public int $batch = 2;

    public function columns(OneCSetting $settings, string $table): array
    {
        $rows = $this->tables[$table] ?? [];

        return $rows === [] ? [] : array_keys($rows[0]);
    }

    public function schema(OneCSetting $settings): array
    {
        return array_map(fn (array $rows): array => $rows === [] ? [] : array_keys($rows[0]), $this->tables);
    }

    public function select(OneCSetting $settings, string $sql): array
    {
        if (preg_match('/SELECT MIN\(`(\w+)`\) AS a, MAX\(`\w+`\) AS b FROM `(\w+)`/', $sql, $m) === 1) {
            $dates = array_map(static fn (array $row): string => substr((string) $row[$m[1]], 0, 10), $this->tables[$m[2]] ?? []);

            return [['a' => $dates === [] ? null : min($dates), 'b' => $dates === [] ? null : max($dates)]];
        }

        if (preg_match('/SELECT COUNT\(\*\) AS c, COALESCE\(SUM\(`(\w+)`\), 0\) AS r, COALESCE\(SUM\(`(\w+)`\), 0\) AS q, COALESCE\(SUM\(`(\w+)`\), 0\) AS k FROM `(\w+)` WHERE `(\w+)` >= \'([^\']+)\' AND `\w+` < \'([^\']+)\'/', $sql, $m) === 1) {
            $rows = $this->inRange($this->tables[$m[4]] ?? [], $m[5], $m[6], $m[7]);

            return [[
                'c' => count($rows),
                'r' => array_sum(array_column($rows, $m[1])),
                'q' => array_sum(array_column($rows, $m[2])),
                'k' => array_sum(array_column($rows, $m[3])),
            ]];
        }

        if (preg_match('/SELECT COUNT\(\*\) AS c, COALESCE\(SUM\(`(\w+)`\), 0\) AS s FROM `(\w+)`/', $sql, $m) === 1) {
            $rows = $this->tables[$m[2]] ?? [];

            return [['c' => count($rows), 's' => array_sum(array_column($rows, $m[1]))]];
        }

        if (preg_match('/SELECT COUNT\(\*\) AS c FROM `(\w+)`/', $sql, $m) === 1) {
            return [['c' => count($this->tables[$m[1]] ?? [])]];
        }

        throw new \LogicException('Подставной источник не знает запрос: '.$sql);
    }

    public function stream(OneCSetting $settings, string $sql, int $batch = 50000): Generator
    {
        if ($this->onStream !== null) {
            ($this->onStream)($sql);
        }

        $rows = $this->rowsFor($sql);

        foreach (array_chunk($rows, $this->batch) as $chunk) {
            yield $chunk;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsFor(string $sql): array
    {
        // Соединение остатков со справочником.
        if (preg_match('/FROM `(\w+)` s JOIN `(\w+)` c ON c\.`(\w+)` = s\.`(\w+)`/', $sql, $m) === 1) {
            preg_match_all('/([cs])\.`(\w+)` AS (\w+)/', $sql, $aliases, PREG_SET_ORDER);
            $catalog = [];

            foreach ($this->tables[$m[2]] ?? [] as $row) {
                $catalog[$row[$m[3]]] = $row;
            }

            $out = [];

            foreach ($this->tables[$m[1]] ?? [] as $stock) {
                $item = $catalog[$stock[$m[4]]] ?? null;

                if ($item === null) {
                    continue;
                }

                $line = [];

                foreach ($aliases as [, $side, $column, $alias]) {
                    $line[$alias] = $side === 'c' ? $item[$column] : $stock[$column];
                }

                $out[] = $line;
            }

            return $out;
        }

        preg_match('/FROM `(\w+)`(?: WHERE `(\w+)` >= \'([^\']+)\' AND `\w+` < \'([^\']+)\')?/', $sql, $m);
        preg_match_all('/`(\w+)` AS `(\w+)`/', $sql, $pairs, PREG_SET_ORDER);
        $source = $this->tables[$m[1]] ?? [];

        if (isset($m[2])) {
            $this->streamedDays[$m[3]] = ($this->streamedDays[$m[3]] ?? 0) + 1;

            if ($this->failOnDay === $m[3]) {
                throw new \RuntimeException('Соединение с источником оборвалось.');
            }

            $source = $this->inRange($source, $m[2], $m[3], $m[4]);
        }

        return array_map(static function (array $row) use ($pairs): array {
            $line = [];

            foreach ($pairs as [, $column, $alias]) {
                $line[$alias] = $row[$column] ?? null;
            }

            return $line;
        }, $source);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function inRange(array $rows, string $column, string $from, string $to): array
    {
        return array_values(array_filter($rows, static function (array $row) use ($column, $from, $to): bool {
            $day = substr((string) $row[$column], 0, 10);

            return $day >= $from && $day < $to;
        }));
    }
}

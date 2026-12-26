<?php

declare(strict_types=1);

use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
use App\Services\Analytics\SqlServerRetailExtrasLoader;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;

/**
 * Списания, история себестоимости и цен, движения по складам.
 *
 * Настоящих серверов нет: источник и ClickHouse подменены объектами, которые записывают всё,
 * что им прислали. Каждый запрос к источнику проходит настоящий ReadOnlyQueryGuard.
 */
function extrasSource(): object
{
    return new class implements StreamsExchangeRows
    {
        /** @var list<string> */
        public array $queries = [];

        /** Сколько раз чтение движений оборвётся посреди куска, прежде чем пойдёт нормально. */
        public int $movementDrops = 0;

        public function select(OneCSetting $settings, string $sql): array
        {
            return iterator_to_array($this->stream($settings, $sql), false)[0] ?? [];
        }

        public function stream(OneCSetting $settings, string $sql, int $batch = 50000): Generator
        {
            $this->queries[] = $sql;

            (new ReadOnlyQueryGuard)->assertReadOnly($sql);

            if (str_contains($sql, 'AS wo_day')) {
                yield [['wo_day' => '2026-12-01', 'doc' => 'D1', 'store_ref' => 'S1', 'wh_ref' => 'W1', 'op_ref' => 'O1', 'nom_ref' => 'N1', 'reason' => '', 'quantity' => '2.000', 'amount' => '30.50']];
            }

            if (str_contains($sql, 'AS cost_day')) {
                yield [['cost_day' => '2026-12-01', 'store_ref' => 'S1', 'nom_ref' => 'N1', 'cost' => '12.34']];
            }

            if (str_contains($sql, 'AS price_day')) {
                yield [['price_day' => '2026-12-01', 'price_ts' => '2026-12-01 09:00:00', 'type_ref' => 'T1', 'nom_ref' => 'N1', 'price' => '20.00']];
            }

            if (str_contains($sql, 'AS mv_day')) {
                yield [
                    ['mv_day' => '2026-12-01', 'wh_ref' => 'W1', 'nom_ref' => 'N1', 'doc_type' => '000001A0', 'received' => '0', 'issued' => '3.000', 'lines' => '2', 'is_virtual' => '0'],
                    ['mv_day' => '2026-12-01', 'wh_ref' => 'W1', 'nom_ref' => 'N2', 'doc_type' => '0000016B', 'received' => '1000004.128', 'issued' => '0', 'lines' => '1', 'is_virtual' => '1'],
                ];

                if ($this->movementDrops > 0) {
                    $this->movementDrops--;

                    throw new PDOException('SQLSTATE[08S01]: Physical connection is not usable');
                }
            }

            if (str_contains($sql, 'AS store_ref') && str_contains($sql, 'Справочник_Склады')) {
                yield [['ref' => 'W1', 'name' => 'Склад 1', 'store_ref' => 'S1']];
            }

            if (str_contains($sql, 'Справочник_АналитикаХозяйственныхОпераций')) {
                yield [['ref' => 'O1', 'name' => ' Списание БРАК']];
            }
        }
    };
}

function extrasClickHouse(bool $corrupt = false): object
{
    return new class($corrupt) extends ClickHouseService
    {
        /** @var list<string> */
        public array $commands = [];

        /** @var array<string, list<array<int|string, mixed>>> */
        public array $inserted = [];

        /** Что уже лежит в действующей таблице: последний день, строк до окна и в окне. */
        public ?string $latest = '2026-12-04';

        public int $history = 500;

        public int $replaced = 0;

        /** Сколько строк «потеряется» при переносе истории. */
        public int $lost = 0;

        public string $sourceUrl = 'sqlsrv://192.168.90.96:1433/BI';

        public function __construct(private bool $corrupt)
        {
            parent::__construct();
        }

        public function command(string $sql): array
        {
            $sql = trim((string) preg_replace('/\s+/', ' ', $sql));
            $this->commands[] = $sql;

            // Очистка куска перед повтором: в подставной витрине стирается вся таблица, а не часть.
            if (preg_match('/^(?:TRUNCATE TABLE|ALTER TABLE) \S+\.(xsrc_\w+)/', $sql, $m) === 1) {
                $this->inserted[$m[1]] = [];
            }

            return [];
        }

        public function insertTsv(string $table, array $columns, iterable $rows, int $batch = 100000): int
        {
            $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
            $this->inserted[$table] = [...($this->inserted[$table] ?? []), ...$rows];

            return count($rows);
        }

        public function query(string $query, array $params = []): array
        {
            if (str_contains($query, 'SELECT source_base_url')) {
                return [['source_base_url' => $this->sourceUrl]];
            }

            if (str_contains($query, 'AS latest_date')) {
                return [['latest_date' => $this->latest]];
            }

            if (str_contains($query, 'AS history_rows')) {
                return [['history_rows' => $this->history, 'replaced_rows' => $this->replaced]];
            }

            if (str_contains($query, 'AS combined_rows')) {
                return [['combined_rows' => $this->history - $this->lost + count(match (true) {
                    str_contains($query, 'writeoffs') => $this->inserted['xsrc_writeoffs'] ?? [], str_contains($query, 'cost_history') => $this->inserted['xsrc_cost'] ?? [], str_contains($query, 'price_history') => $this->inserted['xsrc_prices'] ?? [], default => array_filter($this->inserted['xsrc_movements'] ?? [], fn (array $r): bool => (string) $r['is_virtual'] === '0')
                })]];
            }

            $lines = fn (string $t, string $c): float => array_sum(array_map(fn (array $r): float => (float) $r[$c], $this->inserted[$t] ?? []));
            $skew = $this->corrupt && str_contains($query, '_new') ? 1000.0 : 0.0;

            if (preg_match('/FROM \S+\.xsrc_writeoffs|FROM \S+\.writeoffs_new/', $query) === 1) {
                $rows = $this->inserted['xsrc_writeoffs'] ?? [];

                return [[
                    'rows' => count($rows), 'docs' => count(array_unique(array_column($rows, 'doc'))),
                    'quantity' => $lines('xsrc_writeoffs', 'quantity'), 'amount' => $lines('xsrc_writeoffs', 'amount') + $skew,
                    'without_sku' => 0, 'without_warehouse' => 0,
                ]];
            }

            if (preg_match('/FROM \S+\.xsrc_cost|FROM \S+\.cost_history_new/', $query) === 1) {
                return [['rows' => count($this->inserted['xsrc_cost'] ?? []), 'cost' => $lines('xsrc_cost', 'cost') + $skew, 'without_sku' => 0, 'without_warehouse' => 0]];
            }

            if (preg_match('/FROM \S+\.xsrc_prices|FROM \S+\.price_history_new/', $query) === 1) {
                return [['rows' => count($this->inserted['xsrc_prices'] ?? []), 'price' => $lines('xsrc_prices', 'price') + $skew, 'without_sku' => 0, 'price_types' => 1]];
            }

            if (preg_match('/FROM \S+\.xsrc_movements|FROM \S+\.stock_movements_new/', $query) === 1) {
                $real = array_values(array_filter($this->inserted['xsrc_movements'] ?? [], fn (array $r): bool => (string) $r['is_virtual'] === '0'));
                $virtual = array_filter($this->inserted['xsrc_movements'] ?? [], fn (array $r): bool => (string) $r['is_virtual'] === '1');

                return [[
                    'rows' => count($real),
                    'received' => array_sum(array_map(fn (array $r): float => (float) $r['received'], $real)) + $skew,
                    'issued' => array_sum(array_map(fn (array $r): float => (float) $r['issued'], $real)),
                    'lines' => array_sum(array_map(fn (array $r): float => (float) $r['lines'], $real)),
                    'real_received' => array_sum(array_map(fn (array $r): float => (float) $r['received'], $real)),
                    'real_issued' => array_sum(array_map(fn (array $r): float => (float) $r['issued'], $real)),
                    'real_lines' => array_sum(array_map(fn (array $r): float => (float) $r['lines'], $real)),
                    'virtual_lines' => array_sum(array_map(fn (array $r): float => (float) $r['lines'], $virtual)),
                    'without_sku' => 0, 'without_warehouse' => 0,
                ]];
            }

            return [];
        }
    };
}

function extrasSettings(): OneCSetting
{
    return new OneCSetting([
        'sql_driver' => 'sqlsrv', 'mysql_host' => '192.168.90.96', 'mysql_port' => 1433, 'mysql_database' => 'BI',
    ]);
}

function extrasLoader(object $source, object $clickHouse): SqlServerRetailExtrasLoader
{
    return (new SqlServerRetailExtrasLoader($source, $clickHouse))->retryingAfter([0, 0, 0]);
}

/**
 * @return list<string>
 */
function extrasQueriesLike(object $source, string $needle): array
{
    return array_values(array_filter($source->queries, fn (string $q): bool => str_contains($q, $needle)));
}

it('builds only read queries that the guard accepts', function (): void {
    $loader = extrasLoader(extrasSource(), extrasClickHouse());
    $guard = new ReadOnlyQueryGuard;
    $from = new DateTimeImmutable('2026-09-05');
    $to = new DateTimeImmutable('2026-12-05');

    foreach ([
        $loader->warehousesQuery(), $loader->operationsQuery(), $loader->writeoffsQuery($from, $to),
        $loader->costMonthQuery($from), $loader->pricesQuery($from, $to), $loader->movementsQuery($from, $from->modify('+6 days')),
    ] as $sql) {
        $guard->assertReadOnly($sql);
    }

    expect(true)->toBeTrue();
});

it('reads the movement register by period, shifted by 2000 years, and never without a period filter', function (): void {
    $sql = extrasLoader(extrasSource(), extrasClickHouse())->movementsQuery(new DateTimeImmutable('2026-12-02'), new DateTimeImmutable('2026-12-02'));

    expect($sql)->toContain("_Period >= '4026-12-02T00:00:00'")
        ->and($sql)->toContain("_Period < '4026-12-03T00:00:00'")
        ->and($sql)->toContain('_AccumRg18145')
        ->and($sql)->not->toContain('_AccumRgT');
});

it('reads the cost register directly, only active records with a positive cost', function (): void {
    $sql = extrasLoader(extrasSource(), extrasClickHouse())->costMonthQuery(new DateTimeImmutable('2026-10-15'));

    expect($sql)->toContain('_InfoRg16157')
        ->and($sql)->toContain("_Period >= '4026-10-01T00:00:00'")
        ->and($sql)->toContain("_Period < '4026-11-01T00:00:00'")
        ->and($sql)->toContain('_Active = 0x01')
        ->and($sql)->toContain('_Fld16161 > 0');
});

it('reads only posted, not deleted write-off documents', function (): void {
    $sql = extrasLoader(extrasSource(), extrasClickHouse())->writeoffsQuery(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-03'));

    expect($sql)->toContain('d.Проведен = 1')
        ->and($sql)->toContain('d.ПометкаУдаления = 0')
        ->and($sql)->toContain("d.Дата >= '2026-12-01'")
        ->and($sql)->toContain("d.Дата < '2026-12-04'");
});

it('loads all four sets and swaps only its own tables', function (): void {
    $source = extrasSource();
    $clickHouse = extrasClickHouse();

    $report = extrasLoader($source, $clickHouse)->load(extrasSettings(), 92, new DateTimeImmutable('2026-12-05'));

    expect(array_keys($report['rows']))->toBe(SqlServerRetailExtrasLoader::ENTITIES)
        ->and($report['from'])->toBe('2026-09-05')
        ->and($report['to'])->toBe('2026-12-05');

    foreach (SqlServerRetailExtrasLoader::ENTITIES as $table) {
        expect(collect($clickHouse->commands)->contains(fn (string $c): bool => preg_match("/^EXCHANGE TABLES \\S+\\.{$table}_new AND \\S+\\.{$table}\$/", $c) === 1))->toBeTrue("не подменена {$table}");
    }

    // Продажи, остатки, номенклатура и магазины этой выгрузкой не изменяются.
    foreach ($clickHouse->commands as $command) {
        expect($command)->not->toMatch('/EXCHANGE TABLES \S+\.(sales|stock|nomenclature|stores)(_new)? /');
        expect($command)->not->toMatch('/(INSERT INTO|TRUNCATE TABLE|DROP TABLE IF EXISTS) \S+\.(sales|stock|nomenclature|stores)\b(?!_)/');
    }
});

it('drops the staging tables after the load', function (): void {
    $clickHouse = extrasClickHouse();

    extrasLoader(extrasSource(), $clickHouse)->load(extrasSettings(), 5, new DateTimeImmutable('2026-12-05'));

    $last = array_slice($clickHouse->commands, -10);

    foreach (['xsrc_warehouses', 'xsrc_operations', 'xsrc_writeoffs', 'xsrc_cost', 'xsrc_prices', 'xsrc_movements'] as $table) {
        expect(collect($last)->contains(fn (string $c): bool => str_contains($c, 'DROP TABLE IF EXISTS') && str_ends_with($c, ".{$table}")))->toBeTrue("{$table} остался");
    }
});

it('loads a single chosen set and leaves the others alone', function (): void {
    $source = extrasSource();
    $clickHouse = extrasClickHouse();

    $report = extrasLoader($source, $clickHouse)->load(extrasSettings(), 5, new DateTimeImmutable('2026-12-05'), [SqlServerRetailExtrasLoader::ENTITY_WRITEOFFS]);

    expect(array_keys($report['rows']))->toBe(['writeoffs'])
        ->and(extrasQueriesLike($source, '_AccumRg18145'))->toBe([])
        ->and(extrasQueriesLike($source, 'РегистрСведений_ЦеныНоменклатуры'))->toBe([]);
});

it('leaves the old table in place and stops when the check does not match', function (): void {
    $clickHouse = extrasClickHouse(corrupt: true);

    expect(fn () => extrasLoader(extrasSource(), $clickHouse)->load(extrasSettings(), 5, new DateTimeImmutable('2026-12-05'), [SqlServerRetailExtrasLoader::ENTITY_WRITEOFFS]))
        ->toThrow(RuntimeException::class, 'Сверка не сошлась');

    expect(collect($clickHouse->commands)->contains(fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES')))->toBeFalse();
});

it('reads movements a week at a time', function (): void {
    $source = extrasSource();

    extrasLoader($source, extrasClickHouse())->load(extrasSettings(), 92, new DateTimeImmutable('2026-12-05'), [SqlServerRetailExtrasLoader::ENTITY_STOCK_MOVEMENTS]);

    // 92 дня по 7 — 14 кусков.
    expect(extrasQueriesLike($source, '_AccumRg18145'))->toHaveCount(14);
});

it('keeps the made-up stock of own production out of the movements and says so', function (): void {
    $report = extrasLoader(extrasSource(), extrasClickHouse())->load(extrasSettings(), 5, new DateTimeImmutable('2026-12-05'), [SqlServerRetailExtrasLoader::ENTITY_STOCK_MOVEMENTS]);

    expect($report['rows']['stock_movements'])->toBe(1)
        ->and(implode(' ', $report['warnings']))->toContain('условный остаток');
});

it('names the write-off document type in the movements and nothing else', function (): void {
    $clickHouse = extrasClickHouse();

    extrasLoader(extrasSource(), $clickHouse)->load(extrasSettings(), 5, new DateTimeImmutable('2026-12-05'), [SqlServerRetailExtrasLoader::ENTITY_STOCK_MOVEMENTS]);

    $insert = collect($clickHouse->commands)->first(fn (string $c): bool => str_starts_with($c, 'INSERT INTO') && str_contains($c, 'stock_movements_new'));

    expect($insert)->toContain("if(m.doc_type = '000001A0', 'Списание товаров', concat('Документ вида ', m.doc_type))");
});

it('rereads a chunk after a dropped connection without duplicating its rows', function (): void {
    $source = extrasSource();
    $source->movementDrops = 1;
    $clickHouse = extrasClickHouse();

    $report = extrasLoader($source, $clickHouse)->load(extrasSettings(), 5, new DateTimeImmutable('2026-12-05'), [SqlServerRetailExtrasLoader::ENTITY_STOCK_MOVEMENTS]);

    expect($report['rows']['stock_movements'])->toBe(1)
        // Две строки куска (обычная и условная), прочитанные заново, — без дублей от оборванного чтения.
        ->and(count($clickHouse->inserted['xsrc_movements'] ?? []))->toBe(2);
});

it('rejects a window outside of 1 to 400 days and an unknown set', function (int $days, array $entities): void {
    expect(fn () => extrasLoader(extrasSource(), extrasClickHouse())->load(extrasSettings(), $days, new DateTimeImmutable('2026-12-05'), $entities))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'нет дней' => [0, ['writeoffs']],
    'слишком много' => [401, ['writeoffs']],
    'неизвестный набор' => [5, ['orders']],
    'пустой выбор' => [5, []],
]);

it('keeps every earlier row of its four sets; the cost is replaced from the first day of the month it is read by', function (): void {
    $clickHouse = extrasClickHouse();

    extrasLoader(extrasSource(), $clickHouse)->load(extrasSettings(), 31, new DateTimeImmutable('2026-12-20'), preserveHistory: true);

    $commands = implode("\n", $clickHouse->commands);

    foreach (['writeoffs' => '2026-11-20', 'cost_history' => '2026-11-01', 'price_history' => '2026-11-20', 'stock_movements' => '2026-11-20'] as $table => $day) {
        expect($commands)->toMatch("/INSERT INTO \\S+\\.{$table}_new SELECT \\* FROM \\S+\\.{$table} WHERE date < '{$day}'/");
    }

    expect(substr_count($commands, 'EXCHANGE TABLES'))->toBe(4);
});

it('leaves its tables alone when history cannot be kept safely', function (string $property, mixed $value): void {
    $clickHouse = extrasClickHouse();
    $clickHouse->$property = $value;

    expect(fn () => extrasLoader(extrasSource(), $clickHouse)->load(extrasSettings(), 31, new DateTimeImmutable('2026-12-20'), ['writeoffs'], preserveHistory: true))
        ->toThrow(RuntimeException::class)
        ->and(implode("\n", $clickHouse->commands))->not->toContain('EXCHANGE TABLES');
})->with(['потеряна строка' => ['lost', 1], 'чужая база' => ['sourceUrl', 'sqlsrv://other:1433/BI']]);

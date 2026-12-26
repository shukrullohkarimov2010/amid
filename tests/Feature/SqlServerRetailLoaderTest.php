<?php

declare(strict_types=1);

use App\Contracts\StreamsExchangeRows;
use App\Exceptions\UnsafeQueryException;
use App\Models\OneCSetting;
use App\Services\Analytics\MartSync;
use App\Services\Analytics\SqlServerRetailLoader;
use App\Services\Data\ClickHouseService;
use App\Services\Data\OneCMysqlProbe;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Data\WindowsSqlServerReader;
use Illuminate\Support\Carbon;

/**
 * Выгрузка розничной базы на MS SQL Server в витрину.
 *
 * Настоящих серверов нет: источник и ClickHouse подменены объектами, которые
 * записывают всё, что им прислали. Каждый запрос к источнику при этом проходит
 * настоящий ReadOnlyQueryGuard — так проверяется и то, что выгрузка только читает.
 */
const RETAIL_SALE = 'D0EDFEA4-A67D-480D-4EE4-8B6C4BE07A6A';
const RETAIL_STATUS = 'F17AF589-7D60-E302-48AA-4420D45671C8';

/** Товар, который продавался в окне и лежит на складе. */
const RETAIL_SOLD_REF = 'AAAAAAAA-0000-0000-0000-000000000001';

/** Товар, который лежит на складе и в окне не продавался ни разу. */
const RETAIL_NEVER_SOLD_REF = 'AAAAAAAA-0000-0000-0000-000000000002';

/** Товар на складе, которого нет в регистре себестоимости. */
const RETAIL_NO_COST_REF = 'AAAAAAAA-0000-0000-0000-000000000003';

function retailSource(): object
{
    return new class implements StreamsExchangeRows
    {
        /** @var list<string> */
        public array $queries = [];

        /** Сколько раз чтение себестоимости оборвётся посреди куска, прежде чем пойдёт нормально. */
        public int $costDrops = 0;

        /** Сколько лишних товаров добавить к остаткам (для проверки чтения себестоимости партиями). */
        public int $extraStock = 0;

        public function select(OneCSetting $settings, string $sql): array
        {
            return iterator_to_array($this->stream($settings, $sql), false)[0] ?? [];
        }

        public function stream(OneCSetting $settings, string $sql, int $batch = 50000): Generator
        {
            $this->queries[] = $sql;

            (new ReadOnlyQueryGuard)->assertReadOnly($sql);

            if (str_contains($sql, 'NOT EXISTS')) {
                yield [['sale_day' => '2026-12-01', 'sale_hour' => '11', 'doc' => 't', 'store_ref' => 'S1', 'revenue' => '0.40']];

                return;
            }
            if (str_contains($sql, 'AS cost_day')) {
                yield [['cost_day' => '2026-12-01', 'store_ref' => 'S1', 'nom_ref' => RETAIL_SOLD_REF, 'price' => '100.00']];

                if ($this->costDrops > 0) {
                    $this->costDrops--;

                    throw new PDOException('SQLSTATE[08S01]: Physical connection is not usable');
                }
            }

            if (str_contains($sql, 'AS sale_day')) {
                yield [[
                    'sale_day' => '2026-12-01', 'sale_hour' => '17', 'doc' => 'ABC  ', 'store_ref' => 'S1', 'op_ref' => RETAIL_SALE,
                    'status_ref' => RETAIL_STATUS, 'nom_ref' => RETAIL_SOLD_REF, 'quantity' => '2.000', 'revenue' => '300.00',
                ]];
            }

            if (str_contains($sql, 'AS wh_ref')) {
                $stock = [
                    ['wh_ref' => 'W1', 'nom_ref' => RETAIL_SOLD_REF, 'quantity' => '5.000', 'reserved' => '1.000'],
                    ['wh_ref' => 'W1', 'nom_ref' => RETAIL_NEVER_SOLD_REF, 'quantity' => '7.000', 'reserved' => '0.000'],
                    ['wh_ref' => 'W1', 'nom_ref' => RETAIL_NO_COST_REF, 'quantity' => '3.000', 'reserved' => '0.000'],
                ];

                for ($i = 1; $i <= $this->extraStock; $i++) {
                    $stock[] = ['wh_ref' => 'W1', 'nom_ref' => sprintf('BBBBBBBB-0000-0000-0000-%012d', $i), 'quantity' => '1.000', 'reserved' => '0.000'];
                }

                yield $stock;
            }

            if (str_contains($sql, 'AS unit_cost')) {
                preg_match_all("/uniqueidentifier, '([0-9A-F-]{36})'\\)/", $sql, $found);

                $register = [
                    RETAIL_SOLD_REF => ['store_ref' => 'S1', 'cost_from' => '2026-11-30', 'unit_cost' => '80.50'],
                    RETAIL_NEVER_SOLD_REF => ['store_ref' => 'S1', 'cost_from' => '2025-03-01', 'unit_cost' => '12.00'],
                ];

                $answer = [];

                foreach ($found[1] as $ref) {
                    if (isset($register[$ref])) {
                        $answer[] = ['nom_ref' => $ref, ...$register[$ref]];
                    }
                }

                yield $answer;
            }
        }
    };
}

/**
 * @param  int  $skippedRows  сколько строк чеков отбраковано по статусу (общее число больше учтённого)
 */
function retailClickHouse(?int $builtRows = null, ?float $builtRevenue = null, int $withoutCost = 0, int $skippedRows = 0, int $virtualStockRows = 0): object
{
    return new class($builtRows, $builtRevenue, $withoutCost, $skippedRows, $virtualStockRows) extends ClickHouseService
    {
        /** @var list<string> */
        public array $commands = [];

        public int $missingDays = 0;

        public int $copiedRows = 123;

        public ?string $sourceUrl = null;

        public ?string $latestSale = '2026-12-02';

        /** @var array<string, list<array<string, mixed>>> */
        public array $inserted = [];

        /** @var array<string, list<array<int|string, mixed>>> */
        public array $origin = [];

        /** @var list<string> */
        public array $queries = [];

        public function __construct(private ?int $builtRows, private ?float $builtRevenue, private int $withoutCost, private int $skippedRows, private int $virtualStockRows)
        {
            parent::__construct();
        }

        public function ensureTables(): void
        {
            $this->commands[] = 'ensureTables';
        }

        /** Что сделать при каждой команде (проверка пульса долгих шагов). */
        public ?Closure $onCommand = null;

        public function command(string $sql): array
        {
            $sql = trim((string) preg_replace('/\s+/', ' ', $sql));
            $this->commands[] = $sql;
            $this->onCommand?->__invoke($sql);

            // Очистка куска перед повтором: в подставной витрине стирается вся таблица, а не часть.
            if (preg_match('/^(?:TRUNCATE TABLE|ALTER TABLE) \S+\.(src_\w+)/', $sql, $m) === 1) {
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

        public function insert(string $table, array $rows): bool
        {
            $this->origin[$table] = $rows;

            return true;
        }

        public function query(string $query, array $params = []): array
        {
            $this->queries[] = $query;
            if (str_contains($query, 'AS unitemized_rows')) {
                return [['unitemized_rows' => 1, 'duplicates' => 0]];
            }
            if (str_contains($query, 'latest_sale')) {
                return [['latest_sale' => $this->latestSale]];
            }
            if (str_contains($query, 'SELECT source_base_url')) {
                $settings = retailSettings();

                return [['source_base_url' => $this->sourceUrl ?? sprintf('sqlsrv://%s:%d/%s', $settings->mysql_host, $settings->sqlPort(), $settings->mysql_database)]];
            }
            if (str_contains($query, 'AS missing_days')) {
                return [['existing_rows' => 125, 'missing_days' => $this->missingDays]];
            }
            if (str_contains($query, 'AS history_rows')) {
                return [['history_rows' => 123, 'replaced_rows' => 2]];
            }
            if (str_contains($query, 'AS combined_rows')) {
                return [['combined_rows' => $this->copiedRows + 1]];
            }
            $sales = $this->inserted['src_sales'] ?? [];
            $stock = $this->inserted['src_stock'] ?? [];
            $revenue = array_sum(array_map(fn (array $r): float => (float) $r['revenue'], $sales));

            if (str_contains($query, 'AS total, countIf')) {
                return [['total' => count($sales) + $this->skippedRows, 'used' => count($sales), 'revenue' => (string) $revenue]];
            }

            if (str_contains($query, 'SELECT DISTINCT nom_ref')) {
                $limit = (int) config('one-c-exchange.sqlserver_retail.stock_totals.virtual_quantity_from');
                $refs = array_unique(array_column(array_filter($stock, fn (array $r): bool => (float) $r['quantity'] > 0 && (float) $r['quantity'] < $limit), 'nom_ref'));
                sort($refs);

                return array_map(fn (string $ref): array => ['nom_ref' => $ref], $refs);
            }

            if (str_contains($query, '.src_stock')) {
                return [[
                    'total' => count($stock),
                    'total_quantity' => array_sum(array_map(fn (array $r): float => (float) $r['quantity'], $stock)),
                    'total_reserved' => array_sum(array_map(fn (array $r): float => (float) $r['reserved'], $stock)),
                    'virtual_rows' => $this->virtualStockRows,
                ]];
            }

            if (str_contains($query, '.stock_new')) {
                $costed = array_column($this->inserted['src_stock_cost'] ?? [], 'nom_ref');
                $withoutCost = count(array_filter($stock, fn (array $r): bool => (float) $r['quantity'] > 0 && ! in_array($r['nom_ref'], $costed, true)));

                return [[
                    'without_cost' => $withoutCost, 'positive' => count($stock),
                    'rows' => count($stock),
                    'total_quantity' => array_sum(array_map(fn (array $r): float => (float) $r['quantity'], $stock)),
                    'total_reserved' => array_sum(array_map(fn (array $r): float => (float) $r['reserved'], $stock)),
                    'skus' => 1, 'warehouses' => 1, 'without_sku' => 0, 'without_warehouse' => 0, 'negative' => 0,
                ]];
            }

            return [[
                'rows' => $this->builtRows ?? count($sales), 'revenue' => $this->builtRevenue ?? $revenue,
                'documents' => 2, 'skus' => 2, 'without_sku' => 0, 'without_store' => 0, 'without_category' => 0,
                'without_cost' => $this->withoutCost, 'first_day' => '2026-12-01', 'last_day' => '2026-12-03',
            ]];
        }
    };
}

function retailSettings(): OneCSetting
{
    return new OneCSetting([
        'sql_driver' => 'sqlsrv', 'mysql_host' => '192.168.90.96', 'mysql_port' => 1433, 'mysql_database' => 'BI',
    ]);
}

function retailLoader(object $source, object $clickHouse): SqlServerRetailLoader
{
    return (new SqlServerRetailLoader($source, $clickHouse))->retryingAfter([0, 0, 0]);
}

/**
 * @return list<string>
 */
function retailQueriesLike(object $source, string $needle): array
{
    return array_values(array_filter($source->queries, fn (string $q): bool => str_contains($q, $needle)));
}

it('blocks writes before starting the Windows reader', function (): void {
    expect(fn () => app(WindowsSqlServerReader::class)->select(retailSettings(), 'DELETE FROM sales'))->toThrow(UnsafeQueryException::class);
});

it('builds only read queries that the guard accepts', function (): void {
    $loader = retailLoader(retailSource(), retailClickHouse());
    $guard = new ReadOnlyQueryGuard;

    foreach ([
        $loader->nomenclatureQuery(),
        $loader->categoriesQuery(),
        $loader->storesQuery(),
        $loader->warehousesQuery(),
        $loader->costMonthQuery(new DateTimeImmutable('2026-12-03')),
        $loader->salesChunkQuery(new DateTimeImmutable('2026-11-27'), new DateTimeImmutable('2026-12-03')),
        $loader->stockQuery(),
        $loader->stockCostQuery([RETAIL_SOLD_REF, RETAIL_NEVER_SOLD_REF]),
    ] as $sql) {
        expect($guard->isReadOnly($sql))->toBeTrue($sql);
    }
});

it('reads check lines of a period from 1C with the join done on the 1C side, shifted by 2000 years', function (): void {
    $sql = retailLoader(retailSource(), retailClickHouse())
        ->salesChunkQuery(new DateTimeImmutable('2026-11-27 15:30'), new DateTimeImmutable('2026-12-03'));

    expect($sql)
        ->toContain('DATEPART(hour, h._Date_Time) AS sale_hour')
        ->toContain("h._Date_Time >= '4026-11-27T00:00:00'")
        ->toContain("h._Date_Time < '4026-12-04T00:00:00'")
        ->toContain('h._Posted = 0x01')
        ->toContain('h._Marked = 0x00')
        ->toContain('FROM [192.168.90.82].Retail.dbo._Document445 AS h INNER REMOTE JOIN [192.168.90.82].Retail.dbo._Document445_VT10285 AS l')
        ->not->toContain('OPENQUERY')
        ->not->toContain('_AccumRg17973');
});

it('reads the current stock totals, not the movements', function (): void {
    $sql = retailLoader(retailSource(), retailClickHouse())->stockQuery();

    expect($sql)
        ->toContain('FROM [192.168.90.82].Retail.dbo._AccumRgT18153')
        ->toContain("_Period = '5999-11-01T00:00:00'")
        ->toContain('HAVING SUM(_Fld18149) <> 0 OR SUM(_Fld18150) <> 0')
        ->not->toContain('_AccumRg18145');
});

it('reads the cost register one month at a time, directly and only active records', function (): void {
    $sql = retailLoader(retailSource(), retailClickHouse())->costMonthQuery(new DateTimeImmutable('2026-12-17'));

    expect($sql)
        ->toContain("_Period >= '4026-12-01T00:00:00'")
        ->toContain("_Period < '4027-01-01T00:00:00'")
        ->toContain('_Active = 0x01')
        ->toContain('FROM [192.168.90.82].Retail.dbo._InfoRg16157')
        ->not->toContain('raw_roz.РегистрСведений');
});

it('takes items, not folders: 1C stores the folder flag inverted', function (): void {
    expect(retailLoader(retailSource(), retailClickHouse())->nomenclatureQuery())
        ->toContain('WHERE ЭтоГруппа = 1');
});

it('refuses a table or period that could carry extra SQL', function (string $key, string $value): void {
    config(["one-c-exchange.sqlserver_retail.{$key}" => $value]);

    $loader = retailLoader(retailSource(), retailClickHouse());

    $loader->salesChunkQuery(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-01'));
    $loader->stockQuery();
})->with([
    'header table' => ['checks.header_table', 'dbo.t; DROP TABLE x'],
    'stock table' => ['stock_totals.table', 'dbo.t; DROP TABLE x'],
    'stock period' => ['stock_totals.current_period', "5999-11-01'; DROP TABLE x --"],
])->throws(InvalidArgumentException::class);

it('refuses an enumeration value that is not a GUID', function (): void {
    config(['one-c-exchange.sqlserver_retail.checks.operation_sale' => "x' OR 1=1 --"]);

    retailLoader(retailSource(), retailClickHouse())
        ->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03'), null, ['sales']);
})->throws(InvalidArgumentException::class);

it('reads check lines in chunks of the configured number of days', function (): void {
    config(['one-c-exchange.sqlserver_retail.checks.chunk_days' => 2]);
    $source = retailSource();

    retailLoader($source, retailClickHouse())->load(retailSettings(), 3, new DateTimeImmutable('2026-12-03'), null, ['sales']);

    // Чеки без товарных строк читаются отдельным запросом по шапкам за всё окно.
    $chunks = array_values(array_filter(retailQueriesLike($source, 'AS sale_day'), fn (string $q): bool => ! str_contains($q, 'NOT EXISTS')));

    expect($chunks)->toHaveCount(2)
        ->and($chunks[0])->toContain("h._Date_Time >= '4026-12-01T00:00:00'")->toContain("h._Date_Time < '4026-12-03T00:00:00'")
        ->and($chunks[1])->toContain("h._Date_Time >= '4026-12-03T00:00:00'")->toContain("h._Date_Time < '4026-12-04T00:00:00'");
});

it('catches up missed days and carries only earlier sales into the verified night snapshot', function (): void {
    config(['one-c.sqlserver.reread_days' => 2]);
    $ch = retailClickHouse();
    $loader = retailLoader(retailSource(), $ch);
    expect($loader->refreshDays(retailSettings(), new DateTimeImmutable('2026-12-06'), 90))->toBe(6);
    $report = $loader->load(retailSettings(), 3, new DateTimeImmutable('2026-12-03'), null, ['sales'], true);
    expect($report['stats']['preserved_rows'])->toBe(123)
        ->and($ch->origin['etl_runs'][0])->toMatchArray(['sales_rows' => 124, 'full_reload' => 0])
        ->and(implode("\n", $ch->commands))->toContain("sales WHERE date < '2026-12-01'", "sales_unitemized WHERE sale_day < '2026-12-01'", 'EXCHANGE TABLES')->not->toContain('orders_new');
});

it('replaces receipts without items together with the sales when the mart is loaded anew', function (): void {
    $ch = retailClickHouse();
    $report = retailLoader(retailSource(), $ch)->load(retailSettings(), 3, new DateTimeImmutable('2026-12-03'), null, ['sales']);
    $commands = implode("\n", $ch->commands);

    expect($report['stats'])->not->toHaveKey('preserved_rows')
        ->and($ch->origin['etl_runs'][0])->toMatchArray(['sales_rows' => 1, 'full_reload' => 1])
        ->and($commands)->toMatch('/EXCHANGE TABLES \S+\.sales_unitemized_new AND/')
        // Прежние строки могли прийти из другой базы: ни продажи, ни чеки без товаров не переносятся.
        ->not->toMatch('/INSERT INTO \S+ SELECT \* FROM/');
});

it('knows whether the mart already holds the sales of this very base', function (?string $latest, ?string $source, bool $expected): void {
    $ch = retailClickHouse();
    $ch->latestSale = $latest;
    $ch->sourceUrl = $source;

    expect(retailLoader(retailSource(), $ch)->holdsSalesOf(retailSettings()))->toBe($expected);
})->with([
    'та же база' => ['2026-12-02', null, true],
    'другая база' => ['2026-12-02', 'sqlsrv://other:1433/BI', false],
    'витрина пуста' => [null, null, false],
]);

it('rereads a month by default, reads an empty mart in full and never more than the allowed window', function (): void {
    $ch = retailClickHouse();
    $loader = retailLoader(retailSource(), $ch);

    expect($loader->refreshDays(retailSettings(), new DateTimeImmutable('2026-12-03'), 92))->toBe(32)
        ->and($loader->refreshDays(retailSettings(), new DateTimeImmutable('2028-12-03'), 92))->toBe(400)
        ->and(fn () => $loader->refreshDays(retailSettings(), new DateTimeImmutable('2026-12-01'), 92))->toThrow(RuntimeException::class, 'из будущего');

    $ch->latestSale = null;
    expect($loader->refreshDays(retailSettings(), new DateTimeImmutable('2026-12-03'), 92))->toBe(92);
});

it('does not publish a nightly snapshot with missing days, lost history or a different source', function (string $fault): void {
    $ch = retailClickHouse();
    $ch->$fault = $fault === 'sourceUrl' ? 'another' : 1;
    expect(fn () => retailLoader(retailSource(), $ch)->load(retailSettings(), 3, new DateTimeImmutable('2026-12-03'), null, ['sales'], true))->toThrow(RuntimeException::class)
        ->and(implode("\n", $ch->commands))->not->toContain('EXCHANGE TABLES')
        // Недособранная копия продаж не остаётся занимать место до следующей ночи.
        ->and(array_filter($ch->commands, fn (string $c): bool => preg_match('/^DROP TABLE IF EXISTS \S+\.sales_new$/', $c) === 1))->toHaveCount(2)
        ->and($ch->origin)->toBeEmpty();
})->with(['missingDays', 'copiedRows', 'sourceUrl']);

it('loads sales and stock, and swaps the mart only after the check', function (): void {
    $source = retailSource();
    $clickHouse = retailClickHouse();

    $report = retailLoader($source, $clickHouse)->load(retailSettings(), 3, new DateTimeImmutable('2026-12-03'));

    expect($report['entities'])->toBe(['sales', 'stock'])
        ->and($report['from'])->toBe('2026-12-01')
        ->and($report['to'])->toBe('2026-12-03')
        ->and($report['rows']['sales'])->toBe(1)
        ->and($report['rows']['stock'])->toBe(3)
        ->and($report['stats']['rows'])->toBe(1)
        ->and($report['stats']['stock_rows'])->toBe(3);

    $lastBuild = array_key_last(array_filter($clickHouse->commands, fn (string $c): bool => str_contains($c, 'INSERT INTO') && str_contains($c, '_new')));
    $swaps = array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES'));

    expect(array_key_first($swaps))->toBeGreaterThan($lastBuild)
        ->and($swaps)->toHaveCount(8);
});

it('turns a return check into negative quantity and revenue and counts only valid statuses', function (): void {
    $clickHouse = retailClickHouse();

    retailLoader(retailSource(), $clickHouse)->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03'), null, ['sales']);

    $insert = implode("\n", array_filter($clickHouse->commands, fn (string $c): bool => str_contains($c, 'INSERT INTO') && str_contains($c, 'sales_new')));

    expect($insert)
        ->toContain('if(op_ref = \'AF25C99A-2E75-8749-4F08-7740D1C06FE7\', -quantity, quantity) AS qty')
        ->toContain('if(op_ref = \'AF25C99A-2E75-8749-4F08-7740D1C06FE7\', -revenue, revenue) AS rev')
        ->toContain("status_ref IN ('F17AF589-7D60-E302-48AA-4420D45671C8', '9407BCA5-0D15-5943-4A2D-ACE5EDBD2DDA')")
        ->toContain('ASOF LEFT JOIN');
});

it('writes the hour of the check and accepts more than a hundred days in one insert', function (): void {
    $clickHouse = retailClickHouse();

    retailLoader(retailSource(), $clickHouse)->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03'), null, ['sales']);

    $insert = implode("\n", array_filter($clickHouse->commands, fn (string $c): bool => str_contains($c, 'INSERT INTO') && str_contains($c, 'sales_new')));

    // Продажи разбиты по дням: окно длиннее 100 дней без снятия предела ClickHouse обрывает на сборке, после часов чтения.
    expect($insert)
        ->toContain('line_id, hour) SETTINGS max_partitions_per_insert_block = 0 SELECT')
        ->toContain('a.sale_hour AS sale_hour')
        ->and($clickHouse->inserted['src_sales'][0]['sale_hour'])->toBe('17');
});

it('loads only the stock without reading checks or cost, and keeps the origin untouched', function (): void {
    $source = retailSource();
    $clickHouse = retailClickHouse();

    $report = retailLoader($source, $clickHouse)->load(retailSettings(), 30, new DateTimeImmutable('2026-12-03'), null, ['stock']);

    $swaps = array_values(array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES')));
    $stockBuild = implode("\n", array_filter($clickHouse->commands, fn (string $c): bool => str_contains($c, 'INSERT INTO') && str_contains($c, 'stock_new')));

    expect(retailQueriesLike($source, 'AS sale_day'))->toBeEmpty()
        ->and(retailQueriesLike($source, 'AS cost_day'))->toBeEmpty()
        ->and($report['entities'])->toBe(['stock'])
        ->and($swaps)->toHaveCount(1)
        ->and($swaps[0])->toContain('stock_new AND')
        ->and($clickHouse->origin)->toBeEmpty()
        // Цена остатка — из действующей номенклатуры витрины, потому что продажи не грузились.
        ->and($stockBuild)->toContain('SELECT ref_key AS nom_ref, price FROM '.config('services.clickhouse.database').'.nomenclature');
});

it('asks the cost register for the stocked goods themselves, so a never-sold item gets its cost too', function (): void {
    $source = retailSource();
    $clickHouse = retailClickHouse();

    $report = retailLoader($source, $clickHouse)->load(retailSettings(), 30, new DateTimeImmutable('2026-12-03'), null, ['stock']);

    $queries = retailQueriesLike($source, 'AS unit_cost');
    $costed = array_column($clickHouse->inserted['src_stock_cost'], 'unit_cost', 'nom_ref');
    $stockBuild = implode("\n", array_filter($clickHouse->commands, fn (string $c): bool => str_contains($c, 'INSERT INTO') && str_contains($c, 'stock_new')));

    expect($queries)->toHaveCount(1)
        ->and($queries[0])->toContain(RETAIL_SOLD_REF)->toContain(RETAIL_NEVER_SOLD_REF)->toContain(RETAIL_NO_COST_REF)
        ->and($queries[0])->toContain('FROM [192.168.90.82].Retail.dbo._InfoRg16157')->toContain('_Active = 0x01')
        ->and($queries[0])->toContain('ROW_NUMBER() OVER (PARTITION BY _Fld16159RRef, _Fld16158RRef ORDER BY _Period DESC)')
        ->and($queries[0])->toContain('WHERE x.rn = 1')
        // Продажи не читались, но себестоимость остатка есть и у проданного, и у не продававшегося товара.
        ->and(retailQueriesLike($source, 'AS sale_day'))->toBeEmpty()
        ->and($costed)->toHaveKey(RETAIL_SOLD_REF)->toHaveKey(RETAIL_NEVER_SOLD_REF)->not->toHaveKey(RETAIL_NO_COST_REF)
        ->and((float) $costed[RETAIL_NEVER_SOLD_REF])->toBe(12.0)
        ->and($report['rows']['stock_cost'])->toBe(2)
        ->and($stockBuild)->toContain('unit_cost)')
        // Сначала запись того же магазина, иначе последняя по товару среди всех; нет записи — ноль.
        ->and($stockBuild)->toContain('uc.store_ref = w.store_ref')
        ->and($stockBuild)->toContain('argMax(unit_cost, cost_from)')
        ->and($stockBuild)->toContain('if(ifNull(uc.unit_cost, 0) > 0, uc.unit_cost, ifNull(un.latest_cost, 0))');
});

it('reports the stocked goods that have no cost in the register instead of hiding them', function (): void {
    $report = retailLoader(retailSource(), retailClickHouse())->load(retailSettings(), 30, new DateTimeImmutable('2026-12-03'), null, ['stock']);

    expect($report['stats']['stock_without_cost'])->toBe(1)
        ->and(implode("\n", $report['warnings']))->toContain('1 строк остатков с положительным количеством без себестоимости');
});

it('reads the cost register in batches that fit the guard and covers every stocked good once', function (): void {
    $source = retailSource();
    $source->extraStock = 320;
    $clickHouse = retailClickHouse();

    retailLoader($source, $clickHouse)->load(retailSettings(), 30, new DateTimeImmutable('2026-12-03'), null, ['stock']);

    $queries = retailQueriesLike($source, 'AS unit_cost');
    $asked = array_map(fn (string $q): int => preg_match_all("/uniqueidentifier, '[0-9A-F-]{36}'\\)/", $q), $queries);

    expect($queries)->toHaveCount(3)
        ->and(array_sum($asked))->toBe(323)
        ->and(max(array_map('strlen', $queries)))->toBeLessThan(20000);
});

it('selects the goods to ask about only among positive, real stock', function (): void {
    $clickHouse = retailClickHouse();

    retailLoader(retailSource(), $clickHouse)->load(retailSettings(), 30, new DateTimeImmutable('2026-12-03'), null, ['stock']);

    $selection = array_values(array_filter($clickHouse->queries, fn (string $q): bool => str_contains($q, 'SELECT DISTINCT nom_ref')));

    expect($selection)->toHaveCount(1)
        ->and($selection[0])->toContain('quantity > 0 AND quantity < 90000');
});

it('refuses a reference that is not a GUID when building the cost query', function (): void {
    retailLoader(retailSource(), retailClickHouse())->stockCostQuery(["x'); DROP TABLE y; --"]);
})->throws(InvalidArgumentException::class);

it('refuses to build a cost query for no goods', function (): void {
    retailLoader(retailSource(), retailClickHouse())->stockCostQuery([]);
})->throws(InvalidArgumentException::class);

it('drops the cost staging table together with the other staging tables', function (): void {
    $clickHouse = retailClickHouse();

    retailLoader(retailSource(), $clickHouse)->load(retailSettings(), 30, new DateTimeImmutable('2026-12-03'), null, ['stock']);

    expect($clickHouse->commands)->toContain('DROP TABLE IF EXISTS '.config('services.clickhouse.database').'.src_stock_cost');
});

it('keeps the made-up stock of own-production goods out of the mart and says so', function (): void {
    $clickHouse = retailClickHouse(virtualStockRows: 118);

    $report = retailLoader(retailSource(), $clickHouse)->load(retailSettings(), 30, new DateTimeImmutable('2026-12-03'), null, ['stock']);

    $stockBuild = implode('
', array_filter($clickHouse->commands, fn (string $c): bool => str_contains($c, 'INSERT INTO') && str_contains($c, 'stock_new')));

    expect($stockBuild)->toContain('WHERE s.quantity < 90000')
        ->and(implode('
', $report['warnings']))->toContain('118 строк остатков не загружено');
});

it('trims the padded text columns that 1C returns', function (): void {
    $clickHouse = retailClickHouse();

    retailLoader(retailSource(), $clickHouse)->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03'), null, ['sales']);

    expect($clickHouse->inserted['src_sales'][0]['doc'])->toBe('ABC');
});

it('leaves the mart untouched and drops the staging tables when the check fails', function (): void {
    $clickHouse = retailClickHouse(builtRows: 2);

    expect(fn () => retailLoader(retailSource(), $clickHouse)
        ->load(retailSettings(), 3, new DateTimeImmutable('2026-12-03')))
        ->toThrow(RuntimeException::class, 'Витрина не тронута');

    $swaps = array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES'));

    expect($swaps)->toBeEmpty()
        ->and($clickHouse->origin)->toBeEmpty()
        ->and(end($clickHouse->commands))->toContain('DROP TABLE IF EXISTS')
        ->and(end($clickHouse->commands))->toContain('src_stock');
});

it('treats an empty answer to the check query as a failure, not as zero', function (): void {
    $clickHouse = new class extends ClickHouseService
    {
        public array $commands = [];

        public function __construct()
        {
            parent::__construct();
        }

        public function ensureTables(): void {}

        public function command(string $sql): array
        {
            $this->commands[] = trim($sql);

            return [];
        }

        public function insertTsv(string $table, array $columns, iterable $rows, int $batch = 100000): int
        {
            return is_countable($rows) ? count($rows) : 0;
        }

        public function query(string $query, array $params = []): array
        {
            return [];
        }
    };

    expect(fn () => retailLoader(retailSource(), $clickHouse)
        ->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03'), null, ['stock']))
        ->toThrow(RuntimeException::class, 'Сверка остатков не выполнена');

    expect(array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES')))->toBeEmpty();
});

it('writes the origin of the data when sales are loaded', function (): void {
    $clickHouse = retailClickHouse();

    retailLoader(retailSource(), $clickHouse)->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03'), null, ['sales']);

    expect($clickHouse->origin['etl_runs'][0]['source_base_url'])->toBe('sqlsrv://192.168.90.96:1433/BI');
});

it('warns about missing cost and skipped checks instead of hiding them', function (): void {
    $report = retailLoader(retailSource(), retailClickHouse(withoutCost: 1, skippedRows: 4))
        ->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03'), null, ['sales']);

    expect($report['warnings'])->toHaveCount(2)
        ->and($report['warnings'][0])->toContain('4 строк чеков не учтены')
        ->and($report['warnings'][1])->toContain('без себестоимости');
});

it('reads the cost history only a few months back from the start of the sales window', function (): void {
    $source = retailSource();

    retailLoader($source, retailClickHouse())->load(retailSettings(), 3, new DateTimeImmutable('2026-12-03'), null, ['sales']);

    $months = retailQueriesLike($source, 'AS cost_day');

    expect($months)->toHaveCount(4)
        ->and($months[0])->toContain("_Period >= '4026-09-01T00:00:00'")
        ->and($months[3])->toContain("_Period >= '4026-12-01T00:00:00'");
});

it('rereads a chunk after a dropped connection without duplicating its rows', function (): void {
    $source = retailSource();
    $source->costDrops = 2;
    $clickHouse = retailClickHouse();

    retailLoader($source, $clickHouse)->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03'), null, ['sales']);

    // Четыре месяца истории: по одной строке на месяц, хотя два чтения обрывались после первой строки.
    expect($clickHouse->inserted['src_cost'])->toHaveCount(4)
        ->and(implode("\n", $clickHouse->commands))->toContain('ALTER TABLE')->toContain('DELETE WHERE cost_day >= ');
});

it('gives up with the source error when the connection keeps dropping, and leaves the mart alone', function (): void {
    $source = retailSource();
    $source->costDrops = 99;
    $clickHouse = retailClickHouse();

    expect(fn () => (new SqlServerRetailLoader($source, $clickHouse))->retryingAfter([0, 0])
        ->load(retailSettings(), 1, new DateTimeImmutable('2026-12-03')))
        ->toThrow(PDOException::class, 'Physical connection is not usable');

    $swaps = array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES'));
    expect($swaps)->toBeEmpty();
});

it('keeps beating while it works, so a long load is not declared dead', function (): void {
    $sync = app(MartSync::class);
    $alive = [];

    // Каждая пачка источника и каждый долгий шаг витрины «идут» восемь минут: меньше срока, после которого загрузка
    // считается остановившейся (десять), но два таких подряд без пульса — уже больше.
    $eightMinutesPass = function () use ($sync, &$alive): void {
        $alive[] = $sync->isRunning();
        Carbon::setTestNow(now()->addMinutes(8));
    };

    $source = new class(retailSource(), $eightMinutesPass) implements StreamsExchangeRows
    {
        public function __construct(private readonly object $inner, private readonly Closure $tick) {}

        public function select(OneCSetting $settings, string $sql): array
        {
            return $this->inner->select($settings, $sql);
        }

        public function stream(OneCSetting $settings, string $sql, int $batch = 50000): Generator
        {
            foreach ($this->inner->stream($settings, $sql, $batch) as $rows) {
                ($this->tick)();

                yield $rows;
            }
        }
    };

    $clickHouse = retailClickHouse();
    $clickHouse->onCommand = function (string $sql) use ($eightMinutesPass): void {
        if (str_starts_with($sql, 'INSERT INTO') || str_starts_with($sql, 'EXCHANGE TABLES')) {
            $eightMinutesPass();
        }
    };

    Carbon::setTestNow('2026-12-03 01:00:00');

    try {
        expect($sync->begin('test'))->toBeTrue();

        retailLoader($source, $clickHouse)->load(retailSettings(), 14, new DateTimeImmutable('2026-12-03'));

        expect(count($alive))->toBeGreaterThan(10)
            ->and($alive)->not->toContain(false)
            ->and($sync->isRunning())->toBeTrue()
            ->and($sync->isStalled())->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
});

it('rejects a window outside of 1 to 400 days and an unknown part to load', function (int $days, array $entities): void {
    retailLoader(retailSource(), retailClickHouse())
        ->load(retailSettings(), $days, new DateTimeImmutable('2026-12-03'), null, $entities);
})->with([
    'no days' => [0, ['sales']],
    'too many days' => [401, ['sales']],
    'unknown part' => [30, ['orders']],
    'nothing to load' => [30, []],
])->throws(InvalidArgumentException::class);

it('connects to MS SQL Server with encryption, certificate trust and a login timeout in the connection string', function (): void {
    $dsn = new ReflectionMethod(OneCMysqlProbe::class, 'dsn');
    $probe = new OneCMysqlProbe(new ReadOnlyQueryGuard);

    expect($dsn->invoke($probe, retailSettings()))
        ->toBe('sqlsrv:Server=192.168.90.96,1433;Database=BI;Encrypt=yes;TrustServerCertificate=1;LoginTimeout=30');

    config(['one-c-exchange.sqlserver_retail.trust_server_certificate' => false]);

    expect($dsn->invoke($probe, retailSettings()))->toContain('TrustServerCertificate=0');
});

it('does not hand pdo_sqlsrv the attributes it refuses', function (): void {
    $source = file_get_contents(app_path('Services/Data/OneCMysqlProbe.php'));

    expect($source)->toContain("if (\$settings->sqlDriver() !== 'sqlsrv') {")
        ->and($source)->toMatch('/sqlDriver\(\) !== \'sqlsrv\'\) \{\s+\$options\[PDO::ATTR_TIMEOUT\]/');
});

test('the window starts on the same date the given number of months ago and includes it', function (string $today, int $months, string $firstDay, int $days) {
    $count = SqlServerRetailLoader::daysForMonths(new DateTimeImmutable($today), $months);
    $from = (new DateTimeImmutable($today))->modify(sprintf('-%d days', $count - 1))->format('Y-m-d');

    expect($count)->toBe($days)->and($from)->toBe($firstDay);
})->with([
    'a month back from 04.12' => ['2026-12-04', 1, '2026-11-04', 31],
    'three months back from 04.12' => ['2026-12-04', 3, '2026-09-04', 92],
    'across new year' => ['2027-01-15', 3, '2026-10-15', 93],
    'no such day a month back falls on its last day' => ['2026-03-31', 1, '2026-02-28', 32],
    'leap february' => ['2028-03-31', 1, '2028-02-29', 32],
    'from the first of the month' => ['2026-12-01', 1, '2026-11-01', 31],
]);

test('the command takes the window from the months setting unless days are given', function () {
    expect(config('one-c-exchange.sqlserver_retail.window_months'))->toBeInt()->toBeGreaterThanOrEqual(1);

    $source = file_get_contents(app_path('Console/Commands/EtlSqlServerToClickHouse.php'));

    expect($source)->toContain('SqlServerRetailLoader::daysForMonths(')
        ->and($source)->toContain('window_months');
});

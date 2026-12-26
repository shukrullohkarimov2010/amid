<?php

declare(strict_types=1);

use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
use App\Services\Analytics\MartDetails;
use App\Services\Analytics\SqlServerSupplyLoader;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;

/**
 * Поставщики, закупки и складские документы из баз 1С.
 *
 * Настоящих серверов нет: источник и ClickHouse подменены объектами, которые записывают всё,
 * что им прислали. Каждый запрос к источнику проходит настоящий ReadOnlyQueryGuard.
 */
function supplySource(): object
{
    return new class implements StreamsExchangeRows
    {
        /** @var list<string> */
        public array $queries = [];

        public function select(OneCSetting $settings, string $sql): array
        {
            return iterator_to_array($this->stream($settings, $sql), false)[0] ?? [];
        }

        public function stream(OneCSetting $settings, string $sql, int $batch = 50000): Generator
        {
            $this->queries[] = $sql;

            (new ReadOnlyQueryGuard)->assertReadOnly($sql);

            if (str_contains($sql, 'AS sup_ref') && str_contains($sql, '_AccumRg17888')) {
                yield [
                    ['d' => '2026-12-01', 'store_ref' => 'S1', 'sup_ref' => 'P1', 'nom_ref' => 'N1', 'quantity' => '10.000', 'amount' => '250.50'],
                    ['d' => '2026-12-02', 'store_ref' => 'S1', 'sup_ref' => 'P1', 'nom_ref' => 'N2', 'quantity' => '4.000', 'amount' => '80.00'],
                ];
            }
        }
    };
}

function supplyClickHouse(float $skew = 0.0): object
{
    return new class($skew) extends ClickHouseService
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

        public ?string $firstReceipt = null;

        public function __construct(private float $skew)
        {
            parent::__construct();
        }

        public function command(string $sql): array
        {
            $this->commands[] = trim((string) preg_replace('/\s+/', ' ', $sql));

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
            if (str_contains($query, 'AS first_date')) {
                return [['first_date' => $this->firstReceipt]];
            }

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
                return [['combined_rows' => $this->history - $this->lost + count($this->inserted['xsrc_purchases'] ?? [])]];
            }

            if (preg_match('/FROM \S+\.xsrc_purchases|FROM \S+\.purchases_new/', $query) !== 1) {
                // Прочие наборы: все итоги нулевые, то есть прочитанное и собранное совпадают.
                return [array_fill_keys(['c', 'c0', 'c1', 'c2', 'c3', 'c4', 'without_sku', 'without_warehouse', 'without_supplier'], 0)];
            }

            $rows = $this->inserted['xsrc_purchases'] ?? [];
            $skew = str_contains($query, 'purchases_new') ? $this->skew : 0.0;

            return [[
                'c0' => count($rows),
                'c1' => array_sum(array_map(fn (array $r): float => (float) $r['quantity'], $rows)),
                'c2' => array_sum(array_map(fn (array $r): float => (float) $r['amount'], $rows)) + $skew,
                'without_sku' => 0, 'without_warehouse' => 0, 'without_supplier' => 0,
            ]];
        }
    };
}

function supplySettings(): OneCSetting
{
    return new OneCSetting([
        'sql_driver' => 'sqlsrv', 'mysql_host' => '192.168.90.96', 'mysql_port' => 1433, 'mysql_database' => 'BI',
    ]);
}

function supplyLoader(object $source, object $clickHouse): SqlServerSupplyLoader
{
    return (new SqlServerSupplyLoader($source, $clickHouse))->retryingAfter([0, 0, 0]);
}

it('reads from the sources with read-only queries the guard accepts, every one filtered by the period', function (): void {
    $guard = new ReadOnlyQueryGuard;
    $from = new DateTimeImmutable('2026-09-05');
    $to = new DateTimeImmutable('2026-12-05');
    $checked = 0;

    foreach (supplyLoader(supplySource(), supplyClickHouse())->definitions() as $entity => $definition) {
        if ($definition['chunk'] === 'dictionary') {
            continue;
        }

        $sql = ($definition['query'])($from, $to);
        $guard->assertReadOnly($sql);

        // Регистры и документы читаются только с отбором по периоду, сдвинутому на 2000 лет: без него
        // 1С просматривает таблицу целиком (десятки миллионов строк), и боевая база не справляется.
        // Исключение — небольшие справочники и регистры сведений без периода (штрихкоды, договоры, ассортимент):
        // они читаются целиком, одним запросом, и в описании помечены windowed = false.
        if (($definition['windowed'] ?? true) === false) {
            $this->assertSame('once', $definition['chunk'], $entity);
        } else {
            $this->assertStringContainsString("'4026-09-05'", $sql, $entity);
            $this->assertStringContainsString("'4026-12-06'", $sql, $entity);
        }

        if ($entity === 'organization_stock') {
            $this->assertStringContainsString('_AccumRgT18168', $sql);
            $this->assertStringContainsString("d._Period='5999-11-01T00:00:00'", $sql);
        } else {
            $this->assertStringNotContainsString('_AccumRgT', $sql, $entity);
        }

        // Таблицы 1С называются с ведущим подчёркиванием (_Document981): без него источник отвечает «таблицы нет».
        $this->assertDoesNotMatchRegularExpression('/\.dbo\.(?!_)/', $sql, $entity);

        if (str_contains($sql, ' JOIN ') && (str_contains($sql, '_VT') || ! in_array($entity, MartDetails::ENTITIES, true))) {
            $this->assertStringContainsString('d._IDRRef = t._', $sql, $entity);
        }

        $checked++;
    }

    expect($checked)->toBe(count(SqlServerSupplyLoader::ENTITIES) - 1);
});

it('keeps each entity consistent: stage columns are selected, built and checked', function (): void {
    $loader = supplyLoader(supplySource(), supplyClickHouse());
    $from = new DateTimeImmutable('2026-09-05');
    $to = new DateTimeImmutable('2026-12-05');

    expect(array_keys($loader->definitions()))->toBe(SqlServerSupplyLoader::ENTITIES);

    foreach ($loader->definitions() as $entity => $definition) {
        $this->assertStringContainsString("{$entity}_new", $definition['build'], $entity);
        $this->assertNotEmpty($definition['checks'], $entity);

        if (preg_match('/ORDER BY \(([\w, ]+)\)/', $definition['storage'], $sortKey)) {
            $columns = array_map(fn (string $column): string => explode(' ', trim($column))[0], explode(',', $definition['columns']));

            foreach (explode(',', $sortKey[1]) as $column) {
                $this->assertContains(trim($column), $columns, "{$entity}: неизвестный столбец сортировки {$column}");
            }
        }

        if ($definition['chunk'] === 'dictionary') {
            continue;
        }

        $sql = ($definition['query'])($from, $to);
        $stageNames = array_map(fn (string $column): string => explode(' ', trim($column))[0], explode(',', $definition['stage']));

        $this->assertSame($stageNames, $definition['stage_columns'], $entity);
        $this->assertStringContainsString("xsrc_{$entity}", $definition['build'], $entity);

        foreach ($definition['stage_columns'] as $column) {
            $this->assertMatchesRegularExpression('/\bAS '.preg_quote($column, '/').'\b/', $sql, "{$entity}: источник не отдаёт столбец {$column}");
        }
    }
});

it('refuses a prefix that could smuggle another statement into the source query', function (): void {
    config(['one-c-exchange.sqlserver_retail.supply.retail_prefix' => '[x].db.dbo.; DROP TABLE a;--']);

    supplyLoader(supplySource(), supplyClickHouse())->definitions();
})->throws(InvalidArgumentException::class);

it('stages the purchases, builds them next to the live table, checks the sums and swaps once', function (): void {
    $clickHouse = supplyClickHouse();

    $report = supplyLoader(supplySource(), $clickHouse)->load(supplySettings(), 92, new DateTimeImmutable('2026-12-05'), ['purchases']);

    // Окно в 92 дня — четыре календарных месяца: четыре чтения регистра по две строки подставного источника.
    expect($report['rows'])->toBe(['purchases' => 8])
        ->and($clickHouse->inserted['xsrc_purchases'])->toHaveCount(8)
        ->and(array_values(array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES'))))->toHaveCount(1);

    // Справочники читаются один раз на выгрузку, а собранная таблица подменяет действующую только после сверки.
    $order = array_keys(array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'INSERT INTO') || str_starts_with($c, 'EXCHANGE')));
    expect($order)->toHaveCount(2);
});

it('does not touch the live table when the built sums differ from what was read', function (): void {
    $clickHouse = supplyClickHouse(skew: 1000.0);

    expect(fn () => supplyLoader(supplySource(), $clickHouse)->load(supplySettings(), 92, new DateTimeImmutable('2026-12-05'), ['purchases']))
        ->toThrow(RuntimeException::class, 'Сверка не сошлась');

    expect(array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES')))->toBeEmpty()
        ->and(array_filter($clickHouse->commands, fn (string $c): bool => str_contains($c, 'DROP TABLE IF EXISTS') && str_contains($c, 'purchases_new')))->not->toBeEmpty();
});

it('rejects an unknown entity and a window outside the allowed range', function (): void {
    $loader = supplyLoader(supplySource(), supplyClickHouse());

    expect(fn () => $loader->load(supplySettings(), 92, new DateTimeImmutable('2026-12-05'), ['writeoffs']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $loader->load(supplySettings(), 0, new DateTimeImmutable('2026-12-05'), ['purchases']))->toThrow(InvalidArgumentException::class);
});

it('leaves the placeholder stock of own production out of count, surplus and act documents', function (): void {
    $clickHouse = supplyClickHouse();

    supplyLoader(supplySource(), $clickHouse)->load(supplySettings(), 30, new DateTimeImmutable('2026-12-05'), ['recounts', 'stock_surpluses', 'inventory_counts', 'pending_surplus_shortage']);

    $builds = array_values(array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'INSERT INTO') && str_contains($c, '_new (')));

    expect($builds)->toHaveCount(4);

    foreach ($builds as $build) {
        expect($build)->toContain('WHERE NOT (')->and($build)->toContain('abs(x.')->and($build)->toContain('>= 90000')
            ->and($build)->toContain('BETWEEN 9990 AND 11100');
    }

    // Строки с условной ценой (999 999 за единицу) отсекаются по сумме строки, но только в наборах с суммами.
    expect($builds[0].$builds[1].$builds[2])->toContain('>= 500000');

    // Закупки и поступления эту границу не знают: 200 000 пакетов от поставщика — настоящая партия.
    $clickHouse = supplyClickHouse();
    supplyLoader(supplySource(), $clickHouse)->load(supplySettings(), 30, new DateTimeImmutable('2026-12-05'), ['purchases']);

    foreach ($clickHouse->commands as $command) {
        expect($command)->not->toContain('>= 90000');
    }
});

it('reads the shared name dictionaries and the chart of accounts with read-only queries', function (): void {
    $guard = new ReadOnlyQueryGuard;
    $loader = supplyLoader(supplySource(), supplyClickHouse());

    foreach (['xsrc_names', 'xsrc_accounts'] as $table) {
        $guard->assertReadOnly($loader->dictionaryQuery($table));
    }

    $names = $loader->dictionaryQuery('xsrc_names');

    // Кассы, статьи движения денег, сегменты, виды цен, категории, марки — из розничной; организации и договоры — из бухгалтерской.
    foreach (['Retail.dbo._Reference124', 'Retail.dbo._Reference259', 'Retail.dbo._Reference242', 'Accounting.dbo._Reference378', 'Accounting.dbo._Reference159'] as $table) {
        expect($names)->toContain($table);
    }

    expect($loader->dictionaryQuery('xsrc_accounts'))->toContain('ПланСчетов_Хозрасчетный');
});

it('identifies active accounting returns by recorder type in the turnover register', function (): void {
    $returns = supplyLoader(supplySource(), supplyClickHouse())->definitions()['accounting_returns'];
    $query = $returns['query'](new DateTimeImmutable('2025-01-01'), new DateTimeImmutable('2025-01-31'));

    expect($query)->toContain('_AccumRg53964', '_Active = 0x01', 'CONVERT(int, _RecorderTRef) AS recorder_type')
        ->not->toContain('_RecordKind');
    expect($returns['build'])->toContain("if(x.recorder_type = 777, 'Возврат от покупателя', 'Не определено')");
});

it('keeps people and card numbers out of the ledger and the bonus points', function (): void {
    $definitions = supplyLoader(supplySource(), supplyClickHouse())->definitions();
    $from = new DateTimeImmutable('2026-09-05');
    $to = new DateTimeImmutable('2026-12-05');

    // Содержание проводок (_Fld38166) и субконто несут имена людей и номера документов; номера карт — только их число.
    $ledger = ($definitions['ledger']['query'])($from, $to);
    expect($ledger)->not->toContain('_Fld38166')->and($ledger)->not->toContain('_Value');

    // Данные главной книги лежат в таблице с суффиксом X1 (одноимённая без суффикса пуста), а восемь миллионов проводок в месяц
    // суммируются на стороне 1С: по сети идёт оборот пары счетов за день, а не каждая проводка.
    expect($ledger)->toContain('_AccRg38156X1')->and($ledger)->toContain('GROUP BY')->and($ledger)->toContain('SUM(_Fld38160) AS amount');

    $bonus = ($definitions['bonus_points']['query'])($from, $to);
    expect($bonus)->toContain('COUNT(DISTINCT _Fld17799RRef) AS cards')->and($bonus)->not->toContain('_Fld17799RRef AS');
});

it('loads every new entity next to the live table and swaps it once after the sums agree', function (string $entity): void {
    $clickHouse = supplyClickHouse();

    $report = supplyLoader(supplySource(), $clickHouse)->load(supplySettings(), 30, new DateTimeImmutable('2026-12-05'), [$entity]);

    expect($report['rows'])->toHaveKey($entity)
        ->and(array_values(array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES'))))->toHaveCount(1);
})->with([
    'cash_shifts', 'cash_movements', 'cash_register_money', 'bonus_points', 'assortment', 'assortment_quotas', 'product_segments', 'current_prices',
    'barcodes', 'packaging', 'assembly', 'transfer_orders', 'warehouse_orders', 'store_schedules', 'supplier_payments', 'contracts',
    'accounting_writeoffs', 'vat_sales_book', 'accounting_returns', 'ledger',
]);

it('keeps the 400-day window guard by default and lets a one-off full-history load raise it by setting', function (): void {
    $today = new DateTimeImmutable('2026-12-05');

    expect(fn () => supplyLoader(supplySource(), supplyClickHouse())->load(supplySettings(), 401, $today, ['purchases']))
        ->toThrow(InvalidArgumentException::class, 'от 1 до 400 дней');

    config(['one-c-exchange.sqlserver_retail.supply.max_window_days' => 800]);
    $clickHouse = supplyClickHouse();

    $report = supplyLoader(supplySource(), $clickHouse)->load(supplySettings(), 731, $today, ['purchases']);

    expect($report['rows']['purchases'])->toBeGreaterThan(0)
        ->and(fn () => supplyLoader(supplySource(), supplyClickHouse())->load(supplySettings(), 801, $today, ['purchases']))
        ->toThrow(InvalidArgumentException::class, 'от 1 до 800 дней');
});

it('keeps the documents loaded earlier and replaces only the reread days', function (): void {
    $clickHouse = supplyClickHouse();
    $clickHouse->replaced = 8;
    $source = supplySource();

    supplyLoader($source, $clickHouse)->load(supplySettings(), 31, new DateTimeImmutable('2026-12-05'), ['purchases'], preserveHistory: true);

    $copy = array_values(array_filter($clickHouse->commands, fn (string $c): bool => str_contains($c, 'SELECT * FROM')));
    $swap = array_key_first(array_filter($clickHouse->commands, fn (string $c): bool => str_starts_with($c, 'EXCHANGE TABLES')));

    expect($copy)->toHaveCount(1)
        ->and($copy[0])->toMatch("/^INSERT INTO \\S+\\.purchases_new SELECT \\* FROM \\S+\\.purchases WHERE date < '2026-11-05'/")
        ->and(array_search($copy[0], $clickHouse->commands, true))->toBeLessThan($swap);
});

it('fills the days missed since the last load and takes the whole window for an empty table', function (?string $latest, string $from): void {
    $clickHouse = supplyClickHouse();
    $clickHouse->latest = $latest;
    $source = supplySource();

    supplyLoader($source, $clickHouse)->load(supplySettings(), 31, new DateTimeImmutable('2026-12-05'), ['purchases'], preserveHistory: true);

    $first = array_values(array_filter($source->queries, fn (string $q): bool => str_contains($q, '_AccumRg17888')))[0];

    expect($first)->toContain("'{$from}'");
})->with([
    'загрузка шла каждую ночь' => ['2026-12-04', '4026-11-05'],
    'перерыв в два месяца' => ['2026-10-03', '4026-10-03'],
    'таблица пуста' => [null, '4026-09-05'],
]);

it('never publishes documents when the kept history is short, the fresh window is empty or the base is another one', function (string $property, mixed $value, string $entity, string $message): void {
    $clickHouse = supplyClickHouse();
    $clickHouse->$property = $value;

    expect(fn () => supplyLoader(supplySource(), $clickHouse)->load(supplySettings(), 31, new DateTimeImmutable('2026-12-05'), [$entity], preserveHistory: true))
        ->toThrow(RuntimeException::class, $message)
        ->and(implode("\n", $clickHouse->commands))->not->toContain('EXCHANGE TABLES');
})->with([
    'строки истории потеряны' => ['lost', 1, 'purchases', 'строки вместе с прежними'],
    'источник вернул пусто' => ['replaced', 20, 'transfer_orders', 'не вернул ни одной строки'],
    'чужая база' => ['sourceUrl', 'sqlsrv://other:1433/BI', 'purchases', 'Смешивать историю разных баз нельзя'],
]);

it('rebuilds the last-receipt list from the first day it already covers', function (): void {
    $clickHouse = supplyClickHouse();
    $clickHouse->firstReceipt = '2026-03-14';
    $source = supplySource();

    supplyLoader($source, $clickHouse)->load(supplySettings(), 31, new DateTimeImmutable('2026-12-05'), ['supplier_items'], preserveHistory: true);

    // Поставщик, у которого последняя поставка была весной, не должен исчезнуть из списка из-за короткого окна.
    expect(implode("\n", $source->queries))->toContain("'4026-03-14'")
        ->and(implode("\n", $clickHouse->commands))->not->toContain('SELECT * FROM');
});

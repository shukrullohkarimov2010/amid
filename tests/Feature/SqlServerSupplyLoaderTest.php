<?php

declare(strict_types=1);

use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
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
        $this->assertStringContainsString("'4026-09-05'", $sql, $entity);
        $this->assertStringContainsString("'4026-12-06'", $sql, $entity);
        $this->assertStringNotContainsString('_AccumRgT', $sql, $entity);

        // Таблицы 1С называются с ведущим подчёркиванием (_Document981): без него источник отвечает «таблицы нет».
        $this->assertDoesNotMatchRegularExpression('/\.dbo\.(?!_)/', $sql, $entity);

        if (str_contains($sql, ' JOIN ')) {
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

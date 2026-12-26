<?php

declare(strict_types=1);

use App\Contracts\DescribesColumnTypes;
use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Analytics\MartRefresher;
use App\Services\Data\ClickHouseService;
use App\Services\Data\LiveSalesWindow;
use App\Services\Data\ReadOnlyQueryGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;

/**
 * Продажи за последний час прямо из источника и строка «как обновляется витрина».
 *
 * Настоящей базы нет: источник подменяется объектом поверх SQLite в памяти. Запросы, которые
 * строит служба, исполняются на нём по-настоящему — так суммы, топы и окно проверяются
 * на фикстурах, а не на заготовленных ответах. Каждый запрос предварительно проходит
 * настоящий ReadOnlyQueryGuard.
 */
function liveUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate($role));

    return $user;
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @param  array<string, string>  $names  имена таблицы и колонок в источнике
 */
function liveSource(array $rows, string $dateType = 'datetime', string $now = '2026-11-17 14:30:00', array $names = []): object
{
    $names = array_merge([
        'table' => 'Document_SalesLines', 'date' => 'Period', 'sku' => 'Code', 'name' => 'Description',
        'warehouse' => 'Warehouse', 'document' => 'Document_Number', 'quantity' => 'Quantity', 'amount' => 'Amount',
    ], $names);

    $fake = new class implements DescribesColumnTypes, StreamsExchangeRows
    {
        public ?PDO $pdo = null;

        /** @var list<string> */
        public array $queries = [];

        public string $now = '';

        public ?Throwable $failure = null;

        /** @var array<string, string> */
        public array $types = [];

        public ReadOnlyQueryGuard $guard;

        public function columnTypes(OneCSetting $settings, string $table): array
        {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            return $this->types;
        }

        public function select(OneCSetting $settings, string $sql): array
        {
            $this->queries[] = $sql;

            if ($this->failure !== null) {
                throw $this->failure;
            }

            // Тот же сторож, что и у настоящего источника: только чтение.
            $this->guard->assertReadOnly($sql);

            if (str_contains($sql, 'NOW()')) {
                return [['server_now' => $this->now, 'server_today' => substr($this->now, 0, 10)]];
            }

            return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        }

        public function stream(OneCSetting $settings, string $sql, int $batch = 50000): Generator
        {
            yield from [];
        }
    };

    $fake->guard = app(ReadOnlyQueryGuard::class);
    $fake->now = $now;
    $fake->types = [
        strtolower($names['date']) => $dateType,
        strtolower($names['sku']) => 'varchar',
        strtolower($names['quantity']) => 'decimal',
        strtolower($names['amount']) => 'decimal',
    ];

    $pdo = new PDO('sqlite::memory:');
    $pdo->exec(sprintf(
        'CREATE TABLE `%s` (`%s` TEXT, `%s` TEXT, `%s` TEXT, `%s` TEXT, `%s` TEXT, `%s` REAL, `%s` REAL)',
        $names['table'], $names['date'], $names['sku'], $names['name'], $names['warehouse'], $names['document'], $names['quantity'], $names['amount'],
    ));
    $insert = $pdo->prepare(sprintf('INSERT INTO `%s` VALUES (?, ?, ?, ?, ?, ?, ?)', $names['table']));

    foreach ($rows as $row) {
        $insert->execute([$row[0], $row[1], $row[2], $row[3], $row[4], $row[5], $row[6]]);
    }

    $fake->pdo = $pdo;

    app()->instance(StreamsExchangeRows::class, $fake);
    app()->instance(DescribesColumnTypes::class, $fake);

    return $fake;
}

function liveSetting(array $overrides = []): OneCSetting
{
    return OneCSetting::create(array_merge([
        'base_url' => 'http://localhost/1c/hs',
        'test_method' => 'GET',
        'verify_ssl' => true,
        'sql_driver' => 'mysql',
        'mysql_host' => '10.0.0.5',
        'mysql_port' => 3306,
        'mysql_database' => 'trade',
        'mysql_username' => 'reader',
        'mysql_password' => 'Live-Secret-1',
        'currency' => 'TJS',
        'is_active' => true,
    ], $overrides));
}

/** @return list<array<int, mixed>> строки: время, артикул, товар, склад, документ, количество, сумма */
function liveHourRows(): array
{
    return [
        ['2026-11-17 14:20:00', 'SKU-A', 'Молоко', 'Склад 1', 'D1', 2, 200],
        ['2026-11-17 14:20:00', 'SKU-B', 'Хлеб', 'Склад 1', 'D1', 1, 50],
        ['2026-11-17 14:05:00', 'SKU-A', 'Молоко', 'Склад 2', 'D2', 3, 300],
        ['2026-11-17 13:45:00', 'SKU-C', 'Сыр', 'Склад 2', 'D3', 10, 1000],
        // Ровно на границе окна: входит.
        ['2026-11-17 13:30:00', 'SKU-B', 'Хлеб', 'Склад 1', 'D4', 4, 200],
        // Вне окна: на секунду раньше, из будущего, вчера.
        ['2026-11-17 13:29:59', 'SKU-A', 'Молоко', 'Склад 1', 'D5', 100, 99999],
        ['2026-11-17 14:30:01', 'SKU-A', 'Молоко', 'Склад 1', 'D6', 100, 99999],
        ['2026-11-16 14:10:00', 'SKU-A', 'Молоко', 'Склад 1', 'D7', 100, 99999],
    ];
}

beforeEach(function () {
    Cache::flush();
});

// ------------------------------------------------------------- окно часа

test('a datetime column gives the hour window with correct totals and tops', function () {
    $source = liveSource(liveHourRows());
    liveSetting();

    $result = app(LiveSalesWindow::class)->read();

    expect($result['state'])->toBe('ok')
        ->and($result['as_of'])->toBe('2026-11-17 14:30:00')
        ->and($result['window'])->toBe(['from' => '2026-11-17 13:30:00', 'to' => '2026-11-17 14:30:00'])
        ->and($result['currency'])->toBe('сомони')
        ->and($result['kpi'])->toBe(['documents' => 4, 'lines' => 5, 'units' => 20.0, 'revenue' => 1750.0]);

    expect($result['top_products'])->toBe([
        ['sku' => 'SKU-C', 'name' => 'Сыр', 'units' => 10.0, 'revenue' => 1000.0],
        ['sku' => 'SKU-A', 'name' => 'Молоко', 'units' => 5.0, 'revenue' => 500.0],
        ['sku' => 'SKU-B', 'name' => 'Хлеб', 'units' => 5.0, 'revenue' => 250.0],
    ]);

    expect($result['top_warehouses'])->toBe([
        ['name' => 'Склад 2', 'units' => 13.0, 'revenue' => 1300.0],
        ['name' => 'Склад 1', 'units' => 7.0, 'revenue' => 450.0],
    ]);

    expect($result['lines'])->toHaveCount(5)
        ->and($result['lines'][0]['at'])->toBe('2026-11-17 14:20:00')
        ->and($result['lines'][4])->toBe(['at' => '2026-11-17 13:30:00', 'document' => 'D4', 'product' => 'Хлеб', 'warehouse' => 'Склад 1', 'quantity' => 4.0, 'amount' => 200.0])
        ->and($source->queries)->not->toBeEmpty();
});

test('the clock is the database server clock and not the application clock', function () {
    liveSource(liveHourRows(), 'datetime', '2026-11-17 14:30:00');
    liveSetting();
    config(['app.timezone' => 'Pacific/Auckland']);
    Carbon::setTestNow('2030-01-01 03:00:00');

    $result = app(LiveSalesWindow::class)->read();

    Carbon::setTestNow();

    expect($result['as_of'])->toBe('2026-11-17 14:30:00')
        ->and($result['window']['from'])->toBe('2026-11-17 13:30:00')
        ->and($result['state'])->toBe('ok');
});

test('timestamp columns count as having a time', function (string $type) {
    liveSource(liveHourRows(), $type);
    liveSetting();

    expect(app(LiveSalesWindow::class)->read()['state'])->toBe('ok');
})->with(['timestamp', 'datetime']);

test('an hour without sales is shown as zeros and not as an empty frame', function () {
    liveSource([['2026-11-17 09:00:00', 'SKU-A', 'Молоко', 'Склад 1', 'D1', 2, 200]]);
    liveSetting();

    $result = app(LiveSalesWindow::class)->read();

    expect($result['state'])->toBe('empty')
        ->and($result['message'])->toBe('За последний час продаж не было.')
        ->and($result['kpi'])->toBe(['documents' => 0, 'lines' => 0, 'units' => 0.0, 'revenue' => 0.0])
        ->and($result['top_products'])->toBe([])
        ->and($result['lines'])->toBe([])
        ->and($result['window'])->toBe(['from' => '2026-11-17 13:30:00', 'to' => '2026-11-17 14:30:00']);
});

test('the last lines are limited to ten and the tops to five', function () {
    $rows = [];

    for ($i = 1; $i <= 12; $i++) {
        $rows[] = [sprintf('2026-11-17 14:%02d:00', $i), "SKU-$i", "Товар $i", "Склад $i", "D$i", 1, $i * 10];
    }

    liveSource($rows);
    liveSetting();

    $result = app(LiveSalesWindow::class)->read();

    expect($result['kpi']['lines'])->toBe(12)
        ->and($result['lines'])->toHaveCount(10)
        ->and($result['top_products'])->toHaveCount(5)
        ->and($result['top_warehouses'])->toHaveCount(5)
        ->and($result['top_products'][0]['sku'])->toBe('SKU-12');
});

// ------------------------------------------------------------- только дата

test('a date only column never invents an hour and falls back to today', function () {
    liveSource([
        ['2026-11-17', 'SKU-A', 'Молоко', 'Склад 1', 'D1', 2, 200],
        ['2026-11-17', 'SKU-B', 'Хлеб', 'Склад 2', 'D2', 3, 90],
        ['2026-11-16', 'SKU-A', 'Молоко', 'Склад 1', 'D3', 50, 5000],
    ], 'date');
    liveSetting();

    $result = app(LiveSalesWindow::class)->read();

    expect($result['state'])->toBe('no_time')
        ->and($result['message'])->toBe('В источнике у продаж нет времени (только дата), поэтому точный «последний час» посчитать нельзя. Ниже — данные за сегодня (17.11.2026).')
        ->and($result)->not->toHaveKey('window')
        ->and($result)->not->toHaveKey('kpi')
        ->and($result['today']['date'])->toBe('2026-11-17')
        ->and($result['today']['has_sales'])->toBeTrue()
        ->and($result['today']['kpi'])->toBe(['documents' => 2, 'lines' => 2, 'units' => 5.0, 'revenue' => 290.0])
        ->and($result['today']['top_products'][0]['sku'])->toBe('SKU-A')
        ->and($result['today']['top_warehouses'][0]['name'])->toBe('Склад 1')
        ->and($result['today']['lines'])->toHaveCount(2)
        ->and($result['today']['lines'][0]['at'])->toBe('2026-11-17');
});

test('a date only source with no sales today says so', function () {
    liveSource([['2026-11-15', 'SKU-A', 'Молоко', 'Склад 1', 'D1', 2, 200]], 'date');
    liveSetting();

    $result = app(LiveSalesWindow::class)->read();

    expect($result['state'])->toBe('no_time')
        ->and($result['today']['has_sales'])->toBeFalse()
        ->and($result['today']['kpi']['lines'])->toBe(0)
        ->and($result['today']['lines'])->toBe([]);
});

// ------------------------------------------------------ состояния без данных

test('a missing connection or an http source is reported honestly', function () {
    liveSource([]);

    expect(app(LiveSalesWindow::class)->read()['state'])->toBe('not_configured');

    liveSetting(['mysql_host' => null, 'mysql_database' => null]);
    $http = app(LiveSalesWindow::class)->read();

    expect($http['state'])->toBe('unsupported')
        ->and($http['message'])->toContain('SQL-подключения');
});

test('other sql engines are unsupported for now', function (string $driver) {
    $source = liveSource([]);
    liveSetting(['sql_driver' => $driver]);

    $result = app(LiveSalesWindow::class)->read();

    expect($result['state'])->toBe('unsupported')
        ->and($result['message'])->toContain('MySQL')
        ->and($source->queries)->toBeEmpty();
})->with(['pgsql', 'sqlsrv']);

test('an unavailable source is reported without technical text', function () {
    $source = liveSource(liveHourRows());
    $source->failure = new RuntimeException('SQLSTATE[HY000] [2002] connect to 10.1.2.3:3306 failed, user=reader, C:\\secret\\path.php');
    liveSetting();

    $result = app(LiveSalesWindow::class)->read();

    expect($result['state'])->toBe('unavailable')
        ->and(json_encode($result, JSON_UNESCAPED_UNICODE))->not->toContain('10.1.2.3')->not->toContain('SQLSTATE')->not->toContain('secret')->not->toContain('reader')->not->toContain('Live-Secret-1');
});

test('a missing sales table or date column is reported as unavailable', function () {
    $source = liveSource(liveHourRows());
    $source->types = [];
    liveSetting();

    expect(app(LiveSalesWindow::class)->read()['state'])->toBe('unavailable');
});

// ------------------------------------------------- соответствие и безопасность

test('table and column names come from the exchange mapping', function () {
    liveSource(liveHourRows(), 'datetime', '2026-11-17 14:30:00', [
        'table' => 'Sales2', 'date' => 'Dt', 'sku' => 'Art', 'name' => 'Title', 'warehouse' => 'Wh', 'document' => 'DocNo', 'quantity' => 'Qty', 'amount' => 'Sum1',
    ]);
    liveSetting();
    config([
        'one-c-exchange.sales.table' => 'Sales2',
        'one-c-exchange.sales.columns.date' => 'Dt',
        'one-c-exchange.sales.columns.sku' => 'Art',
        'one-c-exchange.sales.columns.product_name' => 'Title',
        'one-c-exchange.sales.columns.warehouse' => 'Wh',
        'one-c-exchange.sales.columns.document_id' => 'DocNo',
        'one-c-exchange.sales.columns.quantity' => 'Qty',
        'one-c-exchange.sales.columns.revenue' => 'Sum1',
    ]);

    $result = app(LiveSalesWindow::class)->read();

    expect($result['state'])->toBe('ok')->and($result['kpi']['revenue'])->toBe(1750.0);
});

test('every query is a read only select with a limit and no foreign values', function () {
    $source = liveSource(liveHourRows());
    liveSetting();
    app(LiveSalesWindow::class)->read();

    $guard = app(ReadOnlyQueryGuard::class);

    expect($source->queries)->toHaveCount(5);

    foreach ($source->queries as $sql) {
        $guard->assertReadOnly($sql);

        expect($sql)->toStartWith('SELECT')
            ->and($sql)->toMatch('/\bLIMIT \d+$/')
            ->and($sql)->not->toContain(';')
            ->and(preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|GRANT)\b/i', $sql))->toBe(0);
    }

    // Окно в запросе — литералы, которые вернул сам сервер базы.
    expect(implode("\n", $source->queries))->toContain("'2026-11-17 13:30:00'")->toContain("'2026-11-17 14:30:00'");
});

test('an unsafe name in the mapping is refused before any sales query', function () {
    $source = liveSource(liveHourRows());
    liveSetting();
    config(['one-c-exchange.sales.table' => 'Sales`; DROP TABLE x; --']);

    $result = app(LiveSalesWindow::class)->read();

    expect($result['state'])->toBe('unavailable')->and($source->queries)->toBeEmpty();
});

test('a malformed clock answer from the server is not used in a query', function () {
    $source = liveSource(liveHourRows(), 'datetime', "2026-11-17' OR '1'='1");
    liveSetting();

    expect(app(LiveSalesWindow::class)->read()['state'])->toBe('unavailable')
        ->and(count($source->queries))->toBe(1);
});

// ---------------------------------------------------------------- маршрут

test('the live hour route is for admins only and answers json without secrets', function () {
    liveSource(liveHourRows());
    liveSetting();

    foreach (['marketer', 'financial-analyst', 'category-manager', 'client'] as $role) {
        $this->actingAs(liveUser($role))->getJson(route('one-c.live-hour'))->assertForbidden();
    }

    $response = $this->actingAs(liveUser('admin'))
        ->getJson(route('one-c.live-hour'))
        ->assertOk()
        ->assertJsonPath('state', 'ok')
        ->assertJsonPath('kpi.lines', 5)
        ->assertJsonPath('kpi.documents', 4);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->not->toContain('Live-Secret-1')->not->toContain('10.0.0.5')->not->toContain('mysql_password');
});

test('a guest cannot read the live hour', function () {
    $this->getJson(route('one-c.live-hour'))->assertUnauthorized();
});

test('the live hour is not cached', function () {
    $source = liveSource(liveHourRows());
    liveSetting();
    $admin = liveUser('admin');

    $this->actingAs($admin)->getJson(route('one-c.live-hour'))->assertOk();
    $first = count($source->queries);
    $this->actingAs($admin)->getJson(route('one-c.live-hour'))->assertOk();

    expect(count($source->queries))->toBe($first * 2);
});

test('the live hour is throttled to six a minute per admin', function () {
    liveSource(liveHourRows());
    liveSetting();
    $admin = liveUser('admin');

    for ($i = 0; $i < 6; $i++) {
        $this->actingAs($admin)->getJson(route('one-c.live-hour'))->assertOk();
    }

    $this->actingAs($admin)->getJson(route('one-c.live-hour'))->assertStatus(429);

    // У другого администратора счётчик свой.
    $this->actingAs(liveUser('admin'))->getJson(route('one-c.live-hour'))->assertOk();
});

// ----------------------------------------------------- как обновляется витрина

function liveWarehouse(?string $loadedAt = null): void
{
    $warehouse = test()->createMock(ClickHouseService::class);
    $warehouse->method('readQuery')->willReturnCallback(
        fn (string $query): array => str_contains($query, 'etl_runs') && $loadedAt !== null
            ? [['finished_at' => $loadedAt, 'source_base_url' => 'mysql://10.0.0.5:3306/trade', 'sales_rows' => 5]]
            : [],
    );
    app()->instance(ClickHouseService::class, $warehouse);
}

function liveRefreshStatus(): array
{
    return test()->actingAs(liveUser('admin'))->getJson(route('one-c.sync-status'))->assertOk()->json('refresh');
}

test('the refresh block reports a healthy schedule', function () {
    Carbon::setTestNow('2026-11-17 12:03:20');
    liveWarehouse();
    config(['one-c.auto_refresh' => true, 'one-c.refresh_days' => 3]);
    Cache::put(MartRefresher::LAST_KEY, ['state' => 'done', 'message' => 'перечитаны продажи с 2026-11-15', 'at' => now()->subMinutes(3)->toIso8601String()], 600);

    $refresh = liveRefreshStatus();

    expect($refresh['enabled'])->toBeTrue()
        ->and($refresh['days'])->toBe(3)
        ->and($refresh['interval_minutes'])->toBe(5)
        ->and($refresh['stale'])->toBeFalse()
        ->and($refresh['last']['state'])->toBe('done')
        ->and($refresh['last_success_at'])->not->toBeNull()
        ->and(Carbon::parse($refresh['next_expected_at'])->format('H:i:s'))->toBe('12:05:00');

    Carbon::setTestNow();
});

test('the refresh block warns when the last success is older than fifteen minutes', function () {
    Carbon::setTestNow('2026-11-17 12:03:20');
    liveWarehouse();
    config(['one-c.auto_refresh' => true]);
    Cache::put(MartRefresher::LAST_KEY, ['state' => 'done', 'message' => 'x', 'at' => now()->subMinutes(16)->toIso8601String()], 600);

    expect(liveRefreshStatus()['stale'])->toBeTrue();

    Cache::put(MartRefresher::LAST_KEY, ['state' => 'done', 'message' => 'x', 'at' => now()->subMinutes(14)->toIso8601String()], 600);
    expect(liveRefreshStatus()['stale'])->toBeFalse();

    Carbon::setTestNow();
});

test('a failed last run is not counted as success', function () {
    Carbon::setTestNow('2026-11-17 12:03:20');
    liveWarehouse('2026-11-17 11:00:00');
    config(['one-c.auto_refresh' => true]);
    Cache::put(MartRefresher::LAST_KEY, ['state' => 'failed', 'message' => 'ошибка', 'at' => now()->subMinutes(2)->toIso8601String()], 600);

    $refresh = liveRefreshStatus();

    expect($refresh['last']['state'])->toBe('failed')
        ->and($refresh['last_success_at'])->toBeNull()
        ->and($refresh['stale'])->toBeTrue();

    Carbon::setTestNow();
});

test('with no runs at all the clock starts from the mart load', function () {
    Carbon::setTestNow('2026-11-17 12:03:20');
    config(['one-c.auto_refresh' => true]);

    liveWarehouse('2026-11-17 11:00:00');
    Cache::flush();
    expect(liveRefreshStatus())->toMatchArray(['stale' => true, 'last' => null, 'last_success_at' => null]);

    // Свежезагруженная витрина ещё не успела обновиться: предупреждения нет.
    liveWarehouse('2026-11-17 11:55:00');
    Cache::flush();
    expect(liveRefreshStatus()['stale'])->toBeFalse();

    // Нет и отметки о загрузке — судить не по чему.
    liveWarehouse();
    Cache::flush();
    expect(liveRefreshStatus()['stale'])->toBeFalse();

    Carbon::setTestNow();
});

test('a disabled auto refresh has no schedule and no warning', function () {
    liveWarehouse('2026-11-17 01:00:00');
    config(['one-c.auto_refresh' => false]);
    Cache::put(MartRefresher::LAST_KEY, ['state' => 'done', 'message' => 'x', 'at' => now()->subDay()->toIso8601String()], 600);

    $refresh = liveRefreshStatus();

    expect($refresh['enabled'])->toBeFalse()
        ->and($refresh['next_expected_at'])->toBeNull()
        ->and($refresh['stale'])->toBeFalse();
});

// ---------------------------------------------------------------- страница

test('the panel carries the live hour button the refresh line and the warning text', function () {
    liveWarehouse();

    $page = $this->actingAs(liveUser('admin'))->get(route('one-c.index'))->assertOk();

    foreach (['mart-live', 'mart-live-box', 'mart-live-body', 'mart-live-refresh', 'mart-refresh', 'mart-refresh-line', 'mart-refresh-warning'] as $id) {
        $page->assertSee('id="'.$id.'"', false);
    }

    $page->assertSee('data-live-url="'.route('one-c.live-hour').'"', false)
        ->assertSee('Данные за последний час (из источника)', false)
        ->assertSee('Данные читаются напрямую из базы-источника, минуя витрину.', false)
        ->assertSee('Давно не было успешного обновления. Проверьте расписание, подключение к 1С и журнал загрузки.', false)
        ->assertSee('Продажи обновляются ежедневно в ${r.nightly_at}', false)
        ->assertSee('Остатки обновляются с ${r.stock_from} до ${r.stock_to}', false)
        ->assertSee('Автообновление: включено', false)
        ->assertSee('Автообновление: выключено', false);
});

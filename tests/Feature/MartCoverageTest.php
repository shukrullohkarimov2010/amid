<?php

declare(strict_types=1);

use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\MartCoverage;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;

/**
 * Что лежит в витрине и по какое число.
 *
 * Настоящий ClickHouse в тестах не нужен: витрина подменяется объектом,
 * отвечающим на запросы по их тексту, и считает число обращений.
 */
function coverageUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate($role));

    return $user;
}

/**
 * Подменить ClickHouse. Возвращает счётчик обращений.
 *
 * @param  array<string, mixed>  $data
 */
function coverageWarehouse(array $data = [], ?Throwable $failure = null, ?Throwable $countsFailure = null): object
{
    $data = array_merge([
        'first_date' => '2026-09-17',
        'last_date' => '2026-11-15',
        'sales_rows' => 323259,
        'balance_date' => '2026-11-16',
        'stock_rows' => 42000,
        'nomenclature_rows' => 1505,
        'stores_rows' => 38,
        'finished_at' => '2026-11-16 03:12:45',
        'source_base_url' => 'http://server/1c/hs',
    ], $data);

    $counter = new class
    {
        public int $queries = 0;
    };

    $warehouse = test()->createMock(ClickHouseService::class);
    $warehouse->method('readQuery')->willReturnCallback(
        function (string $query) use ($data, $failure, $countsFailure, $counter): array {
            $counter->queries++;

            if ($failure !== null) {
                throw $failure;
            }

            return match (true) {
                str_contains($query, 'min(date)') => [[
                    'first_date' => $data['first_date'], 'last_date' => $data['last_date'], 'rows' => $data['sales_rows'],
                ]],
                str_starts_with($query, 'SHOW TABLES') => isset($data['report_counts']) ? [['name' => 'retail_sales_reports']] : [],
                str_contains($query, 'max(updated_at)') => [['updated_at' => '2026-11-16 03:00:00']],
                str_contains($query, 'max(period)') => [['balance_date' => $data['balance_date']]],
                str_contains($query, 'stock_rows') => $countsFailure !== null
                    ? throw $countsFailure
                    : [[
                        ...($data['report_counts'] ?? []),
                        'stock_rows' => $data['stock_rows'],
                        'nomenclature_rows' => $data['nomenclature_rows'],
                        'stores_rows' => $data['stores_rows'],
                    ]],
                str_contains($query, 'etl_runs') => [[
                    'finished_at' => $data['finished_at'], 'source_base_url' => $data['source_base_url'], 'sales_rows' => 1,
                ]],
                default => [],
            };
        },
    );

    app()->instance(ClickHouseService::class, $warehouse);

    $health = test()->createMock(ClickHouseHealthCheck::class);
    $health->method('isAvailable')->willReturn(true);
    app()->instance(ClickHouseHealthCheck::class, $health);

    return $counter;
}

beforeEach(function () {
    Cache::flush();
    Carbon::setTestNow('2026-11-17 12:00:00');
    config(['services.one_c.base_url' => 'http://server/1c/hs']);
});

afterEach(function () {
    Carbon::setTestNow();
});

// ------------------------------------------------------------ состояния

test('the panel separates early reports from receipts and warns about a partial transition day', function () {
    coverageWarehouse(['first_date' => '2025-04-30', 'report_counts' => [
        'report_first' => '2025-01-01', 'report_last' => '2025-04-29', 'report_days' => 119, 'report_rows' => 19027,
        'first_check_stores' => 6, 'first_report_stores' => 10,
    ]]);
    $coverage = app(MartCoverage::class)->describe(true);
    expect($coverage['sales']['first_date'])->toBe('2025-04-30')
        ->and($coverage['retail_reports'])->toMatchArray(['first_date' => '2025-01-01', 'last_date' => '2025-04-29', 'rows' => 19027, 'days' => 119, 'first_check_stores' => 6, 'first_report_stores' => 10]);
});

test('a fresh mart reports the period and the lag', function () {
    coverageWarehouse();

    $coverage = app(MartCoverage::class)->describe();

    expect($coverage['state'])->toBe('fresh')
        ->and($coverage['has_data'])->toBeTrue()
        ->and($coverage['sales'])->toBe(['first_date' => '2026-09-17', 'last_date' => '2026-11-15', 'rows' => 323259, 'lag_days' => 2])
        ->and($coverage['stock'])->toBe(['balance_date' => '2026-11-16', 'rows' => 42000])
        ->and($coverage['nomenclature_rows'])->toBe(1505)
        ->and($coverage['stores_rows'])->toBe(38)
        ->and($coverage['loaded_at'])->toBe('2026-11-16 08:12:45')
        ->and($coverage['checked_at'])->toBeString();
});

test('the threshold between fresh and stale is two days of lag', function (string $lastDate, string $state, int $lag) {
    coverageWarehouse(['last_date' => $lastDate]);

    $coverage = app(MartCoverage::class)->describe();

    expect($coverage['state'])->toBe($state)->and($coverage['sales']['lag_days'])->toBe($lag);
})->with([
    'сегодня' => ['2026-11-17', 'fresh', 0],
    'два дня' => ['2026-11-15', 'fresh', 2],
    'три дня' => ['2026-11-14', 'stale', 3],
]);

test('an old mart is stale', function () {
    coverageWarehouse(['last_date' => '2026-10-12']);

    $coverage = app(MartCoverage::class)->describe();

    expect($coverage['state'])->toBe('stale')
        ->and($coverage['has_data'])->toBeTrue()
        ->and($coverage['sales']['lag_days'])->toBe(36);
});

test('empty tables mean an empty mart', function () {
    coverageWarehouse([
        'first_date' => '1970-01-01', 'last_date' => '1970-01-01', 'sales_rows' => 0, 'balance_date' => '1970-01-01',
        'stock_rows' => 0, 'nomenclature_rows' => 0, 'stores_rows' => 0,
    ]);

    $coverage = app(MartCoverage::class)->describe();

    expect($coverage['state'])->toBe('empty')
        ->and($coverage['has_data'])->toBeFalse()
        ->and($coverage['sales']['last_date'])->toBeNull()
        ->and($coverage['sales']['first_date'])->toBeNull()
        ->and($coverage['stock']['balance_date'])->toBeNull()
        ->and($coverage['sales']['rows'])->toBe(0);
});

test('an unavailable warehouse is reported as such without throwing', function () {
    coverageWarehouse(failure: DataSourceUnavailableException::clickHouse());

    $coverage = app(MartCoverage::class)->describe();

    expect($coverage['state'])->toBe('unavailable')
        ->and($coverage['has_data'])->toBeFalse()
        ->and($coverage['sales']['last_date'])->toBeNull()
        ->and($coverage['stores_rows'])->toBeNull();
});

test('any unexpected failure becomes unavailable and its text is not exposed', function () {
    coverageWarehouse(failure: new RuntimeException('secret host 10.1.2.3 SQLSTATE[08006]'));

    $coverage = app(MartCoverage::class)->describe();

    expect($coverage['state'])->toBe('unavailable')
        ->and(json_encode($coverage))->not->toContain('10.1.2.3')->not->toContain('SQLSTATE');
});

test('data without a last sale date is unknown', function () {
    coverageWarehouse(['first_date' => '1970-01-01', 'last_date' => '1970-01-01', 'sales_rows' => 0, 'stock_rows' => 500]);

    $coverage = app(MartCoverage::class)->describe();

    expect($coverage['state'])->toBe('unknown')->and($coverage['has_data'])->toBeTrue();
});

test('a failing count query does not hide the sales period', function () {
    coverageWarehouse(countsFailure: new RuntimeException('boom'));

    $coverage = app(MartCoverage::class)->describe();

    expect($coverage['state'])->toBe('fresh')
        ->and($coverage['sales']['rows'])->toBe(323259)
        ->and($coverage['stock']['rows'])->toBeNull()
        ->and($coverage['nomenclature_rows'])->toBeNull()
        ->and($coverage['stores_rows'])->toBeNull();
});

// ------------------------------------------------------------------ кэш

test('the answer is cached for a short time and can be refreshed', function () {
    $queries = coverageWarehouse();
    $service = app(MartCoverage::class);

    $service->describe();
    $afterFirst = $queries->queries;
    $service->describe();
    $service->describe();

    expect($queries->queries)->toBe($afterFirst)
        ->and($service->cached())->not->toBeNull();

    $service->describe(fresh: true);
    expect($queries->queries)->toBeGreaterThan($afterFirst);

    $this->travel(100)->seconds();
    expect($service->cached())->toBeNull();
});

test('the measure does not use the shared freshness cache', function () {
    $queries = coverageWarehouse();
    $probe = app(DataFreshnessProbe::class);

    $probe->probe();
    $afterProbe = $queries->queries;
    $probe->probe();
    expect($queries->queries)->toBe($afterProbe);

    $probe->measureNow();
    expect($queries->queries)->toBeGreaterThan($afterProbe);
});

test('the number of queries stays small', function () {
    $queries = coverageWarehouse();

    app(MartCoverage::class)->describe();

    // продажи, обновление остатков, дата остатков, загружены ли отчёты розницы, счётчики, отметка о загрузке
    expect($queries->queries)->toBeLessThanOrEqual(6);
});

// ----------------------------------------------------------- sync-status

test('the admin sees coverage in the sync status', function () {
    coverageWarehouse();

    $this->actingAs(coverageUser('admin'))
        ->getJson(route('one-c.sync-status'))
        ->assertOk()
        ->assertJsonPath('coverage.state', 'fresh')
        ->assertJsonPath('coverage.has_data', true)
        ->assertJsonPath('coverage.sales.first_date', '2026-09-17')
        ->assertJsonPath('coverage.sales.last_date', '2026-11-15')
        ->assertJsonPath('coverage.sales.rows', 323259)
        ->assertJsonPath('coverage.sales.lag_days', 2)
        ->assertJsonPath('coverage.stock.balance_date', '2026-11-16')
        ->assertJsonPath('coverage.nomenclature_rows', 1505)
        ->assertJsonPath('coverage.stores_rows', 38)
        ->assertJsonPath('coverage.loaded_at', '2026-11-16 08:12:45');
});

test('the sync status for an unavailable warehouse carries no technical text', function () {
    coverageWarehouse(failure: new RuntimeException('connect to 10.1.2.3:8123 refused, user=default'));

    $response = $this->actingAs(coverageUser('admin'))
        ->getJson(route('one-c.sync-status'))
        ->assertOk()
        ->assertJsonPath('coverage.state', 'unavailable');

    expect($response->getContent())->not->toContain('10.1.2.3')->not->toContain('8123')->not->toContain('default');
});

test('only an admin may read the sync status', function () {
    coverageWarehouse();

    foreach (['marketer', 'financial-analyst', 'category-manager', 'client'] as $role) {
        $this->actingAs(coverageUser($role))->getJson(route('one-c.sync-status'))->assertForbidden();
    }

    auth()->logout();
    $this->getJson(route('one-c.sync-status'))->assertUnauthorized();
});

// ------------------------------------------------------------ data_until

test('other roles get only the date of the last sale', function () {
    coverageWarehouse(['last_date' => '2026-11-16']);

    foreach (['marketer', 'client', 'admin'] as $role) {
        $response = $this->actingAs(coverageUser($role))
            ->getJson(route('chat.source-status'))
            ->assertOk()
            ->assertExactJson(['state' => 'ready', 'data_until' => '2026-11-16']);

        expect($response->getContent())->not->toContain('323259')->not->toContain('coverage')->not->toContain('rows');
    }
});

test('data_until comes with the stale notice too', function () {
    coverageWarehouse(['last_date' => '2026-10-12']);

    $this->actingAs(coverageUser('marketer'))
        ->getJson(route('chat.source-status'))
        ->assertOk()
        ->assertJsonPath('state', 'stale')
        ->assertJsonPath('data_until', '2026-10-12');
});

test('there is no data_until when the mart is empty or unavailable', function () {
    coverageWarehouse(['first_date' => '1970-01-01', 'last_date' => '1970-01-01', 'sales_rows' => 0]);

    $this->actingAs(coverageUser('marketer'))
        ->getJson(route('chat.source-status'))
        ->assertOk()
        ->assertJsonMissingPath('data_until');

    Cache::flush();
    coverageWarehouse(failure: new RuntimeException('down'));
    $health = test()->createMock(ClickHouseHealthCheck::class);
    $health->method('isAvailable')->willReturn(false);
    app()->instance(ClickHouseHealthCheck::class, $health);

    $this->actingAs(coverageUser('marketer'))
        ->getJson(route('chat.source-status'))
        ->assertOk()
        ->assertJsonPath('state', 'unavailable')
        ->assertJsonMissingPath('data_until');
});

test('data_until never throws when the probe fails', function () {
    coverageWarehouse(failure: new RuntimeException('down'));

    expect(app(MartCoverage::class)->dataUntil())->toBeNull();
});

// -------------------------------------------------------------- страница

test('the first paint of the panel uses the cache and never calls the warehouse', function () {
    $queries = coverageWarehouse();
    $admin = coverageUser('admin');

    $cold = $this->actingAs($admin)->get(route('one-c.index'))->assertOk();
    expect($queries->queries)->toBe(0);
    $cold->assertSee('id="mart-coverage"', false)->assertSee('data-coverage=""', false);

    app(MartCoverage::class)->describe();

    $warm = $this->actingAs($admin)->get(route('one-c.index'))->assertOk();
    $warm->assertSee('&quot;state&quot;:&quot;fresh&quot;', false)
        ->assertSee('&quot;last_date&quot;:&quot;2026-11-15&quot;', false);
});

test('the panel has the places the script fills in', function () {
    coverageWarehouse();

    $page = $this->actingAs(coverageUser('admin'))->get(route('one-c.index'))->assertOk();

    foreach (['mart-coverage', 'mart-cov-headline', 'mart-cov-sales', 'mart-cov-stock', 'mart-cov-products', 'mart-cov-stores', 'mart-cov-loaded', 'mart-state', 'mart-content', 'mart-verified'] as $id) {
        $page->assertSee('id="'.$id.'"', false);
    }

    $page->assertSee('Витрина пуста — данных нет, загрузите данные', false)
        ->assertSee('id="mart-cov-reports"', false)
        // Пока не известно, есть ли отчёты, строка о них скрыта, а не мелькает с прочерком.
        ->assertSee('<tr hidden>', false)
        ->assertSee('Продажи по чекам')
        ->assertSee('Продажи по отчётам розницы')
        ->assertSee('Витрина недоступна (ClickHouse не отвечает)', false)
        ->assertSee('Данные устарели: последняя продажа', false);
});

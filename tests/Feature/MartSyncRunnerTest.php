<?php

declare(strict_types=1);

use App\Models\OneCSetting;
use App\Services\Analytics\MartSync;
use App\Services\Analytics\MartSyncRunner;
use App\Services\Data\ClickHouseService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

/**
 * Кнопка «Загрузить данные» и ночная загрузка: когда история продаж сохраняется, а когда витрина заменяется целиком.
 */
function connectRetailBase(string $driver = 'sqlsrv', string $database = 'BI'): void
{
    OneCSetting::query()->create([
        'base_url' => 'https://one-c.test/hs/exchange', 'odata_url' => 'https://one-c.test/odata/standard.odata',
        'username' => 'x', 'password' => 'y', 'test_path' => '/ping', 'test_method' => 'GET', 'verify_ssl' => true,
        'mysql_host' => 'db.test', 'mysql_port' => 1433, 'mysql_database' => $database, 'sql_driver' => $driver, 'is_active' => true,
    ]);
}

/** @param  list<array<string, mixed>>|null  $sales  ответ о последней продаже; null — витрина ничего не вернула */
function martHolding(?array $sales, string $source = 'sqlsrv://db.test:1433/BI'): void
{
    $warehouse = Mockery::mock(ClickHouseService::class);
    $warehouse->shouldReceive('query')->andReturnUsing(fn (string $sql): array => str_contains($sql, 'etl_runs') ? [['source_base_url' => $source]] : ($sales ?? []));
    $warehouse->shouldReceive('readQuery')->andReturn([['finished_at' => '2026-12-22 02:40:00', 'source_base_url' => $source, 'sales_rows' => 7]]);
    app()->instance(ClickHouseService::class, $warehouse);
}

function expectRetailLoad(array $arguments): void
{
    Artisan::shouldReceive('call')->once()->with('etl:sqlserver-to-clickhouse', $arguments)->andReturn(0);
    Artisan::shouldReceive('output')->andReturn('');
}

it('keeps the sales history when the button reloads the same base', function (): void {
    connectRetailBase();
    martHolding([['latest_sale' => '2026-12-22']]);
    expectRetailLoad(['--preserve-history' => true]);

    app(MartSyncRunner::class)->run();

    expect(app(MartSync::class)->status()['state'])->toBe('done');
});

it('replaces the mart when it is empty, holds another base or a full reload is asked for', function (?string $latest, string $source, bool $replace): void {
    connectRetailBase();
    martHolding([['latest_sale' => $latest]], $source);
    expectRetailLoad([]);

    app(MartSyncRunner::class)->run(replace: $replace);

    expect(app(MartSync::class)->status()['state'])->toBe('done');
})->with([
    'витрина пуста' => [null, 'sqlsrv://db.test:1433/BI', false],
    'другая база' => ['2026-12-22', 'sqlsrv://old.test:1433/BI', false],
    'просят заменить' => ['2026-12-22', 'sqlsrv://db.test:1433/BI', true],
]);

it('loads nothing when the mart does not say what it holds', function (): void {
    connectRetailBase();
    martHolding(null);
    Artisan::shouldReceive('call')->never();

    app(MartSyncRunner::class)->run();

    expect(app(MartSync::class)->status()['state'])->toBe('failed');
});

it('always keeps history at night and leaves other databases to their own schedule', function (): void {
    connectRetailBase('mysql', 'trade');
    martHolding([['latest_sale' => '2026-12-22']]);
    Artisan::shouldReceive('call')->never();
    app(MartSyncRunner::class)->run(nightly: true);

    OneCSetting::query()->update(['is_active' => false]);
    connectRetailBase();
    // Чужую базу ночью отклоняет сама выгрузка: заменить историю без человека нельзя.
    martHolding([['latest_sale' => '2026-12-22']], 'sqlsrv://old.test:1433/BI');
    expectRetailLoad(['--preserve-history' => true]);
    app(MartSyncRunner::class)->run(nightly: true);
});

it('passes the wish to replace everything from the command line', function (): void {
    connectRetailBase();
    martHolding([['latest_sale' => '2026-12-22']]);
    $runner = Mockery::mock(MartSyncRunner::class);
    $runner->shouldReceive('run')->once()->with(null, false, true);
    app()->instance(MartSyncRunner::class, $runner);

    $this->artisan('mart:sync', ['--full' => true]);
});

it('keeps history in the nightly sales load and leaves the documents off until a time is set', function (): void {
    $commands = fn (): array => collect(app(Schedule::class)->events())->map(fn (Event $event): string => (string) $event->command)->all();

    expect(implode("\n", $commands()))->toContain('mart:sync --preserve-history')->not->toContain('etl:sqlserver-supply')->not->toContain('etl:sqlserver-extras');

    foreach (['04:30' => 2, 'утром' => 0] as $time => $expected) {
        config(['one-c.sqlserver.documents_at' => (string) $time]);
        app()->forgetInstance(Schedule::class);
        app()->instance(Schedule::class, $schedule = new Schedule);
        Illuminate\Support\Facades\Schedule::clearResolvedInstances();
        require base_path('routes/console.php');

        $documents = array_values(array_filter($schedule->events(), fn (Event $event): bool => preg_match('/etl:sqlserver-(supply|extras)/', (string) $event->command) === 1));

        expect($documents)->toHaveCount($expected);

        foreach ($documents as $event) {
            expect((string) $event->command)->toContain('--preserve-history')->and($event->expression)->toBe('30 4 * * *');
        }
    }
});

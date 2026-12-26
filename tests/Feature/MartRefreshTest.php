<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\RefreshMart;
use App\Models\OneCSetting;
use App\Services\Analytics\ConnectedSource;
use App\Services\Analytics\MartOrigin;
use App\Services\Analytics\MartRefresher;
use App\Services\Analytics\MartRefreshStatus;
use App\Services\Analytics\MartSync;
use App\Services\Data\ClickHouseService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

/**
 * Автообновление витрины: свежие данные подключённой базы каждые пять минут.
 *
 * Обновление ничего не пишет там, где могло бы навредить: поверх полной
 * загрузки, в витрину другой базы, в витрину без отметки происхождения.
 * Каждый такой отказ проверяется отдельно — молчаливое обновление «не туда»
 * хуже отсутствия обновления.
 */
class MartRefreshTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'mysql://db.test:3306/trade';

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $calls = [];

    public int $exitCode = 0;

    public ?\Throwable $throws = null;

    /** @var array<string, mixed> */
    public array $seenDuringEtl = [];

    private function connectMysql(): void
    {
        OneCSetting::query()->create([
            'base_url' => 'https://one-c.test/hs/exchange', 'odata_url' => 'https://one-c.test/odata/standard.odata',
            'username' => 'x', 'password' => 'y', 'test_path' => '/ping', 'test_method' => 'GET', 'verify_ssl' => true,
            'mysql_host' => 'db.test', 'mysql_port' => 3306, 'mysql_database' => 'trade', 'sql_driver' => 'mysql',
            'is_active' => true,
        ]);
    }

    private function connectSqlServer(): void
    {
        OneCSetting::query()->create([
            'base_url' => 'https://one-c.test/hs/exchange', 'odata_url' => 'https://one-c.test/odata/standard.odata',
            'username' => 'x', 'password' => 'y', 'test_path' => '/ping', 'test_method' => 'GET', 'verify_ssl' => true,
            'mysql_host' => 'db.test', 'mysql_port' => 1433, 'mysql_database' => 'BI', 'sql_driver' => 'sqlsrv',
            'is_active' => true,
        ]);
    }

    private function connectHttp(): void
    {
        OneCSetting::query()->create([
            'base_url' => 'https://one-c.test/hs/exchange', 'odata_url' => 'https://one-c.test/odata/standard.odata',
            'username' => 'x', 'password' => 'y', 'test_path' => '/ping', 'test_method' => 'GET', 'verify_ssl' => true,
            'is_active' => true,
        ]);
    }

    /**
     * Витрина с заданным происхождением и последним днём продаж.
     *
     * @param  string|null  $origin  адрес источника в отметке; null — отметки нет
     */
    private function refresher(?string $origin = self::ORIGIN, string $lastDate = '2026-08-20', int $salesRows = 5000): MartRefresher
    {
        $test = $this;

        $warehouse = new class($origin, $lastDate, $salesRows) extends ClickHouseService
        {
            public function __construct(private readonly ?string $origin, private readonly string $lastDate, private readonly int $salesRows) {}

            public function readQuery(string $query): array
            {
                if (str_contains($query, 'etl_runs')) {
                    return $this->origin === null ? [] : [['finished_at' => '2026-08-20 10:00:00', 'source_base_url' => $this->origin, 'sales_rows' => 100]];
                }

                return [['last_date' => $this->lastDate, 'n' => $this->salesRows]];
            }
        };

        $this->app->instance(ClickHouseService::class, $warehouse);
        $this->app->forgetInstance(MartOrigin::class);
        Cache::forget('analytics:mart-origin');

        return new class(app(MartSync::class), new MartOrigin($warehouse), $warehouse, $test) extends MartRefresher
        {
            public function __construct(MartSync $sync, MartOrigin $origin, ClickHouseService $warehouse, private readonly MartRefreshTest $test)
            {
                parent::__construct($sync, $origin, $warehouse);
            }

            protected function callEtl(string $command, array $arguments): int
            {
                $this->test->calls[] = [$command, $arguments];
                $sync = app(MartSync::class);
                $this->test->seenDuringEtl = ['running_status' => $sync->isRunning(), 'second_begin_allowed' => (new MartSync)->beginQuiet()];

                if ($this->test->throws !== null) {
                    throw $this->test->throws;
                }

                return $this->test->exitCode;
            }
        };
    }

    public function test_it_rereads_the_last_days_from_a_direct_database(): void
    {
        $this->connectMysql();

        $result = $this->refresher()->run(2);

        $this->assertSame('done', $result['state']);
        $this->assertSame('2026-08-19', $result['from'], 'Окно: последний загруженный день и один день до него.');
        $this->assertSame([['etl:mysql-to-clickhouse', ['--only' => 'sales', '--date-from' => '2026-08-19']]], $this->calls);
    }

    public function test_it_rereads_the_last_days_from_the_http_service(): void
    {
        $this->connectHttp();

        $result = $this->refresher('https://one-c.test/hs/exchange')->run(3);

        $this->assertSame('done', $result['state']);
        $this->assertSame([['etl:1c-to-clickhouse', ['--only' => 'sales', '--date-from' => '2026-08-18']]], $this->calls);
    }

    public function test_the_window_comes_from_the_config_by_default(): void
    {
        $this->connectMysql();
        config(['one-c.refresh_days' => 5]);

        $this->refresher()->run();

        $this->assertSame('2026-08-16', $this->calls[0][1]['--date-from']);
    }

    /** Остатки и номенклатура — ReplacingMergeTree без FINAL в запросах: повтор каждые пять минут удвоил бы остатки. */
    public function test_only_sales_are_refreshed_never_stock_or_nomenclature(): void
    {
        $this->connectMysql();
        $this->refresher()->run(2);

        $this->connectHttp();
        $this->refresher('https://one-c.test/hs/exchange')->run(2);

        foreach ($this->calls as [, $arguments]) {
            $this->assertSame('sales', $arguments['--only']);
        }
    }

    public function test_the_chat_is_not_told_that_a_load_is_running(): void
    {
        $this->connectMysql();

        $this->refresher()->run(2);

        $this->assertFalse($this->seenDuringEtl['running_status'], 'Обновление включило «идёт загрузка» — чат стал бы предупреждать каждые пять минут.');
        $this->assertNull(app(MartSync::class)->status());
    }

    public function test_the_lock_is_shared_with_the_full_load(): void
    {
        $this->connectMysql();

        $this->refresher()->run(2);

        $this->assertFalse($this->seenDuringEtl['second_begin_allowed'], 'Во время обновления можно начать второе — и они писали бы в одни партиции.');
        $this->assertTrue(app(MartSync::class)->begin('после'), 'Замок после обновления не отпущен.');
    }

    public function test_it_waits_while_a_full_load_is_running(): void
    {
        $this->connectMysql();
        app(MartSync::class)->begin('полная загрузка');

        $result = $this->refresher()->run(2);

        $this->assertSame('skipped', $result['state']);
        $this->assertSame([], $this->calls, 'Обновление пошло поверх полной загрузки.');
    }

    public function test_it_does_nothing_without_a_connected_base(): void
    {
        $result = $this->refresher()->run(2);

        $this->assertSame('skipped', $result['state']);
        $this->assertStringContainsString('не подключена', $result['message']);
        $this->assertSame([], $this->calls);
    }

    public function test_it_does_nothing_when_auto_refresh_is_off(): void
    {
        $this->connectMysql();
        config(['one-c.auto_refresh' => false]);

        $result = $this->refresher()->run(2);

        $this->assertSame('skipped', $result['state']);
        $this->assertStringContainsString('выключено', $result['message']);
        $this->assertSame([], $this->calls);
    }

    /** Витрина без отметки происхождения — генератор тестовых данных или чужая выгрузка: дописывать к ней нечего. */
    public function test_it_does_not_append_to_a_mart_without_an_origin_mark(): void
    {
        $this->connectMysql();

        $result = $this->refresher(origin: null)->run(2);

        $this->assertSame('skipped', $result['state']);
        $this->assertStringContainsString('отметки происхождения', $result['message']);
        $this->assertSame([], $this->calls);
    }

    public function test_it_does_not_mix_two_bases_in_one_mart(): void
    {
        $this->connectMysql();

        $result = $this->refresher(origin: 'mysql://other.test:3306/old')->run(2);

        $this->assertSame('skipped', $result['state']);
        $this->assertStringContainsString('другой базы', $result['message']);
        $this->assertSame([], $this->calls, 'Свежие строки новой базы легли бы в витрину старой.');
    }

    public function test_it_needs_a_first_full_load_when_the_mart_is_empty(): void
    {
        $this->connectMysql();

        $result = $this->refresher(salesRows: 0)->run(2);

        $this->assertSame('skipped', $result['state']);
        $this->assertStringContainsString('полная загрузка', $result['message']);
        $this->assertSame([], $this->calls);
    }

    public function test_a_failed_load_is_reported_and_the_lock_is_released(): void
    {
        $this->connectMysql();
        $this->exitCode = 1;

        $result = $this->refresher()->run(2);

        $this->assertSame('failed', $result['state']);
        $this->assertSame('failed', MartRefresher::last()['state']);
        $this->assertTrue(app(MartSync::class)->begin('после сбоя'), 'После сбоя замок остался занятым — обновления встали бы навсегда.');
    }

    public function test_an_exception_is_reported_and_the_lock_is_released(): void
    {
        $this->connectMysql();
        $this->throws = new RuntimeException('база недоступна');

        $result = $this->refresher()->run(2);

        $this->assertSame('failed', $result['state']);
        $this->assertStringContainsString('база недоступна', $result['message']);
        $this->assertTrue(app(MartSync::class)->begin('после исключения'));
    }

    public function test_a_skip_does_not_erase_the_last_real_refresh(): void
    {
        $this->connectMysql();
        $this->refresher()->run(2);
        $done = MartRefresher::last();

        app(MartSync::class)->begin('полная загрузка');
        $this->refresher()->run(2);

        $this->assertSame('done', MartRefresher::last()['state']);
        $this->assertSame($done['at'], MartRefresher::last()['at'], '«Пропущено» затёрло время последнего настоящего обновления.');
    }

    public function test_the_progress_of_a_full_load_survives_the_cache_reset(): void
    {
        $this->connectMysql();
        $sync = app(MartSync::class);
        $sync->begin('полная загрузка');
        $sync->finish(1234, 'источник', ['verified' => true, 'summary' => 'ok']);
        $sync->saveReport(['verified' => true, 'summary' => 'ok']);

        $this->refresher()->run(2);

        $this->assertSame('done', $sync->status()['state'], 'Сброс кэшей стёр итог полной загрузки.');
        $this->assertSame('ok', $sync->report()['summary']);
    }

    public function test_the_command_succeeds_on_a_skip_and_fails_on_an_error(): void
    {
        $this->connectMysql();

        $this->app->instance(MartRefresher::class, $this->refresher(origin: null));
        $this->assertSame(0, Artisan::call('mart:refresh'));
        $this->assertStringContainsString('skipped', Artisan::output());

        $this->exitCode = 1;
        $this->app->instance(MartRefresher::class, $this->refresher());
        $this->assertSame(1, Artisan::call('mart:refresh', ['--days' => 2]));
        $this->assertStringContainsString('failed', Artisan::output());
    }

    public function test_sql_server_schedule_distinguishes_hourly_stock_from_nightly_sales(): void
    {
        $this->connectSqlServer();
        config(['one-c.auto_refresh' => true, 'one-c.sqlserver.stock_every_minutes' => 60, 'one-c.sqlserver.full_load_at' => '02:00']);
        $this->travelTo(now('Asia/Dushanbe')->setTime(13, 0));
        Cache::put(MartRefresher::LAST_KEY, ['state' => 'done', 'at' => now()->subMinutes(40)->toIso8601String()], 86400);
        $status = app(MartRefreshStatus::class);
        $current = $status->describe();
        $this->assertSame('02:00', $current['nightly_at']);
        $this->assertSame(60, $current['interval_minutes']);
        $this->assertNull($current['next_expected_at']);
        $this->assertFalse($current['stale']);
        $this->travel(45)->minutes();
        $this->assertTrue($status->describe()['stale']);
        $this->travelTo(now('Asia/Dushanbe')->setTime(23, 30));
        $this->assertFalse($status->describe()['stale']);
    }

    public function test_a_sql_server_base_gets_its_stock_reread_during_the_day(): void
    {
        $this->connectSqlServer();
        $this->travelTo(now('Asia/Dushanbe')->setTime(12, 0));

        $result = $this->refresher('sqlsrv://db.test:1433/BI')->run();

        $this->assertSame('done', $result['state']);
        $this->assertSame('перечитаны остатки', $result['message']);
        $this->assertSame([['etl:sqlserver-to-clickhouse', ['--only' => 'stock']]], $this->calls, 'Продажи днём не читаются: их обновляет ночная загрузка.');
    }

    public function test_a_sql_server_base_is_left_alone_at_night_when_the_full_load_runs(): void
    {
        $this->connectSqlServer();
        $this->travelTo(now('Asia/Dushanbe')->setTime(2, 30));

        $result = $this->refresher('sqlsrv://db.test:1433/BI')->run();

        $this->assertSame('skipped', $result['state']);
        $this->assertStringContainsString('ночью идёт полная загрузка', $result['message']);
        $this->assertSame([], $this->calls);
    }

    public function test_the_live_base_is_not_read_more_often_than_the_set_interval(): void
    {
        $this->connectSqlServer();
        config(['one-c.sqlserver.stock_every_minutes' => 60]);
        $this->travelTo(now('Asia/Dushanbe')->setTime(12, 0));

        $refresher = $this->refresher('sqlsrv://db.test:1433/BI');
        $this->assertSame('done', $refresher->run()['state']);

        $this->travelTo(now('Asia/Dushanbe')->setTime(12, 40));
        $second = $refresher->run();
        $this->assertSame('skipped', $second['state']);
        $this->assertStringContainsString('через 20 мин', $second['message']);

        $this->travelTo(now('Asia/Dushanbe')->setTime(13, 1));
        $this->assertSame('done', $refresher->run()['state']);
        $this->assertCount(2, $this->calls);
    }

    public function test_a_failed_read_of_the_live_base_is_not_retried_every_five_minutes(): void
    {
        $this->connectSqlServer();
        $this->travelTo(now('Asia/Dushanbe')->setTime(12, 0));
        $this->exitCode = 1;

        $refresher = $this->refresher('sqlsrv://db.test:1433/BI');
        $this->assertSame('failed', $refresher->run()['state']);

        $this->travelTo(now('Asia/Dushanbe')->setTime(12, 5));
        $this->assertSame('skipped', $refresher->run()['state']);
        $this->assertCount(1, $this->calls);
    }

    public function test_a_sql_server_mart_from_another_base_is_not_refreshed(): void
    {
        $this->connectSqlServer();
        $this->travelTo(now('Asia/Dushanbe')->setTime(12, 0));

        $result = $this->refresher('sqlsrv://other.test:1433/BI')->run();

        $this->assertSame('skipped', $result['state']);
        $this->assertSame([], $this->calls);
    }

    public function test_the_nightly_full_load_is_scheduled_only_for_a_sql_server_base(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'mart:sync'));

        $this->assertNotNull($event, 'Ночная полная загрузка стоит в расписании.');
        $this->assertSame('Asia/Dushanbe', (string) $event->timezone, 'Ночь считается по времени магазинов, а не приложения.');
        $this->assertSame('0 2 * * *', $event->expression);

        $this->assertFalse(MartRefresher::connectedToSqlServer());

        $this->connectMysql();
        $this->assertFalse(MartRefresher::connectedToSqlServer());

        OneCSetting::query()->update(['is_active' => false]);
        $this->connectSqlServer();
        $this->assertTrue(MartRefresher::connectedToSqlServer());
    }

    public function test_it_is_scheduled_every_five_minutes(): void
    {
        Artisan::call('schedule:list');

        $this->assertMatchesRegularExpression('/\*\/5\s+\*\s+\*\s+\*\s+\*\s+php artisan mart:refresh/', preg_replace('/\e\[[0-9;]*m/', '', Artisan::output()));
        $this->assertTrue(class_exists(RefreshMart::class));
    }

    public function test_the_source_card_reports_the_refresh(): void
    {
        $this->connectMysql();
        $this->refresher()->run(2);

        $described = app(ConnectedSource::class)->describe(null);

        $this->assertTrue($described['refresh']['enabled']);
        $this->assertSame('done', $described['refresh']['last']['state']);
    }
}

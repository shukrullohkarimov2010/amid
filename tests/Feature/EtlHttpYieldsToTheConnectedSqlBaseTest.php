<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use App\Services\Data\OneCService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Ночная выгрузка по HTTP не трогает витрину, наполняемую из SQL-базы.
 *
 * Расписание запускает etl:1c-to-clickhouse каждую ночь и раз в неделю с
 * --full, не спрашивая, какая база подключена. Достаточно было доступного по
 * HTTP сервиса 1С, чтобы выгрузка дописала в живую витрину чужие остатки
 * и номенклатуру, подменила дни продаж и записала отметку «витрина из другой
 * 1С». Теперь при подключённой SQL-базе она ничего не делает и не ходит ни в 1С,
 * ни в витрину.
 */
final class EtlHttpYieldsToTheConnectedSqlBaseTest extends TestCase
{
    use RefreshDatabase;

    private function connect(bool $withSql): void
    {
        OneCSetting::query()->update(['is_active' => false]);

        OneCSetting::query()->create([
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => true,
            'sql_driver' => 'mysql',
            'mysql_host' => $withSql ? '127.0.0.1' : '',
            'mysql_port' => $withSql ? 3300 : 3306,
            'mysql_database' => $withSql ? 'shop' : '',
            'is_active' => true,
        ]);
    }

    /** Витрина и 1С, к которым нельзя обращаться: любое обращение — провал теста. */
    private function forbidAnyCall(): void
    {
        $warehouse = new class extends ClickHouseService
        {
            public function __construct() {}

            public function command(string $sql): array
            {
                throw new \LogicException('Выгрузка по HTTP написала в витрину при подключённой SQL-базе: '.$sql);
            }

            public function readQuery(string $query): array
            {
                throw new \LogicException('Выгрузка по HTTP читала витрину при подключённой SQL-базе.');
            }

            public function ping(): void
            {
                throw new \LogicException('Выгрузка по HTTP проверяла витрину при подключённой SQL-базе.');
            }
        };

        $this->app->instance(ClickHouseService::class, $warehouse);

        $oneC = $this->createMock(OneCService::class);
        $oneC->expects($this->never())->method($this->anything());
        $this->app->instance(OneCService::class, $oneC);
    }

    public function test_the_nightly_run_does_nothing_when_a_sql_base_is_connected(): void
    {
        $this->connect(withSql: true);
        $this->forbidAnyCall();

        $this->assertSame(0, Artisan::call('etl:1c-to-clickhouse'));
        $this->assertStringContainsString('пропущена', Artisan::output());
    }

    public function test_the_weekly_full_run_does_nothing_either(): void
    {
        $this->connect(withSql: true);
        $this->forbidAnyCall();

        $this->assertSame(0, Artisan::call('etl:1c-to-clickhouse', ['--full' => true]));
    }

    public function test_a_connected_http_one_c_is_still_loaded_by_the_old_route(): void
    {
        $this->connect(withSql: false);

        $oneC = $this->createMock(OneCService::class);
        $oneC->expects($this->atLeastOnce())->method('read')->willReturn(new \Illuminate\Http\Client\Response(
            new Response(500),
        ));
        $this->app->instance(OneCService::class, $oneC);

        // Без SQL-базы команда доходит до проверки подключения к 1С — прежний путь работает.
        $this->assertSame(1, Artisan::call('etl:1c-to-clickhouse'));
        $this->assertStringContainsString('Не удалось подключиться', Artisan::output());
    }
}

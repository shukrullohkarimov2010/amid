<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Analytics\AnalyticsSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Команда приёмки — единственное, что связывает «тесты зелёные»
 * с «в этом окружении работает». Поэтому она сама должна быть проверена:
 * приёмка, которая рапортует об успехе вслепую, хуже её отсутствия.
 */
class AnalyticsPreflightTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function jsonEachRow(array $rows): string
    {
        return implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        ));
    }

    /**
     * Исправное окружение: читает, схема на месте, запись отклоняется.
     *
     * @param  bool  $rejectWrites  отклоняет ли СУБД CREATE TABLE
     */
    private function fakeHealthyClickHouse(bool $rejectWrites = true): void
    {
        $schema = new AnalyticsSchema;

        Http::fake(function (Request $request) use ($schema, $rejectWrites) {
            $sql = $request->body();

            if (str_starts_with(ltrim($sql), 'CREATE TABLE')) {
                return $rejectWrites
                    ? Http::response('Not enough privileges', 497)
                    : Http::response('');
            }

            if (str_starts_with($sql, 'DESCRIBE TABLE')) {
                foreach ($schema->tables() as $table) {
                    if (preg_match('/\.'.preg_quote($table, '/').'\b/', $sql) !== 1) {
                        continue;
                    }

                    return Http::response($this->jsonEachRow(array_map(
                        static fn (string $column): array => ['name' => $column],
                        array_keys($schema->columns($table)),
                    )));
                }
            }

            if (str_contains($sql, 'SELECT 1 AS ok')) {
                return Http::response($this->jsonEachRow([['ok' => 1]]));
            }

            if (str_contains($sql, 'min(date) AS first_date')) {
                return Http::response($this->jsonEachRow([[
                    'first_date' => '2025-01-01',
                    'last_date' => now()->format('Y-m-d'),
                    'rows' => 500000,
                ]]));
            }

            if (str_contains($sql, 'max(updated_at)')) {
                return Http::response($this->jsonEachRow([['updated_at' => now()->format('Y-m-d H:i:s')]]));
            }

            // Разбиение таблицы продаж: здоровая витрина на этот запрос
            // отвечает, и подделка обязана вести себя так же — иначе
            // проверка ушла бы в предупреждение и «здоровый» путь
            // проверялся бы не полностью.
            if (str_contains($sql, 'system.parts')) {
                return Http::response($this->jsonEachRow([['parts' => 1096, 'rows' => 5073267]]));
            }

            // Пробы SQL-функций
            return Http::response($this->jsonEachRow([['probe' => 1]]));
        });
    }

    public function test_it_reports_ready_when_everything_is_healthy(): void
    {
        $this->fakeHealthyClickHouse();

        $this->artisan('analytics:preflight', ['--skip-1c' => true])
            ->assertSuccessful();
    }

    /**
     * Главная проверка: если СУБД позволила создать таблицу, приёмка
     * обязана провалиться. Молчаливое «всё хорошо» здесь означало бы,
     * что учётная запись агента имеет права на запись.
     */
    public function test_it_fails_when_the_database_accepts_a_write(): void
    {
        $this->fakeHealthyClickHouse(rejectWrites: false);

        $this->artisan('analytics:preflight', ['--skip-1c' => true])
            ->expectsOutputToContain('СУБД СОЗДАЛА таблицу')
            ->assertFailed();
    }

    public function test_it_fails_when_the_warehouse_is_unreachable(): void
    {
        Http::fake(fn () => Http::response('Service Unavailable', 503));

        $this->artisan('analytics:preflight', ['--skip-1c' => true])
            ->assertFailed();
    }

    /**
     * Регрессия, найденная при первом реальном запуске.
     *
     * Первая версия считала отказом СУБД любое исключение, поэтому при
     * незапущенном ClickHouse проверка запрета записи рапортовала «pass»,
     * не проверив ничего. Для рубежа безопасности это худший исход: он
     * создаёт уверенность там, где нет знания.
     */
    public function test_an_unreachable_server_never_reports_writes_as_rejected(): void
    {
        $checks = $this->runWithUnreachableServer();

        $writeCheck = collect($checks)->firstWhere('name', 'ClickHouse отклоняет запись');

        $this->assertNotNull($writeCheck);
        $this->assertNotSame(
            'pass',
            $writeCheck['status'],
            'Недоступный сервер выдан за отклонение записи — проверка обманывает.',
        );
        $this->assertStringContainsString('НЕ означает', $writeCheck['detail']);
    }

    /**
     * Один недоступный сервер не должен превращаться в десяток одинаковых
     * отказов: за шумом теряется единственная настоящая причина.
     */
    public function test_dependent_checks_are_skipped_rather_than_repeated(): void
    {
        $statuses = array_column($this->runWithUnreachableServer(), 'status');

        // Один отказ по доступности плюс пропуски зависимых проверок.
        $this->assertSame(1, count(array_filter($statuses, static fn (string $s): bool => $s === 'fail')));
        $this->assertGreaterThanOrEqual(4, count(array_filter($statuses, static fn (string $s): bool => $s === 'skip')));
    }

    /**
     * Проверки, не зависящие от витрины, обязаны отработать и при её отказе —
     * иначе приёмка перестаёт что-либо сообщать в самый нужный момент.
     */
    public function test_infrastructure_independent_checks_still_run(): void
    {
        $tools = collect($this->runWithUnreachableServer())->firstWhere('name', 'Инструменты агента');

        $this->assertSame('pass', $tools['status']);
    }

    /**
     * Выполнить приёмку с недоступным сервером и вернуть разобранные проверки.
     *
     * Используется Artisan::call вместо $this->artisan(): последний не отдаёт
     * вывод команды, а разбирать здесь нужно именно JSON.
     *
     * @return list<array{name: string, status: string, detail: string}>
     */
    private function runWithUnreachableServer(): array
    {
        Http::fake(function (): never {
            throw new ConnectionException('Connection refused');
        });

        $exitCode = Artisan::call('analytics:preflight', ['--skip-1c' => true, '--json' => true]);

        $this->assertSame(1, $exitCode, 'Недоступный сервер обязан приводить к провалу приёмки.');

        $output = Artisan::output();
        $decoded = json_decode($output, true);

        $this->assertIsArray($decoded, 'Вывод команды не является корректным JSON: '.$output);

        return $decoded['checks'];
    }

    /**
     * Расхождение витрины со схемой обязано всплыть на приёмке,
     * а не при первом вопросе пользователя.
     */
    public function test_it_fails_when_a_column_is_missing_from_the_warehouse(): void
    {
        Http::fake(function (Request $request) {
            $sql = $request->body();

            if (str_starts_with(ltrim($sql), 'CREATE TABLE')) {
                return Http::response('Not enough privileges', 497);
            }

            if (str_starts_with($sql, 'DESCRIBE TABLE')) {
                // Витрина отстала от кода: колонки margin нет.
                return Http::response($this->jsonEachRow([
                    ['name' => 'date'], ['name' => 'sku'], ['name' => 'revenue'],
                ]));
            }

            if (str_contains($sql, 'SELECT 1 AS ok')) {
                return Http::response($this->jsonEachRow([['ok' => 1]]));
            }

            if (str_contains($sql, 'min(date) AS first_date')) {
                return Http::response($this->jsonEachRow([[
                    'first_date' => '2025-01-01', 'last_date' => now()->format('Y-m-d'), 'rows' => 10,
                ]]));
            }

            return Http::response($this->jsonEachRow([['probe' => 1]]));
        });

        $this->artisan('analytics:preflight', ['--skip-1c' => true])
            ->expectsOutputToContain('отсутствуют колонки')
            ->assertFailed();
    }

    /**
     * Пустая витрина — не «всё хорошо»: агент будет честно отвечать
     * «данных нет» на каждый вопрос, и это надо заметить до пользователей.
     */
    public function test_it_fails_when_the_warehouse_has_no_sales_data(): void
    {
        $schema = new AnalyticsSchema;

        Http::fake(function (Request $request) use ($schema) {
            $sql = $request->body();

            if (str_starts_with(ltrim($sql), 'CREATE TABLE')) {
                return Http::response('Not enough privileges', 497);
            }

            if (str_starts_with($sql, 'DESCRIBE TABLE')) {
                foreach ($schema->tables() as $table) {
                    if (preg_match('/\.'.preg_quote($table, '/').'\b/', $sql) === 1) {
                        return Http::response($this->jsonEachRow(array_map(
                            static fn (string $c): array => ['name' => $c],
                            array_keys($schema->columns($table)),
                        )));
                    }
                }
            }

            if (str_contains($sql, 'SELECT 1 AS ok')) {
                return Http::response($this->jsonEachRow([['ok' => 1]]));
            }

            if (str_contains($sql, 'min(date) AS first_date')) {
                // ClickHouse отдаёт нулевую дату для пустой таблицы.
                return Http::response($this->jsonEachRow([[
                    'first_date' => '1970-01-01', 'last_date' => '1970-01-01', 'rows' => 0,
                ]]));
            }

            return Http::response($this->jsonEachRow([['probe' => 1]]));
        });

        $this->artisan('analytics:preflight', ['--skip-1c' => true])
            ->expectsOutputToContain('ETL не выполнялся')
            ->assertFailed();
    }

    public function test_json_output_is_machine_readable(): void
    {
        $this->fakeHealthyClickHouse();

        $this->artisan('analytics:preflight', ['--skip-1c' => true, '--json' => true])
            ->assertSuccessful();
    }
}

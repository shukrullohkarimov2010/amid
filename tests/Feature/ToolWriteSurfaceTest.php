<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\UnsafeQueryException;
use App\Exceptions\WriteAccessDeniedException;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Рубежи, отделяющие агента от записи данных.
 *
 * Запрет на изменение данных держится не на добросовестности автора
 * инструмента, а на четырёх независимых рубежах:
 *
 *  1. ToolRegistry отклоняет инструмент с isReadOnly() === false
 *     (проверяется в ToolRegistryReadOnlyTest);
 *  2. ни один класс инструмента не обращается к пишущим методам —
 *     проверяется здесь разбором исходников, поэтому новый инструмент
 *     попадает под проверку сам;
 *  3. ClickHouseService::query() пропускает запрос через сторож read-only,
 *     а запись возможна только через command();
 *  4. command() закрыт вне консольного контекста, то есть из веб-запроса,
 *     чата и вызова инструмента недоступен ни при каких аргументах.
 *
 * Третий и четвёртый рубежи появились после того, как выяснилось, что
 * один из инструментов ходил в витрину через query() — то есть мимо
 * сторожа и под учётной записью с правом на запись.
 */
class ToolWriteSurfaceTest extends TestCase
{
    /**
     * Обращения, недопустимые в коде инструмента.
     *
     * Ключ — человекочитаемое описание для сообщения об ошибке,
     * значение — регулярное выражение по исходному тексту класса.
     *
     * @return array<string, string>
     */
    private function forbiddenCalls(): array
    {
        return [
            'запись в витрину (insert)' => '~->\s*insert\s*\(~',
            'создание таблиц витрины (ensureTables)' => '~->\s*ensureTables\s*\(~',
            'пишущий запрос к витрине (command)' => '~->\s*command\s*\(~',
            'прямой запрос к базе приложения (DB::)' => '~\bDB::~',
            'сохранение модели (save)' => '~->\s*save\s*\(~',
            'удаление модели (delete)' => '~->\s*(force)?delete\s*\(~',
            'массовое обновление (update)' => '~->\s*update\s*\(~',
            'создание записи (create)' => '~->\s*create\s*\(~',
            'HTTP-запрос с изменением данных' => '~Http::.*->\s*(post|put|patch|delete)\s*\(~',
        ];
    }

    /**
     * @return list<array{name: string, source: string}>
     */
    private function toolSources(): array
    {
        $files = glob(app_path('Services/Tools/*.php'));

        $this->assertIsArray($files);
        $this->assertGreaterThanOrEqual(15, count($files), 'Файлы инструментов не найдены.');

        $sources = [];

        foreach ($files as $file) {
            $contents = file_get_contents($file);

            $this->assertIsString($contents);

            $sources[] = ['name' => basename($file), 'source' => $contents];
        }

        return $sources;
    }

    /**
     * Ни один инструмент не обращается к пишущим методам.
     *
     * Проверка идёт по исходному тексту, а не по списку известных
     * инструментов: перечень имён разошёлся бы с реестром при первом же
     * добавлении, и защита молча перестала бы работать ровно для новых
     * инструментов — то есть для тех, где ошибка вероятнее всего.
     */
    public function test_no_tool_calls_a_write_api(): void
    {
        foreach ($this->toolSources() as $tool) {
            foreach ($this->forbiddenCalls() as $description => $pattern) {
                $this->assertSame(
                    0,
                    preg_match($pattern, $tool['source']),
                    "Инструмент {$tool['name']} обращается к запрещённой операции: {$description}.",
                );
            }
        }
    }

    /**
     * Инструменты ходят в витрину только через readQuery.
     *
     * query() безопасен сам по себе, но идёт под основной учётной записью
     * и без лимитов, поэтому для инструментов он всё равно закрыт.
     */
    public function test_no_tool_uses_the_unrestricted_read_path(): void
    {
        foreach ($this->toolSources() as $tool) {
            if (! str_contains($tool['source'], 'ClickHouseService')) {
                continue;
            }

            $this->assertSame(
                0,
                preg_match('~->\s*query\s*\(~', $tool['source']),
                "Инструмент {$tool['name']} обращается к витрине через query() вместо readQuery().",
            );
        }
    }

    /**
     * Сторож read-only стоит и на query(): раньше этот метод пропускал
     * в витрину что угодно, включая DDL.
     */
    public function test_query_rejects_anything_that_writes(): void
    {
        Http::fake();

        $service = new ClickHouseService(new ReadOnlyQueryGuard);

        foreach ([
            'INSERT INTO analytics.sales VALUES (1)',
            'DROP TABLE analytics.sales',
            'ALTER TABLE analytics.sales DELETE WHERE 1',
            'CREATE TABLE analytics.tmp (a UInt8) ENGINE = Memory',
        ] as $sql) {
            try {
                $service->query($sql);
                $this->fail("Запрос «{$sql}» не был отклонён.");
            } catch (UnsafeQueryException) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertNothingSent();
    }

    /**
     * Запись недоступна вне консоли — то есть из любого пути,
     * по которому приходит запрос пользователя.
     */
    public function test_writes_are_impossible_outside_the_console(): void
    {
        Http::fake();

        $service = new class(new ReadOnlyQueryGuard) extends ClickHouseService
        {
            protected function writesAllowed(): bool
            {
                return false;
            }
        };

        try {
            $service->command('INSERT INTO analytics.sales VALUES (1)');
            $this->fail('Пишущий запрос выполнился вне консольного контекста.');
        } catch (WriteAccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->insert('sales', [['sku' => 'A', 'revenue' => 1]]);
            $this->fail('Вставка выполнилась вне консольного контекста.');
        } catch (WriteAccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->ensureTables();
            $this->fail('Создание таблиц выполнилось вне консольного контекста.');
        } catch (WriteAccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        // Ни один из отклонённых вызовов не должен был дойти до ClickHouse.
        Http::assertNothingSent();
    }

    /**
     * В консоли запись разрешена, но не пока работает инструмент агента.
     *
     * Воркер очереди консольный, и в нём выполняется чат. Одного условия
     * «процесс консольный» для записи недостаточно.
     */
    public function test_a_running_tool_cannot_write_even_in_a_console_worker(): void
    {
        Http::fake(fn () => Http::response(''));

        $service = new ClickHouseService(new ReadOnlyQueryGuard);

        // Тест сам идёт в консольном контексте, как воркер очереди.
        $this->assertTrue(app()->runningInConsole());

        $inside = ClickHouseService::withoutWrites(function () use ($service): string {
            try {
                $service->command('INSERT INTO analytics.sales VALUES (1)');

                return 'written';
            } catch (WriteAccessDeniedException) {
                return 'denied';
            }
        });

        $this->assertSame('denied', $inside);
        Http::assertNothingSent();

        // Забор снят после выхода — загрузка витрины из консоли работает как прежде.
        $service->command('SELECT 1');
        Http::assertSentCount(1);
    }

    public function test_the_fence_is_lifted_even_when_the_tool_throws(): void
    {
        Http::fake(fn () => Http::response(''));

        try {
            ClickHouseService::withoutWrites(static function (): never {
                throw new \RuntimeException('сбой инструмента');
            });
        } catch (\RuntimeException) {
        }

        (new ClickHouseService(new ReadOnlyQueryGuard))->command('SELECT 1');

        Http::assertSentCount(1);
    }

    public function test_fences_nest(): void
    {
        Http::fake(fn () => Http::response(''));
        $service = new ClickHouseService(new ReadOnlyQueryGuard);

        $result = ClickHouseService::withoutWrites(function () use ($service): string {
            ClickHouseService::withoutWrites(static fn (): null => null);

            try {
                $service->command('SELECT 1');

                return 'written';
            } catch (WriteAccessDeniedException) {
                return 'denied';
            }
        });

        $this->assertSame('denied', $result, 'Выход из вложенного забора снял внешний.');
    }

    /**
     * Читающая учётная запись не подменяется писательской молча.
     */
    public function test_a_production_mart_without_a_readonly_account_refuses_to_read(): void
    {
        config(['services.clickhouse.readonly_username' => '']);
        $this->app['env'] = 'production';
        Http::fake();

        try {
            (new ClickHouseService(new ReadOnlyQueryGuard))->readQuery('SELECT 1');
            $this->fail('Чтение прошло под учётной записью с правом записи.');
        } catch (DataSourceUnavailableException $exception) {
            $this->assertStringContainsString('CLICKHOUSE_READONLY_USERNAME', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    /**
     * query() идёт читающей учётной записью, а не основной.
     */
    public function test_query_reads_with_the_readonly_account(): void
    {
        config([
            'services.clickhouse.username' => 'writer',
            'services.clickhouse.readonly_username' => 'reader',
            'services.clickhouse.readonly_password' => 'x',
        ]);
        Http::fake(fn () => Http::response('{"ok":1}'));

        (new ClickHouseService(new ReadOnlyQueryGuard))->query('SELECT 1 AS ok');

        Http::assertSent(fn ($request): bool => str_contains($request->header('Authorization')[0] ?? '', base64_encode('reader:x')));
    }

    /**
     * Чтение при этом не пострадало: закрыта именно запись.
     */
    public function test_reading_still_works_outside_the_console(): void
    {
        Http::fake(fn () => Http::response('{"ok":1}'));

        $service = new class(new ReadOnlyQueryGuard) extends ClickHouseService
        {
            protected function writesAllowed(): bool
            {
                return false;
            }
        };

        $this->assertSame([['ok' => 1]], $service->query('SELECT 1 AS ok'));
    }
}

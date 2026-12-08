<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Data;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Data\ClickHouseService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Лежащий ClickHouse не должен удерживать вопрос пользователя на десятки секунд:
 * на Windows каждый отказ в соединении по localhost занимает около двух секунд,
 * а вопрос порождает десяток запросов к витрине (замер: 98 с до ответа «недоступно»).
 */
class ClickHouseOutageBreakerTest extends TestCase
{
    public function test_after_a_refused_connection_the_next_queries_do_not_reach_the_server(): void
    {
        Cache::flush();
        $attempts = 0;

        Http::fake(function (Request $request) use (&$attempts) {
            $attempts++;

            throw new ConnectionException('cURL error 7: Failed to connect to localhost port 8123 after 2269 ms: Could not connect to server');
        });

        $service = new ClickHouseService;

        for ($i = 0; $i < 5; $i++) {
            try {
                $service->readQuery('SELECT 1');
                $this->fail('Ожидался отказ источника.');
            } catch (DataSourceUnavailableException) {
                // так и должно быть
            }
        }

        $this->assertSame(1, $attempts, 'После первого отказа сервер больше не опрашивается.');
        $this->assertSame([], $service->query('SELECT 1 AS test'), 'query() по-прежнему возвращает [] вместо исключения.');
    }

    public function test_a_slow_query_timeout_does_not_trip_the_breaker(): void
    {
        Cache::flush();
        $attempts = 0;

        Http::fake(function (Request $request) use (&$attempts) {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out after 35001 milliseconds');
        });

        $service = new ClickHouseService;

        for ($i = 0; $i < 2; $i++) {
            try {
                $service->readQuery('SELECT 1');
            } catch (DataSourceUnavailableException) {
            }
        }

        $this->assertSame(2, $attempts, 'Тяжёлый запрос, не уложившийся во время, не означает, что сервер лежит.');
    }

    public function test_the_failure_message_never_carries_internals(): void
    {
        Cache::flush();
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to localhost port 8123'));

        $service = new ClickHouseService;

        try {
            $service->readQuery('SELECT 1');
        } catch (DataSourceUnavailableException $e) {
            $this->assertStringNotContainsString('8123', $e->getMessage());
            $this->assertStringNotContainsString('cURL', $e->getMessage());
        }

        try {
            $service->readQuery('SELECT 1');
        } catch (DataSourceUnavailableException $e) {
            $this->assertSame(DataSourceUnavailableException::userMessage(), $e->getMessage());
        }
    }
}

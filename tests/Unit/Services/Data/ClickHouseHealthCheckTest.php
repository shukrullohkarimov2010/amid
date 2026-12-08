<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Data;

use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Repository;
use Tests\TestCase;

class ClickHouseHealthCheckTest extends TestCase
{
    public function test_returns_true_when_clickhouse_is_available(): void
    {
        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->expects($this->once())
            ->method('ping');

        $cache = $this->createMock(Repository::class);
        $cache->expects($this->once())
            ->method('remember')
            ->with(
                'clickhouse:health',
                8,
                $this->callback(fn (callable $callback) => $callback() === true)
            )
            ->willReturn(true);

        $healthCheck = new ClickHouseHealthCheck($clickHouse, $cache);
        $this->assertTrue($healthCheck->isAvailable());
    }

    public function test_returns_false_when_clickhouse_is_unavailable(): void
    {
        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->expects($this->once())
            ->method('ping')
            ->willThrowException(new \RuntimeException('Connection timeout'));

        $cache = $this->createMock(Repository::class);
        $cache->expects($this->once())
            ->method('remember')
            ->with(
                'clickhouse:health',
                8,
                $this->callback(fn (callable $callback) => $callback() === false)
            )
            ->willReturn(false);

        $healthCheck = new ClickHouseHealthCheck($clickHouse, $cache);
        $this->assertFalse($healthCheck->isAvailable());
    }

    public function test_caches_result_within_ttl(): void
    {
        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->expects($this->once()) // Should only ping once
            ->method('ping');

        // A real repository is used here on purpose: a mocked remember() would
        // never invoke the closure, so it could not prove that the ping is cached.
        $cache = new CacheRepository(new ArrayStore);

        $healthCheck = new ClickHouseHealthCheck($clickHouse, $cache);

        // Multiple calls within TTL should use cache
        $this->assertTrue($healthCheck->isAvailable());
        $this->assertTrue($healthCheck->isAvailable());
        $this->assertTrue($healthCheck->isAvailable());
    }
}

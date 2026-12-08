<?php

declare(strict_types=1);

namespace App\Services\Data;

use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * ClickHouse health-check with TTL cache to avoid redundant pings.
 *
 * Senior-level optimization: instead of pinging before every query
 * (which doubles latency in normal mode), we cache the availability
 * state for a short TTL and let the next request recover within seconds.
 */
class ClickHouseHealthCheck
{
    private const CACHE_KEY = 'clickhouse:health';

    private const TTL_SECONDS = 8;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly CacheRepository $cache,
    ) {}

    /**
     * Check if ClickHouse is available, using cached state when possible.
     */
    public function isAvailable(): bool
    {
        return $this->cache->remember(self::CACHE_KEY, self::TTL_SECONDS, function (): bool {
            try {
                $this->clickHouse->ping();

                return true;
            } catch (\Throwable) {
                return false;
            }
        });
    }
}

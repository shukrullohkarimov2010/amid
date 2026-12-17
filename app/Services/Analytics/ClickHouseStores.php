<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Contracts\KnowsAllStores;
use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\StoreScope;
use App\Services\Data\ClickHouseService;
use App\Support\DistributionCenterName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Справочник магазинов, читаемый из витрины.
 *
 * Справочник меняется выгрузкой из 1С, то есть раз в сутки: короткого кэша
 * достаточно, чтобы вопрос не ходил в витрину заново, а новый магазин не ждал
 * перезапуска приложения.
 */
final class ClickHouseStores implements KnowsAllStores
{
    private const CACHE_KEY = 'analytics:stores:directory';

    private const CACHE_TTL_SECONDS = 300;

    public function __construct(private readonly ClickHouseService $clickHouse) {}

    /**
     * Магазины, видимые пользователю: названия чужих магазинов под ограничением по магазинам не показываются.
     */
    public function stores(): array
    {
        $active = StoreScope::active();

        return $active === null
            ? $this->allStores()
            : array_values(array_filter($this->allStores(), static fn (array $store): bool => in_array($store['name'], $active, true)));
    }

    public function allStores(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, fn (): array => $this->load());
        } catch (Throwable $e) {
            // Нет справочника — нет и отбора по городу; вопрос отвечается как раньше, но сбой остаётся в журнале.
            Log::warning('Store directory unavailable', [
                'reason' => $e instanceof DataSourceUnavailableException ? $e->reason() : 'unknown',
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return list<array{name: string, city: string, format: string, is_distribution_center: bool}>
     */
    private function load(): array
    {
        $rows = $this->clickHouse->readQuery(sprintf(
            'SELECT name, city, `format`, is_distribution_center FROM %s.stores ORDER BY code',
            config('services.clickhouse.database', 'analytics'),
        ));

        return array_map(static fn (array $row): array => [
            'name' => (string) $row['name'],
            'city' => (string) $row['city'],
            'format' => (string) $row['format'],
            'is_distribution_center' => (int) $row['is_distribution_center'] === 1 || DistributionCenterName::matches((string) $row['name']),
        ], $rows);
    }
}

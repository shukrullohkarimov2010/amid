<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Contracts\KnowsTheStores;
use App\Services\Data\ClickHouseService;
use App\Support\DistributionCenterName;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Справочник магазинов, читаемый из витрины.
 *
 * Справочник меняется выгрузкой из 1С, то есть раз в сутки: короткого кэша
 * достаточно, чтобы вопрос не ходил в витрину заново, а новый магазин не ждал
 * перезапуска приложения.
 */
final class ClickHouseStores implements KnowsTheStores
{
    private const CACHE_KEY = 'analytics:stores:directory';

    private const CACHE_TTL_SECONDS = 300;

    public function __construct(private readonly ClickHouseService $clickHouse) {}

    public function stores(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, fn (): array => $this->load());
        } catch (Throwable) {
            // Нет справочника — нет и отбора по городу; вопрос отвечается как раньше.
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

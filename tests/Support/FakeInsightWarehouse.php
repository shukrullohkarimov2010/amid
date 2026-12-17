<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Authorization\AccessScope;
use App\Services\Authorization\StoreScope;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;

/**
 * Витрина для проверок вокруг движка причин: границы данных, полнота дней, первые продажи магазинов — из тех же строк,
 * что видит `FakeInsightMart`. Всё остальное отвечает пустым списком.
 *
 * Читает так же строго, как настоящий сервис: запрос без метки области доступа и запрос на запись отклоняются.
 */
final class FakeInsightWarehouse extends ClickHouseService
{
    /** @var list<string> */
    public array $queries = [];

    public function __construct(private readonly InsightFacts $facts) {}

    public function readQuery(string $query): array
    {
        AccessScope::assertScoped($query);
        app(ReadOnlyQueryGuard::class)->assertReadOnly($query);
        $this->queries[] = $query;

        $rows = $this->facts->rows();

        if (str_contains($query, 'min(date) AS first_date, max(date) AS last_date')) {
            return [['first_date' => $this->facts->firstDate(), 'last_date' => $this->facts->lastDate(), 'rows' => count($rows)]];
        }

        if (str_contains($query, 'max(updated_at)')) {
            return [['updated_at' => $this->facts->lastDate().' 03:00:00']];
        }

        if (str_contains($query, 'max(period)')) {
            return [['balance_date' => $this->facts->lastDate()]];
        }

        if (str_contains($query, 'AS day, count() AS lines')) {
            $days = [];

            foreach ($rows as $row) {
                $days[$row['date']]['lines'] = ($days[$row['date']]['lines'] ?? 0) + 1;
                $days[$row['date']]['stores'][$row['store']] = true;
            }

            ksort($days);

            return array_map(static fn (string $day, array $info): array => ['day' => $day, 'lines' => $info['lines'], 'stores' => count($info['stores'])], array_keys($days), $days);
        }

        if (str_contains($query, 'warehouse, min(date) AS first_date')) {
            $first = [];

            foreach ($rows as $row) {
                if (StoreScope::allows($row['store'])) {
                    $first[$row['store']] = isset($first[$row['store']]) ? min($first[$row['store']], $row['date']) : $row['date'];
                }
            }

            return array_map(static fn (string $store, string $date): array => ['warehouse' => $store, 'first_date' => $date], array_keys($first), $first);
        }

        return [];
    }
}

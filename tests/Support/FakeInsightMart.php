<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\StoreScope;
use App\Services\Insights\Data\InsightDataSource;
use App\Services\Insights\Data\InsightQuery;
use App\Services\Insights\QueryPool;

/**
 * Источник чисел движка причин по строкам в памяти: то же, что отдаёт витрина, но без витрины.
 *
 * Область доступа действует так же, как в настоящем источнике: строки вне действующих магазинов и категорий не видны
 * ни одному чтению. Каждое чтение идёт через пул запросов анализа, поэтому считается в бюджете и не повторяется.
 */
final class FakeInsightMart implements InsightDataSource
{
    private const FIELD = ['store' => 'store', 'category' => 'category', 'item' => 'item'];

    public function __construct(private readonly QueryPool $pool, private readonly InsightFacts $facts) {}

    public function dailySeries(InsightQuery $query): array
    {
        /** @var list<array{group: list<string>, day: string, value: float}> */
        return $this->pool->remember($query->purpose, $query->toArray(), function () use ($query): array {
            $sums = [];

            foreach ($this->visible($query) as $row) {
                if (! $this->inWindow($row['date'], $query->windows['current']) && ! $this->inWindow($row['date'], $query->windows['basis'])) {
                    continue;
                }

                $group = $this->groupOf($row, $query->groupBy);
                $key = json_encode([$group, $row['date']], JSON_UNESCAPED_UNICODE);
                $sums[$key] ??= ['group' => $group, 'day' => $row['date'], 'value' => 0.0];
                $sums[$key]['value'] += (float) $row[$query->metric];
            }

            $rows = array_values($sums);
            usort($rows, static fn (array $a, array $b): int => [$a['day'], $a['group']] <=> [$b['day'], $b['group']]);

            return $rows;
        });
    }

    public function windowTotals(InsightQuery $query): array
    {
        /** @var list<array{group: list<string>, current: float, basis: float}> */
        return $this->pool->remember($query->purpose, $query->toArray(), function () use ($query): array {
            $sums = [];

            foreach ($this->visible($query) as $row) {
                $current = $this->inWindow($row['date'], $query->windows['current']);
                $basis = $this->inWindow($row['date'], $query->windows['basis']);

                if (! $current && ! $basis) {
                    continue;
                }

                $group = $this->groupOf($row, $query->groupBy);
                $key = json_encode($group, JSON_UNESCAPED_UNICODE);
                $sums[$key] ??= ['group' => $group, 'current' => 0.0, 'basis' => 0.0];
                $sums[$key]['current'] += $current ? (float) $row[$query->metric] : 0.0;
                $sums[$key]['basis'] += $basis ? (float) $row[$query->metric] : 0.0;
            }

            $rows = array_values(array_filter($sums, static fn (array $row): bool => $row['current'] != 0.0 || $row['basis'] != 0.0));
            usort($rows, static fn (array $a, array $b): int => abs($b['current'] - $b['basis']) <=> abs($a['current'] - $a['basis']));

            return $query->limit > 0 ? array_slice($rows, 0, $query->limit) : $rows;
        });
    }

    public function itemSums(InsightQuery $query): array
    {
        /** @var list<array{item: string, current_revenue: float, current_quantity: float, basis_revenue: float, basis_quantity: float, current_rows: int, basis_rows: int}> */
        return $this->pool->remember($query->purpose, $query->toArray(), function () use ($query): array {
            $sums = [];

            foreach ($this->visible($query) as $row) {
                $current = $this->inWindow($row['date'], $query->windows['current']);
                $basis = $this->inWindow($row['date'], $query->windows['basis']);

                if (! $current && ! $basis) {
                    continue;
                }

                $sums[$row['item']] ??= ['item' => $row['item'], 'current_revenue' => 0.0, 'current_quantity' => 0.0, 'basis_revenue' => 0.0, 'basis_quantity' => 0.0, 'current_rows' => 0, 'basis_rows' => 0];

                if ($current) {
                    $sums[$row['item']]['current_revenue'] += $row['revenue'];
                    $sums[$row['item']]['current_quantity'] += $row['quantity'];
                    $sums[$row['item']]['current_rows']++;
                }

                if ($basis) {
                    $sums[$row['item']]['basis_revenue'] += $row['revenue'];
                    $sums[$row['item']]['basis_quantity'] += $row['quantity'];
                    $sums[$row['item']]['basis_rows']++;
                }
            }

            return array_values($sums);
        });
    }

    /**
     * Строки, которые видны чтению: область доступа, сужение вопроса, ячейки спуска.
     *
     * @return list<array{date: string, store: string, category: string, item: string, revenue: float, quantity: float}>
     */
    private function visible(InsightQuery $query): array
    {
        $categories = CategoryScope::active();
        $rows = [];

        foreach ($this->facts->rows() as $row) {
            if (! StoreScope::allows($row['store']) || ($categories !== null && ! in_array($row['category'], $categories, true))) {
                continue;
            }

            foreach ($query->restrict as $role => $values) {
                if (! in_array($row[self::FIELD[$role]], $values, true)) {
                    continue 2;
                }
            }

            if ($query->cells !== [] && ! $this->inAnyCell($row, $query->cells)) {
                continue;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<string, string>>  $cells
     */
    private function inAnyCell(array $row, array $cells): bool
    {
        foreach ($cells as $cell) {
            foreach ($cell as $role => $value) {
                if ($row[self::FIELD[$role]] !== $value) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $roles
     * @return list<string>
     */
    private function groupOf(array $row, array $roles): array
    {
        return array_map(static fn (string $role): string => (string) $row[self::FIELD[$role]], $roles);
    }

    /**
     * @param  array{start: string, end: string}  $window
     */
    private function inWindow(string $date, array $window): bool
    {
        return $date >= $window['start'] && $date <= $window['end'];
    }
}

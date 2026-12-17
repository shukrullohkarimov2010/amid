<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\InventoryAnalyticsTool;

/**
 * Чего не хватает в одном магазине: товары, которые в нём продаются, а доступного остатка нет или он на исходе.
 *
 * Считается запросом к витрине, без языковой модели: окно по клику на магазин в таблице нехватки обязано совпадать
 * и с таблицей, и с базой. Признаки те же, что у инструмента аналитики запасов (там они считаются по паре
 * «товар × магазин»): «закончилось» — товар за период продавался в магазине, а доступного остатка (остаток минус резерв)
 * нет; «скоро закончится» — остатка меньше чем на порог дней при темпе продаж магазина за период. Товар, который
 * в магазине не продаётся, нехваткой не считается.
 */
final class StoreShortageBreakdown
{
    /**
     * Строк в окне. Нехватка в одном магазине — тысячи пар; показываются самые важные, а сколько их всего, говорят итоги.
     */
    private const ITEM_LIMIT = 300;

    /**
     * Страховка от безразмерного ответа при подсчёте: пар «товар × магазин» в одном магазине на порядок меньше.
     */
    private const FETCH_LIMIT = 20000;

    public const SOLD_OUT = 'sold_out';

    public const RUNNING_LOW = 'running_low';

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * @return array{
     *     store: string,
     *     period: array{start: string, end: string, days: int},
     *     threshold_days: int,
     *     items: list<array{sku: string, product: string, category: string, status: string, available: float, sold_quantity: float, average_daily_sales: float, days_of_supply: float|null, revenue: float}>,
     *     totals: array{sold_out: int, running_low: int, shown: int, total: int}
     * }
     */
    public function for(string $store, string $start, string $end): array
    {
        // Область доступа берётся у вошедшего пользователя запроса (и из действующего `run()`): окно детализации
        // не покажет магазин или категорию, которых пользователь не видит, откуда бы его ни вызвали.
        return AccessScope::run(AccessScope::forCurrentRequest(), fn (): array => $this->forScoped($store, $start, $end));
    }

    /**
     * @return array<string, mixed>
     */
    private function forScoped(string $store, string $start, string $end): array
    {
        $days = max(1, (int) ((strtotime($end) - strtotime($start)) / 86400) + 1);
        $threshold = InventoryAnalyticsTool::STOCKOUT_DAYS_THRESHOLD;

        $rows = $this->clickHouse->readQuery(sprintf(
            'SELECT st.sku AS sku, st.stock_product_name AS product_name, st.stock_category AS category, '
                .'st.stock_available AS available, sl.sold_quantity AS sold_quantity, sl.sold_revenue AS revenue '
                .'FROM (SELECT sku, any(product_name) AS stock_product_name, any(category) AS stock_category, '
                .'sum(quantity) - sum(reserved) AS stock_available FROM %1$s WHERE warehouse = %3$s%9$s GROUP BY sku) AS st '
                .'LEFT JOIN (SELECT sku, sum(quantity) AS sold_quantity, sum(revenue) AS sold_revenue FROM %2$s '
                .'WHERE warehouse = %3$s AND date >= %4$s AND date <= %5$s%9$s GROUP BY sku) AS sl USING (sku) '
                .'WHERE ifNull(sl.sold_quantity, 0) > 0 AND (st.stock_available <= 0 '
                .'OR st.stock_available / (sl.sold_quantity / %6$d) < %7$s) LIMIT %8$d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            SqlEscaper::literal($store),
            SqlEscaper::literal(SqlEscaper::date($start)),
            SqlEscaper::literal(SqlEscaper::date($end)),
            $days,
            SqlEscaper::number($threshold),
            self::FETCH_LIMIT,
            // Под ограничением по категориям (CategoryScope::run в контроллере) условие стоит у обеих таблиц:
            // и остаток, и продажи читаются только по разрешённым категориям.
            AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
        ));

        $items = array_map(static function (array $row) use ($days): array {
            $available = (float) ($row['available'] ?? 0);
            $sold = (float) ($row['sold_quantity'] ?? 0);
            $daily = $sold / $days;

            return [
                'sku' => (string) ($row['sku'] ?? ''),
                'product' => (string) ($row['product_name'] ?? ''),
                'category' => (string) ($row['category'] ?? ''),
                'status' => $available <= 0 ? self::SOLD_OUT : self::RUNNING_LOW,
                'available' => round($available, 3),
                'sold_quantity' => round($sold, 3),
                'average_daily_sales' => round($daily, 3),
                'days_of_supply' => $available <= 0 ? null : round($available / $daily, 1),
                'revenue' => round((float) ($row['revenue'] ?? 0), 2),
            ];
        }, $rows);

        // Сначала то, чего уже нет, и среди него — что приносит больше выручки; затем то, что кончится: чем раньше, тем выше.
        usort($items, static function (array $a, array $b): int {
            if ($a['status'] !== $b['status']) {
                return $a['status'] === self::SOLD_OUT ? -1 : 1;
            }

            return $a['status'] === self::SOLD_OUT
                ? [$b['revenue'], $a['product']] <=> [$a['revenue'], $b['product']]
                : [$a['days_of_supply'], $b['revenue']] <=> [$b['days_of_supply'], $a['revenue']];
        });

        $soldOut = count(array_filter($items, static fn (array $item): bool => $item['status'] === self::SOLD_OUT));
        $shown = array_slice($items, 0, self::ITEM_LIMIT);

        return [
            'store' => $store,
            'period' => ['start' => $start, 'end' => $end, 'days' => $days],
            'threshold_days' => $threshold,
            'items' => $shown,
            'totals' => [
                'sold_out' => $soldOut,
                'running_low' => count($items) - $soldOut,
                'shown' => count($shown),
                'total' => count($items),
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;

/**
 * Продажи одного товара по магазинам: выручка, маржа, количество, число чеков и доля магазина.
 *
 * Считается запросом к витрине, без языковой модели: окно «по магазинам» в таблице показателей обязано показывать
 * ровно то, что лежит в базе. Товар отбирается по точному наименованию (как оно стоит в строке таблицы), а не по
 * основам слов: другой товар с тем же началом названия в итог попасть не может.
 */
final class ProductStoreBreakdown
{
    /**
     * Магазинов в сети на порядок меньше предела; он нужен только как страховка от безразмерного ответа.
     */
    private const STORE_LIMIT = 500;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * @return array{
     *     product: string,
     *     period: array{start: string, end: string},
     *     stores: list<array{store: string, revenue: float, margin: float|null, quantity: float, orders: int, share_percent: float|null, cost_missing_percent: float|null}>,
     *     totals: array{stores: int, revenue: float, margin: float|null, quantity: float, orders: int, share_percent: float|null, cost_missing_percent: float|null}
     * }
     */
    public function for(string $product, string $start, string $end): array
    {
        // Область доступа берётся у вошедшего пользователя запроса (и из действующего `run()`): окно детализации
        // не покажет магазин или категорию, которых пользователь не видит, откуда бы его ни вызвали.
        return AccessScope::run(AccessScope::forCurrentRequest(), fn (): array => $this->forScoped($product, $start, $end));
    }

    /**
     * @return array<string, mixed>
     */
    private function forScoped(string $product, string $start, string $end): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);
        $where = sprintf(
            'product_name = %s AND date >= %s AND date <= %s%s',
            SqlEscaper::literal($product),
            SqlEscaper::literal(SqlEscaper::date($start)),
            SqlEscaper::literal(SqlEscaper::date($end)),
            AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
        );

        $rows = $this->clickHouse->readQuery(sprintf(
            'SELECT warehouse AS store_name, sum(revenue) AS revenue_sum, '.CostRule::MARGIN.' AS margin_sum, sum(quantity) AS quantity_sum, uniqExact(document_id) AS orders_sum, sumIf(sales.revenue, NOT ('.CostRule::KNOWN.')) AS uncosted_sum '
            .'FROM %s WHERE %s GROUP BY warehouse ORDER BY revenue_sum DESC, store_name LIMIT %d',
            $table,
            $where,
            self::STORE_LIMIT,
        ));

        // Итог — отдельным запросом: число различных чеков по всем магазинам вместе не обязано равняться сумме по магазинам.
        $total = $this->clickHouse->readQuery(sprintf(
            'SELECT sum(revenue) AS revenue_sum, '.CostRule::MARGIN.' AS margin_sum, sum(quantity) AS quantity_sum, uniqExact(document_id) AS orders_sum, sumIf(sales.revenue, NOT ('.CostRule::KNOWN.')) AS uncosted_sum FROM %s WHERE %s',
            $table,
            $where,
        ))[0] ?? [];

        $totalRevenue = round((float) ($total['revenue_sum'] ?? 0), 2);

        $stores = array_map(static fn (array $row): array => [
            'store' => (string) ($row['store_name'] ?? ''),
            'revenue' => round((float) ($row['revenue_sum'] ?? 0), 2),
            'margin' => self::money($row['margin_sum'] ?? null),
            'quantity' => round((float) ($row['quantity_sum'] ?? 0), 3),
            'orders' => (int) ($row['orders_sum'] ?? 0),
            'share_percent' => Metrics::share((float) ($row['revenue_sum'] ?? 0), $totalRevenue),
            'cost_missing_percent' => Metrics::share((float) ($row['uncosted_sum'] ?? 0), (float) ($row['revenue_sum'] ?? 0)),
        ], $rows);

        return [
            'product' => $product,
            'period' => ['start' => $start, 'end' => $end],
            'stores' => $stores,
            'totals' => [
                'stores' => count($stores),
                'revenue' => $totalRevenue,
                'margin' => self::money($total['margin_sum'] ?? null),
                'quantity' => round((float) ($total['quantity_sum'] ?? 0), 3),
                'orders' => (int) ($total['orders_sum'] ?? 0),
                'share_percent' => $stores === [] || $totalRevenue == 0.0 ? null : 100.0,
                'cost_missing_percent' => Metrics::share((float) ($total['uncosted_sum'] ?? 0), $totalRevenue),
            ],
        ];
    }

    /** Маржа пустая, когда себестоимости нет ни в одной строке: ноль означал бы «продавали без прибыли». */
    private static function money(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }
}

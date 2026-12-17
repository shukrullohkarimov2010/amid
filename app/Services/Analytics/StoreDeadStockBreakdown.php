<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;

/**
 * Что залежалось в одном магазине или на складе: товары, которых за период не продали нигде в сети, а здесь они лежат.
 *
 * Считается запросом к витрине, без языковой модели: окно по клику на строку в таблице «где лежит залежавшееся» обязано
 * совпадать и с таблицей, и с базой. Признак тот же, что у инструмента аналитики запасов: товар за период не продавался
 * ни в одном магазине (сумма продаж по сети равна нулю), а доступный остаток (остаток минус резерв) здесь больше нуля.
 * Стоимость — по учётной себестоимости 1С (колонка unit_cost витрины): цена продажи у ни разу не продававшегося товара неизвестна. Нет себестоимости — стоимость не выдумывается.
 * Условный остаток 1С по собственному производству (VirtualStockRule) в залежавшееся не входит; сколько его исключено, говорят итоги.
 */
final class StoreDeadStockBreakdown
{
    /** Строк в окне; сколько позиций всего, говорят итоги. */
    private const ITEM_LIMIT = 300;

    /** Страховка от безразмерного ответа: пар «артикул × склад» на один склад на порядок меньше. */
    private const FETCH_LIMIT = 20000;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
        private readonly VirtualStockRule $virtualStock,
    ) {}

    /**
     * @return array{
     *     store: string,
     *     period: array{start: string, end: string},
     *     items: list<array{sku: string, product: string, category: string, available: float, unit_cost: float|null, value: float|null}>,
     *     totals: array{positions: int, quantity: float, value: float|null, shown: int, virtual_excluded: array{positions: int, articles: int, quantity: float, rule: string}}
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
        $rows = $this->clickHouse->readQuery(sprintf(
            'SELECT st.sku AS sku, st.stock_product_name AS product_name, st.stock_category AS category, '
                .'st.stock_available AS available, st.stock_value AS stock_value '
                .'FROM (SELECT sku, any(product_name) AS stock_product_name, any(category) AS stock_category, '
                .'sum(quantity) - sum(reserved) AS stock_available, sum(quantity * unit_cost) AS stock_value '
                .'FROM %1$s WHERE warehouse = %3$s AND %7$s%8$s GROUP BY sku) AS st '
                .'WHERE st.stock_available > 0 AND st.sku NOT IN (SELECT sku FROM %2$s WHERE date >= %4$s AND date <= %5$s%8$s '
                .'GROUP BY sku HAVING sum(quantity) <> 0) '
                .'ORDER BY st.stock_value DESC, st.stock_available DESC, st.sku LIMIT %6$d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            SqlEscaper::literal($store),
            SqlEscaper::literal(SqlEscaper::date($start)),
            SqlEscaper::literal(SqlEscaper::date($end)),
            self::FETCH_LIMIT,
            $this->withScopedSalesSubselect($this->virtualStock->realRowCondition()),
            // Под ограничением по категориям (CategoryScope::run в контроллере) условие стоит у обеих таблиц.
            AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
        ));

        $items = array_map(static function (array $row): array {
            $available = (float) ($row['available'] ?? 0);
            $value = (float) ($row['stock_value'] ?? 0);

            return [
                'sku' => (string) ($row['sku'] ?? ''),
                'product' => (string) ($row['product_name'] ?? ''),
                'category' => (string) ($row['category'] ?? ''),
                'available' => round($available, 3),
                // Себестоимость неизвестна — не ноль, а отсутствие: «0,00» читалось бы как «дешёвый товар».
                'unit_cost' => $value > 0 && $available > 0 ? round($value / $available, 2) : null,
                'value' => $value > 0 ? round($value, 2) : null,
            ];
        }, $rows);

        $knownValue = array_sum(array_map(static fn (array $item): float => (float) ($item['value'] ?? 0), $items));
        $shown = array_slice($items, 0, self::ITEM_LIMIT);

        return [
            'store' => $store,
            'period' => ['start' => $start, 'end' => $end],
            'items' => $shown,
            'totals' => [
                'positions' => count($items),
                'quantity' => round(array_sum(array_column($items, 'available')), 3),
                'value' => $knownValue > 0 ? round($knownValue, 2) : null,
                'shown' => count($shown),
                // Условный остаток 1С в залежавшееся не входит; сколько исключено здесь — называется, а не скрывается.
                'virtual_excluded' => $this->virtualExcluded($store, $start, $end),
            ],
        ];
    }

    /**
     * Сколько условного остатка 1С в этом магазине не засчитано как залежавшееся.
     *
     * @return array{positions: int, articles: int, quantity: float, rule: string}
     */
    private function virtualExcluded(string $store, string $start, string $end): array
    {
        if (! $this->virtualStock->enabled()) {
            return $this->virtualStock->disclosure([]);
        }

        $row = $this->clickHouse->readQuery($this->withScopedSalesSubselect($this->virtualStock->excludedSql(
            'warehouse = '.SqlEscaper::literal($store).AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
            'date >= '.SqlEscaper::literal(SqlEscaper::date($start)).' AND date <= '.SqlEscaper::literal(SqlEscaper::date($end))
                .AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
        )))[0] ?? [];

        return $this->virtualStock->disclosure($row);
    }

    /**
     * Дописать условие по категориям к первому подзапросу «SELECT DISTINCT warehouse FROM продажи» в тексте правила.
     *
     * Правило условного остатка узнаёт магазин подзапросом к продажам, и под ограничением по категориям этот подзапрос
     * обязан нести его условие. Подзапрос в тексте правила один, и стоит он раньше любого значения из вопроса
     * пользователя, поэтому подменяется первое вхождение. Без ограничения текст возвращается как есть.
     */
    private function withScopedSalesSubselect(string $sql): string
    {
        $scope = AccessScope::condition(AnalyticsSchema::TABLE_SALES);
        $needle = 'SELECT DISTINCT warehouse FROM '.$this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);
        $position = strpos($sql, $needle);

        if ($scope === '' || $position === false) {
            return $sql;
        }

        return substr_replace($sql, $needle.' WHERE '.$scope, $position, strlen($needle));
    }
}

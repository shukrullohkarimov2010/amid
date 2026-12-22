<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;
use App\Services\Tools\InventoryAnalyticsTool;

final class StockCoverageView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'stock_coverage';
    }

    public function title(): string
    {
        return 'Запас в днях, риск нехватки, неликвид';
    }

    public function description(): string
    {
        return 'Снимок, period=null. Одна позиция на магазин и артикул, без условных слоёв. '
            .'Запас в днях = доступное количество / среднесуточные продажи за последние 30 полных дней. '
            .'Дефицит: is_shortage = 1 (товар продавался, сейчас закончился или запаса меньше чем на '.InventoryAnalyticsTool::STOCKOUT_DAYS_THRESHOLD.' дней). '
            .'Неликвид N дней: available_real > 0 AND days_without_sales >= N. Без спроса days_of_supply = NULL, это отдельная группа от избытка в днях. '
            .'Склады не продают: у строки склада дни без продаж идут от продажи артикула в любом магазине. По товару в целом — min(days_without_sales). '
            .'Указывай базу расчёта. Вопрос о другом периоде спроса требует отдельного расчёта.';
    }

    public function sourceTable(): string
    {
        return 'stock';
    }

    public function sourceDateColumn(): ?string
    {
        return 'period';
    }

    public function columns(): array
    {
        return [
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            new Column('as_of', 'Nullable(Date)', 'дата снимка остатков'),
            new Column('sales_through', 'Date', 'последний полный день продаж для расчёта'),
            new Column('available_real', 'Float64', 'доступно после резерва в единицах товара'),
            new Column('value_at_cost', 'Nullable(Float64)', 'стоимость запасов без условных слоёв по известной себестоимости', isMoney: true),
            new Column('daily_sales', 'Nullable(Float64)', 'спрос за день в единицах товара'),
            new Column('days_of_supply', 'Nullable(Float64)', 'дней запаса при положительном спросе', 'дн.'),
            new Column('days_without_sales', 'Int64', 'дней подряд без продаж в пределах доступной истории', 'дн.'),
            new Column('is_shortage', 'UInt8', 'признак нехватки'),
        ];
    }

    public function caveats(array $usedColumns): array
    {
        $facts = ['Условные слои исключены. Срок без продаж ограничен доступной историей.'];
        if (array_intersect(['days_of_supply', 'is_shortage', 'daily_sales'], $usedColumns)) {
            $facts[] = 'Спрос рассчитан за последние тридцать дней по последний полностью загруженный день.';
        }
        if (in_array('value_at_cost', $usedColumns, true)) {
            $facts[] = 'Стоимость учитывает только позиции с известной себестоимостью.';
        }

        return $facts;
    }

    protected function select(string $where): string
    {
        $stock = Fragments::table('stock');
        $sales = Fragments::table('sales');
        $complete = Fragments::completeThroughSales();
        $virtual = Fragments::virtualStockLayer('t.quantity', 't.warehouse', 't.category');
        $store = Fragments::storeName('st.warehouse');
        $number = Fragments::storeNumber('st.warehouse');
        $unit = Fragments::unit('st.sku');
        $minimumCost = Fragments::PLACEHOLDER_UNIT_COST;
        $threshold = InventoryAnalyticsTool::STOCKOUT_DAYS_THRESHOLD;

        return <<<SQL
        WITH {$complete} AS sales_end, (SELECT min(date) FROM {$sales}) AS sales_start
        SELECT {$store} AS store, {$number} AS store_number, st.sku AS sku,
               st.item AS product_name, st.grp AS category, {$unit} AS unit, st.snapshot AS as_of,
               sales_end AS sales_through, st.available AS available_real, st.stock_value AS value_at_cost,
               if(sales_start <= sales_end - 29, ifNull(sl.sold, 0) / 30, NULL) AS daily_sales,
               if(daily_sales > 0, st.available / daily_sales, NULL) AS days_of_supply,
               dateDiff('day', ifNull(if({$number} IS NULL, nw.last_sale, sl.last_sale), sales_start - 1), sales_end) AS days_without_sales,
               toUInt8(ifNull(days_of_supply < {$threshold}, 0)) AS is_shortage
        FROM (
            SELECT t.warehouse, t.sku, any(t.product_name) AS item, any(t.category) AS grp, max(t.period) AS snapshot,
                   sum(t.quantity - t.reserved) AS available,
                   sumOrNullIf(t.quantity * t.unit_cost, t.unit_cost > {$minimumCost}) AS stock_value
            FROM {$stock} AS t WHERE {$where} AND {$virtual} = 0 GROUP BY t.warehouse, t.sku
        ) AS st
        LEFT JOIN (
            SELECT t.warehouse, t.sku, maxOrNull(t.date) AS last_sale,
                   sumIf(t.quantity, t.date > sales_end - 30) AS sold
            FROM {$sales} AS t WHERE {$where} AND t.date <= sales_end AND t.quantity > 0
            GROUP BY t.warehouse, t.sku
        ) AS sl ON st.warehouse = sl.warehouse AND st.sku = sl.sku
        LEFT JOIN (
            SELECT t.sku, maxOrNull(t.date) AS last_sale
            FROM {$sales} AS t WHERE {$where} AND t.date <= sales_end AND t.quantity > 0
            GROUP BY t.sku
        ) AS nw ON st.sku = nw.sku
        SQL;
    }
}

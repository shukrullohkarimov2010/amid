<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Продажи: одна строка — позиция в чеке (сырая таблица sales).
 */
final class SalesView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'sales';
    }

    public function title(): string
    {
        return 'Продажи (позиции чеков)';
    }

    public function description(): string
    {
        return 'Одна строка — позиция в чеке. Возвратов покупателей здесь нет (они в customer_returns). Период — колонка date. '
            .'Выручка и маржа — в сомони. Маржа и себестоимость даны как в учёте: sum(margin) — маржа по всем строкам; где себестоимость не '
            .'заведена (cost_known = 0), маржа строки равна выручке, поэтому итог завышен — приложение само проверит долю таких строк по '
            .'твоим отборам и добавит оговорку с числами, не пиши её сам. Процент маржи: 100 * sum(margin) / nullIf(sum(revenue), 0). '
            .'Маржа только по строкам с известной себестоимостью — margin_known и revenue_with_cost (бери их, если человек просит '
            .'«только по известной себестоимости»). '
            .'Количество разных единиц не складывать: quantity_pcs — штуки, quantity_kg — килограммы, либо группируй по unit.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата продажи'),
            new Column('day_complete', 'UInt8', '1 — день загружен целиком, 0 — последний день данных загружен частично (его итоги занижены)'),
            ...$this->goodsColumns(),
            ...$this->storeColumnsFor(),
            new Column('document_id', 'String', 'номер чека (документа продажи)'),
            ...$this->quantityColumns('проданное количество'),
            new Column('revenue', 'Float64', 'выручка строки', isMoney: true),
            new Column('cost_known', 'UInt8', '1 — себестоимость строки заведена, 0 — нет (в данных нули и копейки)'),
            new Column('cost', 'Float64', 'себестоимость строки как в учёте (где cost_known = 0 — ноль или копейки)', isMoney: true),
            new Column('margin', 'Float64', 'маржа строки как в учёте (выручка минус себестоимость; где cost_known = 0 — равна выручке)', isMoney: true),
            new Column('margin_known', 'Nullable(Float64)', 'ТОЛЬКО по прямой просьбе («по известной себестоимости»): маржа строки с заведённой себестоимостью, иначе NULL. По умолчанию бери margin, а не эту колонку', isMoney: true),
            new Column('revenue_with_cost', 'Float64', 'ТОЛЬКО вместе с margin_known: выручка строк с известной себестоимостью (0 у остальных); знаменатель процента маржи по известной себестоимости', isMoney: true),
            new Column('unit_price', 'Nullable(Float64)', 'цена продажи за единицу (выручка / количество): за штуку или за килограмм по unit', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'sales';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = [];

        if (array_intersect($usedColumns, ['margin', 'cost'])) {
            $notes[] = 'Себестоимость заведена не во всех строках продаж: где её нет, маржа равна выручке, поэтому итоговая маржа и её процент завышены. Верно только «по строкам с известной себестоимостью».';
        } elseif (array_intersect($usedColumns, ['margin_known', 'revenue_with_cost', 'cost_known'])) {
            $notes[] = 'Маржа посчитана только по строкам продаж с известной себестоимостью: строки без неё в маржу не вошли.';
        }

        if (in_array('quantity', $usedColumns, true) && ! in_array('unit', $usedColumns, true)) {
            $notes[] = 'Количество измеряется в штуках у одних товаров и в килограммах у других: суммы разных единиц складывать нельзя.';
        }

        if (in_array('unit_price', $usedColumns, true) && ! in_array('unit', $usedColumns, true)) {
            $notes[] = 'Цена за единицу: за штуку у штучных товаров и за килограмм у весовых.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        $sales = Fragments::table('sales');
        $unit = Fragments::unit('t.sku');
        $ratio = Fragments::COST_RATIO;
        $complete = Fragments::completeThroughSales();

        return 'SELECT date, day_complete, sku, product_name, category, unit, store, store_number, document_id, quantity, '
            .$this->quantitySplitSql().', revenue, cost_known, '
            .'cost_raw AS cost, margin_raw AS margin, if(cost_known = 1, margin_raw, NULL) AS margin_known, '
            .'if(cost_known = 1, revenue, 0) AS revenue_with_cost, revenue / nullIf(quantity, 0) AS unit_price '
            .'FROM (SELECT t.date AS date, toUInt8(t.date <= '.$complete.') AS day_complete, t.sku AS sku, t.product_name AS product_name, '
            ."t.category AS category, {$unit} AS unit, ".Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, t.document_id AS document_id, t.quantity AS quantity, '
            ."t.revenue AS revenue, toUInt8(abs(t.cost) > abs(t.revenue) * {$ratio}) AS cost_known, t.cost AS cost_raw, t.margin AS margin_raw "
            ."FROM {$sales} AS t WHERE {$where})";
    }
}

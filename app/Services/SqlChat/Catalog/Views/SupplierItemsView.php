<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Кто поставляет товар в магазин, по какой цене и когда поставил в последний раз.
 */
final class SupplierItemsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'supplier_items';
    }

    public function title(): string
    {
        return 'Товары поставщиков (последняя цена и дата поставки)';
    }

    public function description(): string
    {
        return 'Одна строка на товар, поставщика и магазин: last_price — цена последней поставки, last_receipt_date — когда она была. Для вопросов «кто возит товар», '
            .'«у кого дешевле», «сколько поставщиков у товара», «кто давно не привозил». Цены по строкам не складывать: min, max, argMax(last_price, last_receipt_date). '
            .'Период не нужен (period = null), отбор по дате — только если спросили, когда привозили. supplier = \'\' — поставщик не указан. Объём закупок — purchases.';
    }

    public function columns(): array
    {
        return [
            new Column('last_receipt_date', 'Date', 'дата последней поставки этого товара этим поставщиком в этот магазин'),
            ...$this->storeColumnsFor(),
            ...$this->supplierColumnsFor(),
            ...$this->goodsColumns(),
            new Column('last_price', 'Float64', 'закупочная цена последней поставки за единицу товара', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'supplier_items';
    }

    public function sourceDateColumn(): ?string
    {
        return 'last_receipt_date';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['В список поставщиков товара входят только те, кто поставлял его в загруженный период.'];

        if (array_intersect($usedColumns, ['supplier', 'supplier_family']) !== []) {
            $notes[] = 'У части товаров поставщик в учёте не указан.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT last_receipt_date, store, store_number, supplier, '.$this->supplierSql().', sku, product_name, category, unit, last_price '
            .'FROM (SELECT t.last_receipt_date AS last_receipt_date, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, '.Fragments::supplierName('t.supplier').' AS supplier, '
            .'t.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, t.price AS last_price '
            .'FROM '.Fragments::table('supplier_items')." AS t WHERE {$where})";
    }
}

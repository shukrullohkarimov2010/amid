<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Возвраты товара поставщикам (документы «Возврат поставщику» бухгалтерской базы).
 */
final class SupplierReturnsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'supplier_returns';
    }

    public function title(): string
    {
        return 'Возвраты поставщикам';
    }

    public function description(): string
    {
        return 'Позиция возврата поставщику. Склад по бухгалтерии.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата возврата'),
            new Column('document_id', 'String', 'номер документа возврата'),
            ...$this->storeColumnsFor(),
            ...$this->supplierColumnsFor(),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('возвращённое количество'),
            new Column('price', 'Float64', 'цена строки', isMoney: true),
            new Column('amount', 'Float64', 'сумма строки в закупочной оценке', isMoney: true),
            new Column('retail_amount', 'Float64', 'сумма строки в розничной оценке', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'supplier_returns';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Возвраты поставщикам загружены за ограниченный период: за его пределами данных нет.'];

        if (in_array('retail_amount', $usedColumns, true)) {
            $notes[] = 'Нулевая розничная сумма может означать, что в документах не заполнена розничная оценка. По ней нельзя установить фактическую стоимость товара в рознице.';
        }

        if (in_array('quantity', $usedColumns, true) && ! in_array('unit', $usedColumns, true)) {
            $notes[] = 'Количество измеряется в штуках у одних товаров и в килограммах у других: суммы разных единиц складывать нельзя.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT date, document_id, store, store_number, supplier, '.$this->supplierSql().', sku, product_name, category, unit, quantity, '
            .$this->quantitySplitSql().', price, amount, retail_amount '
            .'FROM (SELECT t.date AS date, t.document_id AS document_id, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, '.Fragments::supplierName('t.supplier').' AS supplier, '
            .'t.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, '
            .'t.quantity AS quantity, t.price AS price, t.amount AS amount, t.retail_amount AS retail_amount '
            .'FROM '.Fragments::table('supplier_returns')." AS t WHERE {$where})";
    }
}

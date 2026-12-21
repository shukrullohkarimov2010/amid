<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Поступления товара от поставщиков по накладным бухгалтерской базы (сырая таблица receipts).
 */
final class SupplierReceiptsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'supplier_receipts';
    }

    public function title(): string
    {
        return 'Поступления от поставщиков (накладные)';
    }

    public function description(): string
    {
        return 'Поступления товара по проведённым накладным: одна строка — позиция накладной (это не чеки покупателей — они в checks). '
            .'Склад получателя назван как в бухгалтерской базе; «Центральный склад» и «РЦС1» — склады, не магазины. '
            .'Сумма — закупочная оценка по строкам товаров без НДС шапки; retail_amount — розничная оценка. '
            .'Суммы отличаются от закупок по регистру (purchases) на 20–25 %: источники не смешивать. Данные за ограниченный период.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата поступления'),
            new Column('document_id', 'String', 'номер накладной'),
            ...$this->storeColumnsFor(),
            ...$this->supplierColumnsFor(),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('поступившее количество'),
            new Column('price', 'Float64', 'закупочная цена строки', isMoney: true),
            new Column('amount', 'Float64', 'сумма строки в закупочной оценке', isMoney: true),
            new Column('retail_amount', 'Float64', 'сумма строки в розничной оценке', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'receipts';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Поступления загружены за ограниченный период: за его пределами данных нет.'];

        if (array_intersect($usedColumns, ['supplier', 'supplier_family'])) {
            $notes[] = 'Среди поставщиков есть внутренний распределительный центр «Амид РЦ»: его поставки — перемещение внутри компании, а не внешняя закупка.';
        }

        if (in_array('amount', $usedColumns, true)) {
            $notes[] = 'Сумму поступлений посчитали по накладным. Сумма закупок по регистру может отличаться.';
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
            .'FROM '.Fragments::table('receipts')." AS t WHERE {$where})";
    }
}

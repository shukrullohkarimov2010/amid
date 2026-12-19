<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Закупки у поставщиков по регистру «Закупки» розничной базы.
 */
final class PurchasesView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'purchases';
    }

    public function title(): string
    {
        return 'Закупки у поставщиков (регистр)';
    }

    public function description(): string
    {
        return 'Закупки товара по дням, магазинам и поставщикам (регистр розничной базы 1С); данные за ограниченный период. '
            .'sum(amount) уже учитывает отрицательные строки (возвраты и корректировки). Закупки и поступления по накладным '
            .'(supplier_receipts) — разные источники, суммы отличаются на 20–25 %: не складывать и не смешивать, называй источник.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата закупки'),
            ...$this->storeColumnsFor(),
            ...$this->supplierColumnsFor(),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('закупленное количество'),
            new Column('amount', 'Float64', 'сумма закупки по регистру (отрицательная — возврат или корректировка)', isMoney: true),
            new Column('is_negative', 'UInt8', '1 — отрицательная строка (возврат поставщику, корректировка)'),
        ];
    }

    public function sourceTable(): string
    {
        return 'purchases';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Закупки загружены за ограниченный период: за его пределами данных нет.'];

        if (array_intersect($usedColumns, ['supplier', 'supplier_family'])) {
            $notes[] = 'Среди поставщиков есть внутренний распределительный центр «Амид РЦ»: его поставки — перемещение внутри компании, а не внешняя закупка.';
        }

        if (in_array('amount', $usedColumns, true)) {
            $notes[] = 'Сумма закупок — по регистру закупок; поступления по накладным (supplier_receipts) дают другие суммы.';
        }

        if (in_array('quantity', $usedColumns, true) && ! in_array('unit', $usedColumns, true)) {
            $notes[] = 'Количество измеряется в штуках у одних товаров и в килограммах у других: суммы разных единиц складывать нельзя.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT date, store, store_number, supplier, '.$this->supplierSql().', sku, product_name, category, unit, quantity, '
            .$this->quantitySplitSql().', amount, toUInt8(amount < 0) AS is_negative '
            .'FROM (SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, '.Fragments::supplierName('t.supplier').' AS supplier, '
            .'t.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, '
            .'t.quantity AS quantity, t.amount AS amount '
            .'FROM '.Fragments::table('purchases')." AS t WHERE {$where})";
    }
}

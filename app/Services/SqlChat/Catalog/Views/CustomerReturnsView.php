<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Возвраты товара от покупателей.
 */
final class CustomerReturnsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'customer_returns';
    }

    public function title(): string
    {
        return 'Возвраты от покупателей';
    }

    public function description(): string
    {
        return 'Возврат товара покупателем в магазин: одна строка — позиция документа. В sales возвратов нет (там только состоявшиеся '
            .'продажи), поэтому чистая выручка = выручка sales минус amount отсюда за тот же период и магазин. Причины возврата в данных нет. '
            .'Данные за ограниченный период.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата возврата'),
            new Column('document_id', 'String', 'номер документа возврата'),
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('возвращённое количество'),
            new Column('price', 'Float64', 'цена строки', isMoney: true),
            new Column('amount', 'Float64', 'сумма возврата по строке', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'customer_returns';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Возвраты от покупателей загружены за ограниченный период: за его пределами данных нет. Причины возврата в данных нет.'];

        if (in_array('quantity', $usedColumns, true) && ! in_array('unit', $usedColumns, true)) {
            $notes[] = 'Количество измеряется в штуках у одних товаров и в килограммах у других: суммы разных единиц складывать нельзя.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT date, document_id, store, store_number, sku, product_name, category, unit, quantity, '
            .$this->quantitySplitSql().', price, amount '
            .'FROM (SELECT t.date AS date, t.document_id AS document_id, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, t.sku AS sku, t.product_name AS product_name, '
            .'t.category AS category, '.Fragments::unit('t.sku').' AS unit, t.quantity AS quantity, t.price AS price, t.amount AS amount '
            .'FROM '.Fragments::table('customer_returns')." AS t WHERE {$where})";
    }
}

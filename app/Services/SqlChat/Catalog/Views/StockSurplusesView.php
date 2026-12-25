<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Оприходования: товар, поставленный на учёт без поставщика, чаще всего излишек после пересчёта.
 */
final class StockSurplusesView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'stock_surpluses';
    }

    public function title(): string
    {
        return 'Оприходования (излишки, поставленные на учёт)';
    }

    public function description(): string
    {
        return 'Проведённые документы «Оприходование товаров» бухгалтерской базы, строка — позиция: товар поставлен на учёт без поставщика, чаще всего излишек '
            .'после пересчёта. Это ОФОРМЛЕННЫЕ излишки; выявленные при пересчёте — recounts. К закупкам не относится. Зеркало для недостач — writeoffs.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата документа'),
            new Column('document_id', 'String', 'номер документа'),
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('оприходованное количество'),
            new Column('price', 'Float64', 'цена строки документа', isMoney: true),
            new Column('amount', 'Float64', 'сумма строки по цене документа', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'stock_surpluses';
    }

    public function caveats(array $usedColumns): array
    {
        return ['Оприходования загружены за ограниченный период: за его пределами данных нет. Это оформленные излишки, а не все выявленные.'];
    }

    protected function select(string $where): string
    {
        return 'SELECT date, document_id, store, store_number, sku, product_name, category, unit, quantity, '
            .$this->quantitySplitSql().', price, amount '
            .'FROM (SELECT t.date AS date, t.document_id AS document_id, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, t.sku AS sku, t.product_name AS product_name, t.category AS category, '
            .Fragments::unit('t.sku').' AS unit, t.quantity AS quantity, t.price AS price, t.amount AS amount '
            .'FROM '.Fragments::table('stock_surpluses')." AS t WHERE {$where})";
    }
}

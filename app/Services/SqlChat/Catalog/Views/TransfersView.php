<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Перемещения товара между складами и магазинами: откуда и куда.
 */
final class TransfersView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'transfers';
    }

    public function title(): string
    {
        return 'Перемещения между складами';
    }

    public function description(): string
    {
        return 'Проведённые документы «Перемещение товаров»: одна строка — позиция документа; откуда — from_store, куда — to_store. '
            .'Центральный склад и РЦ тоже склады, магазинами они не являются (у них store_number = NULL). Для перемещений между магазинами нужны оба номера и from_store_number != to_store_number (есть движения внутри одного магазина). Сумма — по цене документа. '
            .'Это внутреннее перемещение, к выручке и закупкам не относится. Данные за ограниченный период.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата перемещения'),
            new Column('document_id', 'String', 'номер документа перемещения'),
            ...$this->storeColumnsFor('from_'),
            ...$this->storeColumnsFor('to_'),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('перемещённое количество'),
            new Column('price', 'Float64', 'цена строки документа', isMoney: true),
            new Column('amount', 'Float64', 'сумма строки по цене документа', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'transfers';
    }

    public function storeColumns(): array
    {
        return ['from_warehouse', 'to_warehouse'];
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Перемещения загружены за ограниченный период: за его пределами данных нет. Центральный склад и РЦ — склады, не магазины.'];

        if (in_array('quantity', $usedColumns, true) && ! in_array('unit', $usedColumns, true)) {
            $notes[] = 'Количество измеряется в штуках у одних товаров и в килограммах у других: суммы разных единиц складывать нельзя.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT date, document_id, from_store, from_store_number, to_store, to_store_number, sku, product_name, category, unit, quantity, '
            .$this->quantitySplitSql().', price, amount '
            .'FROM (SELECT t.date AS date, t.document_id AS document_id, '
            .Fragments::storeName('t.from_warehouse').' AS from_store, '.Fragments::storeNumber('t.from_warehouse').' AS from_store_number, '
            .Fragments::storeName('t.to_warehouse').' AS to_store, '.Fragments::storeNumber('t.to_warehouse').' AS to_store_number, '
            .'t.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, '
            .'t.quantity AS quantity, t.price AS price, t.amount AS amount '
            .'FROM '.Fragments::table('transfers')." AS t WHERE {$where})";
    }
}

<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Списания товаров по проведённым документам «Списание товаров».
 */
final class WriteoffsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'writeoffs';
    }

    public function title(): string
    {
        return 'Списания товаров';
    }

    public function description(): string
    {
        return 'Строка списания по учётной цене. Итог по магазину включает все виды. Для разбивки по причинам используй operation, не reason_text.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата списания'),
            new Column('document_id', 'String', 'номер документа списания'),
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            new Column('operation', 'String', 'вид списания (причина): название вида документа'),
            new Column('reason_text', 'String', 'основание — свободный текст из документа, чаще пустое'),
            ...$this->quantityColumns('списанное количество'),
            new Column('amount', 'Float64', 'сумма списания по учётной цене документа', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'writeoffs';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Списания загружены за ограниченный период: за его пределами данных нет.'];

        if (array_intersect($usedColumns, ['amount', 'quantity', 'quantity_pcs', 'quantity_kg'])) {
            $notes[] = 'Сумма списаний — по учётной цене документа; в списания входят и недостачи по инвентаризации — их стоит различать по виду списания.';
        }

        if (in_array('reason_text', $usedColumns, true)) {
            $notes[] = 'Основание списания — свободный текст, чаще пустой; он не полная причина.';
        }

        if (in_array('quantity', $usedColumns, true) && ! in_array('unit', $usedColumns, true)) {
            $notes[] = 'Количество измеряется в штуках у одних товаров и в килограммах у других: суммы разных единиц складывать нельзя.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT date, document_id, store, store_number, sku, product_name, category, unit, operation, reason_text, quantity, '
            .$this->quantitySplitSql().', amount '
            .'FROM (SELECT t.date AS date, t.document_id AS document_id, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, t.sku AS sku, t.product_name AS product_name, '
            .'t.category AS category, '.Fragments::unit('t.sku').' AS unit, t.operation AS operation, t.reason AS reason_text, '
            .'t.quantity AS quantity, t.amount AS amount '
            .'FROM '.Fragments::table('writeoffs')." AS t WHERE {$where})";
    }
}

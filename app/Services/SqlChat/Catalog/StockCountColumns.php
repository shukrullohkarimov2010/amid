<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

/**
 * Колонки пересчёта и инвентаризации: числилось, насчитали и разница, где недостача и излишек стоят отдельно.
 */
trait StockCountColumns
{
    /**
     * @return list<Column>
     */
    protected function countColumns(): array
    {
        return [
            new Column('quantity_book', 'Float64', 'числилось по учёту (штуки ИЛИ килограммы), только с GROUP BY unit'),
            new Column('quantity_fact', 'Float64', 'насчитали (штуки ИЛИ килограммы), только с GROUP BY unit'),
            new Column('diff_pcs', 'Float64', 'разница факт минус учёт по штучным товарам (минус — не хватает)', 'шт'),
            new Column('diff_kg', 'Float64', 'разница факт минус учёт по весовым товарам (минус — не хватает)', 'кг'),
            new Column('amount_book', 'Float64', 'стоимость по учёту', isMoney: true),
            new Column('amount_fact', 'Float64', 'стоимость по факту', isMoney: true),
            new Column('amount_diff', 'Float64', 'разница факт минус учёт в деньгах (минус — не хватает)', isMoney: true),
            new Column('shortage_amount', 'Float64', 'недостача строки в деньгах (положительное число, иначе 0)', isMoney: true),
            new Column('surplus_amount', 'Float64', 'излишек строки в деньгах (положительное число, иначе 0)', isMoney: true),
        ];
    }

    protected function countSql(string $table, string $where): string
    {
        return 'SELECT date, document_id, store, store_number, sku, product_name, category, unit, quantity_book, quantity_fact, '
            ."if(unit = 'шт', quantity_fact - quantity_book, 0) AS diff_pcs, if(unit = 'кг', quantity_fact - quantity_book, 0) AS diff_kg, "
            .'amount_book, amount_fact, amount_fact - amount_book AS amount_diff, '
            .'greatest(amount_book - amount_fact, 0) AS shortage_amount, greatest(amount_fact - amount_book, 0) AS surplus_amount '
            .'FROM (SELECT t.date AS date, t.document_id AS document_id, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, t.sku AS sku, t.product_name AS product_name, t.category AS category, '
            .Fragments::unit('t.sku').' AS unit, t.quantity_book AS quantity_book, t.quantity_fact AS quantity_fact, '
            .'t.amount_book AS amount_book, t.amount_fact AS amount_fact '
            .'FROM '.Fragments::table($table)." AS t WHERE {$where})";
    }
}

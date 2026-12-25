<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Заказы поставщикам: сколько заказано и сколько поступило по заказам. Денег в регистре нет, только количество.
 */
final class SupplierOrdersView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'supplier_orders';
    }

    public function title(): string
    {
        return 'Заказы поставщикам (заказано и поступило по заказам)';
    }

    public function description(): string
    {
        return 'Регистр заказов: ordered — заказано в этот день, received — в этот день поступило по заказам. Только количество, сумм заказа нет. '
            .'«Не довезли», «недопоставка» = заказано минус поступило по заказам за один период, доля выполнения = поступило / заказано; '
            .'это верхняя оценка: незакрытые заказы остаются в регистре, а часть товара приходит без ссылки на заказ. '
            .'Количество бери из *_pcs и *_kg. supplier = \'\' — внутренний заказ между складами, не поставщик. Полученное в деньгах — purchases.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата заказа или поступления по заказу'),
            ...$this->storeColumnsFor(),
            ...$this->supplierColumnsFor(),
            ...$this->goodsColumns(),
            new Column('ordered', 'Float64', 'заказано (штуки ИЛИ килограммы), только с GROUP BY unit'),
            new Column('received', 'Float64', 'поступило по заказам (штуки ИЛИ килограммы), только с GROUP BY unit'),
            new Column('ordered_pcs', 'Float64', 'заказано штучных товаров', 'шт'),
            new Column('ordered_kg', 'Float64', 'заказано весовых товаров', 'кг'),
            new Column('received_pcs', 'Float64', 'поступило по заказам штучных товаров', 'шт'),
            new Column('received_kg', 'Float64', 'поступило по заказам весовых товаров', 'кг'),
        ];
    }

    public function sourceTable(): string
    {
        return 'supplier_orders';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Заказы загружены за ограниченный период: за его пределами данных нет.'];

        if (array_intersect($usedColumns, ['ordered', 'ordered_pcs', 'ordered_kg']) !== [] && array_intersect($usedColumns, ['received', 'received_pcs', 'received_kg']) !== []) {
            $notes[] = 'Разница «заказано минус поступило» — верхняя оценка недопоставки: незакрытые заказы остаются в учёте, а часть товара приходит без ссылки на заказ.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT date, store, store_number, supplier, '.$this->supplierSql().', sku, product_name, category, unit, ordered, received, '
            ."if(unit = 'шт', ordered, 0) AS ordered_pcs, if(unit = 'кг', ordered, 0) AS ordered_kg, "
            ."if(unit = 'шт', received, 0) AS received_pcs, if(unit = 'кг', received, 0) AS received_kg "
            .'FROM (SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, '.Fragments::supplierName('t.supplier').' AS supplier, '
            .'t.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, '
            ."if(t.movement = 'Приход', t.quantity, 0) AS ordered, if(t.movement = 'Расход', t.quantity, 0) AS received "
            .'FROM '.Fragments::table('supplier_orders')." AS t WHERE {$where})";
    }
}

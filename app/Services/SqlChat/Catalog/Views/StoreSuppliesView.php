<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ScopeSql;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Весь товар, пришедший в магазин: от поставщиков и с других складов. Сырая таблица называется delivery_cost, но расходов
 * на доставку в ней нет: строки без склада-источника повторяют регистр закупок, строки с источником — перемещения без суммы.
 */
final class StoreSuppliesView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'store_supplies';
    }

    public function title(): string
    {
        return 'Поступление товара в магазины (от поставщиков и со складов)';
    }

    public function description(): string
    {
        return 'Весь товар, пришедший в магазин или на склад, одной таблицей: is_from_supplier = 1 — от поставщика (from_store пустой), 0 — с другого склада '
            .'или магазина (from_store). Нужна, когда спрашивают, откуда пришёл товар и какая часть приходит со склада, а какая от поставщиков. '
            .'Это только приход, возвраты поставщикам не вычтены, поэтому больше, чем purchases. Повторяет purchases и transfers: с ними НЕ складывать. '
            .'Поставки «Амид РЦ» стоят здесь как от поставщика, хотя это склад компании: их часть видна в purchases (is_internal_supplier = 1). Сумма есть только у поставок от поставщиков; у внутренних amount = NULL. '
            .'Расходов на доставку и транспорт в данных НЕТ. Имени поставщика здесь нет — бери purchases.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата поступления'),
            ...$this->storeColumnsFor(),
            ...$this->storeColumnsFor('from_'),
            new Column('is_from_supplier', 'UInt8', '1 — от поставщика, 0 — с другого склада или магазина компании'),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('поступившее количество'),
            new Column('amount', 'Nullable(Float64)', 'стоимость поступившего товара; NULL у внутренних поставок', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'delivery_cost';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Поступления загружены за ограниченный период: за его пределами данных нет.'];

        if (in_array('amount', $usedColumns, true)) {
            $notes[] = 'Сумма известна только у поставок от поставщиков. Это стоимость товара, а не расходы на доставку: их в данных нет.';
        }

        return $notes;
    }

    /**
     * Магазин-источник, как и в перемещениях, тоже должен быть открыт роли; у поставок от поставщика он пустой.
     */
    protected function scopeWhere(?AccessScope $scope): string
    {
        $where = parent::scopeWhere($scope);

        return $scope?->stores === null ? $where : $where." AND (t.source_warehouse = '' OR ".ScopeSql::inList('t.source_warehouse', $scope->stores).')';
    }

    protected function select(string $where): string
    {
        return 'SELECT date, store, store_number, from_store, from_store_number, is_from_supplier, sku, product_name, category, unit, quantity, '
            .$this->quantitySplitSql().', if(is_from_supplier = 1, raw_amount, NULL) AS amount '
            .'FROM (SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number, '
            .Fragments::storeName('t.source_warehouse').' AS from_store, '.Fragments::storeNumber('t.source_warehouse').' AS from_store_number, '
            ."toUInt8(t.source_warehouse = '') AS is_from_supplier, "
            .'t.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, '
            .'t.quantity AS quantity, t.amount AS raw_amount '
            .'FROM '.Fragments::table('delivery_cost')." AS t WHERE {$where})";
    }
}

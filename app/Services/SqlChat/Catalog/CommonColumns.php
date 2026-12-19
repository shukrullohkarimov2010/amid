<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

/**
 * Колонки, одинаковые у многих представлений: магазин, товар, количество по единицам.
 */
trait CommonColumns
{
    /**
     * @return list<Column>
     */
    protected function storeColumnsFor(string $prefix = ''): array
    {
        $who = $prefix === '' ? 'магазин или склад' : ($prefix === 'from_' ? 'склад-отправитель' : 'склад-получатель');

        return [
            new Column($prefix.'store', 'String', $who.' (название без неровного пробела, например «Магазин Амид-5 (19 мкр.)»)'),
            new Column($prefix.'store_number', 'Nullable(UInt16)', 'номер магазина; у складов без номера (РЦС1, Центральный склад) — NULL. «Магазин 5» пишется '.$prefix.'store_number = 5'),
        ];
    }

    /**
     * @return list<Column>
     */
    protected function goodsColumns(): array
    {
        return [
            new Column('sku', 'String', 'артикул'),
            new Column('product_name', 'String', 'наименование товара'),
            new Column('category', 'String', 'категория'),
            new Column('unit', 'Nullable(String)', "единица измерения товара: 'шт' или 'кг' (NULL — товара нет в справочнике)"),
        ];
    }

    /**
     * @return list<Column>
     */
    protected function quantityColumns(string $what = 'количество'): array
    {
        return [
            new Column('quantity', 'Float64', $what.' в единицах товара (штуки ИЛИ килограммы): разные единицы не складывать, группируй по unit'),
            new Column('quantity_pcs', 'Float64', $what.' только по штучным товарам', 'шт'),
            new Column('quantity_kg', 'Float64', $what.' только по весовым товарам', 'кг'),
        ];
    }

    /**
     * Внешний слой SELECT: разложение количества по единицам измерения.
     */
    protected function quantitySplitSql(string $quantity = 'quantity'): string
    {
        return "if(unit = 'шт', {$quantity}, 0) AS quantity_pcs, if(unit = 'кг', {$quantity}, 0) AS quantity_kg";
    }

    /**
     * @return list<Column>
     */
    protected function supplierColumnsFor(): array
    {
        return [
            new Column('supplier', 'String', 'поставщик (контрагент), название без повторных пробелов'),
            new Column('supplier_family', 'String', 'семейство поставщика: общее первое слово («Таджеро Микс» и «Таджеро Нестле» → «Таджеро»); иначе само название'),
            new Column('is_internal_supplier', 'UInt8', '1 — внутренний распределительный центр компании («Амид РЦ»): его поставки — перемещение внутри компании, не внешняя закупка'),
        ];
    }

    /**
     * Внешний слой SELECT: семейство и признак внутреннего поставщика по нормализованному названию `supplier`.
     */
    protected function supplierSql(): string
    {
        return Fragments::supplierFamily('supplier').' AS supplier_family, '.Fragments::isInternalSupplier('supplier').' AS is_internal_supplier';
    }
}

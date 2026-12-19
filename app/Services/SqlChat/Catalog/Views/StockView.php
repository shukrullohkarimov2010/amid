<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Остатки: снимок на дату выгрузки по паре «товар — склад». Условные слои 1С помечены и не входят в *_real.
 */
final class StockView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'stock';
    }

    public function title(): string
    {
        return 'Остатки товаров на складах';
    }

    public function description(): string
    {
        return 'Снимок остатков на дату as_of (истории остатков нет). Одна строка — товар на складе или в магазине. '
            .'1С держит под товары собственного производства условный слой остатка (около 10 000 ед. в каждом магазине) — это не товар '
            .'на полке: у таких строк is_virtual_layer = 1. Для настоящего остатка бери quantity_real / quantity_real_pcs / '
            .'quantity_real_kg / available_real (у условных строк там 0). Отрицательные остатки бывают (списание в минус) и входят в суммы. '
            .'Стоимость запаса — value_at_cost (по себестоимости 1С) или value_at_price (по цене последней продажи).';
    }

    public function columns(): array
    {
        return [
            new Column('as_of', 'Nullable(Date)', 'дата остатков (снимок)'),
            ...$this->goodsColumns(),
            ...$this->storeColumnsFor(),
            new Column('is_virtual_layer', 'UInt8', '1 — условный слой остатка 1С под собственное производство (не товар на полке), 0 — настоящий'),
            new Column('quantity', 'Float64', 'остаток по учёту, включая условный слой; в единицах товара (штуки ИЛИ килограммы)'),
            new Column('quantity_real', 'Float64', 'настоящий остаток (0 у условного слоя); в единицах товара — не складывать штуки с килограммами'),
            new Column('quantity_real_pcs', 'Float64', 'настоящий остаток только штучных товаров', 'шт'),
            new Column('quantity_real_kg', 'Float64', 'настоящий остаток только весовых товаров', 'кг'),
            new Column('reserved', 'Float64', 'в резерве, в единицах товара'),
            new Column('available_real', 'Float64', 'доступно: настоящий остаток минус резерв (0 у условного слоя), в единицах товара'),
            new Column('last_sale_price', 'Nullable(Float64)', 'цена последней продажи за единицу; NULL у непроданных товаров', isMoney: true),
            new Column('unit_cost', 'Nullable(Float64)', 'себестоимость единицы из регистра 1С; NULL, если не заведена', isMoney: true),
            new Column('cost_known', 'UInt8', '1 — себестоимость единицы известна'),
            new Column('value_at_cost', 'Nullable(Float64)', 'стоимость настоящего остатка по себестоимости; NULL, если себестоимости нет или слой условный', isMoney: true),
            new Column('value_at_price', 'Nullable(Float64)', 'стоимость настоящего остатка по цене последней продажи; NULL, если цены нет или слой условный', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'stock';
    }

    public function sourceDateColumn(): ?string
    {
        return 'period';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Остатки — снимок на одну дату: истории остатков в данных нет.'];

        if (in_array('quantity', $usedColumns, true) && ! in_array('is_virtual_layer', $usedColumns, true)) {
            $notes[] = 'В остатках есть условные слои 1С под товары собственного производства (это не товар на полке); в колонке quantity они учтены, настоящий остаток — quantity_real.';
        }

        if (array_intersect($usedColumns, ['quantity_real', 'quantity_real_pcs', 'quantity_real_kg', 'available_real', 'value_at_cost', 'value_at_price'])) {
            $notes[] = 'Условные остатки 1С под собственное производство в итог не включены.';
        }

        if (array_intersect($usedColumns, ['quantity', 'quantity_real', 'quantity_real_pcs', 'quantity_real_kg', 'available_real'])) {
            $notes[] = 'В остатках бывают отрицательные значения (списание в минус): они входят в итог и уменьшают его.';
        }

        if (in_array('value_at_cost', $usedColumns, true) || in_array('unit_cost', $usedColumns, true)) {
            $notes[] = 'Стоимость по себестоимости посчитана только по позициям, где себестоимость заведена.';
        }

        if (in_array('value_at_price', $usedColumns, true) || in_array('last_sale_price', $usedColumns, true)) {
            $notes[] = 'Цена в остатках — цена последней продажи; у товаров без продаж её нет.';
        }

        if (array_intersect($usedColumns, ['quantity', 'quantity_real', 'available_real']) && ! in_array('unit', $usedColumns, true)) {
            $notes[] = 'Остаток измеряется в штуках у одних товаров и в килограммах у других: суммы разных единиц складывать нельзя.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        $stock = Fragments::table('stock');
        $placeholder = Fragments::PLACEHOLDER_UNIT_COST;

        return 'SELECT as_of, sku, product_name, category, unit, store, store_number, is_virtual_layer, quantity, '
            .'if(is_virtual_layer = 1, 0, quantity) AS quantity_real, '
            ."if(is_virtual_layer = 0 AND unit = 'шт', quantity, 0) AS quantity_real_pcs, "
            ."if(is_virtual_layer = 0 AND unit = 'кг', quantity, 0) AS quantity_real_kg, "
            .'reserved, if(is_virtual_layer = 1, 0, quantity - reserved) AS available_real, last_sale_price, unit_cost, '
            .'toUInt8(unit_cost IS NOT NULL) AS cost_known, '
            .'if(is_virtual_layer = 0 AND unit_cost IS NOT NULL, quantity * unit_cost, NULL) AS value_at_cost, '
            .'if(is_virtual_layer = 0 AND last_sale_price IS NOT NULL, quantity * last_sale_price, NULL) AS value_at_price '
            .'FROM (SELECT t.period AS as_of, t.sku AS sku, t.product_name AS product_name, t.category AS category, '
            .Fragments::unit('t.sku').' AS unit, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, '
            .Fragments::virtualStockLayer('t.quantity', 't.warehouse', 't.category').' AS is_virtual_layer, '
            .'t.quantity AS quantity, t.reserved AS reserved, nullIf(t.price, 0) AS last_sale_price, '
            ."if(t.unit_cost > {$placeholder}, t.unit_cost, NULL) AS unit_cost "
            ."FROM {$stock} AS t WHERE {$where})";
    }
}

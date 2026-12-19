<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * История себестоимости единицы товара по магазинам: записи регистра себестоимости на начало месяца.
 */
final class CostHistoryView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'cost_history';
    }

    public function title(): string
    {
        return 'История себестоимости единицы';
    }

    public function description(): string
    {
        return 'Себестоимость единицы товара (штуки или килограмма) по магазинам: запись регистра на начало каждого месяца, действует до '
            .'следующей записи. Копейка вместо себестоимости (0,01) — заглушка: у такой строки cost_known = 0 и unit_cost = NULL. '
            .'Товара без записи в регистре здесь нет. Средние себестоимости разных товаров не усреднять — единицы разные.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата записи (первое число месяца)'),
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            new Column('unit_cost', 'Nullable(Float64)', 'себестоимость единицы (за штуку или килограмм по unit); NULL, если не заведена', isMoney: true),
            new Column('cost_known', 'UInt8', '1 — себестоимость заведена, 0 — в данных копейка-заглушка'),
        ];
    }

    public function sourceTable(): string
    {
        return 'cost_history';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Себестоимость загружена за ограниченный период: записи только на начало месяцев, за его пределами данных нет.'];

        if (in_array('unit_cost', $usedColumns, true)) {
            $notes[] = 'У части товаров себестоимость не заведена (в данных копейка-заглушка): такие значения не учитываются.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        $placeholder = Fragments::PLACEHOLDER_UNIT_COST;

        return 'SELECT date, store, store_number, sku, product_name, category, unit, unit_cost, toUInt8(unit_cost IS NOT NULL) AS cost_known '
            .'FROM (SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, t.sku AS sku, t.product_name AS product_name, '
            .'t.category AS category, '.Fragments::unit('t.sku').' AS unit, '
            ."if(t.unit_cost > {$placeholder}, t.unit_cost, NULL) AS unit_cost "
            .'FROM '.Fragments::table('cost_history')." AS t WHERE {$where})";
    }
}

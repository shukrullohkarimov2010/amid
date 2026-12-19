<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Справочник магазинов и складов.
 */
final class StoresView extends ViewSpec
{
    public function name(): string
    {
        return 'stores';
    }

    public function title(): string
    {
        return 'Справочник магазинов и складов';
    }

    public function description(): string
    {
        return 'Одна строка — магазин или склад. У магазинов store_number (номер из названия «Магазин Амид-5»), у складов (РЦС1, '
            .'Центральный склад) он NULL и store_kind = \'склад\'. first_sale_date / last_sale_date — первая и последняя продажа в данных: '
            .'у магазина, который не торгует с какой-то даты, last_sale_date раньше конца данных; у новых магазинов first_sale_date поздний. '
            .'Города и формата в данных нет.';
    }

    public function columns(): array
    {
        return [
            new Column('store', 'String', 'название магазина или склада без неровного пробела'),
            new Column('store_number', 'Nullable(UInt16)', 'номер магазина; у складов NULL'),
            new Column('store_place', 'Nullable(String)', 'место из скобок названия («19 мкр.», «Театр»)'),
            new Column('store_kind', 'String', "'магазин' или 'склад'"),
            new Column('area_m2', 'Nullable(Float64)', 'площадь; NULL, если не указана', 'м²'),
            new Column('first_sale_date', 'Nullable(Date)', 'первая продажа в данных'),
            new Column('last_sale_date', 'Nullable(Date)', 'последняя продажа в данных'),
            new Column('has_sales', 'UInt8', '1 — по магазину есть продажи в данных'),
        ];
    }

    public function sourceTable(): string
    {
        return 'stores';
    }

    public function sourceDateColumn(): ?string
    {
        return null;
    }

    public function categoryColumn(): ?string
    {
        return null;
    }

    public function ignoresCategoryScope(): bool
    {
        return true;
    }

    public function storeColumns(): array
    {
        return ['name'];
    }

    public function caveats(array $usedColumns): array
    {
        return array_intersect($usedColumns, ['first_sale_date', 'last_sale_date', 'has_sales'])
            ? ['Даты продаж магазина — в пределах загруженных данных, а не дата открытия или закрытия.']
            : [];
    }

    protected function select(string $where): string
    {
        $sales = Fragments::table('sales');

        return 'SELECT store, store_number, store_place, if(store_number IS NULL, \'склад\', \'магазин\') AS store_kind, area_m2, '
            .'first_sale_date, last_sale_date, has_sales '
            .'FROM (SELECT '.Fragments::storeName('t.name').' AS store, '.Fragments::storeNumber('t.name').' AS store_number, '
            ."nullIf(extract(t.name, '[(](.*)[)]'), '') AS store_place, nullIf(t.area_m2, 0) AS area_m2, "
            .'if(s.warehouse != \'\', s.first_day, NULL) AS first_sale_date, if(s.warehouse != \'\', s.last_day, NULL) AS last_sale_date, '
            .'toUInt8(s.warehouse != \'\') AS has_sales '
            .'FROM '.Fragments::table('stores').' AS t LEFT JOIN (SELECT warehouse, min(date) AS first_day, max(date) AS last_day FROM '
            ."{$sales} GROUP BY warehouse) AS s ON s.warehouse = t.name WHERE {$where})";
    }
}

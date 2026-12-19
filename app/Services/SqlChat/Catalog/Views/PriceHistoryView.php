<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Записи регистра цен: цена товара определённого вида цены с момента записи.
 */
final class PriceHistoryView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'price_history';
    }

    public function title(): string
    {
        return 'История цен (записи регистра цен)';
    }

    public function description(): string
    {
        return 'Установленная цена товара за единицу (штуку или килограмм) с момента записи changed_at; текущая цена — последняя запись '
            .'(argMax(price, changed_at)) по товару и виду цены. Служебные записи-заглушки (цена не больше копейки) исключены. '
            .'Видов цен около тридцати, названий у них нет (price_type — код): is_sale_price_list = 1 у видов, по которым магазины '
            .'реально продают (их цена совпадает с фактической ценой продажи), остальные — другой уровень цен без названия: не называй '
            .'его розничной, оптовой или закупочной. Для вопроса «по какой цене продавали» бери фактическую цену из sales (unit_price). '
            .'Цены разных видов не складывать и не усреднять. Записи есть только за ограниченный период: у товара без изменений цены '
            .'записей может не быть.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата записи цены'),
            new Column('changed_at', 'DateTime', 'момент записи цены'),
            new Column('price_type', 'String', 'вид цены — служебный код без названия'),
            new Column('is_sale_price_list', 'UInt8', '1 — вид цены, по которому магазины реально продают; 0 — другой уровень цен без названия'),
            ...$this->goodsColumns(),
            new Column('price', 'Float64', 'цена за единицу товара (штуку или килограмм по unit)', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'price_history';
    }

    public function storeColumns(): array
    {
        return [];
    }

    public function isNetworkLevel(): bool
    {
        return true;
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Виды цен — служебные коды без названий: цены разных видов нельзя складывать и сравнивать между собой.'];

        if (in_array('price', $usedColumns, true)) {
            $notes[] = 'Это установленные цены из регистра цен, а не цены фактических продаж; записи загружены за ограниченный период.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        $placeholder = Fragments::PLACEHOLDER_UNIT_COST;

        return 'SELECT date, changed_at, price_type, toUInt8(price_type IN ('.Fragments::salePriceTypes().')) AS is_sale_price_list, '
            .'sku, product_name, category, unit, price '
            .'FROM (SELECT t.date AS date, t.changed_at AS changed_at, t.price_type AS price_type, t.sku AS sku, '
            .'t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, t.price AS price '
            .'FROM '.Fragments::table('price_history')." AS t WHERE t.price > {$placeholder} AND {$where})";
    }
}

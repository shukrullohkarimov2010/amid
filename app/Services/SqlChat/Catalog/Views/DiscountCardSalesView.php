<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Продажи по дисконтным картам: по дню и товару, без магазина.
 */
final class DiscountCardSalesView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'discount_card_sales';
    }

    public function title(): string
    {
        return 'Продажи по дисконтным картам';
    }

    public function description(): string
    {
        return 'Часть продаж без разбивки по магазинам. Не суммируй с sales. Сумма cards не даёт уникальные карты. Скидок нет.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата'),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('проданное по картам количество'),
            new Column('amount', 'Float64', 'сумма продаж по дисконтным картам', isMoney: true),
            new Column('cards', 'UInt32', 'число карт в строке (не складывать в число уникальных карт)'),
        ];
    }

    public function sourceTable(): string
    {
        return 'discount_card_sales';
    }

    public function storeColumns(): array
    {
        return [];
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Продажи по дисконтным картам — часть общих продаж, магазина в них нет; суммы скидок в данных нет.'];

        if (in_array('cards', $usedColumns, true)) {
            $notes[] = 'Число карт по строкам нельзя складывать: одна карта попадает в разные строки.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT date, sku, product_name, category, unit, quantity, '.$this->quantitySplitSql().', amount, cards '
            .'FROM (SELECT t.date AS date, t.sku AS sku, t.product_name AS product_name, t.category AS category, '
            .Fragments::unit('t.sku').' AS unit, t.quantity AS quantity, t.amount AS amount, t.cards AS cards '
            .'FROM '.Fragments::table('discount_card_sales')." AS t WHERE {$where})";
    }
}

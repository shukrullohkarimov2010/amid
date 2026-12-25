<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\StockCountColumns;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Пересчёты товара в магазинах: что числилось и что насчитали.
 */
final class RecountsView extends ViewSpec
{
    use CommonColumns;
    use StockCountColumns;

    public function name(): string
    {
        return 'recounts';
    }

    public function title(): string
    {
        return 'Пересчёты товара (недостачи и излишки)';
    }

    public function description(): string
    {
        return 'Проведённые документы «Пересчёт товаров» в магазинах, строка — позиция: сколько числилось (book) и сколько насчитали (fact). Основной источник о том, '
            .'что ВЫЯВИЛИ: недостача = sum(shortage_amount), излишек = sum(surplus_amount), итог = sum(amount_diff) (минус — не хватает). '
            .'Недостачу и излишек показывай раздельно, они не взаимозачёт. Списанная недостача — writeoffs. '
            .'inventory_counts — те же документы в бухгалтерии: не складывать.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата документа'),
            new Column('document_id', 'String', 'номер документа'),
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            ...$this->countColumns(),
        ];
    }

    public function sourceTable(): string
    {
        return 'recounts';
    }

    public function caveats(array $usedColumns): array
    {
        return ['Пересчёты загружены за ограниченный период: за его пределами данных нет.',
            'Часть излишков появляется там, где по учёту числилось меньше нуля: это исправление учёта, а не лишний товар.'];
    }

    protected function select(string $where): string
    {
        return $this->countSql('recounts', $where);
    }
}

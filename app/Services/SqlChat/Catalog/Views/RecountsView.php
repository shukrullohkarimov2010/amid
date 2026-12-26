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
        return 'Выявлено при пересчёте. Недостачу и излишек показывай отдельно, итог sum(amount_diff). Списанное в writeoffs.';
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

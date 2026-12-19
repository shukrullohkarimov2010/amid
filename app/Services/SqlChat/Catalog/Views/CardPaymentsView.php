<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Оплаты платёжными картами: сумма по дню и магазину.
 */
final class CardPaymentsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'card_payments';
    }

    public function title(): string
    {
        return 'Оплаты платёжными картами';
    }

    public function description(): string
    {
        return 'Оплаты банковскими картами по дням и магазинам: продажи и возвраты по картам раздельно, без вычитания. '
            .'Остальные способы оплаты (наличные) в данных не выделены. Данные за ограниченный период.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата'),
            ...$this->storeColumnsFor(),
            new Column('sales_amount', 'Float64', 'оплаты продаж картами', isMoney: true),
            new Column('returns_amount', 'Float64', 'возвраты по картам', isMoney: true),
            new Column('records', 'UInt32', 'число записей регистра'),
        ];
    }

    public function sourceTable(): string
    {
        return 'card_payments';
    }

    public function categoryColumn(): ?string
    {
        return null;
    }

    public function caveats(array $usedColumns): array
    {
        return ['Оплаты картами — часть продаж; наличные в данных не выделены. Продажи и возвраты по картам даны раздельно.'];
    }

    protected function select(string $where): string
    {
        return 'SELECT date, store, store_number, sales_amount, returns_amount, records '
            .'FROM (SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, t.sales_amount AS sales_amount, '
            .'t.returns_amount AS returns_amount, t.records AS records '
            .'FROM '.Fragments::table('card_payments')." AS t WHERE {$where})";
    }
}

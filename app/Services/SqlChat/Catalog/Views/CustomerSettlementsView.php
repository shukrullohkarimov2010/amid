<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Расчёты с покупателями: начислено и оплачено по дням и магазинам, без имён покупателей.
 */
final class CustomerSettlementsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'customer_settlements';
    }

    public function title(): string
    {
        return 'Расчёты с покупателями (начислено и оплачено)';
    }

    public function description(): string
    {
        return 'Регистр расчётов с покупателями по дням и магазинам: charged — начислено за проданный товар, paid — оплачено покупателями. '
            .'Почти всё — обычная розница, поэтому charged близко к выручке; выручку бери из sales, не отсюда. '
            .'Имён покупателей и остатка долга НЕТ: разницу paid и charged не называй долгом или переплатой.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата движения'),
            ...$this->storeColumnsFor(),
            new Column('charged', 'Float64', 'начислено покупателям за товар', isMoney: true),
            new Column('paid', 'Float64', 'оплачено покупателями', isMoney: true),
            new Column('records', 'UInt32', 'сколько записей регистра сложено в строке'),
        ];
    }

    public function sourceTable(): string
    {
        return 'customer_settlements';
    }

    public function categoryColumn(): ?string
    {
        return null;
    }

    public function caveats(array $usedColumns): array
    {
        return ['Расчёты с покупателями — это движения за ограниченный период, в основном обычная розница. Кто именно должен и сколько, в данных нет.'];
    }

    protected function select(string $where): string
    {
        return 'SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number, '
            ."if(t.movement = 'Приход', t.amount, 0) AS charged, if(t.movement = 'Расход', t.amount, 0) AS paid, t.records AS records "
            .'FROM '.Fragments::table('customer_settlements')." AS t WHERE {$where}";
    }
}

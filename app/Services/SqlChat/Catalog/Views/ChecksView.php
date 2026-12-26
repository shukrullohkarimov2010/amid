<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Чеки: одна строка — один чек (документ продажи), сложенный из позиций таблицы sales.
 */
final class ChecksView extends ViewSpec
{
    use CommonColumns;

    public function __construct(private readonly bool $includeUnitemized = false) {}

    public function name(): string
    {
        return 'checks';
    }

    public function title(): string
    {
        return 'Чеки покупателей';
    }

    public function description(): string
    {
        return 'Одна строка — один чек (не путать с поступлениями от поставщиков supplier_receipts). Число чеков — count(), '
            .'средний чек — sum(revenue) / count() (или avg(revenue)). Чек принадлежит одному магазину и одному дню. '
            .'При ограничении роли по категориям в чек входят только позиции разрешённых категорий.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата чека'),
            new Column('day_complete', 'UInt8', '1 — день загружен целиком, 0 — последний день данных загружен частично'),
            new Column('hour', 'Nullable(UInt8)', 'час чека 0–23 (местное время); NULL — время не загружено'),
            ...$this->storeColumnsFor(),
            new Column('document_id', 'String', 'номер чека'),
            new Column('lines', 'UInt64', 'число позиций в чеке', 'шт'),
            new Column('distinct_items', 'UInt64', 'число разных артикулов в чеке', 'шт'),
            new Column('revenue', 'Float64', 'сумма чека', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'sales';
    }

    protected function select(string $where): string
    {
        $sales = Fragments::table('sales');

        return 'SELECT t_date AS date, toUInt8(t_date <= '.Fragments::completeThroughSales().') AS day_complete, hour, store, store_number, document_id, lines, distinct_items, revenue '
            .'FROM (SELECT t.date AS t_date, any(t.hour) AS hour, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, t.document_id AS document_id, count() AS lines, '
            ."uniqExact(t.sku) AS distinct_items, sum(t.revenue) AS revenue FROM {$sales} AS t WHERE {$where} "
            .'GROUP BY t.date, t.warehouse, t.document_id)'
            .($this->includeUnitemized ? ' UNION ALL SELECT t.date AS date, toUInt8(t.date <= '.Fragments::completeThroughSales().') AS day_complete, t.hour AS hour, '
                .Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number, t.document_id AS document_id, '
                .'toUInt64(0) AS lines, toUInt64(0) AS distinct_items, t.revenue AS revenue FROM '.Fragments::unitemizedChecks()." AS t WHERE {$where}" : '');
    }
}

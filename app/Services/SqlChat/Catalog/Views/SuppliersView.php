<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Справочник поставщиков (контрагентов) без дат.
 */
final class SuppliersView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'suppliers';
    }

    public function title(): string
    {
        return 'Справочник поставщиков';
    }

    public function description(): string
    {
        return 'Контрагенты бухгалтерской базы (все, без периода): нужен, чтобы найти точное название поставщика по части слова '
            .'(positionCaseInsensitiveUTF8(supplier, \'текст\') > 0). Оборотов и долгов здесь нет — они в purchases, supplier_receipts, supplier_settlements. '
            .'В справочнике много физических лиц; наличие записи не значит, что с контрагентом были закупки.';
    }

    public function columns(): array
    {
        return [
            ...$this->supplierColumnsFor(),
            new Column('code', 'String', 'код контрагента'),
            new Column('is_deleted', 'UInt8', '1 — помечен на удаление'),
        ];
    }

    public function sourceTable(): string
    {
        return 'suppliers';
    }

    public function sourceDateColumn(): ?string
    {
        return null;
    }

    public function categoryColumn(): ?string
    {
        return null;
    }

    public function storeColumns(): array
    {
        return [];
    }

    protected function select(string $where): string
    {
        return 'SELECT supplier, '.$this->supplierSql().', code, is_deleted '
            .'FROM (SELECT '.Fragments::supplierName('t.name').' AS supplier, t.code AS code, t.is_deleted AS is_deleted '
            .'FROM '.Fragments::table('suppliers')." AS t WHERE {$where})";
    }
}

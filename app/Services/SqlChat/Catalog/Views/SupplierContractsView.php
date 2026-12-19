<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Договоры с контрагентами: срок оплаты, срок действия, сумма.
 */
final class SupplierContractsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'supplier_contracts';
    }

    public function title(): string
    {
        return 'Договоры с поставщиками';
    }

    public function description(): string
    {
        return 'Договоры с контрагентами на сегодня (не оборот за период). Срок оплаты payment_term_days известен только там, где '
            .'payment_term_set = 1; у остальных он NULL — не называй его нулём дней.';
    }

    public function columns(): array
    {
        return [
            ...$this->supplierColumnsFor(),
            new Column('contract_name', 'String', 'название договора'),
            new Column('number', 'String', 'номер договора'),
            new Column('contract_date', 'Nullable(Date)', 'дата договора'),
            new Column('valid_until', 'Nullable(Date)', 'договор действует до'),
            new Column('payment_term_set', 'UInt8', '1 — срок оплаты в договоре установлен'),
            new Column('payment_term_days', 'Nullable(Float64)', 'срок оплаты; NULL, если не установлен', 'дн.'),
            new Column('closed', 'UInt8', '1 — договор закрыт'),
            new Column('amount', 'Float64', 'сумма договора', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'contracts';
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

    public function caveats(array $usedColumns): array
    {
        return in_array('payment_term_days', $usedColumns, true)
            ? ['Срок оплаты указан не во всех договорах: где он не установлен, значения нет.']
            : [];
    }

    protected function select(string $where): string
    {
        return 'SELECT supplier, '.$this->supplierSql().', contract_name, number, contract_date, valid_until, payment_term_set, payment_term_days, closed, amount '
            .'FROM (SELECT '.Fragments::supplierName('t.supplier').' AS supplier, t.name AS contract_name, t.number AS number, '
            .'t.contract_date AS contract_date, t.valid_until AS valid_until, t.payment_term_set AS payment_term_set, '
            .'if(t.payment_term_set = 1, t.payment_term_days, NULL) AS payment_term_days, t.closed AS closed, t.amount AS amount '
            .'FROM '.Fragments::table('contracts')." AS t WHERE {$where})";
    }
}

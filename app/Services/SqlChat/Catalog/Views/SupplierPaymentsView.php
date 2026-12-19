<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Безналичные оплаты контрагентам с расчётного счёта (бухгалтерская база).
 */
final class SupplierPaymentsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'supplier_payments';
    }

    public function title(): string
    {
        return 'Оплаты поставщикам с расчётного счёта';
    }

    public function description(): string
    {
        return 'Платёжные документы «Списание с расчётного счёта» по договорам: кому, сколько и с каким назначением. '
            .'Это только безналичные оплаты из бухгалтерской базы; наличные расчёты и взаимозачёты в них не входят и с '
            .'supplier_settlements не складываются. База заполняется с отставанием: последние дни периода могут быть пусты.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата платежа'),
            new Column('document_id', 'String', 'номер платёжного документа'),
            ...$this->supplierColumnsFor(),
            new Column('contract', 'String', 'договор'),
            new Column('payment_amount', 'Float64', 'сумма платежа', isMoney: true),
            new Column('settlement_amount', 'Float64', 'сумма взаиморасчётов по строке', isMoney: true),
            new Column('vat', 'Float64', 'НДС в платеже', isMoney: true),
            new Column('purpose', 'String', 'назначение платежа'),
        ];
    }

    public function sourceTable(): string
    {
        return 'supplier_payments';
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
        return [
            'Оплаты с расчётного счёта загружены за ограниченный период и с отставанием: последние дни могут быть пусты, это не значит, что оплат не было.',
            'Здесь только безналичные оплаты; наличные расчёты и взаимозачёты не входят.',
        ];
    }

    protected function select(string $where): string
    {
        return 'SELECT date, document_id, supplier, '.$this->supplierSql().', contract, payment_amount, settlement_amount, vat, purpose '
            .'FROM (SELECT t.date AS date, t.document_id AS document_id, '.Fragments::supplierName('t.supplier').' AS supplier, '
            .'t.contract AS contract, t.payment_amount AS payment_amount, t.settlement_amount AS settlement_amount, t.vat AS vat, t.purpose AS purpose '
            .'FROM '.Fragments::table('supplier_payments')." AS t WHERE {$where})";
    }
}

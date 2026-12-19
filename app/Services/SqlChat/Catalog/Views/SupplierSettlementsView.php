<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Взаиморасчёты с поставщиками: движения долга по дням, магазинам и поставщикам.
 */
final class SupplierSettlementsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'supplier_settlements';
    }

    public function title(): string
    {
        return 'Расчёты с поставщиками (движения долга)';
    }

    public function description(): string
    {
        return 'Движения по взаиморасчётам с поставщиками: «Расход» (accrued) — начислено поставщику за поставленный товар, '
            .'«Приход» (repaid) — погашение долга (оплата или зачёт, различить нельзя). Остатка долга на дату в данных НЕТ — '
            .'только движения за ограниченный период. Долг перед поставщиком за период = sum(debt_delta) = начислено минус погашено '
            .'(плюс — долг вырос); называй это «изменение долга за период», а не «долг на сегодня» и не «просрочка». '
            .'Поставщика ищи по supplier_family (все контрагенты семейства) или positionCaseInsensitiveUTF8(supplier, \'текст\') > 0.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата движения'),
            ...$this->storeColumnsFor(),
            ...$this->supplierColumnsFor(),
            new Column('movement', 'String', "вид движения: 'Расход' — начислено, 'Приход' — погашено"),
            new Column('amount', 'Float64', 'сумма движения (всегда не отрицательная)', isMoney: true),
            new Column('accrued', 'Float64', 'начислено поставщику (сумма при movement = Расход, иначе 0)', isMoney: true),
            new Column('repaid', 'Float64', 'погашено поставщику (сумма при movement = Приход, иначе 0)', isMoney: true),
            new Column('debt_delta', 'Float64', 'изменение долга по движению: начислено минус погашено', isMoney: true),
        ];
    }

    public function sourceTable(): string
    {
        return 'supplier_settlements';
    }

    public function categoryColumn(): ?string
    {
        return null;
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Расчёты с поставщиками загружены за ограниченный период: за его пределами данных нет.'];

        if (array_intersect($usedColumns, ['accrued', 'repaid', 'debt_delta', 'amount', 'movement'])) {
            $notes[] = 'Остатка долга на дату в данных нет: известно только, сколько начислено и погашено за период, и как изменился долг.';
        }

        if (array_intersect($usedColumns, ['supplier', 'supplier_family'])) {
            $notes[] = 'Среди поставщиков есть внутренний распределительный центр «Амид РЦ»: его поставки — перемещение внутри компании, а не внешняя закупка.';
        }

        $notes[] = 'Последние дни регистра расчётов могли быть догружены не полностью.';

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT date, store, store_number, supplier, '.$this->supplierSql().', movement, amount, '
            ."if(movement = 'Расход', amount, 0) AS accrued, if(movement = 'Приход', amount, 0) AS repaid, "
            ."if(movement = 'Расход', amount, 0) - if(movement = 'Приход', amount, 0) AS debt_delta "
            .'FROM (SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '
            .Fragments::storeNumber('t.warehouse').' AS store_number, '.Fragments::supplierName('t.supplier').' AS supplier, '
            .'t.movement AS movement, t.amount AS amount '
            .'FROM '.Fragments::table('supplier_settlements')." AS t WHERE {$where})";
    }
}

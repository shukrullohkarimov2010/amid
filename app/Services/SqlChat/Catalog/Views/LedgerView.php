<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Главная книга бухгалтерии: обороты между счетами по дням и организациям. Доступна только администратору (ViewAccess).
 *
 * Название счёта в источнике записано то с кодом («50.01 Касса организации»), то без него: код из названия убирается, чтобы
 * один счёт не распадался на две строки. Общехозяйственные расходы (26) центр через внутренние расчёты (79) переносит на
 * коммерческие расходы магазинов (44.02). Из дебета 44 и 26 вычитаем все кредитовые обороты этих счетов
 * за исключением закрытия на 90. Переносы и их корректировки учитываются на дату проводки.
 */
final class LedgerView extends ViewSpec
{
    public function name(): string
    {
        return 'ledger';
    }

    public function title(): string
    {
        return 'Бухгалтерские проводки (обороты по счетам)';
    }

    public function description(): string
    {
        return 'Бухгалтерские обороты за день по паре счетов. Прибыль=sum(revenue_net)-sum(cost_net)-sum(expense_net). По 44 и 26 общие расходы центра проходят там дважды, используй expense_net. Счета ищи по префиксу. Зарплата 70, налоги 68, счёта 69 (страховые взносы) в данных нет. Начислено по кредиту, выплачено по дебету с кредита 50, 51 или 79. Покажи оба. 57.03 карты, 56 QR. Статей затрат, лиц, контрагентов и остатков нет. Не складывай все проводки или обороты с sales.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата оборота'),
            new Column('organization', 'String', 'организация по бухгалтерии: «Центральный», магазин или «Интернет магазин»; есть не все магазины сети'),
            new Column('store_number', 'Nullable(UInt16)', 'номер магазина организации; у остальных — NULL'),
            new Column('debit_account', 'String', 'счёт дебета, код'),
            new Column('debit_name', 'String', 'счёт дебета, название'),
            new Column('credit_account', 'String', 'счёт кредита, код'),
            new Column('credit_name', 'String', 'счёт кредита, название'),
            new Column('amount', 'Float64', 'сумма оборота (отрицательная — сторно)', isMoney: true),
            new Column('revenue_net', 'Float64', 'выручка по бухгалтерии: кредит счёта 90.01 за вычетом сторно, иначе 0', isMoney: true),
            new Column('cost_net', 'Float64', 'себестоимость продаж по бухгалтерии: дебет счёта 90.02 за вычетом сторно, иначе 0', isMoney: true),
            new Column('expense_net', 'Float64', 'расходы 44 и 26 за вычетом переносов и корректировок, без закрытия на 90', isMoney: true),
            new Column('entries', 'UInt64', 'сколько проводок сложено в строке'),
        ];
    }

    public function sourceTable(): string
    {
        return 'ledger';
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
        $notes = ['Это данные бухгалтерии, а не касс: выручка и себестоимость здесь отличаются от продаж по чекам. Проводки загружены за ограниченный период, и в них есть не все магазины сети.'];

        if (array_intersect($usedColumns, ['expense_net', 'debit_account', 'debit_name', 'credit_account', 'credit_name']) !== []) {
            $notes[] = 'Налоги, оплату труда и общие расходы бухгалтерия проводит с опозданием: последние месяцы могут быть закрыты не полностью, и расходы в них занижены.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        $name = static fn (string $side): string => "trimBoth(if(startsWith(t.{$side}_account_name, concat(t.{$side}_account, ' ')), "
            ."substring(t.{$side}_account_name, length(t.{$side}_account) + 2), t.{$side}_account_name))";

        return "SELECT t.date AS date, t.organization AS organization, toUInt16OrNull(extract(t.organization, 'Магазин (?:Амид-? *)?([0-9]+)')) AS store_number, "
            .'t.debit_account AS debit_account, '.$name('debit').' AS debit_name, t.credit_account AS credit_account, '.$name('credit').' AS credit_name, t.amount AS amount, '
            ."if(startsWith(t.credit_account, '90.01'), t.amount, 0) - if(startsWith(t.debit_account, '90.01'), t.amount, 0) AS revenue_net, "
            ."if(startsWith(t.debit_account, '90.02'), t.amount, 0) - if(startsWith(t.credit_account, '90.02'), t.amount, 0) AS cost_net, "
            ."if(startsWith(t.debit_account, '44') OR startsWith(t.debit_account, '26'), t.amount, 0) "
            ."- if((startsWith(t.credit_account, '44') OR startsWith(t.credit_account, '26')) AND NOT startsWith(t.debit_account, '90'), t.amount, 0) AS expense_net, t.entries AS entries "
            .'FROM '.Fragments::table('ledger')." AS t WHERE {$where}";
    }
}

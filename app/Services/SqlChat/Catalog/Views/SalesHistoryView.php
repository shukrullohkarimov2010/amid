<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

final class SalesHistoryView extends ViewSpec
{
    use CommonColumns;

    public function __construct(private readonly bool $byProduct = false, private readonly bool $includeUnitemized = false) {}

    public function name(): string
    {
        return $this->byProduct ? 'product_sales_history' : 'sales_history';
    }

    public function title(): string
    {
        return $this->byProduct ? 'История продаж по товарам' : 'История выручки по дням и магазинам';
    }

    public function description(): string
    {
        return 'До первого дня чеков — отчёты розницы, с первого дня — только чеки. Суммируй revenue. Количество строк не является числом чеков.';
    }

    public function sourceTable(): string
    {
        return $this->byProduct ? 'retail_report_goods' : 'retail_sales_reports';
    }

    public function categoryColumn(): ?string
    {
        return $this->byProduct ? 'category' : null;
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата продажи'),
            ...$this->storeColumnsFor(),
            new Column('sales_source', 'String', 'Отчёт или Чек'),
            new Column('revenue', 'Decimal(18, 2)', 'выручка', isMoney: true),
            ...($this->byProduct ? [...$this->goodsColumns(), ...$this->quantityColumns()] : []),
        ];
    }

    public function caveats(array $usedColumns): array
    {
        return ['До первой даты чеков использованы отчёты розницы, далее только чеки. В первый день чеки могут быть неполными. По отчётам нельзя определить число чеков и средний чек.'];
    }

    protected function select(string $where): string
    {
        $sales = Fragments::table('sales');
        $reports = Fragments::table($this->sourceTable());
        $keys = 't.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number';
        $goods = ', t.sku AS sku, t.product_name AS product_name, t.category AS category, ';
        $reportFields = $this->byProduct ? $goods."nullIf(t.unit,'') AS unit, t.quantity AS quantity" : '';
        $saleFields = $this->byProduct ? $goods.Fragments::unit('t.sku').' AS unit, t.quantity AS quantity' : '';
        // Единая граница сети, независимо от фильтра конкретного магазина или категории.
        $reportAmount = Fragments::moneyDecimal('t.amount');
        $checkAmount = Fragments::moneyDecimal('t.revenue');
        $union = "SELECT {$keys}, 'Отчёт' AS sales_source, {$reportAmount} AS revenue{$reportFields} FROM {$reports} AS t "
            ."WHERE ({$where}) AND t.date < (SELECT minOrNull(date) FROM {$sales}) "
            ."UNION ALL SELECT {$keys}, 'Чек' AS sales_source, {$checkAmount} AS revenue{$saleFields} FROM {$sales} AS t WHERE {$where}";

        if (! $this->byProduct && $this->includeUnitemized) {
            $union .= " UNION ALL SELECT {$keys}, 'Чек' AS sales_source, {$checkAmount} AS revenue FROM ".Fragments::unitemizedChecks()." AS t WHERE ({$where}) AND t.date >= (SELECT minOrNull(date) FROM {$sales})";
        }

        return $this->byProduct ? 'SELECT *, '.$this->quantitySplitSql()." FROM ({$union})" : $union;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Safety\ClickHouseSqlValidator;
use App\Services\SqlChat\UnsafeSqlException;

final class AmidSemanticCatalog implements SemanticCatalog
{
    /** @var array<string, ViewSpec> */
    private array $views = [];

    /** @var array<string,array{last_date:string|null,last_day_complete:bool}> */
    private array $windows = [];

    public function __construct(private readonly ClickHouseService $warehouse)
    {
        foreach ([
            new Views\SalesView, new Views\ChecksView, new Views\StockView, new Views\StockCoverageView, new Views\ProductsView,
            new Views\StoresView, new Views\PurchasesView, new Views\SupplierReceiptsView,
            new Views\SupplierSettlementsView, new Views\SupplierPaymentsView, new Views\SupplierReturnsView,
            new Views\SuppliersView, new Views\SupplierContractsView, new Views\CustomerReturnsView,
            new Views\WriteoffsView, new Views\TransfersView, new Views\PriceHistoryView,
            new Views\CostHistoryView, new Views\DiscountCardSalesView, new Views\CardPaymentsView,
        ] as $view) {
            $this->views[$view->name()] = $view;
        }
    }

    public function promptText(): string
    {
        $lines = [
            'ФОРМА ЗАПРОСА (ClickHouse): один SELECT к представлениям ниже. Без JOIN и псевдонимов таблиц, без имён баз и «analytics.», '
                .'без WITH, комментариев и точки с запятой; подзапрос допустим в FROM и в IN (…). Колонки только из описания. '
                .'Каждому вычисляемому столбцу давай псевдоним через AS, не равный имени колонки. Без LIMIT результат режется до '.config('sqlchat.row_limit').' строк.',
            'Разрешённые функции: '.implode(', ', ClickHouseSqlValidator::FUNCTIONS).'. Оконные функции — с OVER (…), фильтр по ним — QUALIFY.',
            'ВАЛЮТА: все деньги в данных — сомони. Валюту рубль не называть и знак рубля не ставить.',
            'ПЕРИОД: всегда ограничивай дату: date >= \'2026-11-01\' AND date < \'2026-12-01\' (полуоткрытый интервал). Данные за ограниченный период; '
                .'за его пределами данных нет — это не нули.',
            'ПРАВИЛА:',
            '1. Количество: у товара единица шт или кг. sum(quantity) без GROUP BY unit запрещён — бери quantity_pcs (штуки) и quantity_kg (килограммы) отдельными колонками либо группируй по unit.',
            '2. Себестоимость: cost_known = 0 — себестоимость не заведена, тогда cost и margin = NULL (не равны выручке). Маржа в процентах = 100 * sum(margin) / sum(revenue_with_cost).',
            '3. Неполный день: day_complete = 0 — последний день данных загружен частично, его итоги занижены; не сравнивай его с полными днями.',
            '4. Магазин: «магазин 5» пишется store_number = 5; склады (РЦС1, Центральный склад) — не магазины (store_number IS NULL).',
            '5. Остатки: настоящий остаток — колонки *_real; is_virtual_layer = 1 — условный слой 1С под собственное производство, это не товар.',
            '6. Продажи — это состоявшиеся чеки; возвраты покупателей — только customer_returns. Закупки (purchases) и поступления по накладным (supplier_receipts) — разные источники, не смешивай.',
            '7. Долг перед поставщиком: остатка на дату в данных нет, есть только начислено и погашено за период (supplier_settlements: accrued, repaid, debt_delta). Поставщика ищи по supplier_family или positionCaseInsensitiveUTF8(supplier, \'часть имени\') > 0.',
            '8. Нет строк — не значит «нет данных»: проверяй окно данных и отбор; не придумывай значения.',
            'ПРИМЕРЫ:',
            "SELECT toStartOfMonth(date) AS month, round(sum(revenue), 2) AS total_revenue FROM sales WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY month ORDER BY month",
            "SELECT store, round(sum(revenue), 2) AS total_revenue, round(100 * sum(margin) / nullIf(sum(revenue_with_cost), 0), 1) AS margin_percent FROM sales WHERE store_number = 5 AND date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store",
            "SELECT unit, round(sum(quantity), 1) AS total_quantity FROM sales WHERE category = 'Молоко' AND date >= '2026-11-01' AND date < '2026-12-01' GROUP BY unit",
            "SELECT supplier, round(sum(accrued), 2) AS accrued, round(sum(repaid), 2) AS repaid, round(sum(debt_delta), 2) AS debt_change FROM supplier_settlements WHERE supplier_family = 'Таджеро' AND date >= '2026-09-01' AND date < '2026-12-01' GROUP BY supplier ORDER BY debt_change DESC",
            'ПРЕДСТАВЛЕНИЯ:',
        ];
        $seen = [];
        foreach ($this->views as $name => $view) {
            $lines[] = $name.' — '.$view->title().'. '.$view->description();
            $fields = [];
            foreach ($view->columns() as $column) {
                $detail = $column->promptLine();
                $fields[] = isset($seen[$detail]) ? $column->name : $detail;
                $seen[$detail] = true;
            }
            $lines[] = implode(', ', $fields);
        }

        return implode("\n", $lines);
    }

    public function viewNames(): array
    {
        return array_keys($this->views);
    }

    public function columnsOf(string $view): array
    {
        return isset($this->views[$view]) ? $this->views[$view]->columnNames() : [];
    }

    public function withClause(array $views, ?AccessScope $scope): string
    {
        $definitions = [];
        foreach (array_unique($views) as $name) {
            $view = $this->views[$name] ?? throw new UnsafeSqlException('Нет такого представления.');
            $definitions[] = $view->definition($scope);
        }

        return $definitions === [] ? '' : 'WITH '.implode(",\n", $definitions);
    }

    public function caveatsFor(array $columnsByView): array
    {
        $facts = [];
        foreach ($columnsByView as $name => $columns) {
            array_push($facts, ...$this->views[$name]->caveats($columns));
        }

        return array_values(array_unique($facts));
    }

    public function measureInfo(string $view, string $column): array
    {
        $field = ($this->views[$view] ?? null)?->column($column);

        return ['currency' => $field?->currency(), 'unit' => $field?->unit];
    }

    public function dataWindow(string $view): array
    {
        $spec = $this->views[$view] ?? null;
        $date = $spec?->sourceDateColumn();
        if ($date === null) {
            return ['last_date' => null, 'last_day_complete' => true];
        }

        $table = Fragments::table($spec->sourceTable());

        if (! isset($this->windows[$table])) {
            $complete = $spec->sourceTable() === 'sales' ? 'last_date <= '.Fragments::completeThroughSales() : '1';
            $row = $this->warehouse->readQuery("SELECT maxOrNull(toDate({$date})) AS last_date, {$complete} AS complete FROM {$table}")[0] ?? [];

            $this->windows[$table] = ['last_date' => $row['last_date'] ?? null, 'last_day_complete' => (bool) ($row['complete'] ?? true)];
        }

        return $this->windows[$table];
    }
}

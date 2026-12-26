<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Safety\ClickHouseSqlValidator;
use App\Services\SqlChat\UnsafeSqlException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AmidSemanticCatalog implements SemanticCatalog
{
    /** @var array<string, ViewSpec> */
    private array $views = [];

    /** @var array<string,array{last_date:string|null,last_day_complete:bool,first_date:string|null,loaded?:bool}> */
    private array $windows = [];

    /** @var list<string>|null */
    private ?array $categories = null;

    /** @var array{views: array<string, array{first_date: string|null, last_date: string|null}>, unitemized: bool}|null */
    private ?array $documents = null;

    public function __construct(private readonly ClickHouseService $warehouse)
    {
        foreach ([
            new Views\SalesView, new Views\ChecksView, new Views\StockView, new Views\StockCoverageView, new Views\ProductsView,
            new Views\StoresView, new Views\PurchasesView, new Views\SupplierReceiptsView,
            new Views\SupplierSettlementsView, new Views\SupplierPaymentsView, new Views\SupplierReturnsView,
            new Views\SuppliersView, new Views\SupplierContractsView, new Views\CustomerReturnsView,
            new Views\WriteoffsView, new Views\TransfersView, new Views\PriceHistoryView,
            new Views\CostHistoryView, new Views\DiscountCardSalesView, new Views\CardPaymentsView,
            new Views\SupplierOrdersView, new Views\SupplierItemsView, new Views\StoreSuppliesView, new Views\RecountsView,
            new Views\InventoryCountsView, new Views\StockSurplusesView, new Views\PendingDifferencesView, new Views\StockMovementsView,
            new Views\CashShiftsView, new Views\CustomerSettlementsView, new Views\LedgerView,
            new Views\SalesHistoryView, new Views\SalesHistoryView(byProduct: true),
            ...Views\MartDetailView::all(), ...Views\OperationsView::all(),
        ] as $view) {
            $this->views[$view->name()] = $view;
        }
    }

    public function promptText(): string
    {
        $lines = [
            'ФОРМА ЗАПРОСА (ClickHouse): один SELECT к представлениям ниже. Без имён баз и «analytics.», '
                .'без комментариев и точки с запятой; подзапрос допустим в FROM и в IN (…). Колонки только из описания. '
                .'Каждому вычисляемому столбцу давай псевдоним через AS, не равный имени колонки. Без LIMIT результат режется до '.config('sqlchat.row_limit').' строк.',
            'Разрешённые функции: '.implode(', ', ClickHouseSqlValidator::FUNCTIONS).'. Оконные функции — с OVER (…), фильтр по ним — QUALIFY.',
            'ВАЛЮТА: все деньги в данных — сомони. Валюту рубль не называть и знак рубля не ставить.',
            'ПЕРИОД: всегда ограничивай дату: date >= \'2026-11-01\' AND date < \'2026-12-01\' (полуоткрытый интервал). Данные за ограниченный период; '
                .'за его пределами данных нет — это не нули.',
            'ПРАВИЛА:',
            '1. Количество: у товара единица шт или кг. sum(quantity) без GROUP BY unit запрещён — бери quantity_pcs (штуки) и quantity_kg (килограммы) отдельными колонками либо группируй по unit.',
            '2. Маржа — по строкам с известной себестоимостью: sum(margin_known), процент = 100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0). Колонка margin (как в учёте, по всем строкам) завышена там, где cost_known = 0, — бери её только по просьбе «как в учёте». Долю выручки без себестоимости приложение проверит само и добавит оговорку с числами — не пиши оговорку.',
            '3. Неполный день: day_complete = 0 — последний день данных загружен частично, его итоги занижены; не сравнивай его с полными днями.',
            '4. Магазин: «магазин 5» пишется store_number = 5; склады (РЦС1, Центральный склад) — не магазины (store_number IS NULL).',
            '5. Остатки: настоящий остаток — колонки *_real; is_virtual_layer = 1 — условный слой 1С под собственное производство, это не товар.',
            '6. Продажи — это состоявшиеся чеки; возвраты покупателей — только customer_returns. Закупки (purchases) и поступления по накладным (supplier_receipts) — разные источники, не смешивай. Общий вопрос о выручке, марже, закупках — sales и purchases, а не ledger, customer_settlements или store_supplies.',
            '7. Долг перед поставщиком: остатка на дату в данных нет, есть только начислено и погашено за период (supplier_settlements: accrued, repaid, debt_delta). Поставщика ищи по supplier_family или positionCaseInsensitiveUTF8(supplier, \'часть имени\') > 0.',
            '8. Нет строк — не значит «нет данных»: проверяй окно данных и отбор; не придумывай значения.',
            '10. Час продажи — колонка hour (0–23, местное время чека) в sales и checks; минут нет. «Утром» — 6–11, «днём» — 12–17, «вечером» — 18–23, «ночью» — 0–5: взятые часы называй в assumptions. «По часам», «пиковые часы» — GROUP BY hour ORDER BY hour; обычный день по часам — сумма за час, делённая на uniqExact(date). Канала продаж, типа оплаты и смены в продажах нет; платежи по картам и продажи по дисконтным картам — представления card_payments и discount_card_sales, сами кассовые смены — cash_shifts.',
            '11. «Что покупают вместе с X»: sales с sales не соединяй — отбери чеки с X подзапросом document_id IN (SELECT document_id FROM sales WHERE …), считай остальные товары uniqExact(document_id), сам X и категорию «Пакет Майка» исключи и назови это. Период не назван — последний полный месяц, назови его.',
            '12. Сравнение двух периодов («почему изменилась», «что выросло и упало»): подзапросы не соединяй — sumIf по датам каждого периода в одном SELECT, ORDER BY abs(after - before) DESC; общий итог — sum(…) OVER ().',
            '13. Итог по списку сам не складывай и не пиши a + b + c: приложение добавит его.',
            'ПРИМЕРЫ:',
            "SELECT toStartOfMonth(date) AS month, round(sum(revenue), 2) AS total_revenue FROM sales WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY month ORDER BY month",
            "SELECT store, round(sum(revenue), 2) AS total_revenue, round(100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0), 2) AS margin_percent FROM sales WHERE store_number = 5 AND date >= '2026-11-01' AND date < '2026-12-01' GROUP BY store",
            "SELECT unit, round(sum(quantity), 1) AS total_quantity FROM sales WHERE category = 'Молоко' AND date >= '2026-11-01' AND date < '2026-12-01' GROUP BY unit",
            "SELECT s.product_name, uniqExact(s.document_id) AS receipts FROM sales AS s WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01' AND s.document_id IN (SELECT document_id FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND category = 'Молоко') AND s.category != 'Молоко' GROUP BY s.product_name ORDER BY receipts DESC LIMIT 20",
            "SELECT category, round(sumIf(revenue, date < '2026-11-01'), 2) AS before, round(sumIf(revenue, date >= '2026-11-01'), 2) AS after, round(after - before, 2) AS change FROM sales WHERE date >= '2026-10-01' AND date < '2026-12-01' GROUP BY category ORDER BY abs(change) DESC LIMIT 30",
            "SELECT supplier, round(sum(accrued), 2) AS accrued, round(sum(repaid), 2) AS repaid, round(sum(debt_delta), 2) AS debt_change FROM supplier_settlements WHERE supplier_family = 'Таджеро' AND date >= '2026-09-01' AND date < '2026-12-01' GROUP BY supplier ORDER BY debt_change DESC",
            'ПРЕДСТАВЛЕНИЯ:',
        ];
        $seen = [];
        $available = $this->available();
        $extra = false;
        foreach ($available as $name => $view) {
            if (! $extra && $this->isDocument($view)) {
                $extra = true;
                array_push($lines, ...$this->documentRules($available));
            }
            $lines[] = $name.' — '.$view->title().'. '.$view->description();
            $fields = [];
            foreach ($view->columns() as $column) {
                $detail = $column->promptLine();
                $fields[] = isset($seen[$detail]) ? $column->name : $detail;
                $seen[$detail] = true;
            }
            $lines[] = implode(', ', $fields);
        }

        $columnsByView = [];
        foreach ($available as $name => $view) {
            $columnsByView[$name] = $view->columnNames();
        }
        $lines[] = JoinGraph::describe($columnsByView);

        return implode("\n", $lines);
    }

    /**
     * Дополнительные представления (документы и регистры 1С): их таблицы загружаются отдельно и есть не в каждой витрине.
     */
    private function isDocument(ViewSpec $view): bool
    {
        return $view instanceof Views\MartDetailView || $view instanceof Views\OperationsView || $view instanceof Views\SalesHistoryView;
    }

    /**
     * Представления, о которых знает модель: основные — всегда, дополнительные — только загруженные и не пустые.
     *
     * @return array<string, ViewSpec>
     */
    private function available(): array
    {
        $documents = $this->documents()['views'];

        return array_filter($this->views, fn (ViewSpec $view): bool => ! $this->isDocument($view) || isset($documents[$view->name()]));
    }

    /**
     * Что из дополнительных таблиц загружено и за какие дни — одним запросом на все. Таблица без строк не считается
     * загруженной: такую оставляет первая выгрузка, если она прервалась, и ответ «ноль» по ней был бы неправдой.
     *
     * @return array{views: array<string, array{first_date: string|null, last_date: string|null}>, unitemized: bool}
     */
    private function documents(): array
    {
        if ($this->documents !== null) {
            return $this->documents;
        }

        try {
            return $this->documents = Cache::remember('sqlchat.documents.'.Fragments::db(), 60, fn (): array => $this->readDocuments());
        } catch (Throwable $e) {
            Log::warning('Не удалось проверить, какие документы загружены', ['error' => $e->getMessage()]);

            return $this->documents = ['views' => [], 'unitemized' => false];
        }
    }

    /**
     * @return array{views: array<string, array{first_date: string|null, last_date: string|null}>, unitemized: bool}
     */
    private function readDocuments(): array
    {
        $tables = array_column($this->warehouse->readQuery('SHOW TABLES FROM '.Fragments::db()), 'name');
        $dates = ['sales_unitemized' => 'sale_day'];

        foreach (array_filter($this->views, $this->isDocument(...)) as $view) {
            $dates[$view->sourceTable()] = $view->sourceDateColumn();
        }

        $dates = array_intersect_key($dates, array_flip($tables));

        if ($dates === []) {
            return ['views' => [], 'unitemized' => false];
        }

        $rows = array_column($this->warehouse->readQuery(implode(' UNION ALL ', array_map(
            static fn (string $table, ?string $date): string => "SELECT '{$table}' AS source, count() AS total, "
                .($date === null ? 'NULL AS first_date, NULL AS last_date' : "toString(minOrNull({$date})) AS first_date, toString(maxOrNull({$date})) AS last_date")
                .' FROM '.Fragments::table($table),
            array_keys($dates),
            $dates,
        ))), null, 'source');
        $rows = array_filter($rows, static fn (array $row): bool => (int) $row['total'] > 0);
        $views = [];

        foreach (array_filter($this->views, $this->isDocument(...)) as $name => $view) {
            $row = $rows[$view->sourceTable()] ?? null;

            if ($row === null) {
                continue;
            }

            $window = ['first_date' => $row['first_date'], 'last_date' => $row['last_date']];

            if ($view instanceof Views\SalesHistoryView) {
                $checks = $this->dataWindow('sales');

                // Отчёты нужны только там, где чеков ещё нет; иначе это второе имя тех же продаж.
                if ($checks['first_date'] === null || $window['first_date'] >= $checks['first_date']) {
                    continue;
                }

                $window['last_date'] = $checks['last_date'];
            }

            $views[$name] = $window;
        }

        return ['views' => $views, 'unitemized' => isset($rows['sales_unitemized'])];
    }

    /**
     * @param  array<string, ViewSpec>  $available
     * @return list<string>
     */
    private function documentRules(array $available): array
    {
        $rules = [
            'ДОПОЛНИТЕЛЬНЫЕ ПРЕДСТАВЛЕНИЯ — документы и регистры 1С. Бери их, только когда спрашивают именно об этих документах; общий вопрос о выручке, марже, закупках, остатках, списаниях, '
                .'перемещениях и возвратах — по основным представлениям выше. Одни и те же деньги и товар стоят в нескольких источниках (розница и бухгалтерия, шапка документа и его строки, документ и регистр): '
                .'сравнивать их можно, складывать НЕЛЬЗЯ. Код бухгалтерии accounting_code — не артикул sku, по нему не соединяй.',
        ];

        if (isset($available['sales_history'])) {
            $rules[] = "ПРОДАЖИ ДО ПЕРВЫХ ЧЕКОВ: чеки (sales, checks) есть с {$this->dataWindow('sales')['first_date']}. Выручка за период раньше этой даты или через неё — sales_history"
                .(isset($available['product_sales_history']) ? ', по товарам и категориям — product_sales_history' : '')
                .'. Числа чеков, среднего чека, часов и маржи до этой даты нет: скажи об этом, а не выдавай данные за часть периода за весь период. С sales не складывать.';
        }

        if ($this->documents()['unitemized']) {
            $rules[] = 'ЧЕКИ БЕЗ ТОВАРОВ: в checks есть чеки, у которых в 1С не записаны товары (lines = 0). Их сумма входит в checks, но не в sales, поэтому итог checks может быть немного больше.';
        }

        return $rules;
    }

    public function viewNames(): array
    {
        return array_keys($this->available());
    }

    public function hasView(string $view): bool
    {
        $spec = $this->views[$view] ?? null;

        return $spec !== null && (! $this->isDocument($spec) || isset($this->documents()['views'][$view]));
    }

    public function viewTitle(string $view): string
    {
        return isset($this->views[$view]) ? $this->views[$view]->title() : $view;
    }

    public function viewDescription(string $view): string
    {
        return isset($this->views[$view]) ? $this->views[$view]->description() : '';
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

            // Чек без товаров не относится ни к одной категории: при ограничении по категориям его не видно.
            if (in_array($name, ['checks', 'sales_history'], true) && $scope?->categories === null && $this->documents()['unitemized']) {
                $view = $name === 'checks' ? new Views\ChecksView(includeUnitemized: true) : new Views\SalesHistoryView(includeUnitemized: true);
            }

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

        // Количество без единицы («штуки ИЛИ килограммы»): сумма по строкам разных единиц ничего не значит.
        return ['currency' => $field?->currency(), 'unit' => $field?->unit, 'mixed_units' => $field !== null && $field->unit === null && str_contains($field->description, 'ИЛИ килограммы')];
    }

    public function categoryNames(): array
    {
        if ($this->categories !== null) {
            return $this->categories;
        }

        try {
            return $this->categories = Cache::remember('sqlchat.category_names', 600, fn (): array => array_map('strval', array_column($this->warehouse->readQuery(
                'SELECT DISTINCT category FROM (SELECT category FROM '.Fragments::table('nomenclature').' UNION ALL SELECT category FROM '.Fragments::table('sales').") WHERE category != ''",
            ), 'category')));
        } catch (Throwable $e) {
            Log::warning('Не удалось прочитать список категорий', ['error' => $e->getMessage()]);

            return [];
        }
    }

    public function dataWindow(string $view): array
    {
        $spec = $this->views[$view] ?? null;

        if ($spec !== null && $this->isDocument($spec)) {
            $window = $this->documents()['views'][$view] ?? null;

            return $window === null
                ? ['last_date' => null, 'last_day_complete' => true, 'first_date' => null, 'loaded' => false]
                : [...$window, 'last_day_complete' => ! $spec instanceof Views\SalesHistoryView || $this->dataWindow('sales')['last_day_complete']];
        }

        $date = $spec?->sourceDateColumn();
        if ($date === null) {
            return ['last_date' => null, 'last_day_complete' => true, 'first_date' => null];
        }

        $table = Fragments::table($spec->sourceTable());

        if (! isset($this->windows[$table])) {
            $complete = $spec->sourceTable() === 'sales' ? 'last_date <= '.Fragments::completeThroughSales() : '1';

            try {
                $row = $this->warehouse->readQuery("SELECT maxOrNull(toDate({$date})) AS last_date, minOrNull(toDate({$date})) AS first_date, {$complete} AS complete FROM {$table}")[0] ?? [];
            } catch (DataSourceUnavailableException $e) {
                // Витрина работает, но этой таблицы в ней нет: закрыто одно представление, а не весь чат.
                if ($e->reason() !== DataSourceUnavailableException::REASON_SCHEMA_MISSING) {
                    throw $e;
                }

                return $this->windows[$table] = ['last_date' => null, 'last_day_complete' => true, 'first_date' => null, 'loaded' => false];
            }

            $this->windows[$table] = ['last_date' => $row['last_date'] ?? null, 'last_day_complete' => (bool) ($row['complete'] ?? true), 'first_date' => $row['first_date'] ?? null];
        }

        return $this->windows[$table];
    }
}

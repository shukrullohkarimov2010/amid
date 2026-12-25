<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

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

    /** @var array<string,array{last_date:string|null,last_day_complete:bool,first_date:string|null}> */
    private array $windows = [];

    /** @var list<string>|null */
    private ?array $categories = null;

    public function __construct(private readonly ClickHouseService $warehouse)
    {
        foreach ([
            new Views\SalesView, new Views\ChecksView, new Views\StockView, new Views\StockCoverageView, new Views\ProductsView,
            new Views\StoresView, new Views\PurchasesView, new Views\SupplierReceiptsView,
            new Views\SupplierSettlementsView, new Views\SupplierPaymentsView, new Views\SupplierReturnsView,
            new Views\SuppliersView, new Views\SupplierContractsView, new Views\CustomerReturnsView,
            new Views\WriteoffsView, new Views\TransfersView, new Views\PriceHistoryView,
            new Views\CostHistoryView, new Views\DiscountCardSalesView, new Views\CardPaymentsView,
            ...Views\MartDetailView::all(),
            ...Views\OperationsView::all(),
            new Views\SalesHistoryView, new Views\SalesHistoryView(byProduct: true),
        ] as $view) {
            $this->views[$view->name()] = $view;
        }
    }

    public function promptText(string $question = ''): string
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
            '6. Продажи — это состоявшиеся чеки; возвраты покупателей — только customer_returns. Закупки (purchases) и поступления по накладным (supplier_receipts) — разные источники, не смешивай.',
            '7. Долг перед поставщиком: остатка на дату в данных нет, есть только начислено и погашено за период (supplier_settlements: accrued, repaid, debt_delta). Поставщика ищи по supplier_family или positionCaseInsensitiveUTF8(supplier, \'часть имени\') > 0.',
            '8. Нет строк — не значит «нет данных»: проверяй окно данных и отбор; не придумывай значения.',
            '10. Час продажи — колонка hour (0–23, местное время чека) в sales и checks; минут нет. «Утром» — 6–11, «днём» — 12–17, «вечером» — 18–23, «ночью» — 0–5: взятые часы называй в assumptions. «По часам», «пиковые часы» — GROUP BY hour ORDER BY hour; обычный день по часам — сумма за час, делённая на uniqExact(date). Канала продаж, типа оплаты и смены в продажах нет; платежи по картам и продажи по дисконтным картам — представления card_payments и discount_card_sales.',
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
        $available = $this->publishedViews();
        if (isset($available['sales_history'])) {
            $lines[] = 'Для выручки за период до первых чеков или пересекающий эту дату используй sales_history и укажи sales_source. Число чеков, средний чек, часы и маржа до даты начала sales недоступны. Если даты чеков покрывают лишь часть периода, не выдавай их за весь период.';
            if (isset($available['product_sales_history'])) {
                $lines[] = 'Для ранних продаж по товарам и категориям используй product_sales_history. Не складывай историю с sales или отчётами.';
            }
        }
        $columnsByView = [];
        $priority = [];
        preg_match_all('/[\p{L}_]{4,}/u', mb_strtolower($question), $words);
        $terms = array_unique(array_map(static fn (string $word): string => mb_substr($word, 0, 5), $words[0]));
        $lines[] = 'Не суммируй один факт из разных регистров, шапок и строк. Сверяй отдельно по общему периоду. Коды бухгалтерии не равны SKU. В таблицах без unit не складывай количество разных товаров.';
        foreach ($available as $name => $view) {
            $columnsByView[$name] = $view->columnNames();
            $title = mb_strtolower($name.' '.$view->title());
            $priority[$name] = count(array_filter($terms, static fn (string $term): bool => str_contains($title, $term)));
            $lines[$name] = $name.' — '.$view->title().".\n".implode(', ', $columnsByView[$name]);
        }
        $lines[] = JoinGraph::describe($columnsByView);

        // Сначала сохраняем полный перечень полей. Остаток бюджета отдаём правилам и расшифровкам по теме вопроса.
        arsort($priority);
        $remaining = 28900 - mb_strlen(implode("\n", $lines));
        foreach (array_keys($priority) as $name) {
            $description = ' '.$available[$name]->description();
            if (mb_strlen($description) <= $remaining) {
                $lines[$name] = str_replace("\n", $description."\n", $lines[$name]);
                $remaining -= mb_strlen($description);
            }
        }
        $seen = [];
        foreach (array_keys($priority) as $name) {
            $fields = [];
            foreach ($available[$name]->columns() as $column) {
                $label = ' — '.$column->description;
                $key = $column->name.$label;
                $field = $column->name;
                if (! isset($seen[$key]) && mb_strlen($label) <= $remaining) {
                    $field .= $label;
                    $remaining -= mb_strlen($label);
                    $seen[$key] = true;
                }
                $fields[] = $field;
            }
            $lines[$name] = explode("\n", $lines[$name], 2)[0]."\n".implode(', ', $fields);
        }

        return implode("\n", $lines);
    }

    /** @return list<string> */
    private function publishedTables(): array
    {
        try {
            return Cache::remember('sqlchat.tables.'.Fragments::db(), 60, fn (): array => array_column($this->warehouse->readQuery('SHOW TABLES FROM '.Fragments::db()), 'name'));
        } catch (Throwable $e) {
            Log::warning('Не удалось проверить публикацию документов', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /** @return array<string, ViewSpec> */
    private function publishedViews(): array
    {
        $tables = $this->publishedTables();

        return array_filter($this->views, static function (ViewSpec $view) use ($tables): bool {
            if (! $view instanceof Views\MartDetailView && ! $view instanceof Views\OperationsView && ! $view instanceof Views\SalesHistoryView) {
                return true;
            }
            $name = $view->sourceTable();
            foreach ($tables as $table) {
                if ($table === $name.'_new' || str_ends_with($table, '_'.$name.'_new')) {
                    return false;
                }
            }

            return in_array($name, $tables, true);
        });
    }

    public function viewNames(): array
    {
        return array_keys($this->views);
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
            // Документы без позиций не принадлежат ни одной категории.
            if (in_array($name, ['checks', 'sales_history'], true) && $scope?->categories === null && in_array('sales_unitemized', $this->publishedTables(), true)) {
                $view = $name === 'checks' ? new Views\ChecksView(true) : new Views\SalesHistoryView(includeUnitemized: true);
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
        if ($spec instanceof Views\SalesHistoryView) {
            $history = $this->dataWindow($spec->sourceTable());
            if ($history['first_date'] === null) {
                return $history;
            }
            $checks = $this->dataWindow('sales');
            if ($checks['first_date'] !== null && $history['first_date'] < $checks['first_date']) {
                $checks['first_date'] = $history['first_date'];
            }

            return $checks;
        }
        $date = $spec?->sourceDateColumn();
        if ($date === null || (($spec instanceof Views\MartDetailView || $spec instanceof Views\OperationsView) && ! isset($this->publishedViews()[$view]))) {
            return ['last_date' => null, 'last_day_complete' => true, 'first_date' => null];
        }

        $table = Fragments::table($spec->sourceTable());

        if (! isset($this->windows[$table])) {
            $complete = $spec->sourceTable() === 'sales' ? 'last_date <= '.Fragments::completeThroughSales() : '1';
            $row = $this->warehouse->readQuery("SELECT maxOrNull(toDate({$date})) AS last_date, minOrNull(toDate({$date})) AS first_date, {$complete} AS complete FROM {$table}")[0] ?? [];

            $this->windows[$table] = ['last_date' => $row['last_date'] ?? null, 'last_day_complete' => (bool) ($row['complete'] ?? true), 'first_date' => $row['first_date'] ?? null];
        }

        return $this->windows[$table];
    }
}

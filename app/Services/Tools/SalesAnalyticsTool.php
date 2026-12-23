<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresDataSource;
use App\DTO\ToolCallDefinition;
use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\UnsafeQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\CostRule;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Support\Currency;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Tool for sales analytics queries.
 *
 * ТЗ v2.1 — Section 4.2: Module "Аналитика продаж"
 * F2.1: Revenue, margin, average check by periods, categories, warehouses
 * F2.2: Comparative analysis ("compare March and April sales")
 * F2.3: All numbers strictly from ClickHouse via function calling
 *
 * Senior-level implementation:
 * - All data is retrieved from ClickHouse (data warehouse fed by nightly 1C export)
 * - SQL injection protection via proper ClickHouse string escaping
 * - Date validation (Y-m-d format enforced)
 * - Connection state is cached per-request to avoid redundant health checks
 * - Comparison and summary queries are optimized into single HTTP calls via UNION ALL
 * - If ClickHouse is unavailable, the tool returns an explicit error — it NEVER fabricates data
 */
class SalesAnalyticsTool extends BaseTool implements RequiresDataSource
{
    protected string $permission = 'module.analytics';

    public function __construct(
        private readonly ClickHouseHealthCheck $healthCheck,
    ) {}

    public function dataSourceAvailable(): bool
    {
        return $this->healthCheck->isAvailable();
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'get_sales_analytics',
            description: 'Get sales analytics data including revenue, margin, average check, '
                .'and comparative analysis. All numbers are from the data warehouse (ClickHouse) '
                .'and are 100% factual. Use this for questions about sales performance, '
                .'revenue by period, margin analysis, top products, etc. '
                // Готовые пары «вопрос → аргументы» отсюда убраны намеренно:
                // модель принимала товар из примера за товар из вопроса.
                // Названо назначение показателей, а значения аргументов
                // берутся только из вопроса пользователя.
                .'Choose metric by what is asked: a ranking of products → top_products, '
                .'a figure for a period → revenue, profitability → margin, two periods side by side → '
                .'comparison. Filter values (product, category, warehouse) come from the user question '
                .'only — never from these instructions.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'metric' => [
                        'type' => 'string',
                        'description' => 'The metric to analyze',
                        'enum' => ['revenue', 'margin', 'average_check', 'top_products', 'comparison', 'summary'],
                    ],
                    'period_start' => [
                        'type' => 'string',
                        'description' => 'Start date (YYYY-MM-DD format)',
                    ],
                    'period_end' => [
                        'type' => 'string',
                        'description' => 'End date (YYYY-MM-DD format)',
                    ],
                    'period' => [
                        'type' => 'string',
                        'description' => 'Predefined period (overrides period_start/period_end)',
                        'enum' => ['today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year'],
                    ],
                    'category' => [
                        'type' => 'string',
                        'description' => 'Filter by product category',
                    ],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Filter by warehouse location',
                    ],
                    'group_by' => [
                        'type' => 'string',
                        'description' => 'Group results by',
                        'enum' => ['day', 'week', 'month', 'category', 'warehouse', 'product'],
                    ],
                    'compare_period' => [
                        'type' => 'string',
                        'description' => 'Period to compare against (for comparison metric)',
                        'enum' => ['previous_period', 'same_period_last_year'],
                    ],
                    'compare_start' => [
                        'type' => 'string',
                        'description' => 'Start of an explicit comparison period, YYYY-MM-DD (with compare_end; overrides compare_period)',
                    ],
                    'compare_end' => [
                        'type' => 'string',
                        'description' => 'End of an explicit comparison period, YYYY-MM-DD',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Maximum number of results (for top_products)',
                        'minimum' => 1,
                        'maximum' => 100,
                    ],
                ],
                'required' => ['metric'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $metric = $arguments['metric'] ?? 'summary';
        $periodStart = $arguments['period_start'] ?? null;
        $periodEnd = $arguments['period_end'] ?? null;
        $period = $arguments['period'] ?? null;
        $category = $arguments['category'] ?? null;
        $warehouse = $arguments['warehouse'] ?? null;
        $groupBy = $arguments['group_by'] ?? null;
        $comparePeriod = $arguments['compare_period'] ?? null;
        $limit = min(max((int) ($arguments['limit'] ?? 10), 1), 100);

        // Validate explicit dates if provided
        if ($periodStart !== null && ! $this->isValidDate($periodStart)) {
            return $this->error('period_start must be in YYYY-MM-DD format.');
        }

        if ($periodEnd !== null && ! $this->isValidDate($periodEnd)) {
            return $this->error('period_end must be in YYYY-MM-DD format.');
        }

        // Явный период сравнения: «сентябрь по сравнению с августом» — август, а не предыдущие 28 дней.
        $compareRange = null;
        $compareStart = $arguments['compare_start'] ?? null;
        $compareEnd = $arguments['compare_end'] ?? null;

        if ($compareStart !== null || $compareEnd !== null) {
            if (! is_string($compareStart) || ! is_string($compareEnd) || ! $this->isValidDate($compareStart) || ! $this->isValidDate($compareEnd)) {
                return $this->error('compare_start and compare_end must both be given in YYYY-MM-DD format.');
            }

            $compareRange = $compareStart <= $compareEnd
                ? ['start' => $compareStart, 'end' => $compareEnd]
                : ['start' => $compareEnd, 'end' => $compareStart];
        }

        // Calculate period range
        $meta = null;
        $dateRange = $this->resolveDateRange($period, $periodStart, $periodEnd, $meta);

        // Ensure start <= end
        if ($dateRange['start'] > $dateRange['end']) {
            [$dateRange['start'], $dateRange['end']] = [$dateRange['end'], $dateRange['start']];
        }

        // Quick availability check with cached health state
        if (! $this->healthCheck->isAvailable()) {
            throw DataSourceUnavailableException::clickHouse();
        }

        if (! in_array($metric, self::METRICS, true)) {
            return $this->error("Unknown metric: {$metric}");
        }

        // Название категории и склада сверяется с данными до расчёта: «молочка» вместо «Молочные продукты»
        // или несуществующий склад давали выручку 0 и маржу 0, и ноль читался как ответ.
        $resolver = new FilterValueResolver(app(ClickHouseService::class), app(AnalyticsSchema::class));
        $filterCheck = $resolver->checkNamed(AnalyticsSchema::TABLE_SALES, $arguments, ['category' => 'category', 'warehouse' => 'warehouse']);

        if ($filterCheck['blocked']) {
            return $this->success([
                'metric' => $metric,
                'period' => $dateRange,
                'currency' => Currency::connected(),
                'data_source' => 'clickhouse',
            ] + $resolver->notFoundFields(AnalyticsSchema::TABLE_SALES, $filterCheck), 'Значение отбора не найдено в данных, расчёт не выполнялся.');
        }

        $category = $filterCheck['arguments']['category'] ?? null;
        $warehouse = $filterCheck['arguments']['warehouse'] ?? null;

        $bounds = $this->loadedBounds();
        $periodLabel = is_string($meta['label'] ?? null) ? $meta['label'] : null;

        if ($metric === 'comparison') {
            $result = $this->getComparison($dateRange, $category, $warehouse, $comparePeriod, $compareRange, $bounds, $period, $periodLabel);
        } else {
            // Период целиком вне загруженных данных — это «данных нет», а не ноль.
            $side = $this->coverage($dateRange, $bounds);

            if ($bounds !== null && $side !== 'inside') {
                return $resolver->withNotes($this->noDataForPeriod(
                    $metric,
                    $dateRange,
                    $periodLabel,
                    $side,
                    $bounds,
                    $period,
                    fn (array $range): array => $this->runMetric($metric, $range, $category, $warehouse, $groupBy, $limit),
                ), $filterCheck);
            }

            $result = $this->runMetric($metric, $dateRange, $category, $warehouse, $groupBy, $limit);
        }

        return $this->withPeriodNotes($resolver->withNotes($result, $filterCheck), $bounds, $meta);
    }

    /** Показатели, которые умеет считать инструмент. */
    private const METRICS = ['revenue', 'margin', 'average_check', 'top_products', 'comparison', 'summary'];

    /**
     * Посчитать один показатель за период (кроме сравнения).
     *
     * @param  array{start: string, end: string}  $dateRange
     * @return array<string, mixed>
     */
    private function runMetric(string $metric, array $dateRange, ?string $category, ?string $warehouse, ?string $groupBy, int $limit): array
    {
        return match ($metric) {
            'revenue' => $this->getRevenue($dateRange, $category, $warehouse, $groupBy),
            'margin' => $this->getMargin($dateRange, $category, $warehouse, $groupBy),
            'average_check' => $this->getAverageCheck($dateRange, $category, $warehouse),
            'top_products' => $this->getTopProducts($dateRange, $category, $warehouse, $limit),
            'summary' => $this->getSummary($dateRange, $category, $warehouse),
            default => $this->error("Unknown metric: {$metric}"),
        };
    }

    /**
     * @param  array{start: string, end: string}  $dateRange
     */
    private function getRevenue(array $dateRange, ?string $category, ?string $warehouse, ?string $groupBy): array
    {
        $where = $this->buildWhereClause($dateRange, $category, $warehouse);
        $groupExpr = match ($groupBy) {
            'day' => 'date',
            'week' => 'toMonday(date)',
            'month' => 'toStartOfMonth(date)',
            'category' => 'category',
            'warehouse' => 'warehouse',
            'product' => 'product_name',
            default => 'date',
        };

        $query = "SELECT {$groupExpr} AS group_key, sum(revenue) AS total "
            ."FROM {$this->table('sales')} "
            ."WHERE {$where} "
            .'GROUP BY group_key ORDER BY group_key';

        $rows = $this->queryClickHouse($query);

        if ($rows === null) {
            throw DataSourceUnavailableException::clickHouse();
        }

        if ($rows === []) {
            $this->confirmEmpty($where);

            return $this->success(['metric' => 'revenue', 'period' => $dateRange, 'status' => 'no_data', 'no_data_for_period' => true,
                'conclusion' => 'За выбранный период с указанными условиями продаж не найдено.', 'data_source' => 'clickhouse']);
        }

        $data = array_map(static fn (array $row): array => [
            'date' => $row['group_key'] ?? null,
            'value' => (float) ($row['total'] ?? 0),
        ], $rows);

        return $this->success([
            'metric' => 'revenue',
            'period' => $dateRange,
            'currency' => Currency::connected(),
            'total' => array_sum(array_column($data, 'value')),
            'data' => $data,
            'data_source' => 'clickhouse',
        ]);
    }

    /**
     * @param  array{start: string, end: string}  $dateRange
     */
    private function getMargin(array $dateRange, ?string $category, ?string $warehouse, ?string $groupBy): array
    {
        $where = $this->buildWhereClause($dateRange, $category, $warehouse);

        $query = 'SELECT count() AS source_row_count, '
            .'sum(revenue) AS total_revenue, '
            .'sum(cost) AS total_cost, '
            .CostRule::MARGIN.' AS total_margin, '
            .CostRule::REVENUE.' AS revenue_with_cost '
            ."FROM {$this->table('sales')} "
            ."WHERE {$where}";

        $rows = $this->queryClickHouse($query);

        if ($rows === null) {
            throw DataSourceUnavailableException::clickHouse();
        }

        if ($rows === []) {
            throw DataSourceUnavailableException::clickHouse();
        }
        if (isset($rows[0]['source_row_count']) && (int) $rows[0]['source_row_count'] === 0) {
            $this->confirmEmpty($where);

            return $this->success(['metric' => 'margin', 'period' => $dateRange, 'status' => 'no_data', 'no_data_for_period' => true,
                'conclusion' => 'За выбранный период с указанными условиями продаж не найдено.', 'data_source' => 'clickhouse']);
        }

        $row = $rows[0] ?? [];
        $totalRevenue = (float) ($row['total_revenue'] ?? 0);
        $totalCost = (float) ($row['total_cost'] ?? 0);
        $totalMargin = $this->knownNumber($row['total_margin'] ?? null);
        $revenueWithCost = (float) ($row['revenue_with_cost'] ?? 0);

        return $this->success([
            'metric' => 'margin',
            'period' => $dateRange,
            'currency' => Currency::connected(),
            'total_revenue' => $totalRevenue,
            'total_cost' => $totalCost,
            'total_margin' => $totalMargin,
            'margin_percent' => $totalMargin !== null && $revenueWithCost > 0 ? round(($totalMargin / $revenueWithCost) * 100, 2) : null,
            'revenue_with_cost' => $revenueWithCost,
            'note' => 'Маржа и рентабельность — по строкам продаж с известной себестоимостью.',
            'data_source' => 'clickhouse',
        ]);
    }

    /**
     * @param  array{start: string, end: string}  $dateRange
     */
    private function getAverageCheck(array $dateRange, ?string $category, ?string $warehouse): array
    {
        $where = $this->buildWhereClause($dateRange, $category, $warehouse);

        $query = 'SELECT count() AS source_row_count, '
            .'count(DISTINCT document_id) AS total_transactions, '
            .'sum(revenue) AS total_revenue '
            ."FROM {$this->table('sales')} "
            ."WHERE {$where}";

        $rows = $this->queryClickHouse($query);

        if ($rows === null) {
            throw DataSourceUnavailableException::clickHouse();
        }

        if ($rows === []) {
            throw DataSourceUnavailableException::clickHouse();
        }
        if (isset($rows[0]['source_row_count']) && (int) $rows[0]['source_row_count'] === 0) {
            $this->confirmEmpty($where);

            return $this->success(['metric' => 'average_check', 'period' => $dateRange, 'status' => 'no_data', 'no_data_for_period' => true,
                'conclusion' => 'За выбранный период с указанными условиями продаж не найдено.', 'data_source' => 'clickhouse']);
        }

        $row = $rows[0] ?? [];
        $totalTransactions = (int) ($row['total_transactions'] ?? 0);
        $totalRevenue = (float) ($row['total_revenue'] ?? 0);

        return $this->success([
            'metric' => 'average_check',
            'period' => $dateRange,
            'currency' => Currency::connected(),
            'average_check' => $totalTransactions > 0 ? round($totalRevenue / $totalTransactions, 2) : null,
            'total_transactions' => $totalTransactions,
            'total_revenue' => $totalRevenue,
            'data_source' => 'clickhouse',
        ]);
    }

    /**
     * @param  array{start: string, end: string}  $dateRange
     */
    private function getTopProducts(array $dateRange, ?string $category, ?string $warehouse, int $limit): array
    {
        $where = $this->buildWhereClause($dateRange, $category, $warehouse);

        $query = 'SELECT '
            .'product_name AS name, '
            .'sku, '
            .'sum(revenue) AS revenue, '
            .'sum(quantity) AS quantity '
            ."FROM {$this->table('sales')} "
            ."WHERE {$where} "
            .'GROUP BY name, sku '
            .'ORDER BY revenue DESC '
            ."LIMIT {$limit}";

        $rows = $this->queryClickHouse($query);

        if ($rows === null) {
            throw DataSourceUnavailableException::clickHouse();
        }

        if ($rows === []) {
            $this->confirmEmpty($where);

            return $this->success(['metric' => 'top_products', 'period' => $dateRange, 'status' => 'no_data', 'no_data_for_period' => true,
                'conclusion' => 'За выбранный период с указанными условиями продаж не найдено.', 'data_source' => 'clickhouse']);
        }

        $products = [];
        foreach ($rows as $index => $row) {
            $products[] = [
                'rank' => $index + 1,
                'name' => $row['name'] ?? null,
                'sku' => $row['sku'] ?? null,
                'revenue' => (float) ($row['revenue'] ?? 0),
                'quantity' => (float) ($row['quantity'] ?? 0),
            ];
        }

        return $this->success([
            'metric' => 'top_products',
            'period' => $dateRange,
            'currency' => Currency::connected(),
            'products' => $products,
            'data_source' => 'clickhouse',
        ]);
    }

    /**
     * @param  array{start: string, end: string}  $dateRange
     * @param  array{start: string, end: string}|null  $compareRange
     * @param  array{first: string|null, last: string}|null  $bounds  границы загруженных данных
     * @return array<string, mixed>
     */
    private function getComparison(array $dateRange, ?string $category, ?string $warehouse, ?string $comparePeriod, ?array $compareRange = null, ?array $bounds = null, ?string $period = null, ?string $periodLabel = null): array
    {
        // Determine comparison period
        $comparisonRange = $compareRange ?? match ($comparePeriod) {
            'same_period_last_year' => [
                'start' => date('Y-m-d', strtotime($dateRange['start'].' -1 year')),
                'end' => date('Y-m-d', strtotime($dateRange['end'].' -1 year')),
            ],
            default => $this->previousPeriod($dateRange),
        };

        $currentSide = $this->coverage($dateRange, $bounds);
        $comparisonSide = $this->coverage($comparisonRange, $bounds);

        if ($bounds !== null && ($currentSide !== 'inside' || $comparisonSide !== 'inside')) {
            return $this->noDataForComparison($dateRange, $comparisonRange, $currentSide, $comparisonSide, $bounds, $period, $periodLabel, $category, $warehouse);
        }

        return $this->success(['metric' => 'comparison'] + $this->compareRanges($dateRange, $comparisonRange, $category, $warehouse) + ['data_source' => 'clickhouse']);
    }

    /**
     * Сравнить два отрезка одним запросом и посчитать изменения.
     *
     * @param  array{start: string, end: string}  $dateRange
     * @param  array{start: string, end: string}  $comparisonRange
     * @return array<string, mixed>
     */
    private function compareRanges(array $dateRange, array $comparisonRange, ?string $category, ?string $warehouse): array
    {
        $currentWhere = $this->buildWhereClause($dateRange, $category, $warehouse);
        $comparisonWhere = $this->buildWhereClause($comparisonRange, $category, $warehouse);

        // Optimized: single query via UNION ALL to get both periods in one HTTP call
        $query = 'SELECT sum(revenue) AS revenue, '.CostRule::MARGIN.' AS margin, '.CostRule::REVENUE.' AS revenue_with_cost, count() AS source_row_count, '
            ."'current' AS period_label "
            ."FROM {$this->table('sales')} WHERE {$currentWhere} "
            .'UNION ALL '
            .'SELECT sum(revenue) AS revenue, '.CostRule::MARGIN.' AS margin, '.CostRule::REVENUE.' AS revenue_with_cost, count() AS source_row_count, '
            ."'comparison' AS period_label "
            ."FROM {$this->table('sales')} WHERE {$comparisonWhere}";

        $rows = $this->queryClickHouse($query);

        if ($rows === null) {
            throw DataSourceUnavailableException::clickHouse();
        }

        $sides = [];
        foreach ($rows as $row) {
            $label = $row['period_label'] ?? '';
            if (! in_array($label, ['current', 'comparison'], true) || array_key_exists($label, $sides)
                || ! is_numeric($row['revenue'] ?? 0) || ! is_numeric($row['margin'] ?? 0)) {
                throw DataSourceUnavailableException::clickHouse();
            }
            $sides[$label] = isset($row['source_row_count']) && (int) $row['source_row_count'] === 0
                ? null : ['revenue' => (float) ($row['revenue'] ?? 0), 'margin' => $this->knownNumber($row['margin'] ?? null), 'revenue_with_cost' => (float) ($row['revenue_with_cost'] ?? 0)];
        }
        if (count($sides) !== 2) {
            throw DataSourceUnavailableException::clickHouse();
        }

        $current = $sides['current'];
        $comparison = $sides['comparison'];
        if ($current === null || $comparison === null) {
            $payload = ['current_period' => $dateRange, 'comparison_period' => $comparisonRange, 'currency' => Currency::connected()];
            $missing = [];
            foreach (['current' => $currentWhere, 'comparison' => $comparisonWhere] as $side => $where) {
                $range = $payload[$side.'_period'];
                if ($sides[$side] === null) {
                    $this->confirmEmpty($where);
                    $missing[] = $range['start'].' — '.$range['end'];
                } else {
                    $payload[$side.'_period_only'] = ['period' => $range] + $sides[$side];
                }
            }
            $payload['status'] = count($missing) === 2 ? 'no_data' : 'partial';
            $payload['no_data_for_period'] = count($missing) === 2;
            $payload['conclusion'] = 'Нет строк продаж с заданным отбором за '.implode(' и ', $missing).'. Изменение вычислить нельзя.';

            return $payload;
        }

        $currentRevenue = $current['revenue'];
        $currentMargin = $current['margin'];
        $comparisonRevenue = $comparison['revenue'];
        $comparisonMargin = $comparison['margin'];

        $payload = [
            'current_period' => $dateRange,
            'comparison_period' => $comparisonRange,
            'currency' => Currency::connected(),
            // Рентабельность приходит посчитанной, а не выводится делением.
            //
            // Имея выручку и маржу обоих периодов, модель делила их сама
            // и дописывала «доля прибыли упала до 42 %» — числа, которого
            // в выдаче нет. Рубеж происхождения такой ответ отвергал
            // целиком, и на вопрос «на сколько процентов изменилась
            // выручка» приходило «У меня нет данных» при полных данных.
            // Живой прогон ловил это в трёх случаях из четырёх, каждый
            // раз с новой цифрой: 42,0 %, 24 %, 0,42.
            'current' => [
                'revenue' => $currentRevenue,
                'margin' => $currentMargin,
                'margin_percent' => $currentMargin !== null && $current['revenue_with_cost'] > 0
                    ? round($currentMargin / $current['revenue_with_cost'] * 100, 2)
                    : null,
            ],
            'comparison' => [
                'revenue' => $comparisonRevenue,
                'margin' => $comparisonMargin,
                'margin_percent' => $comparisonMargin !== null && $comparison['revenue_with_cost'] > 0
                    ? round($comparisonMargin / $comparison['revenue_with_cost'] * 100, 2)
                    : null,
            ],
            // Процент от нулевой базы не определён: прежний «0 %» читался как
            // «выручка не изменилась», хотя сравнивать было не с чем.
            'changes' => [
                'revenue_abs' => round($currentRevenue - $comparisonRevenue, 2),
                'revenue_pct' => $comparisonRevenue > 0 ? round((($currentRevenue - $comparisonRevenue) / $comparisonRevenue) * 100, 2) : null,
                'margin_abs' => $currentMargin === null || $comparisonMargin === null ? null : round($currentMargin - $comparisonMargin, 2),
                'margin_pct' => $currentMargin === null || $comparisonMargin === null || $comparisonMargin <= 0 ? null : round((($currentMargin - $comparisonMargin) / $comparisonMargin) * 100, 2),
            ],
        ];

        $parts = [];
        foreach (['revenue' => 'Выручка', 'margin' => 'Маржа'] as $key => $label) {
            if ($payload['changes'][$key.'_abs'] === null) {
                continue;
            }

            $percent = $payload['changes'][$key.'_pct'];
            $parts[] = sprintf('%s за %s – %s относительно %s – %s: изменение на %s%s%s.',
                $label, $dateRange['start'], $dateRange['end'], $comparisonRange['start'], $comparisonRange['end'],
                number_format($payload['changes'][$key.'_abs'], 2, ',', ' '), $payload['currency'] ? ' '.$payload['currency'] : '',
                $percent === null ? ' (процент не определён)' : ' ('.number_format($percent, 2, ',', ' ').' %)');
        }
        $payload['conclusion'] = implode(' ', $parts);

        if ($comparisonRevenue <= 0 || $comparisonMargin <= 0) {
            $payload['changes']['pct_note'] = 'Процент не рассчитан там, где за период сравнения нулевая база: это не «0 %», а отсутствие базы для сравнения.';
        }

        return $payload;
    }

    /**
     * Ответ о сравнении, когда один из периодов вне загруженных данных.
     *
     * Нулей здесь нет намеренно: «выручка за обе недели 0, изменение 0 %» —
     * подмена отсутствия данных нулём. Вместо неё идёт прямое «данных нет»,
     * последняя дата выгрузки и сравнение двух последних загруженных
     * отрезков той же длины.
     *
     * @param  array{start: string, end: string}  $dateRange
     * @param  array{start: string, end: string}  $comparisonRange
     * @param  array{first: string|null, last: string}  $bounds
     * @return array<string, mixed>
     */
    private function noDataForComparison(array $dateRange, array $comparisonRange, string $currentSide, string $comparisonSide, array $bounds, ?string $period, ?string $periodLabel, ?string $category, ?string $warehouse): array
    {
        $last = $bounds['last'];
        $first = $bounds['first'];
        $missing = [];

        if ($currentSide !== 'inside') {
            $missing[] = ($periodLabel !== null ? $periodLabel.' ' : '').'('.$this->rangeText($dateRange).')';
        }

        if ($comparisonSide !== 'inside') {
            $missing[] = 'период сравнения ('.$this->rangeText($comparisonRange).')';
        }

        $beforeStart = $currentSide === 'before' || $comparisonSide === 'before';
        $afterEnd = $currentSide === 'after' || $comparisonSide === 'after';

        $payload = [
            'metric' => 'comparison',
            'no_data_for_period' => true,
            'requested_period' => implode(' и ', $missing),
            'requested_periods' => [
                'current_period' => $dateRange + ['covered' => $currentSide === 'inside'],
                'comparison_period' => $comparisonRange + ['covered' => $comparisonSide === 'inside'],
            ],
            'data_last_available_date' => $last,
            'earliest_loaded_date' => $first,
            'currency' => Currency::connected(),
            'answer_guidance' => sprintf(
                'Данных за запрошенный период в витрине нет (запрошено: %s). Выгрузка из 1С охватывает период%s по %s. '
                    .'Не называй ноль и не называй «0 %%» — это означало бы, что продаж не было или они не изменились, '
                    .'а данных за этот период просто нет. Скажи прямо, что данных нет, и назови последнюю дату данных%s.',
                implode(' и ', $missing),
                $first !== null ? ' с '.$first : '',
                $last,
                $afterEnd ? ' и приведи сравнение из latest_loaded_comparison, назвав его периоды словами' : '',
            ),
            'data_source' => 'clickhouse',
        ];

        // Сравнение с прошлым годом при данных, начинающихся позже: текущий
        // период посчитан, не хватает только базы. Его цифры не прячутся.
        if ($currentSide === 'inside') {
            $current = $this->compareRanges($dateRange, $dateRange, $category, $warehouse)['current'] ?? null;
            if ($current !== null) {
                $payload['current_period_only'] = [
                    'period' => $dateRange,
                    'revenue' => $current['revenue'],
                    'margin' => $current['margin'],
                ];
            }
        }

        if ($afterEnd && ! $beforeStart) {
            $windows = $this->loadedWindows($this->windowKind($dateRange, $period), $bounds, $this->daysOf($dateRange));
            $payload['latest_loaded_comparison'] = $windows === null || $windows['previous'] === null
                ? null
                : ['label' => $windows['title']]
                    + $this->compareRanges(
                        ['start' => $windows['current']['start'], 'end' => $windows['current']['end']],
                        ['start' => $windows['previous']['start'], 'end' => $windows['previous']['end']],
                        $category,
                        $warehouse,
                    )
                    + ['period_labels' => ['current' => $windows['current']['label'], 'comparison' => $windows['previous']['label']]];
        }

        return $this->success($payload, sprintf('Данных за запрошенный период нет — витрина загружена по %s.', $last));
    }

    /**
     * Ответ об одном показателе за период вне загруженных данных.
     *
     * @param  array{start: string, end: string}  $dateRange
     * @param  array{first: string|null, last: string}  $bounds
     * @param  callable(array{start: string, end: string}): array<string, mixed>  $compute
     * @return array<string, mixed>
     */
    private function noDataForPeriod(string $metric, array $dateRange, ?string $periodLabel, string $side, array $bounds, ?string $period, callable $compute): array
    {
        $last = $bounds['last'];
        $first = $bounds['first'];
        $requested = ($periodLabel !== null ? $periodLabel.' ' : '').'('.$this->rangeText($dateRange).')';

        $payload = [
            'metric' => $metric,
            'no_data_for_period' => true,
            'requested_period' => $requested,
            'data_last_available_date' => $last,
            'earliest_loaded_date' => $first,
            'answer_guidance' => $side === 'before'
                ? sprintf(
                    'Данных за запрошенный период в витрине нет (запрошено: %s): она начинается с %s. Не называй ноль — ноль означал бы, что продаж не было, '
                        .'а их просто нет в выгрузке. Скажи прямо, что данных за этот период нет, и назови дату, с которой они есть.',
                    $requested,
                    (string) $first,
                )
                : sprintf(
                    'Данных за запрошенный период в витрине нет (запрошено: %s): выгрузка из 1С доведена до %s. Не называй ноль — ноль означал бы, что продаж не было, '
                        .'а их просто ещё не выгрузили. Скажи прямо, что данных за этот период нет, и приведи числа из latest_loaded_period, '
                        .'назвав его период словами.',
                    $requested,
                    $last,
                ),
            'data_source' => 'clickhouse',
        ];

        if ($side === 'after') {
            $windows = $this->loadedWindows($this->windowKind($dateRange, $period), $bounds, $this->daysOf($dateRange));

            if ($windows !== null) {
                $range = ['start' => $windows['current']['start'], 'end' => $windows['current']['end']];
                $computed = $compute($range);

                $payload['latest_loaded_period'] = [
                    'label' => $windows['current']['label'],
                    'start' => $range['start'],
                    'end' => $range['end'],
                    'data' => $computed['data'] ?? null,
                ];
            }
        }

        return $this->success($payload, sprintf('Данных за запрошенный период нет — витрина загружена по %s.', $last));
    }

    /**
     * Границы загруженных данных по продажам; null — узнать не удалось.
     *
     * Недоступная витрина не должна ронять инструмент: без границ он
     * считает как прежде, а о недоступности скажет сам запрос.
     *
     * @return array{first: string|null, last: string}|null
     */
    private function loadedBounds(): ?array
    {
        try {
            $probe = app(DataFreshnessProbe::class)->probe();
        } catch (\Throwable) {
            return null;
        }

        $last = substr((string) ($probe['sales_last_date'] ?? ''), 0, 10);
        $first = substr((string) ($probe['sales_first_date'] ?? ''), 0, 10);

        if ($last === '') {
            return null;
        }

        return ['first' => $first !== '' ? $first : null, 'last' => $last];
    }

    /**
     * Где период относительно данных: inside — пересекается с ними (хотя бы частично),
     * after — целиком позже последней загруженной даты, before — целиком раньше первой.
     *
     * @param  array{start: string, end: string}  $range
     * @param  array{first: string|null, last: string}|null  $bounds
     */
    private function coverage(array $range, ?array $bounds): string
    {
        if ($bounds === null) {
            return 'inside';
        }

        if ($range['start'] > $bounds['last']) {
            return 'after';
        }

        if ($bounds['first'] !== null && $range['end'] < $bounds['first']) {
            return 'before';
        }

        return 'inside';
    }

    /**
     * @param  array{start: string, end: string}  $range
     */
    private function daysOf(array $range): int
    {
        return (int) (new DateTimeImmutable($range['start']))->diff(new DateTimeImmutable($range['end']))->days + 1;
    }

    /**
     * Какого размера отрезки подставлять взамен выпавшего за данные периода.
     *
     * @param  array{start: string, end: string}  $range
     */
    private function windowKind(array $range, ?string $period): string
    {
        $days = $this->daysOf($range);

        return match (true) {
            $period === 'today' || $period === 'yesterday' || $days === 1 => 'day',
            ($period !== null && str_contains($period, 'week')) || $days === 7 => 'week',
            $period !== null && str_contains($period, 'month') => 'month',
            default => 'rolling',
        };
    }

    /**
     * Два последних загруженных отрезка того же вида, что запрошенный.
     *
     * Неделя — две последние ПОЛНЫЕ недели (понедельник — воскресенье), день —
     * последний загруженный и предыдущий, месяц — последний загруженный
     * и тот же по длине отрезок месяца до него, прочее — скользящие окна
     * запрошенной длины. previous = null, если предыдущий отрезок начинается
     * раньше первой загруженной даты: сравнивать не с чем.
     *
     * @param  array{first: string|null, last: string}  $bounds
     * @return array{title: string, current: array{start: string, end: string, label: string}, previous: array{start: string, end: string, label: string}|null}|null
     */
    private function loadedWindows(string $kind, array $bounds, int $days): ?array
    {
        $last = new DateTimeImmutable($bounds['last']);
        $first = $bounds['first'];
        $fmt = static fn (DateTimeImmutable $date): string => $date->format('Y-m-d');

        switch ($kind) {
            case 'day':
                $current = [$last, $last];
                $previous = [$last->modify('-1 day'), $last->modify('-1 day')];
                $title = 'сравнение двух последних загруженных дней';
                $names = ['последний загруженный день', 'день до него'];
                break;
            case 'week':
                $dayOfWeek = (int) $last->format('N');
                $end = $dayOfWeek === 7 ? $last : $last->modify("-{$dayOfWeek} days");
                $current = [$end->modify('-6 days'), $end];
                $previous = [$end->modify('-13 days'), $end->modify('-7 days')];
                $title = 'сравнение двух последних полных загруженных недель';
                $names = ['последняя полная загруженная неделя', 'неделя до неё'];
                break;
            case 'month':
                $monthStart = $last->modify('first day of this month');
                $previousStart = $monthStart->modify('-1 month');
                $whole = $fmt($last) === $fmt($last->modify('last day of this month'));
                $previousEnd = $whole
                    ? $monthStart->modify('-1 day')
                    : min($previousStart->modify('+'.((int) $last->format('j') - 1).' days'), $monthStart->modify('-1 day'));
                $current = [$monthStart, $last];
                $previous = [$previousStart, $previousEnd];
                $title = $whole
                    ? 'сравнение двух последних полных загруженных месяцев'
                    : 'сравнение последнего загруженного месяца (он загружен не до конца) с тем же по длине отрезком месяца до него';
                $names = $whole
                    ? ['последний полный загруженный месяц', 'месяц до него']
                    : ['последний загруженный месяц, не до конца', 'тот же по длине отрезок предыдущего месяца'];
                break;
            default:
                $length = max(1, min($days, 366));
                $current = [$last->modify('-'.($length - 1).' days'), $last];
                $previous = [$last->modify('-'.(2 * $length - 1).' days'), $last->modify("-{$length} days")];
                $title = sprintf('сравнение двух последних загруженных отрезков по %d дн.', $length);
                $names = ['последний загруженный отрезок', 'отрезок до него'];
        }

        if ($first !== null && $fmt($current[0]) < $first) {
            return null;
        }

        $make = fn (array $span, string $name): array => [
            'start' => $fmt($span[0]),
            'end' => $fmt($span[1]),
            'label' => $name.' ('.$this->rangeText(['start' => $fmt($span[0]), 'end' => $fmt($span[1])]).')',
        ];

        return [
            'title' => $title,
            'current' => $make($current, $names[0]),
            'previous' => $first !== null && $fmt($previous[0]) < $first ? null : $make($previous, $names[1]),
        ];
    }

    /**
     * Период словами: «с 9 по 15 ноября 2026», «15 ноября 2026».
     *
     * @param  array{start: string, end: string}  $range
     */
    private function rangeText(array $range): string
    {
        $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
            'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

        $from = new DateTimeImmutable($range['start']);
        $to = new DateTimeImmutable($range['end']);
        $day = static fn (DateTimeImmutable $date): string => (int) $date->format('j').' '.$months[(int) $date->format('n')];

        if ($from == $to) {
            return $day($to).' '.$to->format('Y');
        }

        if ($from->format('Y') !== $to->format('Y')) {
            return sprintf('с %s %s по %s %s', $day($from), $from->format('Y'), $day($to), $to->format('Y'));
        }

        if ($from->format('Ym') === $to->format('Ym')) {
            return sprintf('с %d по %s %s', (int) $from->format('j'), $day($to), $to->format('Y'));
        }

        return sprintf('с %s по %s %s', $day($from), $day($to), $to->format('Y'));
    }

    /**
     * Дописать к ответу дату последних данных, оговорку о неполном периоде
     * и пометку о сдвиге окна.
     *
     * @param  array<string, mixed>  $result
     * @param  array{first: string|null, last: string}|null  $bounds
     * @param  array<string, mixed>|null  $meta  итог разбора именованного периода
     * @return array<string, mixed>
     */
    private function withPeriodNotes(array $result, ?array $bounds, ?array $meta): array
    {
        if (($result['success'] ?? false) !== true || ! is_array($result['data'] ?? null)) {
            return $result;
        }

        $data = $result['data'];

        if ($bounds !== null) {
            $data['data_last_available_date'] = $bounds['last'];

            foreach (['period', 'current_period', 'comparison_period'] as $key) {
                $range = $data[$key] ?? null;

                if (is_array($range) && isset($range['start'], $range['end']) && $range['start'] <= $bounds['last'] && $range['end'] > $bounds['last']) {
                    $data['period_warning'] = sprintf(
                        'Период загружен не полностью: данные есть по %s, поэтому итог за него неполный.',
                        $bounds['last'],
                    );
                }
            }
        }

        if (($meta['shifted'] ?? false) === true && (int) ($meta['shift_days'] ?? 0) > 1) {
            $data['period_adjustment'] = [
                'requested' => $meta['requested_label'] ?? null,
                'used' => $meta['label'] ?? null,
                'shift_days' => (int) $meta['shift_days'],
            ];
        }

        $result['data'] = $data;

        return $result;
    }

    /**
     * @param  array{start: string, end: string}  $dateRange
     */
    private function getSummary(array $dateRange, ?string $category, ?string $warehouse): array
    {
        $where = $this->buildWhereClause($dateRange, $category, $warehouse);

        // Optimized: single query via UNION ALL to get both aggregates and top category
        $query = 'SELECT '
            ."'' AS category, "
            .'sum(revenue) AS revenue, '
            .CostRule::MARGIN.' AS margin, '
            .CostRule::REVENUE.' AS revenue_with_cost, '
            .'count(DISTINCT document_id) AS total_orders, '
            .'count() AS source_row_count, 1 AS is_summary '
            ."FROM {$this->table('sales')} "
            ."WHERE {$where} "
            .'UNION ALL '
            .'SELECT '
            .'category, '
            .'sum(revenue) AS revenue, '
            .'0 AS margin, '
            .'0 AS revenue_with_cost, '
            .'0 AS total_orders, '
            .'0 AS source_row_count, 0 AS is_summary '
            ."FROM {$this->table('sales')} "
            ."WHERE {$where} "
            .'GROUP BY category ORDER BY revenue DESC LIMIT 1';

        $rows = $this->queryClickHouse($query);

        if ($rows === null) {
            throw DataSourceUnavailableException::clickHouse();
        }

        if ($rows === []) {
            throw DataSourceUnavailableException::clickHouse();
        }
        $summary = array_values(array_filter($rows, static fn (array $item): bool => (int) ($item['is_summary'] ?? 0) === 1))[0] ?? null;
        if ($summary === null) {
            throw DataSourceUnavailableException::clickHouse();
        }
        if (isset($summary['source_row_count']) && (int) $summary['source_row_count'] === 0) {
            $this->confirmEmpty($where);

            return $this->success(['metric' => 'summary', 'period' => $dateRange, 'status' => 'no_data', 'no_data_for_period' => true,
                'conclusion' => 'За выбранный период с указанными условиями продаж не найдено.', 'data_source' => 'clickhouse']);
        }

        $revenue = 0.0;
        $margin = null;
        $revenueWithCost = 0.0;
        $totalOrders = 0;
        $topCategory = null;

        foreach ($rows as $row) {
            if (($row['is_summary'] ?? 0) == 1) {
                $revenue = (float) ($row['revenue'] ?? 0);
                $margin = $this->knownNumber($row['margin'] ?? null);
                $revenueWithCost = (float) ($row['revenue_with_cost'] ?? 0);
                $totalOrders = (int) ($row['total_orders'] ?? 0);
            } else {
                $topCategory = $row['category'] ?? null;
            }
        }

        return $this->success([
            'metric' => 'summary',
            'period' => $dateRange,
            'currency' => Currency::connected(),
            'revenue' => $revenue,
            'margin' => $margin,
            'margin_percent' => $margin !== null && $revenueWithCost > 0 ? round(($margin / $revenueWithCost) * 100, 2) : null,
            'average_check' => $totalOrders > 0 ? round($revenue / $totalOrders, 2) : null,
            'total_orders' => $totalOrders,
            'top_category' => $topCategory,
            'data_source' => 'clickhouse',
        ]);
    }

    /** Сумма, которой может не быть: маржа неизвестна, когда себестоимость не заведена ни в одной строке отбора. */
    private function knownNumber(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Resolve date range from period or explicit dates.
     *
     * @param  array<string, mixed>|null  $meta  сюда кладётся полный итог резольвера (подпись, признак сдвига)
     * @return array{start: string, end: string}
     */
    private function resolveDateRange(?string $period, ?string $periodStart, ?string $periodEnd, ?array &$meta = null): array
    {
        // Именованный период привязывается к последней дате в данных, как во всех остальных
        // инструментах. Прежде «прошлый месяц» считался по календарю от now(): при данных
        // по 28 сентября он давал 1–30 сентября, и «на сколько изменилась выручка» сравнивало
        // 28 дней с 31 — «снизилась на 6,56 %» при росте на 4,2 % на равных отрезках.
        if ($period !== null && $period !== '') {
            try {
                $range = app(PeriodResolver::class)->resolve($period);
                $meta = $range;

                return ['start' => $range['start'], 'end' => $range['end']];
            } catch (\Throwable) {
                // Незнакомое имя периода — ниже обычный календарный разбор.
            }
        }

        return match ($period) {
            'today' => ['start' => now()->format('Y-m-d'), 'end' => now()->format('Y-m-d')],
            'yesterday' => ['start' => now()->subDay()->format('Y-m-d'), 'end' => now()->subDay()->format('Y-m-d')],
            'this_week' => ['start' => now()->startOfWeek()->format('Y-m-d'), 'end' => now()->format('Y-m-d')],
            'last_week' => ['start' => now()->subWeek()->startOfWeek()->format('Y-m-d'), 'end' => now()->subWeek()->endOfWeek()->format('Y-m-d')],
            'this_month' => ['start' => now()->startOfMonth()->format('Y-m-d'), 'end' => now()->format('Y-m-d')],
            'last_month' => ['start' => now()->subMonth()->startOfMonth()->format('Y-m-d'), 'end' => now()->subMonth()->endOfMonth()->format('Y-m-d')],
            'this_quarter' => ['start' => now()->startOfQuarter()->format('Y-m-d'), 'end' => now()->format('Y-m-d')],
            'last_quarter' => ['start' => now()->subQuarter()->startOfQuarter()->format('Y-m-d'), 'end' => now()->subQuarter()->endOfQuarter()->format('Y-m-d')],
            'this_year' => ['start' => now()->startOfYear()->format('Y-m-d'), 'end' => now()->format('Y-m-d')],
            default => [
                'start' => $periodStart ?? now()->subMonth()->format('Y-m-d'),
                'end' => $periodEnd ?? now()->format('Y-m-d'),
            ],
        };
    }

    /**
     * Build a WHERE clause for ClickHouse queries with proper SQL escaping.
     *
     * @param  array{start: string, end: string}  $dateRange
     */
    private function buildWhereClause(array $dateRange, ?string $category, ?string $warehouse): string
    {
        // Dates are already validated as Y-m-d format, safe to inline
        $conditions = [
            "date >= '{$dateRange['start']}'",
            "date <= '{$dateRange['end']}'",
        ];

        if ($category !== null && $category !== '') {
            $conditions[] = "category = '".$this->escapeString($category)."'";
        }

        if ($warehouse !== null && $warehouse !== '') {
            $conditions[] = "warehouse = '".$this->escapeString($warehouse)."'";
        }

        return implode(' AND ', $conditions);
    }

    /**
     * Escape a string for safe use in ClickHouse SQL single-quoted literals.
     *
     * ClickHouse uses backslash escaping inside single-quoted strings.
     * We escape: backslash, single quote, and null byte.
     * This is safer than addslashes() which doesn't handle all edge cases.
     */
    private function escapeString(string $value): string
    {
        return str_replace(
            ['\\', "'", "\0"],
            ['\\\\', "\\'", ''],
            $value
        );
    }

    /**
     * Validate that a string is a valid date in Y-m-d format.
     */
    private function isValidDate(string $date): bool
    {
        $parsed = date_parse($date);

        return $parsed['error_count'] === 0
            && $parsed['warning_count'] === 0
            && isset($parsed['year'], $parsed['month'], $parsed['day']);
    }

    /**
     * Calculate the previous period of equal length.
     *
     * @param  array{start: string, end: string}  $dateRange
     * @return array{start: string, end: string}
     */
    private function previousPeriod(array $dateRange): array
    {
        return PeriodResolver::previousRange($dateRange['start'], $dateRange['end']);
    }

    private function table(string $name): string
    {
        $database = config('services.clickhouse.database', 'analytics');

        return "{$database}.{$name}";
    }

    /**
     * Execute a ClickHouse query and return rows, or null on failure.
     *
     * Запрос идёт через readQuery: сторож read-only плюс отдельная учётная
     * запись с readonly=2 и лимитами. Прежде здесь вызывался query(), то есть
     * единственный инструмент агента, ходивший в витрину под учёткой с правом
     * на запись и в обход сторожа. Ни один инструмент не должен иметь такого
     * пути — исход зависел бы только от того, какой SQL соберёт код.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function queryClickHouse(string $query): ?array
    {
        try {
            return app(ClickHouseService::class)->readQuery($query);
        } catch (UnsafeQueryException $e) {
            // Инструмент собрал запрос, нарушающий политику read-only.
            // Это дефект кода, а не сбой источника: пишем critical, чтобы
            // такое не растворилось среди обычных предупреждений.
            Log::critical('Sales analytics tool produced an unsafe query', [
                'error' => $e->getMessage(),
                'query' => mb_substr($query, 0, 500),
            ]);

            return null;
        } catch (\Throwable $e) {
            Log::warning('ClickHouse query failed for sales analytics', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function confirmEmpty(string $where): void
    {
        $check = $this->queryClickHouse("SELECT count() AS matching_rows FROM {$this->table('sales')} WHERE {$where} LIMIT 1");
        if (! in_array($check[0]['matching_rows'] ?? null, [0, '0'], true)) {
            throw DataSourceUnavailableException::clickHouse();
        }
    }
}

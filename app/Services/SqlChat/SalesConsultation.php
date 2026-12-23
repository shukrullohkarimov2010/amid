<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\DTO\ToolCall;
use App\Enums\AnswerStatus;
use App\Exceptions\DataSourceUnavailableException;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Support\NumberFormat;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;

final readonly class SalesConsultation
{
    private const RETAIL_ITEM = "positionCaseInsensitiveUTF8(product_name, 'Пакет Амид') = 0 AND positionCaseInsensitiveUTF8(product_name, 'Одноразка') = 0";

    public function __construct(private SqlValidator $validator, private SqlExecutor $executor, private SalesAdviceWidgets $widgets, private SemanticCatalog $catalog, private BusinessFacts $businessFacts, private AdviceWriter $writer) {}

    public function answer(SqlPlanRequest $request, SqlPlan $plan, AccessScope $scope): SqlOutcome
    {
        $advice = $plan->consultation;
        $last = $request->turns[array_key_last($request->turns)] ?? [];
        // «Не продаётся» — это залежавшийся запас, а не двадцать позиций с наименьшей выручкой.
        $stale = $advice['scope'] !== 'previous' && preg_match('/не\s+прода[ёею]тся|залежал|неликвид|без\s+продаж/iu', $request->question);
        $lowest = ! $stale && ($advice['scope'] === 'lowest' || (empty($last['selection']) && $advice['goal'] === 'sales'
            && preg_match('/товар\p{L}*.{0,25}(?:меньше|хуже)\s+всего\s+прода/iu', $request->question)));
        $previous = ! $lowest && $advice['scope'] === 'previous';
        // Что человек просит показать: ходовые, медленные или и то и другое. Каждый список считается по всему отбору.
        // Понимает это модель, читая вопрос любыми словами; шаблоны слов — страховка на случай, когда она не отметила.
        $lists = [];
        if (! $previous && ! $stale && config('chat.sql.advice', true)) {
            $lists = array_values(array_intersect(Popularity::LISTS, [
                ...($advice['show'] ?? []), ...Popularity::requestedLists($request->question), ...($lowest ? [Popularity::BOTTOM] : []),
            ]));
        }
        $selection = $previous ? ($last['selection'] ?? null) : ['rows' => [], 'filters' => []];
        if ($selection === null || (! $previous && ! $lowest && $lists === [] && preg_match('/\b(?:они|их|ним|них|эти(?:х|м|ми)?|этот|этого|этой|those|these|them)\b/iu', $request->question))) {
            return $this->clarify('Какие именно товары или магазины нужно разобрать? Укажите название или повторите запрос списка, чтобы я сохранил точный отбор.');
        }

        $selection['filters'] = [...$selection['filters'], ...$plan->filters];
        if (preg_match('/\bмагазин[аеу]?\s*(?:№|номер|-)?\s*(\d+)\b/iu', $request->question, $match)
            && ! array_intersect(['store', 'store_number'], array_column($selection['filters'], 'column'))) {
            return $this->clarify('Не удалось подтвердить отбор по магазину. Уточните номер и название точки.');
        }
        try {
            $conditions = SalesSelection::conditions($selection['filters']);
            if ($selection['shops_only'] ?? false) {
                $conditions[] = 'store_number IS NOT NULL';
            }
            if ($selection['rows'] !== []) {
                $conditions[] = SalesSelection::rowCondition($selection['rows']);
            }
        } catch (PlanFormatException) {
            return $this->clarify('Уточните название товара, категории или номер магазина.');
        }
        $filter = $conditions === [] ? '' : ' AND '.implode(' AND ', $conditions);
        $window = $request->windows['sales'] ?? [];
        if (empty($window['last_date'])) {
            return $this->clarify('Не удалось проверить период загрузки продаж. Повторите вопрос после обновления данных.');
        }
        $through = min(SqlPeriod::shift($request->today, -1), SqlPeriod::shift($window['last_date'], ($window['last_day_complete'] ?? true) ? 0 : -1));
        $period = $request->periodOverride ?? ($plan->periodAssumed ? null : $plan->period) ?? ($previous ? ($last['period'] ?? null) : null);
        $first = $window['first_date'] ?? null;
        $start = max($period['start'] ?? SqlPeriod::shift($through, -27), $first ?? '');
        $end = min($period['end'] ?? $through, $through);
        if ($start > $end) {
            return $this->clarify('В этом периоде нет полностью загруженных дней продаж. За какой другой период провести проверку?');
        }
        $days = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
        $shift = (int) ceil($days / 7) * 7;
        $baseline = SqlPeriod::shift($start, -$shift);
        $compare = $first !== null && $baseline >= $first;
        $baseEnd = SqlPeriod::shift($end, -$shift);
        $dates = "date >= '{$start}' AND date <= '{$end}'";
        $range = $compare ? "(({$dates}) OR (date >= '{$baseline}' AND date <= '{$baseEnd}'))" : $dates;
        $queries = [];
        // «Самый слабый магазин» не назван: его находит код, и весь разбор идёт по нему.
        $picked = null;
        $wanted = $advice['store'] ?? self::storeWanted($request->question);
        if ($wanted !== null && ! $previous && self::storeFilters($selection['filters']) === []) {
            $picked = $this->pickStore($wanted, $dates, $filter, $scope, $queries);
            if ($picked !== null) {
                $condition = ['column' => 'store', 'op' => '=', 'value' => $picked['store']];
                $selection['filters'][] = $condition;
                $filter .= ' AND '.SalesSelection::conditions([$condition])[0];
            }
        }
        $focus = self::storeFocus($selection);
        foreach ($plan->filters as $condition) {
            if ($condition['column'] === 'category' && strtolower($condition['op']) === 'contains') {
                $categories = $this->read("SELECT category FROM sales WHERE day_complete = 1 AND {$dates}{$filter} GROUP BY category ORDER BY category LIMIT 5", $scope, $queries);
                if ($categories === null || count($categories) > 1) {
                    $names = array_column($categories ?? [], 'category');
                    $examples = $names ? ' Среди совпадений есть «'.implode('», «', $names).'».' : '';

                    return $this->clarify('Уточните категорию или название товара, чтобы не смешать разные группы.'.$examples);
                }
            }
        }
        if ($lists !== []) {
            $listed = $this->listed($request, $plan, $lists, $selection, $filter, [
                'start' => $start, 'end' => $end, 'baseline' => $compare ? $baseline : null, 'base_end' => $compare ? $baseEnd : null,
            ], $window['last_date'], $scope);

            return $listed ?? $this->clarify('Не удалось посчитать список товаров по этому отбору. Уточните период, магазин или категорию.');
        }
        $products = [];
        if ($lowest) {
            $limit = preg_match('/\b(?:топ[- ]*)?(\d+)\s+товар/iu', $request->question, $requested) ? (int) $requested[1] : 20;
            if ($limit < 1 || $limit > 100 || preg_match('/\b(?:по количеству|полный список|все товары)\b/iu', $request->question)) {
                return $this->clarify('Для консультации уточните ограниченный список товаров или сначала запросите нужный рейтинг.');
            }
            $products = $this->productSales($dates, $filter, $limit, $scope, $queries);
            if (! $products || array_filter($products, static fn (array $row): bool => empty($row['unit']) || empty($row['product_name']))) {
                return $this->clarify('Не удалось подтвердить список товаров с продажами. Уточните период и магазин.');
            }
            $selection['rows'] = array_map(static fn (array $row): array => ['product_name' => $row['product_name'], 'unit' => $row['unit']], $products);
            $filter .= ' AND '.SalesSelection::rowCondition($selection['rows']);
        }
        $where = "day_complete = 1 AND {$range}".$filter;
        $goal = $stale && ! array_intersect(['product_name', 'sku'], array_column($selection['filters'], 'column')) ? 'stock' : $advice['goal'];
        // Залежалый товар — это остатки: без права на них по такому вопросу советовать не по чему.
        if ($goal === 'stock') {
            ViewAccess::assert(ViewAccess::actor(), ['stock_coverage'], true);
        }
        $periodText = SqlValueFormat::rangeText($start, $end, $request->language);
        $report = new SalesAdviceReport($request->language);
        $labels = $report->labels($selection);
        if ($lowest) {
            $labels[0] = 'позиций, которые берут реже всего (по числу чеков) — '.count($products).' (только с продажами)';
        }
        $interval = ['start' => $start, 'end' => $end, 'named' => null];
        $common = [
            'period' => $interval, 'period_text' => $periodText, 'filters_text' => $labels, 'currency' => 'сомони',
            'data_last_available_date' => $window['last_date'], 'partial_last_day' => false, 'consultation_selection' => $selection,
        ];
        $basis = [
            'goal' => $goal, 'period_text' => $periodText, 'selected_rows' => count($selection['rows']),
            'clipped' => $period !== null && ($start !== $period['start'] || $end !== $period['end']),
            'test_days' => 14, 'demand_days' => 30,
        ];

        // Совет по фактам идёт первым: тяжёлые запросы прежнего отчёта нужны, только если совет не получился.
        if (config('chat.sql.advice', true)) {
            $collected = $this->businessFacts->collect($filter, ['start' => $start, 'end' => $end, 'baseline' => $compare ? $baseline : null, 'base_end' => $compare ? $baseEnd : null], $scope, $goal, $focus);
            $sections = $collected['sections'];
            $heading = 'полные дни продаж за '.$periodText
                .($compare ? ', сравнение с '.SqlValueFormat::rangeText($baseline, $baseEnd, $request->language) : '')
                .'; отбор: '.implode(', ', $labels)
                .($picked === null ? '' : '; '.self::pickedNote($wanted, $picked))
                .($collected['warnings'] === [] ? '' : '; '.implode(', ', $collected['warnings']))
                .($collected['skipped'] === [] ? '' : '; не удалось проверить: '.implode(', ', $collected['skipped']));
            $text = $this->writer->write($request->question, $heading, $sections, $request->language);

            if ($text !== null) {
                if ($previous && array_intersect(['product_name', 'sku'], array_keys($selection['rows'][0] ?? []))) {
                    $products = $this->productSales($dates, $filter, 100, $scope, $queries);
                }
                [$current, $before] = BusinessFacts::periods($sections);
                array_push($queries, ...$collected['queries']);
                $used = implode(' ', $queries);
                $views = array_values(array_filter(['sales', 'stock_coverage', 'writeoffs'], static fn (string $view): bool => str_contains($used, 'FROM '.$view)));
                $titles = array_map($this->catalog->viewTitle(...), $views);
                $facts = $basis + [
                    'products' => $products, 'current' => $current, 'previous' => $before,
                    'comparison_text' => $before ? SqlValueFormat::rangeText($baseline, $baseEnd, $request->language) : null,
                ];
                // Первый раздел — итоги продаж.
                $rows = $sections[0]['rows'] ?? [];

                return $this->answered($request, $plan, "**Что проверено:** {$heading}.\n\n{$text}".$this->marginNote($text, $sections, $request->language), $common + [
                    'rows' => $rows, 'row_count' => count($rows), 'total_rows' => count($rows),
                    'columns' => array_keys($rows[0] ?? []), 'truncated' => false, 'views' => $views, 'view_titles' => $titles,
                    'consultation' => $facts, 'advice_facts' => $sections,
                ], $queries, $facts + ['sections' => $sections, 'view_titles' => $titles], $collected['queries'][0] ?? '', $selection['filters']);
            }
        }

        $totals = "SELECT if(date >= '{$start}', 1, 0) AS current_window, uniqExact(document_id) AS receipts,
            uniqExact(store) AS locations, uniqExact(sku) AS items, uniqExact(product_name) AS names_count,
            round(sum(revenue), 2) AS turnover, round(sum(revenue) / nullIf(uniqExact(document_id), 0), 2) AS per_receipt,
            round(sum(quantity_pcs), 3) AS pieces, round(sum(quantity_kg), 3) AS weight,
            countIf(unit IS NULL) AS unknown_units, countIf(cost_known = 0) AS missing_cost,
            count() AS sales_lines, round(sum(margin_known), 2) AS known_profit
            FROM sales WHERE {$where} GROUP BY current_window ORDER BY current_window DESC";
        $summary = $this->read($totals, $scope, $queries);
        if ($summary === null) {
            return $this->clarify('Не удалось проверить продажи по всему отбору. Попробуйте меньший список или более короткий период.');
        }
        $current = (int) ($summary[0]['current_window'] ?? 0) === 1 ? $summary[0] : null;
        $before = $compare && isset($summary[1]) ? $summary[1] : null;
        $stockOpen = ViewAccess::allows(ViewAccess::actor(), ViewAccess::WAREHOUSE_VIEWS);
        $stock = ! $stockOpen ? null : $this->read("SELECT sku, product_name, store, unit, as_of, sales_through,
            round(available_real, 3) AS available, days_without_sales, is_shortage, round(days_of_supply, 1) AS supply,
            row_number() OVER (PARTITION BY is_shortage ORDER BY value_at_cost DESC NULLS LAST, days_without_sales DESC, sku, store) AS priority_rank
            FROM stock_coverage WHERE store_number IS NOT NULL AND unit IS NOT NULL AND as_of IS NOT NULL
            AND (is_shortage = 1 OR (available_real > 0 AND days_without_sales >= 30)){$filter}
            QUALIFY priority_rank <= 2 ORDER BY is_shortage DESC, priority_rank", $scope, $queries);

        if ($current === null && ! $stock) {
            return $this->clarify('По этому отбору не нашёл продаж за полные дни и не подтвердил проблему с запасом. Уточните товар, магазин или период.');
        }
        $spot = null;
        $pair = null;
        if ($current !== null) {
            $order = match ($goal) {
                'margin' => 'unpriced_revenue DESC, profit_amount ASC',
                'price', 'basket' => 'receipt_count DESC',
                default => $before ? 'lost_revenue DESC, receipt_count DESC' : 'receipt_count DESC',
            };
            $retail = self::RETAIL_ITEM;
            $eligible = $goal === 'basket' ? " AND {$retail}" : '';
            $having = $goal === 'sales' && $before ? '' : 'HAVING receipt_count > 0';
            $detail = $this->read("SELECT store, sku, product_name, unit,
                uniqExactIf(document_id, date >= '{$start}') AS receipt_count,
                round(sumIf(revenue, date >= '{$start}'), 2) AS amount_now,
                round(sumIf(revenue, date < '{$start}'), 2) AS amount_before,
                round(amount_before - amount_now, 2) AS lost_revenue,
                round(sumIf(revenue, date >= '{$start}' AND cost_known = 0), 2) AS unpriced_revenue,
                round(sumIf(margin_known, date >= '{$start}'), 2) AS profit_amount,
                round(amount_now / nullIf(sumIf(quantity, date >= '{$start}'), 0), 2) AS price_now,
                round(amount_before / nullIf(sumIf(quantity, date < '{$start}'), 0), 2) AS price_before
                FROM sales WHERE {$where}{$eligible} GROUP BY store, sku, product_name, unit
                {$having} ORDER BY {$order}, sku, store LIMIT 1", $scope, $queries);
            $spot = $detail[0] ?? null;
            if (in_array($goal, ['sales', 'basket'], true) && ($spot['receipt_count'] ?? 0) >= 30
                && ! preg_match('/пакет амид|одноразка/iu', $spot['product_name'])) {
                $shop = SqlEscaper::literal($spot['store']);
                $sku = SqlEscaper::literal($spot['sku']);
                $item = SqlEscaper::literal($spot['product_name']);
                $inShop = "day_complete = 1 AND {$dates} AND store = {$shop}";
                $unit = $spot['unit'] === null ? 'unit IS NULL' : 'unit = '.SqlEscaper::literal($spot['unit']);
                $shopTotal = $this->read("SELECT uniqExact(document_id) AS shop_checks FROM sales WHERE {$inShop}", $scope, $queries);
                $all = (int) ($shopTotal[0]['shop_checks'] ?? 0);
                $with = (int) $spot['receipt_count'];
                if ($all - $with >= 30) {
                    $pairs = $this->read("SELECT product_name, uniqExact(document_id) AS companion_checks,
                        uniqExactIf(document_id, document_id IN
                        (SELECT document_id FROM sales WHERE {$inShop} AND sku = {$sku} AND product_name = {$item} AND {$unit}{$filter})) AS together
                        FROM sales WHERE {$inShop} AND sku != {$sku} AND product_name != {$item} AND {$retail}
                        GROUP BY product_name HAVING together >= 10 AND together * {$all} > companion_checks * {$with}
                        ORDER BY together DESC, product_name LIMIT 1", $scope, $queries);
                    if (isset($pairs[0])) {
                        $pair = $pairs[0] + [
                            'with_pct' => round(100 * $pairs[0]['together'] / $with, 2),
                            'without_pct' => round(100 * ($pairs[0]['companion_checks'] - $pairs[0]['together']) / ($all - $with), 2),
                            'shop_checks' => $all,
                        ];
                    }
                }
            }
        }

        if ($current !== null && $previous && $products === [] && array_intersect(['product_name', 'sku'], array_keys($selection['rows'][0] ?? []))) {
            $products = $this->productSales($dates, $filter, 100, $scope, $queries);
        }
        $facts = $basis + [
            'products' => $products,
            'comparison_text' => $before ? SqlValueFormat::rangeText($baseline, $baseEnd, $request->language) : null,
            'current' => $current, 'previous' => $before, 'stock' => $stock, 'spot' => $spot, 'pair' => $pair, 'stock_closed' => ! $stockOpen,
        ];
        $views = $stock === null ? ['sales'] : ['sales', 'stock_coverage'];

        // Запасной отчёт шаблоном: кого приложение сочло самым слабым или сильным, сказано и в нём.
        $note = $picked === null ? '' : '**Какой магазин разобран:** '.self::pickedNote($wanted, $picked).".\n\n";

        return $this->answered($request, $plan, $note.$report->compose($facts, $labels), $common + [
            'rows' => $summary, 'row_count' => count($summary), 'total_rows' => count($summary),
            'columns' => array_keys($summary[0] ?? []), 'truncated' => false, 'views' => $views,
            'view_titles' => array_map($this->catalog->viewTitle(...), $views),
            'consultation' => $facts, 'advice_facts' => [],
        ], $queries, $facts, $totals, $selection['filters']);
    }

    /**
     * Просит ли вопрос разобрать самый слабый или самый сильный магазин, не называя его. Обычно это отмечает модель;
     * слова — страховка на случай, когда она не отметила.
     *
     * @return 'weakest'|'strongest'|null
     */
    private static function storeWanted(string $question): ?string
    {
        $shop = '(?:магазин|филиал|торгов\p{L}+\s+точк)';

        return match (true) {
            preg_match('/(?<![\p{L}])(?:слаб|отста|худш|проблемн)\p{L}*\s+(?:\p{L}+\s+)?'.$shop.'|(?<![\p{L}])сам\p{L}*\s+плох\p{L}*\s+'.$shop.'|'.$shop.'\p{L}*\s+с\s+(?:самой\s+)?(?:наименьш|низк|маленьк|меньш)\p{L}*\s+выручк/iu', $question) === 1 => 'weakest',
            preg_match('/(?<![\p{L}])(?:сильн(?:ый|ом|ого|ому|ым)|сильнейш\p{L}*|лучш(?:ий|ем|его|ему|им)|успешн\p{L}*)\s+'.$shop.'/iu', $question) === 1 => 'strongest',
            default => null,
        };
    }

    /**
     * @param  list<array{column:string,op:string,value:mixed}>  $filters
     * @return list<array{column:string,op:string,value:mixed}>
     */
    private static function storeFilters(array $filters): array
    {
        return array_values(array_filter($filters, static fn (array $filter): bool => in_array($filter['column'], ['store', 'store_number'], true)));
    }

    /**
     * Разбирается один магазин: его условие и тот же отбор без него — для сравнения с остальными.
     *
     * @param  array{rows:list<array<string,string|int>>,filters:list<array{column:string,op:string,value:mixed}>}  $selection
     * @return array{peers: string, condition: string}|null
     */
    private static function storeFocus(array $selection): ?array
    {
        $own = self::storeFilters($selection['filters']);

        if (count($own) !== 1 || $own[0]['op'] !== '=' || $selection['rows'] !== []) {
            return null;
        }

        $others = SalesSelection::conditions(array_values(array_filter($selection['filters'], static fn (array $filter): bool => $filter !== $own[0])));

        return [
            'condition' => SalesSelection::conditions($own)[0],
            'peers' => $others === [] ? '' : ' AND '.implode(' AND ', $others),
        ];
    }

    /**
     * Самый слабый или сильный по выручке за день среди магазинов, торговавших весь период: открытый или простоявший
     * магазин слабым не считается.
     *
     * @param  list<string>  $queries
     * @return array{store: string, skipped: list<string>}|null
     */
    private function pickStore(string $wanted, string $dates, string $filter, AccessScope $scope, array &$queries): ?array
    {
        $rows = $this->read("SELECT store, uniqExact(date) AS days, round(sum(revenue) / nullIf(uniqExact(date), 0), 2) AS revenue_per_day
            FROM sales WHERE day_complete = 1 AND {$dates}{$filter} AND store_number IS NOT NULL
            GROUP BY store ORDER BY revenue_per_day, store LIMIT 100", $scope, $queries) ?? [];

        if (count($rows) < 2) {
            return null;
        }

        $full = 0.8 * max(array_map(static fn (array $row): int => (int) ($row['days'] ?? 0), $rows));
        $regular = array_values(array_filter($rows, static fn (array $row): bool => (int) ($row['days'] ?? 0) >= $full));
        $skipped = array_values(array_map(static fn (array $row): string => (string) $row['store'], array_filter($rows, static fn (array $row): bool => (int) ($row['days'] ?? 0) < $full)));

        if (count($regular) < 2) {
            return null;
        }

        return ['store' => (string) $regular[$wanted === 'weakest' ? 0 : count($regular) - 1]['store'], 'skipped' => $skipped];
    }

    /**
     * @param  array{store: string, skipped: list<string>}  $picked
     */
    private static function pickedNote(string $wanted, array $picked): string
    {
        return ($wanted === 'weakest' ? 'самым слабым' : 'самым сильным').' считаю «'.$picked['store'].'»: по выручке в среднем за день среди магазинов, торговавших весь период'
            .($picked['skipped'] === [] ? '' : ' (не сравнивались, торговали не все дни: «'.implode('», «', array_slice($picked['skipped'], 0, 3)).'»)');
    }

    /**
     * @param  array<string,mixed>  $data  данные результата, по которым проверяются числа ответа
     * @param  list<string>  $queries
     * @param  array<string,mixed>  $widgetFacts
     * @param  list<array<string,mixed>>  $filters
     */
    private function answered(SqlPlanRequest $request, SqlPlan $plan, string $content, array $data, array $queries, array $widgetFacts, string $sql, array $filters): SqlOutcome
    {
        $snapshot = in_array('stock_coverage', $data['views'], true) ? ' Снимок запасов относится к дате последней выгрузки.' : '';
        $data['answer_appendix'] = "**Как получено.** Проверены полные дни продаж.{$snapshot}\n\n"
            .implode("\n\n", array_map(static fn (string $query): string => "```sqlquery\n{$query}\n```", $queries));
        $call = new ToolCall(
            id: 'sql_'.bin2hex(random_bytes(4)), name: 'sql_query',
            arguments: ['question' => $request->question, 'filters' => $filters],
            result: ['success' => true, 'data' => $data],
        );
        $turn = ['question' => $request->question, 'interpretation' => $plan->interpretation, 'sql' => $sql, 'period' => $data['period']];

        return new SqlOutcome(SqlOutcome::ANSWER, $content, AnswerStatus::Ok,
            toolCalls: [$call], widgets: $this->widgets->build($widgetFacts), extra: ['engine' => 'sql', 'interpretation' => $plan->interpretation, 'sql_turn' => $turn]);
    }

    /**
     * @param  list<string>  $queries
     * @return list<array<string,scalar|null>>
     */
    private function productSales(string $dates, string $filter, int $limit, AccessScope $scope, array &$queries): array
    {
        return $this->read("SELECT product_name, unit, uniqExact(document_id) AS receipts, round(sum(quantity), 3) AS sold, round(sum(revenue), 2) AS turnover
            FROM sales WHERE day_complete = 1 AND {$dates}{$filter}
            GROUP BY product_name, unit ORDER BY receipts, turnover, product_name, unit LIMIT {$limit}", $scope, $queries) ?? [];
    }

    /**
     * Совет на вопрос, в котором просят показать ходовые и (или) медленные товары.
     *
     * Списки считает и печатает код — по числу чеков и по всему отбору, поэтому ни одна часть вопроса не теряется
     * и ходовые не выбираются из медленных. Модель пишет только совет по этим же строкам.
     *
     * @param  list<'top'|'bottom'>  $lists
     * @param  array{rows:list<array<string,string|int>>,filters:list<array{column:string,op:string,value:mixed}>}  $selection
     * @param  array{start: string, end: string, baseline: string|null, base_end: string|null}  $days
     */
    private function listed(SqlPlanRequest $request, SqlPlan $plan, array $lists, array $selection, string $filter, array $days, string $lastDate, AccessScope $scope): ?SqlOutcome
    {
        // Названная в вопросе мера важнее; иначе та, что поняла модель (опечатки, другие слова); иначе чеки.
        $measure = Popularity::measure($request->question);
        if ($measure === 'receipts') {
            $measure = $plan->consultation['by'] ?? $measure;
        }
        $limit = preg_match('/(?<!\p{L})(?:топ|top)[\s-]*(\d{1,2})(?!\d)|(?<!\d)(\d{1,2})\s+(?:сам\p{L}*|товар\p{L}*|позици\p{L}*)/iu', $request->question, $asked)
            ? max(1, min(50, (int) ($asked[2] ?? $asked[1]))) : (count($lists) > 1 ? 10 : 20);
        $bags = preg_match('/пакет/iu', $request->question) ? '' : ' AND '.Popularity::WITHOUT_BAGS;
        $where = "day_complete = 1 AND date >= '{$days['start']}' AND date <= '{$days['end']}'{$filter}";
        $by = ['money' => 'turnover', 'quantity' => 'sold', 'receipts' => 'receipts'][$measure];
        $measured = ['money' => 'по выручке', 'quantity' => 'по количеству, отдельно кг и шт', 'receipts' => 'по числу чеков'][$measure];
        $queries = [];
        $sections = [];
        $rows = [];

        $stocked = false;
        $onShelf = "store_number IS NOT NULL AND available_real > 0{$filter}";
        $stockOpen = ViewAccess::allows(ViewAccess::actor(), ViewAccess::WAREHOUSE_VIEWS);

        foreach ([Popularity::TOP, Popularity::BOTTOM] as $list) {
            if (! in_array($list, $lists, true)) {
                continue;
            }
            // Что «медленно продаётся» — это то, что лежит на полке: без остатка советовать нечего. При равном числе чеков
            // первыми идут более дорогие продажи, иначе список заполняют копеечные разовые мелочи.
            $top = $list === Popularity::TOP;
            $order = $by.($top ? ' DESC' : '').', turnover DESC, product_name, unit';
            $ranked = $this->cut($measure, $order, $limit);
            // Не стрелочная функция: та получает копию $queries, и запрос списка пропадает из «Как получено».
            $ranking = function (string $only) use ($where, $bags, $ranked, $scope, &$queries): ?array {
                return $this->read("SELECT product_name, unit, uniqExact(document_id) AS receipts,
                    round(sum(quantity), 3) AS sold, round(sum(revenue), 2) AS turnover, uniqExact(store) AS locations,
                    count() OVER () AS positions, countIf(uniqExact(document_id) = 1) OVER () AS single
                    FROM sales WHERE {$where}{$bags}{$only} GROUP BY product_name, unit {$ranked}", $scope, $queries);
            };
            $found = $top || ! $stockOpen ? null : $ranking(" AND sku IN (SELECT sku FROM stock WHERE {$onShelf})");
            $shelved = (bool) $found;
            $found = $found ?: $ranking('');
            if (! $found) {
                return null;
            }
            $counts[$list] = ['positions' => (int) ($found[0]['positions'] ?? 0), 'single' => (int) ($found[0]['single'] ?? 0)];
            $rows[$list] = array_map(static fn (array $row): array => array_diff_key($row, ['positions' => 0, 'single' => 0]), $found);
            if ($shelved) {
                $stocked = true;
                $rows[$list] = $this->withStock($rows[$list], $onShelf, $scope, $queries);
            }
        }

        $titles = [Popularity::TOP => 'Берут чаще всего', Popularity::BOTTOM => 'Берут реже всего'];
        foreach ($rows as $list => $found) {
            $note = $measured.($bags === '' ? '' : ', кассовые пакеты не считаются');
            if ($list === Popularity::BOTTOM && $stocked) {
                $note .= '; только товары с остатком в магазинах, при равенстве первыми более дорогие';
            }
            $sections[] = ['title' => $titles[$list], 'note' => $note, 'rows' => $found];
        }

        $goal = $plan->consultation['goal'];
        $collected = $this->businessFacts->collect($filter, $days, $scope, in_array($goal, ['sales', 'stock', 'general'], true) ? 'lists' : $goal);
        [$current, $before] = BusinessFacts::periods($collected['sections']);
        $sections = [...$sections, ...$collected['sections']];
        array_push($queries, ...$collected['queries']);

        $periodText = SqlValueFormat::rangeText($days['start'], $days['end'], $request->language);
        $comparison = $before ? SqlValueFormat::rangeText($days['baseline'], $days['base_end'], $request->language) : null;
        $labels = (new SalesAdviceReport($request->language))->labels($selection);
        $heading = 'полные дни продаж за '.$periodText.'; отбор: '.implode(', ', $labels)
            .'; списки товаров — '.$measured.($bags === '' ? '' : ', кассовые пакеты не считаются')
            .($collected['warnings'] === [] ? '' : '; '.implode(', ', $collected['warnings']));
        $text = $this->writer->write($request->question, $heading.' (списки уже показаны человеку таблицами)', $sections, $request->language);

        $blocks = [];
        foreach ($rows as $list => $found) {
            $note = '';
            if ($list === Popularity::BOTTOM) {
                $all = $this->count($counts[$list]['positions'], $request->language);
                $once = $this->count($counts[$list]['single'], $request->language);
                $note = $stocked
                    ? " Только то, что есть в остатке магазинов: таких позиций с продажами {$all}, из них с одним чеком — {$once}. При равном числе чеков первыми — более дорогие."
                    : " Только товары с продажами за период: всего позиций {$all}, из них с одним чеком — {$once}.";
            }
            $blocks[] = '**'.$titles[$list].'** ('.$measured.($bags === '' ? '' : ', без кассовых пакетов').').'.$note."\n\n".$this->markdown($found, $request->language);
        }
        $blocks[] = $text === null ? 'Совет составить не удалось. Списки выше посчитаны по данным — повторите вопрос, чтобы получить рекомендации.'
            : $text.$this->marginNote($text, $sections, $request->language);
        $blocks[] = '**Что проверено:** '.$heading.'.';

        // «Как поднять их продажи» после такого ответа относится к медленным, а если их не просили — к показанным.
        $subject = $rows[Popularity::BOTTOM] ?? $rows[Popularity::TOP];
        $selection['rows'] = array_map(static fn (array $row): array => array_filter(['product_name' => $row['product_name'], 'unit' => $row['unit'] ?? null]), $subject);
        $used = implode(' ', $queries);
        $views = array_values(array_filter(['sales', 'stock', 'stock_coverage', 'writeoffs'], static fn (string $view): bool => preg_match('/FROM '.$view.'\b/', $used) === 1));
        $viewTitles = array_map($this->catalog->viewTitle(...), $views);
        $facts = [
            'goal' => $goal, 'period_text' => $periodText, 'selected_rows' => count($selection['rows']), 'clipped' => false,
            'test_days' => 14, 'demand_days' => 30, 'products' => [], 'current' => $current, 'previous' => $before, 'comparison_text' => $comparison,
        ];
        $first = $rows[Popularity::TOP] ?? $rows[Popularity::BOTTOM];

        return $this->answered($request, $plan, implode("\n\n", $blocks), [
            'period' => ['start' => $days['start'], 'end' => $days['end'], 'named' => null], 'period_text' => $periodText,
            'filters_text' => $labels, 'currency' => 'сомони', 'data_last_available_date' => $lastDate, 'partial_last_day' => false,
            'consultation_selection' => $selection, 'rows' => $first, 'row_count' => count($first), 'total_rows' => count($first),
            'columns' => array_keys($first[0]), 'truncated' => false, 'views' => $views, 'view_titles' => $viewTitles,
            'consultation' => $facts, 'advice_facts' => $sections,
            // Числа из подписей списков: проверка ответа блокирует всё, чего нет в данных.
            'list_totals' => $counts,
        ], $queries, $facts + ['sections' => $sections, 'view_titles' => $viewTitles], $queries[0], $selection['filters']);
    }

    private function count(int $value, string $language): string
    {
        return NumberFormat::number($value, 0, $language, "\u{00A0}");
    }

    /**
     * Остаток в магазинах рядом с каждым товаром списка.
     *
     * @param  list<array<string,scalar|null>>  $rows
     * @param  list<string>  $queries
     * @return list<array<string,scalar|null>>
     */
    private function withStock(array $rows, string $onShelf, AccessScope $scope, array &$queries): array
    {
        $names = implode(', ', array_map(static fn (array $row): string => SqlEscaper::literal((string) $row['product_name']), $rows));
        $found = $this->read("SELECT product_name, unit, round(sum(available_real), 3) AS stock_left, round(sum(value_at_cost), 2) AS stock_cost
            FROM stock WHERE {$onShelf} AND product_name IN ({$names}) GROUP BY product_name, unit", $scope, $queries) ?? [];
        $stock = [];
        foreach ($found as $row) {
            $stock[$row['product_name'].'|'.$row['unit']] = $row;
        }

        return array_map(static function (array $row) use ($stock): array {
            $left = $stock[$row['product_name'].'|'.($row['unit'] ?? '')] ?? [];
            unset($row['locations']);

            return $row + ['stock_left' => $left['stock_left'] ?? null, 'stock_cost' => $left['stock_cost'] ?? null];
        }, $rows);
    }

    /** Первые места рейтинга. Килограммы и штуки по количеству не сравниваются: у каждой единицы свои места. */
    private function cut(string $measure, string $order, int $limit): string
    {
        return $measure === 'quantity'
            ? "QUALIFY row_number() OVER (PARTITION BY unit ORDER BY {$order}) <= {$limit} ORDER BY unit, {$order}"
            : "ORDER BY {$order} LIMIT {$limit}";
    }

    /**
     * @param  list<array<string,scalar|null>>  $rows
     */
    private function markdown(array $rows, string $language): string
    {
        $number = static function (mixed $value) use ($language): string {
            if ($value === null || $value === '') {
                return '—';
            }
            $value = (float) $value;
            $decimals = $value === round($value) ? 0 : (round($value, 2) === $value ? 2 : 3);

            return NumberFormat::number($value, $decimals, $language, "\u{00A0}");
        };
        $money = static fn (mixed $value): string => $value === null ? '—' : NumberFormat::number((float) $value, 2, $language, "\u{00A0}");
        $stocked = array_key_exists('stock_left', $rows[0]);
        $lines = [
            '| Товар | Чеков | Продано | Выручка, сомони | '.($stocked ? 'Остаток сейчас | Запас по себестоимости, сомони |' : 'Магазинов |'),
            '|---|---:|---:|---:|---:|'.($stocked ? '---:|' : ''),
        ];

        foreach ($rows as $row) {
            $unit = ' '.($row['unit'] ?? '');
            $cells = [
                str_replace(['|', "\r", "\n"], ['/', ' ', ' '], (string) $row['product_name']),
                $number($row['receipts']),
                trim($number($row['sold']).$unit),
                $money($row['turnover']),
            ];
            $lines[] = '| '.implode(' | ', array_merge($cells, $stocked
                ? [trim($number($row['stock_left']).$unit), $money($row['stock_cost'])]
                : [$number($row['locations'])])).' |';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $queries
     * @return list<array<string,scalar|null>>|null
     */
    private function read(string $sql, AccessScope $scope, array &$queries): ?array
    {
        try {
            $statement = $this->validator->validate($sql);
            $result = $this->executor->run($statement, $scope);
            $queries[] = $statement->sql;

            return $result->rows;
        } catch (UnsafeSqlException|SqlExecutionException|DataSourceUnavailableException $e) {
            Log::warning('Не удалась проверка при консультации по продажам', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function clarify(string $text): SqlOutcome
    {
        return new SqlOutcome(SqlOutcome::DIALOGUE, $text, AnswerStatus::NeedsClarification, extra: ['engine' => 'sql']);
    }

    /**
     * Маржа в совете посчитана только по строкам с известной себестоимостью: без этой оговорки процент читается как по всей выручке.
     *
     * @param  list<array{title?: string, rows?: list<array<string, scalar|null>>}>  $sections
     */
    private function marginNote(string $text, array $sections, string $language): string
    {
        foreach ($sections[0]['rows'] ?? [] as $row) {
            $share = (float) ($row['without_cost_percent'] ?? 0);

            if (($row['period_name'] ?? '') === 'выбранный период' && $share >= 0.5 && preg_match('/марж/iu', $text) === 1) {
                return "\n\nМаржа посчитана только по продажам с известной себестоимостью: у ".NumberFormat::number($share, 1, $language, "\u{00A0}").'% выручки за период себестоимость не заведена.';
            }
        }

        return '';
    }
}

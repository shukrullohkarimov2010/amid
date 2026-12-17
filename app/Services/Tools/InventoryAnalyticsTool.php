<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\SqlEscaper;
use App\Services\Analytics\VirtualStockRule;
use App\Services\Authorization\CategoryScope;
use App\Support\WordStart;

/**
 * Аналитика запасов: оборачиваемость, дней запаса, неликвид, риск нехватки.
 *
 * Сводит текущие остатки с продажами за период — то, чего не делает
 * ни один из существующих инструментов: InventoryTool показывает остаток,
 * SalesAnalyticsTool — продажи, а вопрос «на сколько нам хватит запаса»
 * требует их вместе.
 *
 * Важное ограничение, которое инструмент сообщает в каждом ответе:
 * витрина хранит остатки только на текущий момент, без истории. Поэтому
 * оборачиваемость считается по текущему остатку, а не по среднему за период,
 * и это оценка, а не точный коэффициент. Умолчать об этом означало бы
 * выдать приблизительную цифру за точную.
 */
final class InventoryAnalyticsTool extends AnalyticsBaseTool
{
    protected string $permission = 'module.warehouse';

    private const MAX_ITEMS = 300;

    /**
     * Ниже этого запаса в днях позиция считается рискующей закончиться.
     */
    public const STOCKOUT_DAYS_THRESHOLD = 14;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'inventory_analytics',
            description: 'Аналитика запасов: оборачиваемость, на сколько дней хватит остатка, '
                .'неликвид (товар лежит, но не продаётся), риск нехватки. Отвечает на вопросы '
                .'«что залежалось на складе», «чего скоро не хватит», «насколько эффективно работает запас».',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'description' => 'Что посчитать. coverage_example — пример крупного запаса с продажами, по одному артикулу в одном магазине. По умолчанию overview.',
                        'enum' => ['overview', 'dead_stock', 'stockout_risk', 'turnover', 'coverage_example'],
                    ],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Ограничить анализ одним складом. Точное название узнай через describe_data.',
                    ],
                    'warehouses' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Ограничить анализ несколькими складами сразу — магазинами города или формата.',
                    ],
                    'warehouse_kind' => [
                        'type' => 'string',
                        'enum' => ['stores', 'distribution_centers'],
                        'description' => 'Только магазины (склады, у которых есть продажи) или только распределительные центры.',
                    ],
                    'category' => [
                        'type' => 'string',
                        'description' => 'Ограничить анализ одной категорией. Точное название узнай через describe_data.',
                    ],
                    'query' => [
                        'type' => 'string',
                        'description' => 'Ограничить анализ товарами, чьё наименование начинается этим словом: '
                            .'«молок», «лимонад». Нужно для вопросов вида «на сколько дней хватит запаса молока».',
                    ],
                    'period' => [
                        'type' => 'string',
                        'description' => 'За какой период брать продажи для расчёта. По умолчанию last_90_days.',
                    ],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'include_warehouses' => [
                        'type' => 'boolean',
                        'description' => 'Добавить сравнение складов по дням запаса. Бери только тогда, '
                            .'когда спрашивают, ГДЕ запас лежит хуже: иначе ответ раздувается сравнением '
                            .'одиннадцати площадок там, где спросили одну цифру.',
                    ],
                    'zero_stock_with_sales' => [
                        'type' => 'boolean',
                        'description' => 'Посчитать артикулы, которые продавались за период, а доступного остатка у них нет: «сколько товаров с нулевым остатком, '
                            .'но с продажами в ноябре». Возвращает только этот счёт, без обзора запаса.',
                    ],
                    'include_categories' => [
                        'type' => 'boolean',
                        'description' => 'Разложить стоимость запаса по категориям (action overview): «стоимость остатков по категориям», '
                            .'«топ категорий по стоимости остатков». Условный остаток 1С в категориях отделён от настоящего.',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько позиций вернуть (по умолчанию 25, максимум '.self::MAX_ITEMS.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_ITEMS,
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.warehouse'],
        );
    }

    /**
     * Каждое обращение к таблицам остатков и продаж идёт под ограничением по категориям: условие ставят общий отбор
     * (scopeConditions) и подзапросы, узнающие магазин по продажам, а то, что обошло бы их, останавливает проверка
     * в ClickHouseService. Подтверждено тестом StockCategoryScopeTest.
     *
     * Признак «магазин» (склад, у которого есть продажи) под ограничением определяется по продажам закреплённых
     * категорий: склад, где этих категорий не продавали вовсе, для пользователя не магазин.
     */
    public function enforcesCategoryScope(): bool
    {
        return true;
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $scope = $this->allowedCategories($user);

        // Ни одной категории: запрос не выполняется. «Остатков не найдено» здесь было бы ложью — данные есть, но не открыты.
        if ($scope === []) {
            return $this->noCategoriesRefusal();
        }

        if ($scope === null) {
            return $this->executeScoped($arguments);
        }

        // Ограничение действует на весь вызов, откуда бы он ни пришёл: из чата, из окна магазина, из пересчёта виджета.
        return $this->withCategoryScopeNotice(
            CategoryScope::run($scope, fn (): array => $this->executeScoped($arguments)),
            $scope,
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function executeScoped(array $arguments): array
    {
        return $this->guarded(function () use ($arguments): array {
            $action = (string) ($arguments['action'] ?? 'overview');

            if (! in_array($action, ['overview', 'dead_stock', 'stockout_risk', 'turnover', 'coverage_example'], true)) {
                throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                    'неизвестное действие «%s». Доступны: overview, dead_stock, stockout_risk, turnover, coverage_example',
                    $action,
                ));
            }

            // Без явного периода берём квартал: по нему темп продаж
            // оценивается устойчивее, чем по последним дням.
            $arguments['period'] = $this->stringOrNull($arguments['period'] ?? null)
                ?? ($this->stringOrNull($arguments['period_start'] ?? null) === null ? 'last_90_days' : null);

            $period = $this->resolvePeriod($arguments);

            // Название категории и склада сверяется с данными: «остатков не найдено» по несуществующему
            // названию читалось как «остатков нет», а причина в названии.
            $arguments = $this->verifyNamedValues(
                AnalyticsSchema::TABLE_STOCK,
                $arguments,
                ['category' => 'category', 'warehouse' => 'warehouse', 'warehouses' => 'warehouse'],
                fn (): array => ['action' => $action, 'items' => []] + $this->sourceMeta($period),
            );

            // «Сколько товаров с нулевым остатком, но с продажами»: счёт артикулов, а не обзор запаса. Обзор смешивал пары «товар — магазин»
            // с позициями и дописывал к ответу стоимость запаса, о которой не спрашивали.
            if (($arguments['zero_stock_with_sales'] ?? false) === true) {
                return $this->success($this->zeroStockWithSales($arguments, $period) + $this->sourceMeta($period), 'Артикулы без остатка, но с продажами посчитаны');
            }

            $items = $this->collect($arguments, $period, $action);
            if ($action === 'coverage_example') {
                return $this->success([
                    'action' => $action, 'items' => $items, 'warehouse' => $items[0]['warehouse'] ?? null,
                    'conclusion' => $items === [] ? 'Нет позиции с положительным физическим остатком и продажами за период.' : 'Остаток и продажи относятся к одному артикулу и одному магазину.',
                ] + $this->sourceMeta($period), 'Запас сопоставлен с продажами');
            }

            // Залежавшееся смотрится на двух уровнях сразу: по сети и по парам «артикул × магазин».
            $storeLevel = $action === 'dead_stock' ? $this->storeLevelDeadStock($arguments, $period) : null;

            if ($items === [] && in_array($action, ['dead_stock', 'stockout_risk'], true)) {
                // Остатки есть, а под признак не попала ни одна позиция: «неликвида нет» и «остатков
                // нет» — разные новости. Прежняя фраза «остатков не найдено» читалась как второе.
                $totals = $this->warehouseTotals($arguments, $period);

                if ((int) ($totals['positions'] ?? 0) > 0) {
                    $virtualExcluded = $action === 'dead_stock'
                        ? $this->virtualStockExcluded($arguments, $period)
                        : $this->virtualStock()->disclosure([]);

                    return $this->success([
                        'action' => $action,
                        'items' => [],
                        'totals' => $storeLevel !== null ? $this->withStoreLevelTotals($totals, $storeLevel) : $totals,
                        'conclusion' => $this->scopeNote($arguments).sprintf(
                            'Остатки есть (позиций: %d), но ни одна не подходит под признак «%s». Это достоверный '
                                .'результат, а не отсутствие данных: так и скажи.',
                            (int) $totals['positions'],
                            $action === 'dead_stock' ? 'лежит без продаж' : 'скоро закончится',
                        ).($storeLevel !== null ? $this->storeLevelVerdict($storeLevel, true, $this->stringOrNull($arguments['warehouse'] ?? null), $this->scopeIsNarrowed($arguments)) : '')
                            .$this->virtualStock()->sentence($virtualExcluded),
                        'virtual_stock_excluded' => $virtualExcluded,
                    ] + ($storeLevel !== null ? ['store_level' => $storeLevel] : []) + $this->sourceMeta($period), 'Позиций по признаку нет');
                }
            }

            if ($items === []) {
                return $this->success([
                    'action' => $action,
                    'items' => [],
                    'conclusion' => 'По заданным условиям остатков не найдено. '
                        .'Сообщи пользователю об отсутствии данных.',
                ] + $this->sourceMeta($period), 'Остатков не найдено');
            }

            $limit = max(1, min((int) ($arguments['limit'] ?? 25), self::MAX_ITEMS));

            // Разрез по складам считается по запросу, а не всегда.
            //
            // Сначала он считался безусловно — и вопрос «сколько осталось
            // остатков по напиткам» получал вместе с ответом ещё и сравнение
            // одиннадцати площадок по дням запаса. Полезная нагрузка выросла
            // до трёх килобайт, ответ в ней потерялся, и модель отнесла
            // неликвид к «лежит на складе»: число верное, смысл другой.
            $acrossStores = ($arguments['include_warehouses'] ?? false) === true
                && $this->stringOrNull($arguments['warehouse'] ?? null) === null;

            // Вопрос о нехватке по магазинам отвечается нехваткой по магазинам, а не их запасом на рубль продаж:
            // таблица «стоимость запаса — продано — запас к продажам» не говорит, чего и где не хватает.
            $shortageByStore = $acrossStores && $action === 'stockout_risk'
                ? $this->shortageByStore($arguments, $period)
                : [];

            // Вопрос о залежавшемся без названного магазина — то же: где именно лежит, а не только сколько.
            $deadByStore = $action === 'dead_stock' && $this->stringOrNull($arguments['warehouse'] ?? null) === null
                ? $this->deadByStore($arguments, $period)
                : [];

            $byWarehouse = $acrossStores && $shortageByStore === [] && $deadByStore === []
                ? $this->byWarehouse($arguments, $period, max(1, $period['days']))
                : [];

            $totals = $this->warehouseTotals($arguments, $period);
            $presented = $this->present($action, $items, $limit, $period, $storeLevel !== null ? $this->withStoreLevelTotals($totals, $storeLevel) : $totals, $byWarehouse, $shortageByStore, $deadByStore);

            if ($storeLevel !== null) {
                $presented['store_level'] = $storeLevel;
                $presented['conclusion'] .= $this->storeLevelVerdict($storeLevel, false, $this->stringOrNull($arguments['warehouse'] ?? null), $this->scopeIsNarrowed($arguments));
            }

            // Условный остаток 1С в залежавшееся не входит — и об этом сказано прямо, а не молча: сколько исключено и по какому правилу.
            if (in_array($action, ['dead_stock', 'overview'], true)) {
                $virtualExcluded = $this->virtualStockExcluded($arguments, $period);
                $presented['virtual_stock_excluded'] = $virtualExcluded;
                $presented['conclusion'] .= $this->virtualStock()->sentence($virtualExcluded);
            }

            $byCategory = ($arguments['include_categories'] ?? false) === true;

            if ($action === 'overview' && ((float) ($totals['stock_virtual_value'] ?? 0) > 0 || $byCategory)) {
                $presented['answer_appendix'] = $this->stockValueBreakdown($arguments, $acrossStores && ! $byCategory, $byCategory, $limit);
                $presented['appendix_title'] = 'Стоимость запаса';
                $presented['answer_guidance'] = trim(((string) ($presented['answer_guidance'] ?? '')).' '.$this->stockValueGuidance($totals, $byCategory));
            }

            if ($this->scopeIsNarrowed($arguments)) {
                $presented['conclusion'] = $this->scopeNote($arguments).$presented['conclusion'];
            }

            if (is_string($arguments['warehouse'] ?? null)) {
                $presented['warehouse'] = $arguments['warehouse'];
            }

            return $this->success($presented + $this->sourceMeta($period), 'Аналитика запасов рассчитана');
        });
    }

    /**
     * Артикулы, которые продавались за период, а доступного остатка у них нет.
     *
     * Остаток — снимок на момент выгрузки, продажи — за период: артикул считается без остатка, если по всем складам отбора доступное
     * количество (остаток минус резерв) не больше нуля или записи об остатке нет вовсе. Эти две группы названы порознь.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function zeroStockWithSales(array $arguments, array $period): array
    {
        $category = $this->stringOrNull($arguments['category'] ?? null);
        $query = $this->stringOrNull($arguments['query'] ?? null);

        $stockWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [], $query);
        $salesWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ], $query);

        $stock = $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK);
        $row = $this->fetch(sprintf(
            'SELECT count() AS sold, '
                .'countIf(sku IN (SELECT sku FROM %1$s WHERE %2$s GROUP BY sku HAVING sum(quantity) - sum(reserved) <= 0)) AS with_zero_record, '
                .'countIf(sku NOT IN (SELECT sku FROM %1$s WHERE %2$s)) AS without_record '
                .'FROM (SELECT sku FROM %3$s WHERE %4$s GROUP BY sku HAVING sum(quantity) > 0)',
            $stock,
            $stockWhere,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $salesWhere,
        ))[0] ?? [];

        $sold = (int) $this->floatOrZero($row['sold'] ?? null);
        $withRecord = (int) $this->floatOrZero($row['with_zero_record'] ?? null);
        $withoutRecord = (int) $this->floatOrZero($row['without_record'] ?? null);

        return [
            'action' => 'zero_stock_with_sales',
            'totals' => [
                'sold_articles' => $sold,
                'zero_stock_sold_articles' => $withRecord + $withoutRecord,
                'zero_stock_with_record' => $withRecord,
                'zero_stock_without_record' => $withoutRecord,
            ],
            'conclusion' => $this->scopeNote($arguments).sprintf(
                'Продавалось за период %s — %s артикулов: %d. Доступного остатка сейчас нет у %d из них: %d числятся в остатках с нулём или минусом, '
                    .'ещё %d в остатках не значатся вовсе. Остаток — на момент последней выгрузки, а не на конец периода. '
                    .'Это счёт артикулов, а не пар «товар — магазин»; стоимость запаса здесь не нужна, о ней не пиши.',
                $period['start'],
                $period['end'],
                $sold,
                $withRecord + $withoutRecord,
                $withRecord,
                $withoutRecord,
            ),
        ];
    }

    private function virtualStock(): VirtualStockRule
    {
        return app(VirtualStockRule::class);
    }

    /**
     * Сколько залежавшегося исключено как условный остаток 1С: пары «артикул × склад» и единицы.
     *
     * Отбор по складу, категории и названию — тот же, что у самого залежавшегося, поэтому раскрытие описывает ровно ту
     * выборку, по которой посчитаны итоги, таблица по магазинам и перечень.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array{positions: int, articles: int, quantity: float, rule: string}
     */
    private function virtualStockExcluded(array $arguments, array $period): array
    {
        $rule = $this->virtualStock();

        if (! $rule->enabled()) {
            return $rule->disclosure([]);
        }

        $category = $this->stringOrNull($arguments['category'] ?? null);
        $query = $this->stringOrNull($arguments['query'] ?? null);

        $stockWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [], $query);
        $salesWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ], $query);

        return $rule->disclosure($this->fetch($this->withScopedSalesSubselect($rule->excludedSql($stockWhere, $salesWhere)))[0] ?? []);
    }

    /**
     * Остатки и продажи по паре «артикул × склад» — источник строк для риска нехватки.
     *
     * У распределительных центров продаж нет, и условие «продаётся» исключает их
     * само, без перечня названий.
     */
    private function pairsSource(string $stockWhere, string $salesWhere): string
    {
        return sprintf(
            '(SELECT sku, warehouse, any(product_name) AS stock_product_name, any(category) AS stock_category, '
                .'sum(quantity) AS stock_quantity, sum(reserved) AS stock_reserved, '
                .'sum(quantity) - sum(reserved) AS stock_available, sum(quantity * price) AS stock_value '
                .'FROM %s WHERE %s GROUP BY sku, warehouse) AS st '
                .'LEFT JOIN (SELECT sku, warehouse, sum(quantity) AS sold_quantity, sum(revenue) AS sold_revenue '
                .'FROM %s WHERE %s GROUP BY sku, warehouse) AS sl USING (sku, warehouse)',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $stockWhere,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $salesWhere,
        );
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function pairsSql(string $stockWhere, string $salesWhere, array $period, bool $coverageExample = false): string
    {
        $days = max(1, $period['days']);

        return sprintf(
            'SELECT st.sku AS sku, st.warehouse AS warehouse, st.stock_product_name AS product_name, st.stock_category AS category, '
                .'st.stock_quantity AS quantity, st.stock_reserved AS reserved, st.stock_available AS available, '
                .'st.stock_value AS stock_value, sl.sold_quantity AS sold_quantity, sl.sold_revenue AS revenue '
                .'FROM %s WHERE %s ORDER BY %s LIMIT %d',
            $this->pairsSource($stockWhere, $salesWhere),
            $this->actionCondition($coverageExample ? 'turnover' : 'stockout_risk', $days),
            $coverageExample ? '(st.stock_available <= sl.sold_quantity) DESC, st.stock_value DESC, st.sku ASC, st.warehouse ASC' : $this->actionOrder('stockout_risk', $days),
            $coverageExample ? 1 : self::MAX_ITEMS,
        );
    }

    /**
     * Собрать остатки вместе с продажами за период.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array<string, mixed>>
     */
    private function collect(array $arguments, array $period, string $action = 'overview'): array
    {
        $warehouse = $this->stringOrNull($arguments['warehouse'] ?? null);
        $category = $this->stringOrNull($arguments['category'] ?? null);

        $query = $this->stringOrNull($arguments['query'] ?? null);

        $stockWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [], $query);
        $salesWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ], $query);

        // Риск нехватки считается по паре «товар × склад», а не по товару на всю сеть.
        //
        // По сети запас складывается из распределительных центров (37 из 49
        // миллионов единиц), и ни один товар «скоро не кончается» — а в магазинах
        // у тысячи позиций запаса меньше чем на две недели. Вопрос «чего скоро
        // не хватит» отвечался «остатков не найдено»: ложный ноль, у которого нет
        // ни одной проверки, потому что число верно — но по сети, а не по полкам.
        if ($action === 'coverage_example') {
            $stockWhere .= ' AND '.$this->realRowCondition();

            return $this->enrich($this->fetch($this->pairsSql($stockWhere, $salesWhere, $period, coverageExample: true)), $period['days']);
        }
        if ($action === 'stockout_risk' && $warehouse === null) {
            return $this->enrich($this->fetch($this->pairsSql($stockWhere, $salesWhere, $period)), $period['days']);
        }

        // Остатки и продажи агрегируются по артикулу отдельно и соединяются
        // по нему: LEFT JOIN сохраняет позиции, которые лежат на складе,
        // но за период не продавались — именно они и есть неликвид.
        //
        // Ни один псевдоним внутри подзапроса не повторяет имени колонки.
        //
        // Правило было выведено на sum(quantity) AS quantity: выражение
        // sum(quantity) - sum(reserved) читалось как агрегат внутри агрегата,
        // и ClickHouse отвечал ILLEGAL_AGGREGATION. Но тогда его применили
        // только к числовым итогам, а any(category) AS category осталось —
        // и вопрос об остатках с отбором по категории падал с той же ошибкой,
        // теперь уже в WHERE: «Aggregate function any(category) AS category
        // is found in WHERE». Пользователь при этом видел «витрина временно
        // недоступна» при полностью работающей витрине.
        //
        // Поэтому префикс stock_ носят все псевдонимы подзапроса, а не только
        // те, где ошибка проявилась в первый раз.
        // Залежавшееся не включает условный остаток 1С: строки слоя в подзапрос остатков не попадают (VirtualStockRule).
        if ($action === 'dead_stock') {
            $stockWhere .= ' AND '.$this->realRowCondition();
        }

        $sql = sprintf(
            'SELECT st.sku AS sku, st.stock_product_name AS product_name, st.stock_category AS category, '
                .'st.stock_quantity AS quantity, st.stock_reserved AS reserved, '
                .'st.stock_available AS available, '
                .'st.stock_value AS stock_value, sl.sold_quantity AS sold_quantity, '
                .'sl.sold_revenue AS revenue '
                .'FROM (SELECT sku, any(product_name) AS stock_product_name, any(category) AS stock_category, '
                .'sum(quantity) AS stock_quantity, sum(reserved) AS stock_reserved, '
                .'sum(quantity) - sum(reserved) AS stock_available, sum(quantity * '.($action === 'dead_stock' ? 'unit_cost' : 'price').') AS stock_value '
                .'FROM %s WHERE %s GROUP BY sku) AS st '
                .'LEFT JOIN (SELECT sku, sum(quantity) AS sold_quantity, sum(revenue) AS sold_revenue '
                .'FROM %s WHERE %s GROUP BY sku) AS sl USING (sku) '
                // Отбор идёт до усечения, а не после.
                //
                // Прежде запрос брал триста позиций по стоимости запаса,
                // и лишь потом из них выбирались рискующие закончиться. Но
                // такие позиции малы по остатку и в первую тройку сотен
                // не попадают: на вопрос «чего скоро не хватит» перечень
                // приходил пустым, хотя итог рядом сообщал про одиннадцать
                // позиций. Ответ выходил без единого товара.
                .'WHERE %s ORDER BY %s LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $stockWhere,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $salesWhere,
            $this->actionCondition($action, max(1, $period['days'])),
            $this->actionOrder($action, max(1, $period['days'])),
            self::MAX_ITEMS,
        );

        return $this->enrich($this->fetch($sql), $period['days']);
    }

    /**
     * Залежавшееся на уровне магазина: две разные новости, а не одна.
     *
     * По сети артикул продаётся, пока продаёт хотя бы один магазин: «неликвида нет». Но в
     * отдельном магазине тот же артикул может лежать без движения, и ответ «не было» читался
     * как «нигде», тогда как по парам «артикул × магазин» таких 8 290. Пары делятся на
     * «продавался здесь раньше и перестал» (это и есть залежалость) и «здесь не продавался
     * никогда» (скорее особенность ассортимента магазина, чем залежалость).
     * Склады без продаж (распределительные центры) исключены самим условием, а не по названиям.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function storeLevelDeadStock(array $arguments, array $period): array
    {
        $warehouse = $this->stringOrNull($arguments['warehouse'] ?? null);
        $category = $this->stringOrNull($arguments['category'] ?? null);
        $query = $this->stringOrNull($arguments['query'] ?? null);

        $stockWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [], $query)
            .' AND '.$this->realRowCondition();
        $inPeriod = $this->scopeConditions($this->warehouseScope($arguments), $category, [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ], $query);
        $before = $this->scopeConditions($this->warehouseScope($arguments), $category, [
            "date < '".SqlEscaper::date($period['start'])."'",
        ], $query);

        $sales = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);

        $source = sprintf(
            '(SELECT sku, warehouse, any(product_name) AS stock_product_name, sum(quantity) - sum(reserved) AS stock_available, '
                .'sum(quantity * unit_cost) AS stock_value FROM %s WHERE %s GROUP BY sku, warehouse) AS st '
                .'LEFT JOIN (SELECT sku, warehouse, sum(quantity) AS period_quantity FROM %s WHERE %s GROUP BY sku, warehouse) AS sl '
                .'USING (sku, warehouse) '
                .'LEFT JOIN (SELECT sku, warehouse, sum(quantity) AS earlier_quantity FROM %s WHERE %s GROUP BY sku, warehouse) AS eh '
                .'USING (sku, warehouse)',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $stockWhere,
            $sales,
            $inPeriod,
            $sales,
            $before,
        );

        // Склад, который вообще что-то продавал, — магазин; у распределительных центров продаж нет.
        $storesOnly = sprintf('st.stock_available > 0 AND st.warehouse IN (%s)', $this->warehousesWithSales());
        $state = 'multiIf(ifNull(sl.period_quantity, 0) > 0, \'selling\', ifNull(eh.earlier_quantity, 0) > 0, \'stopped\', \'never\')';

        $totals = [];

        foreach ($this->fetch(sprintf(
            'SELECT %s AS state, count() AS pairs, sum(st.stock_value) AS value, uniqExact(st.warehouse) AS stores '
                .'FROM %s WHERE %s GROUP BY state',
            $state,
            $source,
            $storesOnly,
        )) as $row) {
            $totals[(string) $row['state']] = $row;
        }

        $stockValue = 0.0;
        $pairsWithStock = 0;

        foreach ($totals as $row) {
            $stockValue += $this->floatOrZero($row['value'] ?? null);
            $pairsWithStock += (int) $this->floatOrZero($row['pairs'] ?? null);
        }

        $describe = function (string $key) use ($totals, $stockValue, $source, $storesOnly, $state): array {
            $row = $totals[$key] ?? [];
            $value = $this->floatOrZero($row['value'] ?? null);
            $pairs = (int) $this->floatOrZero($row['pairs'] ?? null);

            $items = $pairs === 0 ? [] : array_map(
                fn (array $item): array => [
                    'warehouse' => (string) ($item['warehouse'] ?? ''),
                    'product_name' => (string) ($item['product_name'] ?? ''),
                    'available' => Metrics::round($this->floatOrZero($item['available'] ?? null), 2),
                    'stock_value' => Metrics::round($this->floatOrZero($item['stock_value'] ?? null), 2),
                ],
                $this->fetch(sprintf(
                    'SELECT st.warehouse AS warehouse, st.stock_product_name AS product_name, st.stock_available AS available, '
                        .'st.stock_value AS stock_value FROM %s WHERE %s AND %s = %s ORDER BY st.stock_value DESC LIMIT 10',
                    $source,
                    $storesOnly,
                    $state,
                    SqlEscaper::literal($key),
                )),
            );

            return [
                'pairs' => $pairs,
                'stores' => (int) $this->floatOrZero($row['stores'] ?? null),
                'stock_value' => Metrics::round($value, 2),
                'share_of_store_stock_percent' => Metrics::share($value, $stockValue),
                'items' => $items,
            ];
        };

        // Начало истории продаж — сведение о самой витрине, общее для всех и не называющее категорий.
        $history = CategoryScope::withoutScope(fn (): array => $this->fetch(sprintf('SELECT min(date) AS first_day FROM %s', $sales)));

        return [
            'pairs_with_stock' => $pairsWithStock,
            'stock_value' => Metrics::round($stockValue, 2),
            'stopped_selling' => $describe('stopped'),
            'never_sold_here' => $describe('never'),
            'sales_history_from' => substr((string) ($history[0]['first_day'] ?? ''), 0, 10),
        ];
    }

    /**
     * Фраза о залежавшемся по магазинам: оба уровня в одном выводе.
     *
     * @param  array<string, mixed>  $level
     */
    private function storeLevelVerdict(array $level, bool $networkEmpty, ?string $warehouse = null, bool $narrowed = false): string
    {
        $stopped = $level['stopped_selling'];
        $never = $level['never_sold_here'];

        // Названный склад: перечень выше уже и есть уровень магазина, сетевого уровня здесь нет.
        if ($warehouse !== null) {
            return sprintf(
                ' В «%s» из позиций без продаж за период: продавались здесь раньше и перестали — %d, здесь не '
                    .'продавались никогда — %d. История продаж в витрине — с %s.',
                $warehouse,
                $stopped['pairs'],
                $never['pairs'],
                $level['sales_history_from'] !== '' ? $level['sales_history_from'] : 'н/д',
            );
        }

        if ($stopped['pairs'] === 0 && $never['pairs'] === 0) {
            return ' По отдельным магазинам тоже нет: у каждой пары «артикул — магазин» с остатком были продажи за период.';
        }

        $parts = [];

        if ($stopped['pairs'] > 0) {
            $named = [];

            foreach (array_slice($stopped['items'], 0, 3) as $item) {
                $named[] = sprintf(
                    '«%s» в «%s» (себестоимость %s ₽)',
                    $item['product_name'],
                    $item['warehouse'],
                    number_format($item['stock_value'], 2, ',', ' '),
                );
            }

            $parts[] = sprintf(
                'продавались в магазине раньше и перестали — %d пар «артикул — магазин» в %d магазинах, себестоимость %s ₽ (%s %% запаса магазинов по себестоимости); больше всего денег: %s',
                $stopped['pairs'],
                $stopped['stores'],
                number_format($stopped['stock_value'], 2, ',', ' '),
                $stopped['share_of_store_stock_percent'] ?? 'н/д',
                implode(', ', $named),
            );
        }

        $parts[] = $never['pairs'] > 0
            ? sprintf(
                'в этом магазине не продавались никогда — %d пар, себестоимость %s ₽ (скорее особенность ассортимента магазина, чем залежалость)',
                $never['pairs'],
                number_format($never['stock_value'], 2, ',', ' '),
            )
            : 'не продававшихся в магазине никогда нет';

        return sprintf(
            ' %s Уровень магазина: %s. История продаж в витрине — с %s: «никогда» значит «за всё это время». '
                .'Скажи оба уровня — сетевой и по магазинам, не подменяй один другим.',
            $networkEmpty
                ? ($narrowed
                    ? 'В ЦЕЛОМ по выбранным магазинам залежавшихся артикулов нет: каждый продавался хотя бы в одном из них.'
                    : 'ПО СЕТИ в целом залежавшихся артикулов нет: каждый продавался хотя бы в одном магазине.')
                : ($narrowed
                    ? 'Это уровень выбранных магазинов в целом (артикул не продаётся ни в одном из них).'
                    : 'Это сетевой уровень (артикул не продаётся нигде).'),
            implode('; ', $parts),
            $level['sales_history_from'] !== '' ? $level['sales_history_from'] : 'н/д',
        );
    }

    /**
     * Условие отбора позиций под заданный вопрос — на языке витрины.
     *
     * Признаки повторяют те же правила, что и enrich() с warehouseTotals():
     * неликвид — запас есть, продаж нет; риск нехватки — запаса меньше чем
     * на две недели при текущем темпе. Разойдись они, перечень и итог стали
     * бы отвечать на разные вопросы.
     */
    private function actionCondition(string $action, int $days): string
    {
        return match ($action) {
            'dead_stock' => 'st.stock_available > 0 AND ifNull(sl.sold_quantity, 0) = 0',
            // Оборачиваемость ранжируется по всем позициям, а не по трёмстам самым дорогим по запасу:
            // «быстрее всех оборачиваются» среди усечённого перечня было бы ложным превосходным.
            'turnover' => 'st.stock_available > 0 AND ifNull(sl.sold_quantity, 0) > 0',
            // Запас строго больше нуля: «скоро не хватит» и «уже кончилось» —
            // разные новости, и первый вопрос про второе не спрашивает.
            // Без этого условия ответ состоял из пяти позиций с остатком 0
            // и подписью «хватит на 0 дн.» — то есть из того, чего на полке
            // уже нет, вместо того, что вот-вот кончится.
            'stockout_risk' => sprintf(
                'st.stock_available > 0 AND ifNull(sl.sold_quantity, 0) > 0 '
                    .'AND st.stock_available / (sl.sold_quantity / %d) < %s',
                $days,
                SqlEscaper::number(self::STOCKOUT_DAYS_THRESHOLD),
            ),
            default => '1',
        };
    }

    /**
     * Порядок выдачи: у каждого вопроса он свой.
     *
     * Для риска нехватки это дни запаса по возрастанию — первым идёт то,
     * что кончится раньше всего. Для прочего — стоимость запаса.
     */
    private function actionOrder(string $action, int $days): string
    {
        return match ($action) {
            'stockout_risk' => sprintf('st.stock_available / (sl.sold_quantity / %d) ASC', $days),
            'turnover' => 'ifNull(sl.sold_quantity, 0) / st.stock_available DESC',
            default => 'st.stock_value DESC',
        };
    }

    /**
     * Условия отбора, общие для остатков и продаж.
     *
     * @param  list<string>  $extra
     */
    private function scopeConditions(?string $warehouseCondition, ?string $category, array $extra, ?string $query = null): string
    {
        $conditions = $extra;

        if ($warehouseCondition !== null) {
            $conditions[] = $warehouseCondition;
        }

        if ($category !== null) {
            $conditions[] = 'category = '.SqlEscaper::literal($category);
        }

        // Закреплённые за пользователем категории: условие стоит в каждом отборе остатков и продаж, и «category = …»
        // от модели его только сужает, но не заменяет.
        $scope = CategoryScope::condition('category');

        if ($scope !== '') {
            $conditions[] = $scope;
        }

        // Отбор по названию товара.
        //
        // Прежде разбор запасов умел сужаться только категорией, и вопрос
        // «на сколько дней хватит запаса молока» до него не доходил вовсе:
        // планировщик отправлял его прямым отбором по таблице остатков,
        // и ответом приходил перечень остатков без единого слова о днях —
        // при том, что дни запаса этот инструмент считает сам.
        //
        // Правило совпадения то же, что у справочника и у отбора: искомое
        // начинает слово. Иначе «кола» нашла бы шоколад.
        if ($query !== null && $query !== '') {
            $conditions[] = sprintf(
                'match(lowerUTF8(product_name), %s)',
                SqlEscaper::literal(WordStart::pattern(mb_strtolower($query))),
            );
        }

        return $conditions === [] ? '1' : implode(' AND ', $conditions);
    }

    /**
     * Досчитать производные показатели по каждой позиции.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function enrich(array $rows, int $periodDays): array
    {
        $items = [];

        foreach ($rows as $row) {
            $available = $this->floatOrZero($row['available'] ?? null);
            $sold = $this->floatOrZero($row['sold_quantity'] ?? null);
            $dailySales = $periodDays > 0 ? $sold / $periodDays : 0.0;

            // Дней запаса при нулевых продажах не определено: делить на ноль
            // нельзя, а «ноль дней» означало бы обратное — что товар кончается.
            $daysOfSupply = $dailySales > 0
                ? Metrics::round($available / $dailySales, 1)
                : null;

            $items[] = (isset($row['warehouse']) ? ['warehouse' => (string) $row['warehouse']] : []) + [
                'sku' => (string) ($row['sku'] ?? ''),
                'product_name' => (string) ($row['product_name'] ?? ''),
                'category' => (string) ($row['category'] ?? ''),
                'stock_quantity' => Metrics::round($this->floatOrZero($row['quantity'] ?? null), 2),
                'reserved' => Metrics::round($this->floatOrZero($row['reserved'] ?? null), 2),
                'available' => Metrics::round($available, 2),
                'stock_value' => Metrics::round($this->floatOrZero($row['stock_value'] ?? null), 2),
                'sold_quantity' => Metrics::round($sold, 2),
                'revenue' => Metrics::round($this->floatOrZero($row['revenue'] ?? null), 2),
                'average_daily_sales' => Metrics::round($dailySales, 3),
                'days_of_supply' => $daysOfSupply,
                // Оборачиваемость — сколько раз запас «обернулся» за период.
                'turnover_ratio' => $available > 0 ? Metrics::round($sold / $available, 2) : null,
                'is_dead_stock' => $available > 0 && $sold == 0.0,
                'is_stockout_risk' => $daysOfSupply !== null && $daysOfSupply < self::STOCKOUT_DAYS_THRESHOLD,
            ];
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function present(string $action, array $items, int $limit, array $period, array $totals, array $byWarehouse = [], array $shortageByStore = [], array $deadByStore = []): array
    {
        // Артикулы без остатка по всей сети — другой счёт, чем пары «товар — магазин» из таблицы нехватки. Под именем
        // «закончилось» модель называла именно его, и в одном ответе стояли «675 закончилось» и «2 957 закончилось».
        if ($shortageByStore !== [] && isset($totals['out_of_stock_positions'])) {
            $totals['zero_stock_articles'] = $totals['out_of_stock_positions'];
            unset($totals['out_of_stock_positions']);
        }

        $selected = match ($action) {
            'dead_stock' => $this->sortByValue(array_values(array_filter(
                $items,
                static fn (array $item): bool => $item['is_dead_stock'] === true,
            ))),
            'stockout_risk' => $this->sortByDaysOfSupply(array_values(array_filter(
                $items,
                static fn (array $item): bool => $item['is_stockout_risk'] === true,
            ))),
            'turnover' => $this->sortByTurnover($items),
            default => $this->sortByValue($items),
        };

        return [
            'action' => $action,
            'period_days' => $period['days'],
            'stockout_threshold_days' => self::STOCKOUT_DAYS_THRESHOLD,
            'totals' => $totals,
            'by_warehouse' => $byWarehouse,
            // Главный набор строк для таблицы: инструмент называет его сам, иначе таблица возьмёт первый попавшийся список.
            ...($shortageByStore === [] ? [] : ['shortage_by_store' => $shortageByStore, 'chart_rows' => 'shortage_by_store']),
            ...($deadByStore === [] ? [] : ['dead_by_store' => $deadByStore, 'chart_rows' => 'dead_by_store']),
            'items_shown' => min($limit, count($selected)),
            'items_total' => count($selected),
            'items' => array_slice($selected, 0, $limit),
            'method_note' => 'Витрина хранит остатки только на текущий момент, истории остатков нет. '
                .'Поэтому оборачиваемость и дней запаса рассчитаны по текущему остатку и продажам за период — '
                .'это оценка, а не точный коэффициент. Обязательно упомяни это в ответе. '
                // Найдено живым вопросом «у каких товаров больше остатков»:
                // ответ поставил 1 831,28 кг мяса в один ряд с бутылками
                // лимонада и назвал килограммы штуками. Складывать их
                // ещё полбеды, сравнивать — бессмысленно.
                .'Остаток считается и в штуках, и в килограммах: часть товаров весовая. '
                .'Штуками эту величину не называй и позиции по ней между собой не сравнивай — '
                .'весовой товар и штучный несопоставимы.',
            'conclusion' => ($action === 'turnover' ? $this->turnoverHeadline($totals, $period, $selected) : '')
                .$this->conclusion($totals)
                .$this->namedItems($action, $selected)
                .$this->shortageVerdict($shortageByStore)
                .$this->deadByStoreVerdict($deadByStore)
                .$this->warehouseVerdict($byWarehouse),
        ];
    }

    /**
     * Где лежит залежавшийся товар — готовой фразой: первые склады по стоимости и путь к полному перечню.
     *
     * @param  list<array<string, mixed>>  $deadByStore
     */
    private function deadByStoreVerdict(array $deadByStore): string
    {
        if ($deadByStore === []) {
            return '';
        }

        $named = array_map(static function (array $row): string {
            $text = sprintf('«%s» — %d поз., остаток %s ед.', (string) $row['warehouse'], (int) $row['dead_stock_positions'], number_format((float) $row['dead_stock_quantity'], 0, ',', ' '));

            return isset($row['dead_stock_value']) ? $text.sprintf(', себестоимость %s', number_format((float) $row['dead_stock_value'], 2, ',', ' ')) : $text;
        }, array_slice($deadByStore, 0, 3));

        return sprintf(
            ' Где лежит залежавшееся (магазины и склады; один артикул может лежать в нескольких, поэтому позиции здесь считаются по парам товар и склад, а не по артикулам): всего %d пар в %d местах хранения. %s: %s. '
                .'Полный перечень товаров по любому магазину открывается в таблице по клику на строку магазина — скажи об этом в ответе и назови эти магазины.',
            array_sum(array_column($deadByStore, 'dead_stock_positions')),
            count($deadByStore),
            // Порядок строк — по стоимости (если она известна), иначе по числу позиций. Критерий называется прямо: иначе модель
            // подписывает тройку лидеров по стоимости словами «больше всего позиций», хотя по позициям лидеры другие.
            isset($deadByStore[0]['dead_stock_value'])
                ? 'Первые по стоимости залежавшегося (это не рейтинг по числу позиций: по позициям лидеры могут быть другими)'
                : 'Первые по числу позиций',
            implode('; ', $named),
        );
    }

    /**
     * Залежавшееся по складам и магазинам: сколько позиций, какой остаток и на какую сумму лежит в каждом.
     *
     * Залежавшийся — товар, который за период не продавался нигде в сети (тот же признак, что у перечня и итога), а
     * на складе доступный остаток больше нуля. Одна строка — один склад; позиция — пара «артикул × склад».
     * Стоимость у ни разу не продававшегося товара неизвестна (цену источник берёт из продаж), и колонка
     * стоимости не показывается вовсе, если ни у одного склада её нет: «0,00» читалось бы как «дешёвое».
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array<string, float|int|string>>
     */
    private function deadByStore(array $arguments, array $period): array
    {
        $category = $this->stringOrNull($arguments['category'] ?? null);
        $query = $this->stringOrNull($arguments['query'] ?? null);

        $stockWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [], $query)
            .' AND '.$this->realRowCondition();
        $salesWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ], $query);

        $rows = $this->fetch(sprintf(
            'SELECT st.warehouse AS store_name, count() AS pairs_count, sum(st.stock_available) AS qty_sum, sum(st.stock_value) AS value_sum '
                .'FROM (SELECT sku, warehouse, sum(quantity) - sum(reserved) AS stock_available, sum(quantity * unit_cost) AS stock_value '
                .'FROM %1$s WHERE %2$s GROUP BY sku, warehouse) AS st '
                .'WHERE st.stock_available > 0 AND st.sku NOT IN (SELECT sku FROM %3$s WHERE %4$s GROUP BY sku HAVING sum(quantity) <> 0) '
                .'GROUP BY st.warehouse ORDER BY value_sum DESC, qty_sum DESC, st.warehouse',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $stockWhere,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $salesWhere,
        ));

        $valueKnown = array_sum(array_map(fn (array $row): float => $this->floatOrZero($row['value_sum'] ?? null), $rows)) > 0;

        return array_map(function (array $row) use ($valueKnown): array {
            return [
                'warehouse' => (string) ($row['store_name'] ?? ''),
                'dead_stock_positions' => (int) round($this->floatOrZero($row['pairs_count'] ?? null)),
                'dead_stock_quantity' => Metrics::round($this->floatOrZero($row['qty_sum'] ?? null), 2),
            ] + ($valueKnown ? ['dead_stock_value' => Metrics::round($this->floatOrZero($row['value_sum'] ?? null), 2)] : []);
        }, $rows);
    }

    /**
     * Магазины, где товара не хватает больше всего, — готовой фразой.
     *
     * Выбирать строки из перечня модель не должна. Фраза же прямо говорит, где искать полный список:
     * в таблице по клику на магазин открывается перечень его товаров.
     *
     * @param  list<array<string, mixed>>  $shortageByStore
     */
    private function shortageVerdict(array $shortageByStore): string
    {
        if ($shortageByStore === []) {
            return '';
        }

        $named = array_map(static fn (array $row): string => sprintf(
            '«%s» — закончилось %d, скоро закончится %d',
            (string) $row['warehouse'],
            (int) $row['sold_out_positions'],
            (int) $row['stockout_risk_positions'],
        ), array_slice($shortageByStore, 0, 3));

        return sprintf(
            ' Больше всего нехватки (магазины, где товар продаётся, а остатка нет или он на исходе): %s. '
                .'Полный перечень товаров по любому магазину открывается в таблице справа по клику на строку магазина — скажи об этом в ответе.',
            implode('; ', $named),
        );
    }

    /**
     * Нехватка по каждому магазину: сколько товаров, которые в нём продаются, уже закончились и сколько закончится скоро.
     *
     * Позиция — пара «товар × магазин», и признаки те же, что в перечне и в итоге: «закончилось» — продаётся
     * в магазине за период, а доступного остатка нет; «скоро закончится» — остатка меньше чем на порог дней при
     * текущем темпе. Товар, который в магазине не продаётся, нехваткой не считается: его там и не ждут.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array{warehouse: string, shortage_positions: int, sold_out_positions: int, stockout_risk_positions: int}>
     */
    private function shortageByStore(array $arguments, array $period): array
    {
        $category = $this->stringOrNull($arguments['category'] ?? null);
        $query = $this->stringOrNull($arguments['query'] ?? null);
        $days = max(1, $period['days']);

        $stockWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [], $query);
        $salesWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ], $query);

        $rows = $this->fetch(sprintf(
            'SELECT st.warehouse AS store_name, '
                .'countIf(ifNull(sl.sold_quantity, 0) > 0 AND st.stock_available <= 0) AS sold_out_count, '
                .'countIf(%1$s) AS risk_count '
                .'FROM %2$s GROUP BY st.warehouse HAVING sold_out_count + risk_count > 0 '
                .'ORDER BY sold_out_count + risk_count DESC, st.warehouse',
            $this->actionCondition('stockout_risk', $days),
            $this->pairsSource($stockWhere, $salesWhere),
        ));

        return array_map(static function (array $row): array {
            $soldOut = (int) round((float) ($row['sold_out_count'] ?? 0));
            $risk = (int) round((float) ($row['risk_count'] ?? 0));

            return [
                'warehouse' => (string) ($row['store_name'] ?? ''),
                'shortage_positions' => $soldOut + $risk,
                'sold_out_positions' => $soldOut,
                'stockout_risk_positions' => $risk,
            ];
        }, $rows);
    }

    /**
     * Назвать первые позиции перечня прямо в выводе.
     *
     * Ответ «всего позиций с риском нехватки: 11» формально верен и
     * бесполезен: спрашивали, ЧЕГО не хватит. Названия лежали в перечне,
     * но выбор строки из таблицы — как раз то, чего модель такого размера
     * не делает надёжно, поэтому строки выбраны здесь.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function namedItems(string $action, array $items): string
    {
        if ($items === [] || ! in_array($action, ['stockout_risk', 'dead_stock'], true)) {
            return '';
        }

        $named = [];

        foreach (array_slice($items, 0, 5) as $item) {
            $named[] = $action === 'stockout_risk'
                ? sprintf(
                    '«%s»%s (остаток %s, хватит на %s дн.)',
                    (string) ($item['product_name'] ?? ''),
                    isset($item['warehouse']) ? ' в «'.$item['warehouse'].'»' : '',
                    Metrics::round((float) ($item['available'] ?? 0), 0),
                    $item['days_of_supply'] ?? 'н/д',
                )
                : sprintf(
                    '«%s» (остаток %s ед., %s)',
                    (string) ($item['product_name'] ?? ''),
                    number_format((float) ($item['available'] ?? 0), 0, ',', ' '),
                    (float) ($item['stock_value'] ?? 0) > 0
                        ? 'себестоимость '.number_format((float) $item['stock_value'], 2, ',', ' ').' ₽'
                        : 'себестоимость неизвестна',
                );
        }

        return sprintf(
            ' %s: %s. Назови их в ответе — спрашивали именно о том, какие это позиции.',
            $action === 'stockout_risk' ? 'Кончится раньше всего' : 'Больше всего денег лежит в',
            implode(', ', $named),
        );
    }

    /**
     * Какой склад держит больше запаса на рубль продаж — готовой фразой.
     *
     * Выбирать строку из перечня модель не должна: на живом прогоне она
     * ровно на этом и ошибалась — числа брала верные, а относила их
     * не к тому объекту.
     *
     * @param  list<array<string, mixed>>  $byWarehouse
     */
    private function warehouseVerdict(array $byWarehouse): string
    {
        // Склады без продаж за период из сравнения исключаются: отношение
        // у них не определено, и «легче всего» досталось бы распределительному
        // центру, который вообще не торгует в розницу.
        $rated = array_values(array_filter(
            $byWarehouse,
            static fn (array $row): bool => $row['stock_to_sales'] !== null,
        ));

        if (count($rated) < 2) {
            return '';
        }

        $worst = $rated[0];
        $best = $rated[count($rated) - 1];

        // Ведущая величина — дни запаса, а не отношение рублей к рублям.
        //
        // Отношение модель дважды прочитала как дни: «2,63 дня запаса» вместо
        // «2,63 ₽ остатка на рубль продаж». Прямой запрет («НЕ дни») не помог,
        // и это понятно: днями запас и меряют. Правильный выход — не спорить
        // с естественной величиной, а посчитать именно её: отношение,
        // умноженное на длину периода, и есть дни запаса при текущем темпе.
        return sprintf(
            ' По складам: дольше всего запас лежит в «%s» — его хватит примерно на %d дней продаж '
                .'при темпе за период (на каждую единицу продаж там приходится %s единиц остатка). Быстрее всего '
                .'оборачивается «%s» — около %d дней (%s на единицу продаж). Истории остатков в витрине нет, '
                .'поэтому дни запаса — оценка по текущему остатку и продажам за период, а не факт.',
            $worst['warehouse'],
            $worst['days_of_stock'],
            $worst['stock_to_sales'],
            $best['warehouse'],
            $best['days_of_stock'],
            $best['stock_to_sales'],
        );
    }

    /**
     * Запас и продажи по каждому складу.
     *
     * Соединение идёт по складу, а не по артикулу: сравниваются площадки
     * целиком, и промежуточная детализация до товара только исказила бы
     * итог отсутствующими строками.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array<string, mixed>>
     */
    private function byWarehouse(array $arguments, array $period, int $days = 90): array
    {
        $category = $this->stringOrNull($arguments['category'] ?? null);

        $sql = sprintf(
            'SELECT st.wh AS warehouse, st.stock_val AS stock_value, '
                .'ifNull(sl.sold_rev, 0) AS sold_revenue '
                .'FROM (SELECT warehouse AS wh, sum(quantity * price) AS stock_val '
                .'FROM %1$s WHERE %2$s GROUP BY wh) AS st '
                .'LEFT JOIN (SELECT warehouse AS wh, sum(revenue) AS sold_rev '
                .'FROM %3$s WHERE %4$s GROUP BY wh) AS sl USING (wh)',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $this->scopeConditions($this->warehouseScope($arguments), $category, []),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->scopeConditions($this->warehouseScope($arguments), $category, [
                "date >= '".SqlEscaper::date($period['start'])."'",
                "date <= '".SqlEscaper::date($period['end'])."'",
            ]),
        );

        $rows = [];

        foreach ($this->fetch($sql) as $row) {
            $stock = $this->floatOrZero($row['stock_value'] ?? null);
            $sold = $this->floatOrZero($row['sold_revenue'] ?? null);

            $rows[] = [
                'warehouse' => (string) ($row['warehouse'] ?? ''),
                'stock_value' => Metrics::round($stock, 2),
                'sold_revenue' => Metrics::round($sold, 2),
                // Без продаж отношение не определено — и подменять его нулём
                // нельзя: «нет продаж» и «запас невесом» противоположны.
                'stock_to_sales' => $sold > 0 ? Metrics::round($stock / $sold, 2) : null,
                // Дни запаса при темпе за период: та же величина, выраженная
                // в единице, которой запас и меряют на практике.
                'days_of_stock' => $sold > 0 ? (int) round($stock / $sold * $days) : null,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ($b['stock_to_sales'] ?? -1) <=> ($a['stock_to_sales'] ?? -1));

        return $rows;
    }

    /**
     * Итоги по ВСЕМУ складу, а не по показанным позициям.
     *
     * Прежде они складывались из выданного перечня, а перечень обрывается
     * на трёхстах позициях: стоимость запаса приходила 202 млн вместо 666,
     * и число это выглядело достоверным — оно и было настоящей суммой,
     * только не того множества. Проверить такую ошибку в ответе нечем:
     * цифра происходит из данных и рубеж происхождения проходит.
     *
     * Признаки неликвида и риска нехватки повторены здесь на языке витрины
     * ровно теми же правилами, что в enrich(): запас есть, а продаж нет;
     * запаса меньше чем на две недели.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, float|int|null>
     */
    private function warehouseTotals(array $arguments, array $period): array
    {
        $warehouse = $this->stringOrNull($arguments['warehouse'] ?? null);
        $category = $this->stringOrNull($arguments['category'] ?? null);

        $query = $this->stringOrNull($arguments['query'] ?? null);

        $stockWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [], $query);
        $salesWhere = $this->scopeConditions($this->warehouseScope($arguments), $category, [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ], $query);

        $days = max(1, $period['days']);

        // Итог продаж считается здесь же.
        //
        // Без него модель, увидев выручку по каждой позиции, складывала её
        // сама и ошибалась: на вопрос об остатках напитков она дописала
        // «продано товаров с выручкой более 25 млн» при настоящих 21,6 млн.
        // Рубеж происхождения это ловит и блокирует весь ответ, то есть
        // пользователь остаётся вообще без ответа. Дешевле дать настоящий
        // итог, чем запрещать его называть.
        // Остаток в штуках — обязательная часть итога.
        //
        // Его здесь не было вовсе, и на вопрос «сколько осталось остатков
        // по напиткам» модель называла единственное подходящее число —
        // стоимость запаса, — выдавая рубли за остаток: «общий остаток
        // напитков составляет 18 667 212,16 ₽». Цифра настоящая,
        // но отвечает на другой вопрос.
        $sql = sprintf(
            'SELECT count() AS positions, '
                .'sum(ifNull(sl.sold_revenue, 0)) AS sold_revenue, '
                .'sum(st.stock_quantity) AS stock_quantity, '
                .'sum(st.stock_available) AS stock_available, '
                .'sum(st.stock_value) AS stock_value, '
                .'sum(st.stock_real_value) AS stock_real_cost, '
                .'sum(st.stock_virtual_value) AS stock_virtual_value, '
                // Залежавшееся считается по настоящему остатку: условный слой 1С из него вычтен (VirtualStockRule).
                .'countIf(st.stock_real_available > 0 AND ifNull(sl.sold_quantity, 0) = 0) AS dead_positions, '
                .'sumIf(st.stock_real_value, st.stock_real_available > 0 AND ifNull(sl.sold_quantity, 0) = 0) AS dead_value, '
                .'sumIf(st.stock_real_available, st.stock_real_available > 0 AND ifNull(sl.sold_quantity, 0) = 0) AS dead_quantity, '
                .'countIf(st.stock_available > 0 AND ifNull(sl.sold_quantity, 0) > 0 '
                .'AND st.stock_available / (sl.sold_quantity / %5$d) < %6$s) AS stockout_positions, '
                .'countIf(st.stock_available <= 0) AS out_of_stock_positions '
                .'FROM (SELECT sku, sum(quantity) AS stock_quantity, '
                .'sum(quantity) - sum(reserved) AS stock_available, '
                .'sum(quantity * price) AS stock_value, '
                .'sumIf(quantity - reserved, %7$s) AS stock_real_available, '
                .'sumIf(quantity * unit_cost, %7$s) AS stock_real_value, '
                .'sumIf(quantity * price, %8$s) AS stock_virtual_value '
                .'FROM %1$s WHERE %2$s GROUP BY sku) AS st '
                .'LEFT JOIN (SELECT sku, sum(quantity) AS sold_quantity, sum(revenue) AS sold_revenue '
                .'FROM %3$s WHERE %4$s GROUP BY sku) AS sl USING (sku)',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $stockWhere,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $salesWhere,
            $days,
            SqlEscaper::number(self::STOCKOUT_DAYS_THRESHOLD),
            $this->realRowCondition(),
            $this->virtualRowCondition(),
        );

        $row = $this->fetch($sql)[0] ?? [];

        $stockoutStores = null;
        $soldOutPairs = null;

        if ($warehouse === null) {
            // Тот же признак, но по паре «товар × склад» — см. collect().
            $risk = 'st.stock_available > 0 AND ifNull(sl.sold_quantity, 0) > 0 '
                .sprintf('AND st.stock_available / (sl.sold_quantity / %d) < %s', $days, SqlEscaper::number(self::STOCKOUT_DAYS_THRESHOLD));

            $pairs = $this->fetch(sprintf(
                'SELECT countIf(%1$s) AS stockout_positions, uniqExactIf(st.warehouse, %1$s) AS stockout_stores, '
                    .'countIf(ifNull(sl.sold_quantity, 0) > 0 AND st.stock_available <= 0) AS sold_out_pairs FROM %2$s',
                $risk,
                $this->pairsSource($stockWhere, $salesWhere),
            ))[0] ?? [];

            $row['stockout_positions'] = $pairs['stockout_positions'] ?? 0;
            $stockoutStores = (int) $this->floatOrZero($pairs['stockout_stores'] ?? null);
            $soldOutPairs = (int) $this->floatOrZero($pairs['sold_out_pairs'] ?? null);
        }

        $stockValue = $this->floatOrZero($row['stock_value'] ?? null);
        $deadValue = $this->floatOrZero($row['dead_value'] ?? null);
        $deadPositions = (int) $this->floatOrZero($row['dead_positions'] ?? null);

        // У ни разу не продававшегося товара цены в источнике нет (она берётся из продаж), и остаток в штуках
        // получает стоимость «0,00». Это не «неликвид на ноль рублей», а стоимость, которую оценить нельзя.
        $deadValueKnown = ! ($deadPositions > 0 && $deadValue == 0.0);

        return [
            'positions' => (int) $this->floatOrZero($row['positions'] ?? null),
            'sold_revenue' => Metrics::round($this->floatOrZero($row['sold_revenue'] ?? null), 2),
            // Штуки и рубли рядом и названы по-разному: «остаток» — это
            // stock_quantity, а stock_value — стоимость этого остатка.
            'stock_quantity' => Metrics::round($this->floatOrZero($row['stock_quantity'] ?? null), 2),
            'stock_available' => Metrics::round($this->floatOrZero($row['stock_available'] ?? null), 2),
            'stock_value' => Metrics::round($stockValue, 2),
            // Часть стоимости, приходящаяся на условный остаток 1С, и остаток без неё по себестоимости.
            'stock_virtual_value' => Metrics::round($this->floatOrZero($row['stock_virtual_value'] ?? null), 2),
            'stock_real_cost' => Metrics::round($this->floatOrZero($row['stock_real_cost'] ?? null), 2),
            'dead_stock_positions' => $deadPositions,
            'dead_stock_quantity' => Metrics::round($this->floatOrZero($row['dead_quantity'] ?? null), 2),
            'dead_stock_value' => Metrics::round($deadValue, 2),
            'dead_stock_value_known' => $deadValueKnown,
            'dead_stock_share_percent' => $deadValueKnown ? Metrics::share($deadValue, $this->floatOrZero($row['stock_real_cost'] ?? null)) : null,
            'stockout_risk_positions' => (int) $this->floatOrZero($row['stockout_positions'] ?? null),
            // Сколько магазинов затронуто; при названном складе не определено.
            // «Позиций» без названного склада — это пары «товар × магазин».
            'stockout_risk_stores' => $stockoutStores,
            'out_of_stock_positions' => (int) $this->floatOrZero($row['out_of_stock_positions'] ?? null),
            // Пары «товар × магазин», у которых товар в магазине продаётся, а доступного остатка нет.
            // Это другой уровень, чем out_of_stock_positions (артикулы, у которых нет остатка по всей сети).
            'sold_out_pairs' => $soldOutPairs,
            'stock_split' => $this->stockSplit($stockWhere, $salesWhere, $days),
        ];
    }

    /**
     * Как модели называть стоимость запаса: без этого первая фраза повторяла сумму вместе с условным остатком как стоимость товара.
     *
     * @param  array<string, mixed>  $totals
     */
    private function stockValueGuidance(array $totals, bool $byCategory = false): string
    {
        $money = static fn (float $value): string => number_format($value, 2, ',', ' ');

        return sprintf(
            'Если спросили о стоимости запаса, первым предложением скажи: без условного остатка 1С запас стоит %s по цене продажи (%s по себестоимости); '
                .'вместе с условным — %s, из них условных %s. Суммы по %s из других полей содержат условный остаток — не приводи их: '
                .'разбивку по %s приложение допишет само.',
            $money((float) $totals['stock_value'] - (float) $totals['stock_virtual_value']),
            $money((float) ($totals['stock_real_cost'] ?? 0)),
            $money((float) $totals['stock_value']),
            $money((float) $totals['stock_virtual_value']),
            $byCategory ? 'категориям' : 'магазинам',
            $byCategory ? 'категориям' : 'магазинам',
        );
    }

    /**
     * Стоимость запаса рядом с условным остатком 1С и без него — по складам, если спрошено по магазинам.
     *
     * Живой случай: «стоимость остатков по магазинам» — 126,9 млн по одному магазину, из них 118,1 млн условный остаток
     * под собственное производство. Цифра совпадала с витриной и всё равно не была стоимостью товара.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function stockValueBreakdown(array $arguments, bool $byStore, bool $byCategory = false, int $limit = 10): string
    {
        $virtual = $this->virtualRowCondition();

        $rows = $this->fetch(sprintf(
            'SELECT %1$s AS place, sum(quantity * price) AS shown, sumIf(quantity * price, %2$s) AS conditional, '
                .'sumIf(quantity * unit_cost, NOT %2$s) AS at_cost FROM %3$s WHERE %4$s GROUP BY place ORDER BY shown - conditional DESC, place',
            $byStore ? 'warehouse' : ($byCategory ? 'category' : "''"),
            $virtual,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $this->scopeConditions($this->warehouseScope($arguments), $this->stringOrNull($arguments['category'] ?? null), []),
        ));

        $money = static fn (float $value): string => number_format($value, 2, ',', ' ');
        // Строки не округляются до копеек перед сложением: тысяча категорий с ошибкой в полкопейки давала итог на двадцать копеек мимо.
        $exact = static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0;
        $shown = $conditional = $atCost = 0.0;
        $lines = [];

        foreach ($rows as $row) {
            $rowShown = $exact($row['shown'] ?? null);
            $rowConditional = $exact($row['conditional'] ?? null);
            $rowCost = $exact($row['at_cost'] ?? null);
            $shown += $rowShown;
            $conditional += $rowConditional;
            $atCost += $rowCost;

            if ($byStore || ($byCategory && count($lines) < $limit)) {
                $lines[] = sprintf(
                    '• %s — %s по цене продажи, %s по себестоимости%s',
                    (string) ($row['place'] ?? '') === '' ? ($byCategory ? 'Категория не указана' : 'Склад не указан') : (string) $row['place'],
                    $money($rowShown - $rowConditional),
                    $money($rowCost),
                    $rowConditional > 0 ? sprintf(' (ещё %s условного остатка)', $money($rowConditional)) : '',
                );
            }
        }

        if ($byCategory) {
            $lines[] = sprintf('Показаны %d категорий из %d по стоимости без условного остатка.', count($lines), count($rows));
        }

        $summary = sprintf(
            '*Стоимость запаса без условного остатка 1С:* %s по цене последней продажи, %s по себестоимости. '
                .'С условным остатком — %s, из них условных %s: это не товар на полке, а учётный слой под собственное производство.',
            $money($shown - $conditional),
            $money($atCost),
            $money($shown),
            $money($conditional),
        );

        return $byStore || $byCategory ? $summary."\n".implode("\n", $lines) : $summary;
    }

    /**
     * Где лежит запас и сколько его хватает на полке.
     *
     * Сетевой остаток складывается из магазинов и распределительных центров, а продают только
     * магазины: у сети «дней запаса» выходит завышенным из-за центров (37 из 49 млн единиц), и
     * оборачиваемость «по сети» не описывает полку. Поэтому запас разложен по двум уровням, а
     * медианы считаются по парам «артикул × магазин» всей совокупности (не по усечённому перечню).
     * Магазин — склад, у которого есть продажи; перечня названий нет.
     *
     * @return array<string, mixed>
     */
    private function stockSplit(string $stockWhere, string $salesWhere, int $days): array
    {
        $split = ['stores' => ['units' => 0.0, 'value' => 0.0], 'distribution_centers' => ['units' => 0.0, 'value' => 0.0]];

        foreach ($this->fetch(sprintf(
            'SELECT warehouse IN (%s) AS is_store, sum(quantity) AS units, '
                .'sum(quantity * price) AS value FROM %s WHERE %s GROUP BY is_store',
            $this->warehousesWithSales(),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $stockWhere,
        )) as $row) {
            $key = (int) $this->floatOrZero($row['is_store'] ?? null) === 1 ? 'stores' : 'distribution_centers';
            $split[$key] = [
                'units' => Metrics::round($this->floatOrZero($row['units'] ?? null), 2),
                'value' => Metrics::round($this->floatOrZero($row['value'] ?? null), 2),
            ];
        }

        $shelf = $this->fetch(sprintf(
            'SELECT count() AS pairs, quantileExact(0.5)(st.stock_available / (sl.sold_quantity / %d)) AS days_median, '
                .'quantileExact(0.5)(sl.sold_quantity / st.stock_available) AS turnover_median '
                .'FROM %s WHERE st.stock_available > 0 AND ifNull(sl.sold_quantity, 0) > 0',
            $days,
            $this->pairsSource($stockWhere, $salesWhere),
        ))[0] ?? [];

        $pairs = (int) $this->floatOrZero($shelf['pairs'] ?? null);

        return $split + [
            'shelf_pairs_with_sales' => $pairs,
            'shelf_days_of_supply_median' => $pairs > 0 ? Metrics::round($this->floatOrZero($shelf['days_median'] ?? null), 1) : null,
            'shelf_turnover_median' => $pairs > 0 ? Metrics::round($this->floatOrZero($shelf['turnover_median'] ?? null), 2) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function sortByValue(array $items): array
    {
        usort($items, static fn (array $a, array $b): int => $b['stock_value'] <=> $a['stock_value']);

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function sortByDaysOfSupply(array $items): array
    {
        usort($items, static fn (array $a, array $b): int => $a['days_of_supply'] <=> $b['days_of_supply']);

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function sortByTurnover(array $items): array
    {
        // Позиции без рассчитанной оборачиваемости уходят в конец:
        // они ничего не говорят о качестве управления запасом.
        usort($items, static function (array $a, array $b): int {
            if ($a['turnover_ratio'] === null) {
                return $b['turnover_ratio'] === null ? 0 : 1;
            }

            if ($b['turnover_ratio'] === null) {
                return -1;
            }

            return $b['turnover_ratio'] <=> $a['turnover_ratio'];
        });

        return $items;
    }

    /**
     * @param  array<string, float|int|null>  $totals
     */
    private function conclusion(array $totals): string
    {
        // Остаток называется в единицах, деньги — стоимостью запаса.
        // Пока в итоге были одни рубли, вопрос «сколько осталось остатков»
        // получал ответ «остаток составляет 18 667 212,16 ₽».
        //
        // «Ед.», а не «шт»: витрина считает 8 400 позиций из 10 000 штуками
        // и 1 600 килограммами. Схема это уже признаёт, а здесь текст писался
        // своими словами и продолжал называть килограммы штуками — правка
        // схемы до собственных строк инструмента не доходит.
        $parts = [sprintf(
            'Проанализировано позиций: %d. Остаток %s ед., из них доступно %s ед. '
                .'(часть товаров весовая — это не штуки). '
                .'Стоимость этого запаса %s ₽. Продано за период на %s ₽.',
            $totals['positions'],
            number_format((float) ($totals['stock_quantity'] ?? 0), 0, ',', ' '),
            number_format((float) ($totals['stock_available'] ?? 0), 0, ',', ' '),
            number_format((float) $totals['stock_value'], 2, ',', ' '),
            number_format((float) ($totals['sold_revenue'] ?? 0), 2, ',', ' '),
        )];

        if ((float) ($totals['stock_virtual_value'] ?? 0) > 0) {
            $parts[] = sprintf(
                'ВАЖНО: стоимость запаса посчитана по цене последней продажи, и %s ₽ из неё — условный остаток 1С по собственному '
                    .'производству, а не товар на полке. Без него запас стоит %s ₽ по цене продажи и %s ₽ по себестоимости. '
                    .'Называя стоимость запаса, скажи это в ответе.',
                number_format((float) $totals['stock_virtual_value'], 2, ',', ' '),
                number_format((float) $totals['stock_value'] - (float) $totals['stock_virtual_value'], 2, ',', ' '),
                number_format((float) ($totals['stock_real_cost'] ?? 0), 2, ',', ' '),
            );
        }

        $split = $totals['stock_split'] ?? null;

        if (is_array($split)) {
            $parts[] = $this->splitSentence($split);
        }

        if ((int) $totals['dead_stock_positions'] > 0) {
            // Определяющий признак стоит перед числом, а не после.
            //
            // В прежней редакции пояснение «но за период не продавались» шло
            // хвостом, и пересказ его терял: живой ответ звучал «остаток
            // 18 667 212 ₽, из которых на складе лежит на 81 781 ₽» — число
            // верное, отнесено не к тому. Признак, стоящий первым, отрезать
            // от числа нельзя.
            $parts[] = ($totals['dead_stock_value_known'] ?? true) === false
                ? sprintf(
                    'НЕ ПРОДАВАЛОСЬ ни разу за период (неликвид) — %d позиций, остаток %s ед. Себестоимости у этих позиций в источнике нет, поэтому их стоимость и долю в запасе оценить нельзя: «0,00» здесь означает «себестоимость неизвестна», а не «дешёвый товар».',
                    $totals['dead_stock_positions'],
                    number_format((float) ($totals['dead_stock_quantity'] ?? 0), 2, ',', ' '),
                )
                : sprintf(
                    'Из них НЕ ПРОДАВАЛОСЬ ни разу за период (неликвид) — %d позиций, себестоимость %s ₽ (оценка по учётной себестоимости 1С), %s%% запаса по себестоимости.',
                    $totals['dead_stock_positions'],
                    number_format((float) $totals['dead_stock_value'], 2, ',', ' '),
                    $totals['dead_stock_share_percent'] ?? 'н/д',
                );
        }

        if (($totals['sold_out_pairs'] ?? null) !== null) {
            // На полке закончилось не то же самое, что «нулевой остаток по сети»: первое — пары «товар × магазин»,
            // второе — артикулы, которых нет ни на одном складе. Одно в другое не входит, и «из них» говорить нельзя.
            $parts[] = sprintf(
                'Уже закончилось в магазинах (товар в магазине продаётся, а доступного остатка нет): %d пар товар — магазин.',
                $totals['sold_out_pairs'],
            );

            $zeroStockArticles = (int) ($totals['zero_stock_articles'] ?? $totals['out_of_stock_positions'] ?? 0);

            if ($zeroStockArticles > 0) {
                $parts[] = sprintf(
                    'Отдельно: артикулов с нулевым остатком по всем складам сети вместе — %d (это другой счёт, он не часть чисел выше).',
                    $zeroStockArticles,
                );
            }
        } elseif ((int) ($totals['out_of_stock_positions'] ?? 0) > 0) {
            // «Уже кончилось» и «скоро кончится» названы порознь: это
            // разные новости и разные действия.
            $parts[] = sprintf(
                'Уже закончилось (остаток нулевой): %d позиций.',
                $totals['out_of_stock_positions'],
            );
        }

        if ((int) $totals['stockout_risk_positions'] > 0) {
            $parts[] = ($totals['stockout_risk_stores'] ?? null) !== null
                ? sprintf(
                    'Скоро закончится (остаток ещё есть): %d позиций в магазинах (пары товар — магазин; затронуто магазинов: %d), хватит менее чем на %d дней при текущем темпе.',
                    $totals['stockout_risk_positions'],
                    $totals['stockout_risk_stores'],
                    self::STOCKOUT_DAYS_THRESHOLD,
                )
                : sprintf(
                    'Скоро закончится (остаток ещё есть): %d позиций, хватит менее чем на %d дней при текущем темпе.',
                    $totals['stockout_risk_positions'],
                    self::STOCKOUT_DAYS_THRESHOLD,
                );
        }

        return implode(' ', $parts);
    }

    /**
     * Фраза о том, где лежит запас и сколько его хватает на полке.
     *
     * @param  array<string, mixed>  $split
     */
    private function splitSentence(array $split): string
    {
        $fmt = static fn (float $n): string => number_format($n, 0, ',', ' ');
        $text = sprintf(
            'Из этого остатка в магазинах %s ед. (на %s ₽)',
            $fmt((float) $split['stores']['units']),
            number_format((float) $split['stores']['value'], 2, ',', ' '),
        );

        if ((float) $split['distribution_centers']['units'] > 0) {
            $text .= sprintf(
                ', в распределительных центрах %s ед. (на %s ₽): центры сами не продают, поэтому запас «по сети» '
                    .'включает их и для полки завышен',
                $fmt((float) $split['distribution_centers']['units']),
                number_format((float) $split['distribution_centers']['value'], 2, ',', ' '),
            );
        }

        $text .= '.';

        if (($split['shelf_days_of_supply_median'] ?? null) !== null) {
            $text .= sprintf(
                ' На полках магазинов (пар «артикул — магазин» с продажами: %d) медианный запас — %s дн., медианная '
                    .'оборачиваемость за период — %s (оценка по текущему остатку и продажам периода).',
                $split['shelf_pairs_with_sales'],
                $split['shelf_days_of_supply_median'],
                $split['shelf_turnover_median'],
            );
        }

        return $text;
    }

    /**
     * Условие по складу: одно имя, список (магазины города) и/или вид склада.
     *
     * Магазин — склад, у которого есть продажи; распределительный центр — без продаж. Перечня
     * названий нет: признак берётся из самих данных.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function warehouseScope(array $arguments): ?string
    {
        $conditions = [];

        $single = $this->stringOrNull($arguments['warehouse'] ?? null);

        if ($single !== null) {
            $conditions[] = 'warehouse = '.SqlEscaper::literal($single);
        }

        $list = $this->warehouseList($arguments);

        if ($list !== []) {
            $conditions[] = 'warehouse IN ('.implode(', ', array_map(SqlEscaper::literal(...), $list)).')';
        }

        $kind = $this->stringOrNull($arguments['warehouse_kind'] ?? null);

        if ($kind === 'stores') {
            $conditions[] = 'warehouse IN ('.$this->warehousesWithSales().')';
        } elseif ($kind === 'distribution_centers') {
            $conditions[] = 'warehouse NOT IN ('.$this->warehousesWithSales().')';
        }

        return $conditions === [] ? null : implode(' AND ', $conditions);
    }

    /**
     * Подзапрос «склады, у которых есть продажи» — признак магазина.
     *
     * Под ограничением по категориям обращение к продажам несёт то же условие, что и остальные.
     */
    private function warehousesWithSales(): string
    {
        $scope = CategoryScope::condition('category');

        return 'SELECT DISTINCT warehouse FROM '.$this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES)
            .($scope === '' ? '' : ' WHERE '.$scope);
    }

    /**
     * Условие «строка остатка условная» (VirtualStockRule) с ограничением по категориям — парное к realRowCondition().
     */
    private function virtualRowCondition(): string
    {
        return $this->withScopedSalesSubselect($this->virtualStock()->virtualRowCondition());
    }

    /**
     * Условие «строка остатка настоящая» (VirtualStockRule) с ограничением по категориям.
     *
     * Правило узнаёт магазин подзапросом к продажам, и под ограничением этот подзапрос обязан нести его условие.
     * Подзапрос в готовом тексте правила один, и стоит он раньше любого значения из вопроса пользователя, поэтому
     * подменяется первое вхождение.
     */
    private function realRowCondition(): string
    {
        return $this->withScopedSalesSubselect($this->virtualStock()->realRowCondition());
    }

    /**
     * Дописать условие по категориям к первому подзапросу «SELECT DISTINCT warehouse FROM продажи» в тексте правила.
     */
    private function withScopedSalesSubselect(string $sql): string
    {
        $scope = CategoryScope::condition('category');
        $needle = 'SELECT DISTINCT warehouse FROM '.$this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);
        $position = strpos($sql, $needle);

        if ($scope === '' || $position === false) {
            return $sql;
        }

        return substr_replace($sql, $needle.' WHERE '.$scope, $position, strlen($needle));
    }

    /**
     * Фраза об области расчёта — чтобы ответ не читался как относящийся ко всей сети.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function scopeNote(array $arguments): string
    {
        $kind = $this->stringOrNull($arguments['warehouse_kind'] ?? null);
        $list = $this->warehouseList($arguments);
        $notes = [];

        if ($list !== []) {
            $notes[] = sprintf(
                'Расчёт ограничен магазинами (всего %d): %s.',
                count($list),
                implode(', ', array_slice($list, 0, 5)).(count($list) > 5 ? ' и другие' : ''),
            );
        }

        if ($kind === 'stores') {
            $notes[] = 'Расчёт только по магазинам (склады, у которых есть продажи); распределительные центры не учитываются.';
        } elseif ($kind === 'distribution_centers') {
            $notes[] = 'Расчёт только по распределительным центрам (склады без продаж); они сами не продают, '
                .'поэтому дни запаса, оборачиваемость и «неликвид» (нет продаж) к ним не применимы — не называй их залежавшимися.';
        }

        return $notes === [] ? '' : implode(' ', $notes).' ';
    }

    /**
     * Название области для вывода: null — вся сеть.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function scopeIsNarrowed(array $arguments): bool
    {
        return $this->warehouseList($arguments) !== []
            || $this->stringOrNull($arguments['warehouse_kind'] ?? null) !== null;
    }

    /**
     * Залежавшееся на уровне магазинов — в итогах рядом с сетевым, чтобы плитка и вывод не расходились.
     *
     * Сетевой «неликвид, % запаса» равен нулю, пока каждый артикул продаётся хоть где-то, а в магазинах он
     * может быть больше: плитка «0 %» без второго числа читалась как «залежавшегося нет нигде».
     *
     * @param  array<string, mixed>  $totals
     * @param  array<string, mixed>  $storeLevel
     * @return array<string, mixed>
     */
    private function withStoreLevelTotals(array $totals, array $storeLevel): array
    {
        $stopped = $storeLevel['stopped_selling'];

        return $totals + [
            'dead_stock_store_pairs' => $stopped['pairs'],
            'dead_stock_store_value' => $stopped['stock_value'],
            'dead_stock_store_share_percent' => $stopped['share_of_store_stock_percent'],
        ];
    }

    /**
     * Оборачиваемость: ответ идёт первой фразой, а значения отдельных позиций названы как позиции.
     *
     * В прежнем выводе число оборачиваемости стояло только в строках перечня и в середине длинной
     * фразы, и ответ называл оборачиваемостью сети значение самой первой позиции («1,1 раза»).
     * Показатель полки — медиана по парам «артикул — магазин»; быстрее всех оборачивающиеся позиции
     * названы отдельно и подписаны как позиции, а не как показатель.
     *
     * @param  array<string, mixed>  $totals
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  list<array<string, mixed>>  $selected
     */
    private function turnoverHeadline(array $totals, array $period, array $selected): string
    {
        $split = $totals['stock_split'] ?? null;
        $text = '';

        if (is_array($split) && ($split['shelf_turnover_median'] ?? null) !== null) {
            $text = sprintf(
                'ОБОРАЧИВАЕМОСТЬ на полках магазинов за %d дн. (медиана по парам «артикул — магазин» с продажами, их %d): '
                    .'%s оборота запаса за период; запаса в медиане хватит на %s дн. Это показатель всей выборки — '
                    .'значения отдельных позиций ниже им не являются. ',
                $period['days'],
                (int) $split['shelf_pairs_with_sales'],
                $split['shelf_turnover_median'],
                $split['shelf_days_of_supply_median'],
            );
        }

        $named = [];

        foreach (array_slice($selected, 0, 3) as $item) {
            if (($item['turnover_ratio'] ?? null) === null) {
                continue;
            }

            $named[] = sprintf('«%s» — %s оборота за период', (string) ($item['product_name'] ?? ''), $item['turnover_ratio']);
        }

        if ($named !== []) {
            $text .= 'Быстрее всех оборачиваются отдельные позиции (по сети в целом, вместе с распределительными центрами): '
                .implode('; ', $named).'. ';
        }

        return $text;
    }
}

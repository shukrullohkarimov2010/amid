<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\ShortfallQuery;
use App\Services\Analytics\SqlEscaper;

/**
 * Где магазин недобирает по конкретным товарам — и почему.
 *
 * Отвечает на вопрос владельца «что улучшить, чтобы выросли продажи» не
 * классами («группа C», «неликвид»), а объектами: этот товар в этом магазине
 * даёт столько, а должен давать столько, разница такая, причина вот эта.
 *
 * Ожидание считается из самих данных: доля товара в сети, умноженная на
 * размер магазина. Магазин вдвое меньше — ожидание вдвое меньше, и крупная
 * точка не выглядит отстающей просто потому, что она крупная.
 *
 * Два условия делают вывод пригодным для решения, и оба обязательны.
 *
 * Первое — устойчивость. Недобор засчитывается, только если держится
 * несколько месяцев подряд. Без этого условия наверх выходит пила: замеры
 * на живой витрине показали товар с помесячной выручкой 74 000 → 7 400 →
 * 58 000 → 7 500, то есть завоз с перерывами, а не слабый спрос.
 *
 * Второе — причина. «Товар недобирает» само по себе к действию не ведёт:
 * пустая полка лечится завозом, высокая цена — ценой, отсутствие спроса —
 * выводом позиции. Совет без разделения этих случаев в двух третях
 * попадёт не туда. Различаются те причины, которые ВИДНЫ в данных, и
 * только они; чего в данных нет — выкладки, цен соседа, ремонта дороги —
 * инструмент не называет и не угадывает.
 */
final class UnderperformanceTool extends AnalyticsBaseTool
{
    /**
     * Ниже этого ожидания разбирать нечего.
     *
     * Порог отсекает хвост: при девяти тысячах товаров на одиннадцати
     * магазинах пар около ста тысяч, и без него перечень «недоборов»
     * состоял бы из позиций с ожиданием в триста рублей.
     */
    private const MIN_EXPECTED = 50000.0;

    /** Доля ожидания, ниже которой месяц считается слабым. */
    private const WEAK_MONTH_RATIO = 0.6;

    /** Сколько слабых месяцев подряд делает недобор устойчивым. */
    private const MIN_WEAK_MONTHS = 2;

    /** Сколько пар разбирается: дальше это перечень, а не план. */
    private const DEFAULT_LIMIT = 10;

    private const MAX_LIMIT = 30;

    /** Сколько магазинов с наибольшим недобором назвать в итоге. */
    private const TOP_STORES = 5;

    /** На сколько дней запаса хватает, прежде чем это уже дефицит. */
    private const STOCKOUT_DAYS = 14.0;

    /** Насколько цена должна превышать сетевую, чтобы стать объяснением. */
    private const PRICE_GAP_PERCENT = 5.0;

    /** Товар моложе этого срока ещё разгоняется, а не недобирает. */
    private const NEW_PRODUCT_DAYS = 90;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'analyze_underperformance',
            description: 'Где конкретный товар в конкретном магазине продаётся хуже, чем должен: '
                .'факт против ожидания по доле товара в сети и размеру магазина, недобор в деньгах '
                .'и ПРИЧИНА, различённая по данным — нет на полке, запас кончается, продажи '
                .'с перерывами, цена выше сетевой, новинка или спроса действительно нет. '
                .'Отвечает на вопросы «что улучшить», «где теряем», «почему магазин отстаёт», '
                .'«какой товар подтянуть». Недобор засчитывается, только если держится несколько '
                .'месяцев подряд: разовый провал — это перебой поставки, а не слабый спрос.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Ограничить одним магазином. Точное название — через describe_data.',
                    ],
                    'warehouses' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Ограничить несколькими магазинами сразу — магазинами города или формата.',
                    ],
                    'category' => [
                        'type' => 'string',
                        'description' => 'Ограничить одной категорией. Точное название — через describe_data.',
                    ],
                    'period' => ['type' => 'string', 'description' => 'Период анализа. По умолчанию last_90_days.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько пар вернуть (по умолчанию '.self::DEFAULT_LIMIT.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_LIMIT,
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments, $user): array {
            $period = $this->resolvePeriod($arguments);
            $limit = $this->rowLimit($user, $arguments['limit'] ?? null, self::DEFAULT_LIMIT, self::MAX_LIMIT);

            $overview = $this->overview($period, $arguments, $limit);
            $rows = $overview['pairs'];

            if ($rows === []) {
                return $this->success(
                    [
                        'found' => false,
                        'rows' => [],
                        'conclusion' => 'Устойчивого недобора по товарам не нашлось: ни одна пара товар — магазин '
                            .'не отставала от ожидания несколько месяцев подряд на существенную сумму. '
                            .'Это достоверный результат, а не отсутствие данных.',
                    ] + $this->sourceMeta($period),
                    'Устойчивого недобора не найдено',
                );
            }

            $explained = $this->explain($this->withDetails($rows, $period, $arguments), $period);
            $population = $this->population($overview, count($explained));

            return $this->success(
                [
                    'found' => true,
                    'rows' => $explained,
                    'totals' => $this->totals($explained, $population),
                    'population' => $population,
                    'by_cause' => $this->byCause($explained),
                    'method_note' => sprintf(
                        'Ожидание = доля товара в выручке сети × размер магазина. Недобор засчитан, '
                        .'если факт был ниже %d%% ожидания в %d и более месяцах периода.',
                        (int) (self::WEAK_MONTH_RATIO * 100),
                        self::MIN_WEAK_MONTHS,
                    ),
                    'conclusion' => $this->conclusion($explained, $population),
                    // Рисуется недобор по товарам, а не служебные поля.
                    'chart_rows' => 'rows',
                    'chart_label' => 'product_name',
                ] + $this->sourceMeta($period),
                sprintf('Найдено пар с устойчивым недобором: %d', count($explained)),
            );
        });
    }

    /**
     * Отбор пар «товар — магазин» с устойчивым недобором, итог по всей совокупности и разбивка по магазинам.
     *
     * Сама формула живёт в ShortfallQuery: по ней же считается замер
     * эффекта рекомендации через несколько недель, и две копии разошлись бы
     * при первой правке. Все три части приходят ОДНИМ запросом, то есть одним
     * проходом по таблице продаж: три отдельных запроса повторяли тот же расчёт
     * три раза (62 секунды на живой витрине вместо девяти).
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  array<string, mixed>  $arguments
     * @return array{pairs: list<array<string, mixed>>, stores: list<array<string, mixed>>, total: array<string, mixed>|null}
     */
    private function overview(array $period, array $arguments, int $limit): array
    {
        $sql = (new ShortfallQuery($this->schema))->overview(
            $period,
            $this->shortfallFilters($arguments),
            self::WEAK_MONTH_RATIO,
            self::MIN_EXPECTED,
            self::MIN_WEAK_MONTHS,
            $limit,
            self::TOP_STORES,
        );

        $overview = ['pairs' => [], 'stores' => [], 'total' => null];

        foreach ($this->fetch($sql) as $row) {
            match ((int) $this->floatOrZero($row['grouping_level'] ?? null)) {
                ShortfallQuery::LEVEL_PAIR => $overview['pairs'][] = $row,
                ShortfallQuery::LEVEL_STORE => $overview['stores'][] = $row,
                ShortfallQuery::LEVEL_TOTAL => $overview['total'] = $row,
                default => null,
            };
        }

        return $overview;
    }

    /**
     * Дополнить пары артикулом и категорией.
     *
     * Общий запрос их не несёт: any(sku) и any(category) по всем строкам продаж
     * прибавляли к проходу около трёх секунд ради десяти пар.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, mixed>>
     */
    private function withDetails(array $rows, array $period, array $arguments): array
    {
        $pairs = array_map(
            static fn (array $row): array => [
                'product_name' => (string) ($row['product_name'] ?? ''),
                'warehouse' => (string) ($row['warehouse'] ?? ''),
            ],
            $rows,
        );

        $details = [];

        foreach ($this->fetch((new ShortfallQuery($this->schema))->pairDetails($period, $this->shortfallFilters($arguments), $pairs)) as $detail) {
            $details[($detail['product_name'] ?? '').'|'.($detail['warehouse'] ?? '')] = $detail;
        }

        return array_map(
            static function (array $row) use ($details): array {
                $detail = $details[($row['product_name'] ?? '').'|'.($row['warehouse'] ?? '')] ?? [];

                return $row + ['sku' => $detail['sku'] ?? null, 'category' => $detail['category'] ?? null];
            },
            $rows,
        );
    }

    /**
     * Дополнить пары тем, что объясняет недобор.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array<string, mixed>>
     */
    private function explain(array $rows, array $period): array
    {
        $names = array_values(array_unique(array_map(
            static fn (array $row): string => (string) ($row['product_name'] ?? ''),
            $rows,
        )));

        $stock = $this->stockByPair($names);
        $networkPrice = $this->networkPrice($names);
        $firstSale = $this->firstSale($names);
        // Месяцы периода считаются календарём, а не делением дней на 30:
        // окно с 16 мая по 13 августа задевает ЧЕТЫРЕ месяца, и деление
        // давало три — условие «продажи были не во все месяцы» не могло
        // сработать никогда.
        $months = $this->monthsInPeriod($period);

        $explained = [];

        foreach ($rows as $row) {
            $key = $row['product_name'].'|'.$row['warehouse'];
            $available = $stock[$key]['available'] ?? null;
            $price = $stock[$key]['price'] ?? null;
            $network = $networkPrice[$row['product_name']] ?? null;

            $daily = $period['days'] > 0 ? $this->floatOrZero($row['quantity_total'] ?? null) / $period['days'] : 0.0;
            $daysOfStock = $available !== null && $daily > 0 ? $available / $daily : null;

            $verdict = $this->classify([
                'available' => $available,
                'days_of_stock' => $daysOfStock,
                'price' => $price,
                'network_price' => $network,
                'first_sale' => $firstSale[$row['product_name']] ?? null,
                'period_start' => $period['start'],
                'months_with_sales' => (int) ($row['months_with_sales'] ?? 0),
                'months_in_period' => $months,
            ]);

            $explained[] = [
                'product_name' => $row['product_name'],
                'sku' => $row['sku'] ?? null,
                'category' => $row['category'] ?? null,
                'warehouse' => $row['warehouse'],
                'fact' => $this->floatOrZero($row['fact_total'] ?? null),
                'expected' => $this->floatOrZero($row['expected_total'] ?? null),
                'shortfall' => $this->floatOrZero($row['shortfall'] ?? null),
                'weak_months' => (int) ($row['weak_months'] ?? 0),
                'months_with_sales' => (int) ($row['months_with_sales'] ?? 0),
                'available' => $available,
                'days_of_stock' => $daysOfStock === null ? null : Metrics::round($daysOfStock, 1),
                'price' => $price,
                'network_price' => $network,
                'cause' => $verdict['cause'],
                'evidence' => $verdict['evidence'],
                'action' => $verdict['action'],
            ];
        }

        return $explained;
    }

    /**
     * Сколько календарных месяцев задевает период.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function monthsInPeriod(array $period): int
    {
        $from = new \DateTimeImmutable(substr($period['start'], 0, 10));
        $to = new \DateTimeImmutable(substr($period['end'], 0, 10));

        $difference = $from->diff($to);

        return max(1, $difference->y * 12 + $difference->m + 1);
    }

    /**
     * Причина недобора — только та, которую видно в данных.
     *
     * Порядок проверок не произволен: новинка объясняет и короткую историю,
     * и низкие продажи сразу, поэтому идёт первой. Пустая полка объясняет
     * всё остальное, поэтому идёт второй. «Спроса нет» стоит последним —
     * это вывод по остаточному принципу, и назначать его раньше значило бы
     * рекомендовать вывод товара, которого просто не было в продаже.
     *
     * @param  array<string, mixed>  $facts
     * @return array{cause: string, evidence: string, action: string}
     */
    private function classify(array $facts): array
    {
        $firstSale = $facts['first_sale'];

        if (is_string($firstSale) && $firstSale > date('Y-m-d', strtotime($facts['period_start'].' -'.self::NEW_PRODUCT_DAYS.' days'))) {
            return [
                'cause' => 'новинка',
                'evidence' => sprintf('Первая продажа %s — товар ещё разгоняется.', $firstSale),
                'action' => 'не трогать, вернуться к позиции через месяц',
            ];
        }

        if ($facts['available'] !== null && $facts['available'] <= 0) {
            return [
                'cause' => 'нет на полке',
                'evidence' => 'Доступный остаток нулевой: продавать нечего.',
                'action' => 'довезти',
            ];
        }

        if ($facts['days_of_stock'] !== null && $facts['days_of_stock'] < self::STOCKOUT_DAYS) {
            return [
                'cause' => 'запас кончается',
                'evidence' => sprintf(
                    'Остатка хватит примерно на %s дней при текущем темпе продаж.',
                    Metrics::round($facts['days_of_stock'], 1),
                ),
                'action' => 'довезти и поднять минимальный остаток',
            ];
        }

        if ($facts['months_with_sales'] < $facts['months_in_period']) {
            return [
                'cause' => 'продажи с перерывами',
                'evidence' => sprintf(
                    'Продажи были не во все месяцы периода: %d из %d.',
                    $facts['months_with_sales'],
                    $facts['months_in_period'],
                ),
                'action' => 'наладить ритм поставки',
            ];
        }

        $price = $facts['price'];
        $network = $facts['network_price'];

        if (is_numeric($price) && is_numeric($network) && (float) $network > 0.0) {
            $gap = Metrics::share((float) $price - (float) $network, (float) $network) ?? 0.0;

            if ($gap >= self::PRICE_GAP_PERCENT) {
                return [
                    'cause' => 'цена выше сетевой',
                    'evidence' => sprintf(
                        'Цена здесь %s против %s по сети — дороже на %s%%.',
                        Metrics::round((float) $price, 2),
                        Metrics::round((float) $network, 2),
                        Metrics::round($gap, 1),
                    ),
                    'action' => 'сравнять цену с сетевой',
                ];
            }
        }

        return [
            'cause' => 'спроса нет',
            'evidence' => 'Товар на полке, цена не выше сетевой, продажи идут ровно — и всё равно ниже ожидания.',
            'action' => 'кандидат на вывод или замену в этой точке',
        ];
    }

    /**
     * Остаток и цена по паре товар — магазин.
     *
     * @param  list<string>  $names
     * @return array<string, array{available: float, price: float|null}>
     */
    private function stockByPair(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $rows = $this->fetch(sprintf(
            'SELECT product_name, warehouse, sum(quantity) - sum(reserved) AS available, '
            .'round(any(price), 2) AS price FROM %s WHERE product_name IN (%s) '
            .'GROUP BY product_name, warehouse',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $this->literalList($names),
        ));

        $byPair = [];

        foreach ($rows as $row) {
            $byPair[$row['product_name'].'|'.$row['warehouse']] = [
                'available' => $this->floatOrZero($row['available'] ?? null),
                'price' => $this->nullableFloat($row['price'] ?? null),
            ];
        }

        return $byPair;
    }

    /**
     * Сетевая цена — медиана по магазинам.
     *
     * Медиана, а не среднее: одна распродажная точка сдвигает среднее
     * и превращает нормальную цену в «выше сетевой».
     *
     * @param  list<string>  $names
     * @return array<string, float>
     */
    private function networkPrice(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $rows = $this->fetch(sprintf(
            'SELECT product_name, round(median(price), 2) AS network_price FROM %s '
            .'WHERE product_name IN (%s) AND price > 0 GROUP BY product_name',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $this->literalList($names),
        ));

        $prices = [];

        foreach ($rows as $row) {
            $prices[$row['product_name']] = $this->floatOrZero($row['network_price'] ?? null);
        }

        return $prices;
    }

    /**
     * Первая продажа товара — по всей истории, а не по периоду.
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function firstSale(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $rows = $this->fetch(sprintf(
            'SELECT product_name, min(date) AS first_sale FROM %s WHERE product_name IN (%s) '
            .'GROUP BY product_name',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->literalList($names),
        ));

        $dates = [];

        foreach ($rows as $row) {
            $dates[$row['product_name']] = substr((string) ($row['first_sale'] ?? ''), 0, 10);
        }

        return $dates;
    }

    /**
     * @param  list<string>  $values
     */
    private function literalList(array $values): string
    {
        return implode(',', array_map(
            static fn (string $value): string => SqlEscaper::literal($value),
            $values,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, float|int>
     */
    private function totals(array $rows, array $population): array
    {
        return [
            // Итог по ВСЕЙ совокупности, а не по показанным строкам: перечень ограничен пределом.
            'positions' => $population['pairs'],
            'shown_positions' => count($rows),
            'stores_affected' => $population['stores'],
            'shortfall_total' => $population['complete'] ? $population['shortfall'] : Metrics::round(array_sum(array_column($rows, 'shortfall')), 2),
            'shortfall_shown' => Metrics::round(array_sum(array_column($rows, 'shortfall')), 2),
            'fact_total' => Metrics::round(array_sum(array_column($rows, 'fact')), 2),
            'expected_total' => Metrics::round(array_sum(array_column($rows, 'expected')), 2),
        ];
    }

    /**
     * Сколько недобора лечится каждым действием.
     *
     * Это и есть то, ради чего разделялись причины: «двадцать миллионов
     * недобора» — наблюдение, «двенадцать из них лечатся завозом» — план.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function byCause(array $rows): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $cause = (string) $row['cause'];

            $grouped[$cause] ??= ['cause' => $cause, 'action' => $row['action'], 'positions' => 0, 'shortfall' => 0.0];
            $grouped[$cause]['positions']++;
            $grouped[$cause]['shortfall'] += (float) $row['shortfall'];
        }

        $causes = array_values($grouped);

        usort($causes, static fn (array $a, array $b): int => $b['shortfall'] <=> $a['shortfall']);

        return array_map(static function (array $row): array {
            $row['shortfall'] = Metrics::round($row['shortfall'], 2);

            return $row;
        }, $causes);
    }

    /**
     * Готовый вывод: сумма, крупнейшая пара и разрез по действиям.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function conclusion(array $rows, array $population): string
    {
        $top = $rows[0];
        $total = $population['complete'] ? $population['shortfall'] : array_sum(array_column($rows, 'shortfall'));

        $causes = array_map(
            static fn (array $row): string => sprintf(
                '%s — %s ₽ в %d позициях',
                $row['cause'],
                number_format((float) $row['shortfall'], 2, ',', ' '),
                $row['positions'],
            ),
            $this->byCause($rows),
        );

        return sprintf(
            'Устойчивый недобор найден в %d парах товар — магазин%s на %s ₽ за период — это итог по всем таким парам.%s Крупнейшая: '
            .'«%s» в «%s» — факт %s ₽ против ожидаемых %s ₽ (%s). Разрез по причинам (по показанным парам): %s. '
            .'Ожидание считается по доле товара в сети и размеру магазина; причина названа только '
            .'та, что видна в данных — выкладки, цен соседей и спроса района в системе нет.',
            $population['pairs'],
            $population['complete'] ? sprintf(' (затронуто магазинов: %d)', $population['stores']) : '',
            number_format($total, 2, ',', ' '),
            $this->storesSentence($population),
            $top['product_name'],
            $top['warehouse'],
            number_format((float) $top['fact'], 2, ',', ' '),
            number_format((float) $top['expected'], 2, ',', ' '),
            $top['cause'],
            implode('; ', $causes),
        );
    }

    /**
     * Итог по ВСЕЙ совокупности отобранных пар: перечень ограничен пределом строк, и «найдено 10 пар
     * на 980 тысяч» было пределом, а не итогом.
     *
     * @param  array{pairs: list<array<string, mixed>>, stores: list<array<string, mixed>>, total: array<string, mixed>|null}  $overview
     * @return array{pairs: int, stores: int, shortfall: float, top_stores: list<array<string, mixed>>, complete: bool}
     */
    private function population(array $overview, int $shown): array
    {
        $total = $overview['total'] ?? [];
        $pairs = (int) $this->floatOrZero($total['pairs'] ?? null);

        if ($pairs < $shown) {
            return ['pairs' => $shown, 'stores' => 0, 'shortfall' => 0.0, 'top_stores' => [], 'complete' => false];
        }

        $stores = array_map(
            fn (array $row): array => [
                'warehouse' => (string) ($row['warehouse'] ?? ''),
                'pairs' => (int) $this->floatOrZero($row['pairs'] ?? null),
                'shortfall' => Metrics::round($this->floatOrZero($row['shortfall'] ?? null), 2),
            ],
            $overview['stores'],
        );

        return [
            'pairs' => $pairs,
            'stores' => (int) $this->floatOrZero($total['stores'] ?? null),
            'shortfall' => Metrics::round($this->floatOrZero($total['shortfall'] ?? null), 2),
            'top_stores' => $stores,
            'complete' => true,
        ];
    }

    /**
     * @param  array{top_stores: list<array<string, mixed>>}  $population
     */
    private function storesSentence(array $population): string
    {
        if ($population['top_stores'] === []) {
            return '';
        }

        return ' Больше всего недобора в магазинах: '.implode('; ', array_map(
            static fn (array $s): string => sprintf('«%s» — %s ₽ в %d парах', $s['warehouse'], number_format((float) $s['shortfall'], 2, ',', ' '), $s['pairs']),
            $population['top_stores'],
        )).'.';
    }

    /**
     * Отбор по магазину (одному или списку) и категории.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, string|list<string>|null>
     */
    private function shortfallFilters(array $arguments): array
    {
        $single = $this->stringOrNull($arguments['warehouse'] ?? null);
        $list = [];

        if (is_array($arguments['warehouses'] ?? null)) {
            foreach ($arguments['warehouses'] as $name) {
                $name = $this->stringOrNull($name);

                if ($name !== null) {
                    $list[] = $name;
                }
            }
        }

        return [
            'warehouse' => $single ?? ($list === [] ? null : array_values(array_unique($list))),
            'category' => $this->stringOrNull($arguments['category'] ?? null),
        ];
    }
}

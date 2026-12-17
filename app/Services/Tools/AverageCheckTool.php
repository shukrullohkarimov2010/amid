<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\SqlEscaper;

/**
 * Средний чек и то, что его поднимает.
 *
 * Главный вопрос владельца магазина, на который в учётных данных есть
 * честный ответ. Средний чек сам по себе — одно число, и решения из него
 * не следует; решение следует из того, ЧЕМ отличается крупный чек от мелкого.
 *
 * Считаются три вещи, и все три — приложением:
 *
 *  1. размер чека: среднее, медиана, число позиций. Медиана здесь не
 *     украшение: при среднем 3368 и медиане 1869 «средний чек» описывает
 *     не типичную покупку, а хвост из крупных;
 *  2. распределение чеков по размеру — сколько мелких и сколько выручки
 *     дают крупные;
 *  3. для каждой категории — средний чек С НЕЙ против среднего чека БЕЗ НЕЁ.
 *     Разница и есть то, что ищут: категория, попадание которой в корзину
 *     сопровождается чеком на столько-то рублей больше.
 *
 * Граница утверждения, которую инструмент повторяет в каждом ответе:
 * это связь, а не причина. Чек не становится больше «из-за» категории —
 * возможно, и то и другое следствие чего-то третьего, например похода
 * за неделю вперёд вместо забежать за хлебом. Подменять связь причиной
 * здесь особенно соблазнительно, потому что ответ звучит как готовое
 * указание к действию.
 */
final class AverageCheckTool extends AnalyticsBaseTool implements RequiresGroundedText
{
    /**
     * Магазин и категория берутся из вопроса, а не из представлений модели
     * о том, как устроена сеть.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['warehouse', 'category'];
    }

    /**
     * Доля пустых номеров документов, выше которой чек перестаёт быть чеком.
     *
     * Если выгрузка не заполняет document_id, все строки сливаются в одну
     * покупку: средний чек превращается в выручку магазина, а число позиций —
     * в число проданных строк. Такой ответ хуже отсутствия ответа.
     */
    private const MAX_EMPTY_DOCUMENT_SHARE = 20.0;

    /**
     * До скольки строк отбора медиана считается точно.
     *
     * quantileExact держит в памяти все значения чеков. На тестовом наборе
     * это 92 428 чеков и доли секунды; на сорока супермаркетах с настоящей
     * плотностью — десятки миллионов, то есть гигабайты памяти на один
     * вопрос о среднем чеке.
     *
     * Двадцать миллионов строк — примерно четыре миллиона чеков и около
     * сотни мегабайт: столько запрос вправе занять. Выше этого медиана
     * считается детерминированной оценкой, и ответ об этом сообщает.
     */
    private const EXACT_MEDIAN_ROW_LIMIT = 20000000;

    /**
     * Ниже этой доли чеков категория в разбор не идёт.
     *
     * Категория, попавшая в три чека из восьмидесяти тысяч, покажет любую
     * разницу — включая случайную. Она при этом ничего не объясняет:
     * поднять чек «чаще класть в корзину то, чего почти никто не берёт»
     * невозможно.
     */
    private const MIN_BASKET_SHARE_PERCENT = 1.0;

    /** Сколько категорий показать. */
    private const DEFAULT_TOP = 10;

    private const MAX_TOP = 30;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'analyze_average_check',
            description: 'Средний чек и то, что его поднимает: размер чека (среднее, медиана, число '
                .'позиций), распределение чеков по величине и для каждой категории — насколько чек '
                .'с ней больше чека без неё. Отвечает на вопросы «какой у нас средний чек», '
                .'«как поднять средний чек», «что берут в крупных покупках», «чем отличается большая '
                .'корзина от маленькой». ВАЖНО: это связь, а не причина — чек не растёт «из-за» '
                .'категории, так и говори в ответе.',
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
                        'description' => 'Считать только по чекам, где есть эта категория. Точное название — '
                            .'через describe_data.',
                    ],
                    'period' => ['type' => 'string', 'description' => 'Период. По умолчанию last_90_days.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько категорий показать (по умолчанию '.self::DEFAULT_TOP
                            .', максимум '.self::MAX_TOP.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_TOP,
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
            $period = $this->periodFor($arguments);
            $scope = $this->scope($arguments, $period);

            $usability = $this->usability($scope);

            if ($usability['documents_usable'] === false) {
                return $this->error(
                    'Разбор чеков невозможен: в выгрузке не заполнен номер документа продажи '
                        .'(document_id), и отделить одну покупку от другой нечем. '
                        .'Требуется доработка выгрузки из 1С.',
                    'baskets_unavailable',
                );
            }

            $pass = $this->basketPass($scope, $usability['exact_median']);
            $size = $pass['size'];

            if ($size['baskets'] === 0) {
                return $this->success(
                    [
                        'found' => false,
                        'conclusion' => 'За выбранный период чеков нет. Это достоверный результат: '
                            .'сообщи об отсутствии продаж и не описывай покупки по памяти.',
                    ] + $this->sourceMeta($period),
                    'Чеков за период нет',
                );
            }

            $top = $this->rowLimit($user, $arguments['limit'] ?? null, self::DEFAULT_TOP, self::MAX_TOP);
            $drivers = $this->drivers($pass['categories'], $size, $period);

            return $this->success(
                [
                    'found' => true,
                    'baskets' => $size['baskets'],
                    'average_check' => $size['average_check'],
                    'median_check' => $size['median_check'],
                    // Точная медиана или оценка — часть ответа, а не деталь
                    // реализации: сверять число с витриной будут по-разному.
                    'median_is_exact' => $size['median_is_exact'],
                    'items_per_check' => $size['items_per_check'],
                    'revenue' => $size['revenue'],
                    // Числа, которые называет первая строка ответа: панель показывает их карточками, а не только распределение.
                    'headline' => [
                        'average_check' => $size['average_check'],
                        'median_check' => $size['median_check'],
                        'items_per_check' => $size['items_per_check'],
                        'baskets' => $size['baskets'],
                        'revenue' => $size['revenue'],
                    ],
                    'check_size_groups' => $pass['groups'],
                    'category_uplift' => array_slice($drivers, 0, $top),
                    'categories_measured' => count($drivers),
                    'min_basket_share_percent' => self::MIN_BASKET_SHARE_PERCENT,
                    'conclusion' => $this->conclusion($size, $drivers),
                    'caveats' => [
                        'Разница «с категорией / без категории» — связь, а не причина. Чек не становится '
                            .'больше из-за категории: возможно, и то и другое следствие того, что человек '
                            .'пришёл закупиться на неделю, а не забежал за хлебом.',
                        'Медиана и среднее расходятся тем сильнее, чем длиннее хвост крупных покупок. '
                            .'Говоря «средний чек», называй и медиану — типичную покупку описывает она.',
                        'Категории с долей чеков ниже '.self::MIN_BASKET_SHARE_PERCENT.'% в разбор '
                            .'не включены: разница по ним держится на случайности и поднять чек через '
                            .'них нельзя.',
                    ],
                ] + $this->sourceMeta($period),
                'Разбор среднего чека выполнен',
            );
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function periodFor(array $arguments): array
    {
        $explicit = $this->stringOrNull($arguments['period'] ?? null) !== null
            || $this->stringOrNull($arguments['period_start'] ?? null) !== null;

        return $explicit ? $this->resolvePeriod($arguments) : $this->periods->resolve('last_90_days');
    }

    /**
     * Условие отбора строк продаж.
     *
     * Отбор по категории здесь означает «чеки, в которых эта категория
     * встретилась», а не «строки этой категории»: иначе средним чеком
     * назывался бы средний размер её части покупки.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function scope(array $arguments, array $period): string
    {
        $conditions = [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ];

        if (($warehouseCondition = $this->warehouseCondition($arguments)) !== null) {
            $conditions[] = $warehouseCondition;
        }

        if (($category = $this->stringOrNull($arguments['category'] ?? null)) !== null) {
            $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);
            $conditions[] = sprintf(
                'document_id IN (SELECT DISTINCT document_id FROM %s WHERE category = %s)',
                $table,
                SqlEscaper::literal($category),
            );
        }

        return implode(' AND ', $conditions);
    }

    /**
     * Пригодность номеров документов и способ расчёта медианы.
     *
     * Считается ПЕРВОЙ: из числа строк выбирается способ расчёта медианы
     * (точная или оценка), а доля пустых номеров решает, есть ли у выгрузки
     * вообще чеки. Отдельного запроса ради этого не нужно — число строк здесь
     * и так считается.
     *
     * @return array{documents_usable: bool, exact_median: bool}
     */
    private function usability(string $scope): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);

        $usability = $this->fetch(sprintf(
            'SELECT countIf(document_id = %s) AS empty_rows, count() AS total_rows FROM %s WHERE %s',
            SqlEscaper::literal(''),
            $table,
            $scope,
        ))[0] ?? [];

        $totalRows = (int) $this->floatOrZero($usability['total_rows'] ?? null);
        $emptyRows = (int) $this->floatOrZero($usability['empty_rows'] ?? null);
        $emptyShare = $totalRows > 0 ? 100 * $emptyRows / $totalRows : 100.0;

        return [
            // Пустой отбор — это «строк нет» (нет такой категории, магазина или периода), а не «номер документа
            // не заполнен»: обвинять выгрузку 1С в том, чего никто не проверял, нельзя. Ответ «чеков нет» даст ветка выше.
            'documents_usable' => $totalRows === 0 || $emptyShare <= self::MAX_EMPTY_DOCUMENT_SHARE,
            'exact_median' => $totalRows <= self::EXACT_MEDIAN_ROW_LIMIT,
        ];
    }

    /**
     * Всё, что нужно знать о чеках, за ОДИН проход по продажам.
     *
     * Раньше размер чека, четверти по величине и категории считались тремя
     * запросами, и каждый заново группировал двадцать миллионов строк по
     * строковому номеру документа. На живой витрине (90 дней, 19,2 млн строк,
     * 3,35 млн чеков) третий из них — groupUniqArray по строкам категорий —
     * шёл 31 секунду и упирался в предел времени запроса: ответ о среднем чеке
     * вообще не приходил.
     *
     * Теперь строки сворачиваются в чеки один раз, а ключами служат 64-битные
     * хеши (cityHash64): группировка по числу втрое легче группировки по
     * строке, а массив хешей категорий — на порядок легче массива строк.
     * Значения чека хешем не затрагиваются; хеш нужен только как идентификатор,
     * и название категории возвращается отдельным запросом по тем категориям,
     * которые попали в разбор. Две разные покупки с одним хешем слились бы
     * в одну — для трёх миллионов чеков вероятность порядка 3·10⁻⁷, для
     * шестидесяти пяти миллионов — 10⁻⁴, и ошибка тогда в одном чеке.
     *
     * Условная категория с хешем 0 означает «все чеки»: через неё же
     * считаются общие среднее, медиана и четверти — без отдельных проходов.
     * Медиана и границы четвертей берутся из отсортированного массива сумм
     * чеков и совпадают с quantileExact(0.5) и ntile(4) цифра в цифру.
     * Выше EXACT_MEDIAN_ROW_LIMIT массив сумм не строится: медиана — детерминированная
     * оценка, четверти — прежним оконным запросом.
     *
     * @return array{
     *     size: array{baskets: int, average_check: float, median_check: float, median_is_exact: bool, items_per_check: float, revenue: float},
     *     groups: list<array<string, mixed>>,
     *     categories: array<string, array{baskets: int, average: float, sum: float}>
     * }
     */
    private function basketPass(string $scope, bool $exactMedian): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);

        $baskets = sprintf(
            'SELECT cityHash64(document_id) AS basket_key, sum(revenue) AS check_total, count() AS check_items, '
                .'arrayDistinct(groupArray(cityHash64(category))) AS basket_categories '
                .'FROM %s WHERE %s AND document_id != %s GROUP BY basket_key',
            $table,
            $scope,
            SqlEscaper::literal(''),
        );

        $aggregates = 'category_hash, count() AS baskets, round(avg(check_total), 2) AS average_check, '
            .'round(sum(check_total), 2) AS revenue, round(avg(check_items), 2) AS items_per_check';

        if ($exactMedian) {
            $rows = $this->fetch(
                'SELECT toString(category_hash) AS category_key, baskets, average_check, revenue, items_per_check, '
                    .'if(category_hash = 0, sorted_totals[intDiv(length(sorted_totals), 2) + 1], 0) AS median_check, '
                    .$this->quarterColumns()
                    .' FROM (SELECT '.$aggregates.', arraySort(groupArrayIf(check_total, category_hash = 0)) AS sorted_totals '
                    .'FROM ('.$baskets.') '
                    .'ARRAY JOIN arrayConcat([toUInt64(0)], basket_categories) AS category_hash '
                    .'GROUP BY category_hash)',
            );
        } else {
            $rows = $this->fetch(
                'SELECT toString(category_hash) AS category_key, baskets, average_check, revenue, items_per_check, '
                    .'median_check FROM (SELECT '.$aggregates.', '
                    // quantileDeterministic, а не quantile: выборка задаётся хешем номера чека, поэтому
                    // один и тот же период даёт одно и то же число, а память ограничена.
                    .'round(quantileDeterministicIf(0.5)(check_total, basket_key, category_hash = 0), 2) AS median_check '
                    .'FROM ('.$baskets.') '
                    .'ARRAY JOIN arrayConcat([toUInt64(0)], basket_categories) AS category_hash '
                    .'GROUP BY category_hash)',
            );
        }

        $totals = [];
        $categories = [];

        foreach ($rows as $row) {
            if ((string) ($row['category_key'] ?? '') === '0') {
                $totals = $row;

                continue;
            }

            $categories[(string) ($row['category_key'] ?? '')] = [
                'baskets' => (int) $this->floatOrZero($row['baskets'] ?? null),
                'average' => $this->floatOrZero($row['average_check'] ?? null),
                'sum' => $this->floatOrZero($row['revenue'] ?? null),
            ];
        }

        $size = [
            'baskets' => (int) $this->floatOrZero($totals['baskets'] ?? null),
            'average_check' => $this->floatOrZero($totals['average_check'] ?? null),
            'median_check' => $this->floatOrZero($totals['median_check'] ?? null),
            // Точная медиана или оценка — часть ответа: поле уходит в вывод,
            // и оговорка появляется не по усмотрению модели.
            'median_is_exact' => $exactMedian,
            'items_per_check' => $this->floatOrZero($totals['items_per_check'] ?? null),
            'revenue' => $this->floatOrZero($totals['revenue'] ?? null),
        ];

        if ($size['baskets'] === 0) {
            return ['size' => $size, 'groups' => [], 'categories' => []];
        }

        $groups = $exactMedian
            ? $this->groupsFromArrays($totals, $size['revenue'])
            : $this->sizeGroupsByWindow($scope, $size['revenue']);

        return ['size' => $size, 'groups' => $groups, 'categories' => $categories];
    }

    /**
     * Столбцы четвертей по величине чека, посчитанные по отсортированному массиву сумм.
     *
     * Правило то же, что у ntile(4): четверти идут по возрастанию суммы, а остаток
     * от деления на четыре достаётся первым четвертям по одному чеку.
     */
    private function quarterColumns(): string
    {
        $quarters = '[1, 2, 3, 4]';
        $wrap = static fn (string $expression, string $alias): string => 'if(category_hash = 0, '.$expression.', []) AS '.$alias;

        return implode(', ', [$wrap(
            'arrayMap(k -> intDiv(length(sorted_totals), 4) + if(k <= mod(length(sorted_totals), 4), 1, 0), '.$quarters.')',
            'group_baskets',
        ), $wrap(
            'arrayMap(k -> (k - 1) * intDiv(length(sorted_totals), 4) + least(k - 1, mod(length(sorted_totals), 4)), '.$quarters.')',
            'group_offsets',
        ), $wrap(
            'arrayMap(k -> round(arraySum(arraySlice(sorted_totals, group_offsets[k] + 1, group_baskets[k])), 2), '.$quarters.')',
            'group_revenue',
        ), $wrap(
            'arrayMap(k -> round(sorted_totals[group_offsets[k] + 1], 2), '.$quarters.')',
            'group_from',
        ), $wrap(
            'arrayMap(k -> round(sorted_totals[group_offsets[k] + group_baskets[k]], 2), '.$quarters.')',
            'group_to',
        )]);
    }

    /**
     * Распределение чеков по величине из массивов, пришедших с общей строкой.
     *
     * Показывает то, что среднее прячет: сколько покупок мелкие и какую долю
     * выручки приносят крупные.
     *
     * @param  array<string, mixed>  $totals
     * @return list<array<string, mixed>>
     */
    private function groupsFromArrays(array $totals, float $totalRevenue): array
    {
        $rows = [];

        foreach ([1, 2, 3, 4] as $index) {
            $position = $index - 1;

            $rows[] = [
                'quarter_index' => $index,
                'baskets' => $this->arrayValue($totals, 'group_baskets', $position),
                'revenue' => $this->arrayValue($totals, 'group_revenue', $position),
                'from_amount' => $this->arrayValue($totals, 'group_from', $position),
                'to_amount' => $this->arrayValue($totals, 'group_to', $position),
            ];
        }

        return $this->formatGroups($rows, $totalRevenue);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function arrayValue(array $row, string $column, int $position): float
    {
        $values = $row[$column] ?? [];

        return is_array($values) ? $this->floatOrZero($values[$position] ?? null) : 0.0;
    }

    /**
     * Четверти по величине чека прежним оконным запросом — для отбора, где массив сумм не помещается в память.
     *
     * @return list<array<string, mixed>>
     */
    private function sizeGroupsByWindow(string $scope, float $totalRevenue): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);

        $rows = $this->fetch(sprintf(
            'SELECT quarter_index, count() AS baskets, round(sum(check_total), 2) AS revenue, '
                .'round(min(check_total), 2) AS from_amount, round(max(check_total), 2) AS to_amount '
                .'FROM (SELECT cityHash64(document_id) AS basket_key, sum(revenue) AS check_total, '
                .'ntile(4) OVER (ORDER BY sum(revenue)) AS quarter_index '
                .'FROM %s WHERE %s AND document_id != %s GROUP BY basket_key) '
                .'GROUP BY quarter_index ORDER BY quarter_index',
            $table,
            $scope,
            SqlEscaper::literal(''),
        ));

        return $this->formatGroups($rows, $totalRevenue);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function formatGroups(array $rows, float $totalRevenue): array
    {
        $groups = [];
        $labels = [
            1 => 'самые мелкие 25% чеков',
            2 => 'вторая четверть',
            3 => 'третья четверть',
            4 => 'самые крупные 25% чеков',
        ];

        foreach ($rows as $row) {
            $index = (int) $this->floatOrZero($row['quarter_index'] ?? null);
            $revenue = $this->floatOrZero($row['revenue'] ?? null);

            $groups[] = [
                'group' => $labels[$index] ?? ('четверть '.$index),
                'baskets' => (int) $this->floatOrZero($row['baskets'] ?? null),
                'check_from' => $this->floatOrZero($row['from_amount'] ?? null),
                'check_to' => $this->floatOrZero($row['to_amount'] ?? null),
                'revenue' => Metrics::round($revenue, 2),
                'revenue_share_percent' => Metrics::share($revenue, $totalRevenue),
            ];
        }

        return $groups;
    }

    /**
     * Насколько чек с категорией больше чека без неё.
     *
     * Считается по всем чекам сразу: средний чек тех, где категория есть,
     * и средний чек остальных — вычитанием одного из другого. Никакого
     * деления на стороне модели: разница приходит готовой.
     *
     * Категория берётся из чека один раз: чек с пятью пачками молока
     * остаётся одним чеком с молоком, а не пятью.
     *
     * @param  array<string, array{baskets: int, average: float, sum: float}>  $categories  по хешу названия
     * @param  array{baskets: int, revenue: float, average_check: float}  $size
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array<string, mixed>>
     */
    private function drivers(array $categories, array $size, array $period): array
    {
        $eligible = [];

        foreach ($categories as $hash => $category) {
            $basketsWithout = $size['baskets'] - $category['baskets'];
            $share = Metrics::share((float) $category['baskets'], (float) $size['baskets']);

            if ($basketsWithout > 0 && ($share ?? 0.0) >= self::MIN_BASKET_SHARE_PERCENT && ctype_digit((string) $hash)) {
                $eligible[(string) $hash] = $share;
            }
        }

        $names = $this->categoryNames(array_keys($eligible), $period);
        $drivers = [];

        foreach ($eligible as $hash => $share) {
            $category = $names[(string) $hash] ?? '';

            if ($category === '') {
                continue;
            }

            $row = $categories[(string) $hash];
            $basketsWithout = $size['baskets'] - $row['baskets'];
            $avgWithout = ($size['revenue'] - $row['sum']) / $basketsWithout;

            $drivers[] = [
                'category' => $category,
                'baskets_with' => $row['baskets'],
                'basket_share_percent' => $share,
                'average_check_with' => Metrics::round($row['average'], 2),
                'average_check_without' => Metrics::round($avgWithout, 2),
                'uplift' => Metrics::round($row['average'] - $avgWithout, 2),
            ];
        }

        usort($drivers, static fn (array $a, array $b): int => $b['uplift'] <=> $a['uplift']);

        return $drivers;
    }

    /**
     * Названия категорий по хешам, которые попали в разбор.
     *
     * Хеш считается тем же cityHash64, что и в общем проходе. Запрос читает
     * только два столбца за период и сворачивает их до тысячи названий.
     *
     * @param  list<string>  $hashes  десятичные записи 64-битных хешей
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, string>
     */
    private function categoryNames(array $hashes, array $period): array
    {
        if ($hashes === []) {
            return [];
        }

        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);

        $rows = $this->fetch(sprintf(
            "SELECT toString(cityHash64(category)) AS category_key, category FROM %s WHERE date >= '%s' AND date <= '%s' "
                .'GROUP BY category HAVING cityHash64(category) IN (%s)',
            $table,
            SqlEscaper::date($period['start']),
            SqlEscaper::date($period['end']),
            implode(', ', $hashes),
        ));

        $names = [];

        foreach ($rows as $row) {
            $names[(string) ($row['category_key'] ?? '')] = (string) ($row['category'] ?? '');
        }

        return $names;
    }

    /**
     * @param  array{baskets: int, average_check: float, median_check: float, items_per_check: float}  $size
     * @param  list<array<string, mixed>>  $drivers
     */
    private function conclusion(array $size, array $drivers): string
    {
        $parts = [sprintf(
            'Чеков за период: %d. Средний чек %s ₽, медиана %s ₽, в среднем %s позиций в чеке.',
            $size['baskets'],
            number_format($size['average_check'], 2, ',', ' '),
            number_format($size['median_check'], 2, ',', ' '),
            number_format($size['items_per_check'], 2, ',', ' '),
        )];

        // Оговорка об оценке стоит в выводе, а не в указании модели.
        //
        // Указание «скажи, что медиана приблизительная» модель соблюдает
        // не всегда — это уже проверено на других оговорках. Здесь фраза
        // становится частью текста, который пересказывают, и потерять её
        // можно только вместе с самим числом.
        if (($size['median_is_exact'] ?? true) === false) {
            $parts[] = 'Медиана здесь — оценка, а не точное значение: чеков за период слишком много, '
                .'чтобы держать их все в памяти. Оценка воспроизводимая — на тех же данных выйдет '
                .'то же число, — но от точной медианы она отличается на доли процента. '
                .'Так и назови её: приблизительной.';
        }

        if ($size['median_check'] > 0 && $size['average_check'] / $size['median_check'] >= 1.3) {
            $parts[] = 'Среднее заметно выше медианы — его тянет вверх хвост крупных покупок. '
                .'Типичную покупку описывает медиана, и говорить о «среднем чеке» без неё значит '
                .'преувеличивать обычный размер корзины.';
        }

        $leader = $drivers[0] ?? null;

        if ($leader !== null && (float) $leader['uplift'] > 0) {
            $parts[] = sprintf(
                'Сильнее всего с крупным чеком связана категория «%s»: чек с ней в среднем %s ₽ против '
                    .'%s ₽ без неё, разница %s ₽; она есть в %s%% чеков.',
                $leader['category'],
                number_format((float) $leader['average_check_with'], 2, ',', ' '),
                number_format((float) $leader['average_check_without'], 2, ',', ' '),
                number_format((float) $leader['uplift'], 2, ',', ' '),
                $leader['basket_share_percent'],
            );
        }

        $parts[] = 'Это связь, а не причина: не пиши, что чек растёт «из-за» категории, '
            .'и не обещай прироста от того, что её будут класть чаще.';

        return implode(' ', $parts);
    }
}

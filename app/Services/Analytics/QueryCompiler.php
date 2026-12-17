<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\Analytics\PivotSpec;
use App\Exceptions\CategoryScopeViolationException;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\StoreScope;
use App\Support\WordStart;
use DateTimeImmutable;

/**
 * Сборка SQL из проверенной спецификации.
 *
 * Модель никогда не передаёт сюда фрагменты SQL. В запрос попадают только:
 *  - идентификаторы из AnalyticsSchema, то есть строки, написанные в коде;
 *  - литералы, пропущенные через SqlEscaper.
 *
 * Поэтому внедрение SQL невозможно даже при полностью враждебном вводе:
 * подставить нечего, кроме экранированных значений.
 */
final class QueryCompiler
{
    /**
     * Префиксы псевдонимов разделяют разрезы и показатели и снимают
     * конфликт между псевдонимом и одноимённой колонкой
     * (например, показатель quantity поверх колонки quantity).
     */
    private const DIMENSION_PREFIX = 'd_';

    private const MEASURE_PREFIX = 'm_';

    public function __construct(private readonly AnalyticsSchema $schema) {}

    /**
     * Скомпилировать сводный запрос.
     */
    public function compile(PivotSpec $spec, bool $includeSourceCount = false): string
    {
        $select = [];
        $groupBy = [];

        foreach ($spec->dimensions as $dimension) {
            $alias = $this->dimensionAlias($dimension);
            $select[] = $this->schema->dimensionExpression($spec->table, $dimension)." AS {$alias}";
            $groupBy[] = $alias;
        }

        foreach ($spec->measures as $measure) {
            $select[] = $this->schema->measureExpression($spec->table, $measure)
                .' AS '.$this->measureAlias($measure);
        }

        if ($includeSourceCount && $groupBy === []) {
            $select[] = 'count() AS source_row_count';
        }

        $sql = 'SELECT '.implode(', ', $select)
            .' FROM '.$this->schema->qualifiedName($spec->table)
            .' WHERE '.$this->compileWhere($spec->table, $spec->period, $spec->filters);

        if ($groupBy !== []) {
            $sql .= ' GROUP BY '.implode(', ', $groupBy);

            $having = $this->compileMateriality($spec);

            if ($having !== '') {
                $sql .= ' HAVING '.$having;
            }
        }

        // Без разрезов запрос возвращает одну строку — сортировать нечего.
        if ($groupBy !== [] && $spec->orderBy !== null) {
            $primary = $this->orderAlias($spec);
            $sql .= ' ORDER BY '.$primary.' '.strtoupper($spec->orderDirection)
                .' NULLS LAST';

            // Порядок внутри ничьей закреплён разрезами: у «товаров с наименьшим числом штук» десятки позиций
            // с одной штукой, и без этого два одинаковых вопроса возвращали разные десять товаров.
            foreach (array_diff($groupBy, [$primary]) as $alias) {
                $sql .= ', '.$alias.' ASC';
            }
        }

        return $sql.' LIMIT '.$spec->limit.($spec->offset > 0 ? ' OFFSET '.$spec->offset : '');
    }

    /**
     * Отсечь позиции, не дотягивающие до заданной доли в показателе.
     *
     * Порог сравнивается с итогом по всей выборке, поэтому итог считается
     * подзапросом с тем же WHERE — иначе доля считалась бы от чего-то
     * другого, а такая доля хуже, чем никакой.
     */
    private function compileMateriality(PivotSpec $spec): string
    {
        if ($spec->materiality === []) {
            return '';
        }

        $where = $this->compileWhere($spec->table, $spec->period, $spec->filters);
        $conditions = [];

        foreach ($spec->materiality as $threshold) {
            $expression = $this->schema->measureExpression($spec->table, $threshold['measure']);

            if (isset($threshold['min_share_percent'])) {
                $conditions[] = sprintf(
                    '%s >= (SELECT %s FROM %s WHERE %s) * %s',
                    $expression,
                    $expression,
                    $this->schema->qualifiedName($spec->table),
                    $where,
                    $threshold['min_share_percent'] / 100,
                );
            }

            // Прямые границы значения. Подзапрос здесь не нужен: сравнение
            // идёт с числом, а не с долей от итога.
            if (isset($threshold['max_value'])) {
                $conditions[] = sprintf('%s < %s', $expression, $this->number($threshold['max_value']));
            }

            if (isset($threshold['min_value'])) {
                $conditions[] = sprintf('%s > %s', $expression, $this->number($threshold['min_value']));
            }

            // «Не менее», «не более»: граница входит в отбор.
            if (isset($threshold['at_least'])) {
                $conditions[] = sprintf('%s >= %s', $expression, $this->number($threshold['at_least']));
            }

            if (isset($threshold['at_most'])) {
                $conditions[] = sprintf('%s <= %s', $expression, $this->number($threshold['at_most']));
            }

            if (! empty($threshold['above_average'])) {
                $conditions[] = sprintf('%s > (%s)', $expression, $this->averageReference($spec, $threshold['measure']));
            }
        }

        return implode(' AND ', $conditions);
    }

    /**
     * Запрос «среднего», с которым сравнивается строка при условии «выше среднего».
     *
     * Для отношения (средний чек, рентабельность) среднее — значение по всей выборке целиком: «выше среднего по сети».
     * Для складывающегося показателя (выручка по дням) — среднее значение строк разреза: «выше среднедневной». Среднее
     * считается тем же отбором и тем же периодом, что и сам запрос: другое «среднее» было бы числом из другой выборки.
     */
    public function averageReference(PivotSpec $spec, string $measure): string
    {
        $expression = $this->schema->measureExpression($spec->table, $measure);
        $table = $this->schema->qualifiedName($spec->table);
        $where = $this->compileWhere($spec->table, $spec->period, $spec->filters);

        if (! $this->schema->isAdditiveMeasure($spec->table, $measure) || $spec->dimensions === []) {
            return "SELECT {$expression} FROM {$table} WHERE {$where}";
        }

        $groups = implode(', ', array_map(
            fn (string $dimension): string => $this->schema->dimensionExpression($spec->table, $dimension),
            $spec->dimensions,
        ));

        return "SELECT avg(v) FROM (SELECT {$expression} AS v FROM {$table} WHERE {$where} GROUP BY {$groups})";
    }

    /**
     * Сколько строк разреза проходит условия порога — по всей выборке, а не по показанной части.
     *
     * Без порога условия не накладываются, и запрос даёт число всех строк разреза: пара «подошло из всего» делает
     * ответ «сколько магазинов продали меньше 10 млн» проверяемым.
     */
    public function compileCount(PivotSpec $spec, bool $withThreshold = true): string
    {
        $counted = new PivotSpec(
            table: $spec->table,
            measures: $spec->measures,
            dimensions: $spec->dimensions,
            filters: $spec->filters,
            period: $spec->period,
            orderBy: null,
            orderDirection: 'desc',
            limit: 10_000_000,
            materiality: $withThreshold ? $spec->materiality : [],
        );

        return 'SELECT count() AS n FROM ('.$this->compile($counted).')';
    }

    /**
     * Сумма складывающегося показателя по строкам, прошедшим порог: «убыток по убыточным товарам», а не маржа всей сети.
     */
    public function compileMatchingTotal(PivotSpec $spec, string $measure): string
    {
        $matching = new PivotSpec(
            table: $spec->table,
            measures: [$measure],
            dimensions: $spec->dimensions,
            filters: $spec->filters,
            period: $spec->period,
            orderBy: null,
            orderDirection: 'desc',
            limit: 10_000_000,
            materiality: $spec->materiality,
        );

        return 'SELECT sum('.$this->measureAlias($measure).') AS s FROM ('.$this->compile($matching).')';
    }

    /**
     * Число в SQL — без экспоненты и без локальной запятой.
     *
     * `(string) 0.05` в некоторых локалях даёт «0,05», а очень мелкое
     * значение — «1.0E-5»; ClickHouse не примет ни то, ни другое.
     */
    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * Собрать условие WHERE. Публичный метод: им пользуются инструменты,
     * которым нужен собственный SELECT (тренды, ABC, аномалии), но те же
     * правила отбора.
     *
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters
     */
    public function compileWhere(string $table, ?array $period, array $filters): string
    {
        $conditions = [];

        if ($period !== null) {
            $conditions[] = $this->periodCondition($table, $period);
        }

        foreach ($filters as $filter) {
            $conditions[] = $this->filterCondition($table, $filter, $period, $filters);
        }

        // Ограничение пользователя по закреплённым категориям ставится здесь, в единственном месте
        // сборки WHERE: ни один отбор, составленный моделью, его не обходит и не снимает.
        if (CategoryScope::active() !== null) {
            if (! $this->schema->hasColumn($table, 'category')) {
                throw CategoryScopeViolationException::tableHasNoCategory($table);
            }

            $conditions[] = CategoryScope::condition('category');
        }

        // То же по магазинам (D-005): условие по столбцу магазина; таблица без него — только справочник сетевого уровня.
        if (StoreScope::active() !== null) {
            $storeColumns = AccessScope::storeColumns($table, $this->schema);

            if ($storeColumns !== []) {
                $conditions[] = StoreScope::condition($storeColumns);
            } elseif (! AccessScope::isNetworkLevel($table)) {
                throw CategoryScopeViolationException::tableHasNoStore($table);
            }
        }

        // Пустой WHERE недопустим синтаксически, а «1» читается в логах
        // однозначно как «отбор не задан».
        return $conditions === [] ? '1' : implode(' AND ', $conditions);
    }

    /**
     * Условие «строка остатка условная» (eq 1) или «настоящая» (eq 0) по правилу VirtualStockRule.
     *
     * Подзапрос правила к продажам несёт то же ограничение области доступа, что и сам запрос: без метки проверка
     * перед отправкой отклонила бы его у ограниченного пользователя, а без условия он читал бы чужие склады.
     */
    public function virtualStockCondition(bool $virtual): string
    {
        $rule = new VirtualStockRule($this->schema);
        $salesWhere = ltrim(AccessScope::andCondition(AnalyticsSchema::TABLE_SALES), ' ');
        $salesWhere = str_starts_with($salesWhere, 'AND ') ? substr($salesWhere, 4) : $salesWhere;

        return '('.($virtual ? $rule->virtualRowCondition($salesWhere) : $rule->realRowCondition($salesWhere)).')';
    }

    public function dimensionAlias(string $dimension): string
    {
        return self::DIMENSION_PREFIX.$dimension;
    }

    public function measureAlias(string $measure): string
    {
        return self::MEASURE_PREFIX.$measure;
    }

    /**
     * Ограничение по периоду.
     *
     * Для колонок DateTime используется полуинтервал [начало; конец+1 день),
     * иначе сравнение с датой окончания отбросило бы все записи этого дня
     * позже полуночи — самая частая причина «недостающей» выручки в отчётах.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    public function periodCondition(string $table, array $period): string
    {
        $column = $this->schema->dateColumn($table);

        if ($column === null) {
            throw InvalidAnalyticsQueryException::tableHasNoDate($table);
        }

        $start = SqlEscaper::date($period['start']);
        $end = SqlEscaper::date($period['end']);

        if ($this->schema->columnType($table, $column) === 'datetime') {
            $endExclusive = (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');

            return "{$column} >= '{$start} 00:00:00' AND {$column} < '{$endExclusive} 00:00:00'";
        }

        return "{$column} >= '{$start}' AND {$column} <= '{$end}'";
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters
     */
    private function filterCondition(string $table, AnalyticsFilter $filter, ?array $period, array $filters): string
    {
        $derived = $this->schema->derivedFilter($table, $filter->column);

        if ($derived !== null && isset($derived['document_total_sql'])) {
            $operators = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'eq' => '='];

            if (! isset($operators[$filter->operator]) || ! is_numeric($filter->values[0] ?? null)) {
                throw InvalidAnalyticsQueryException::invalidFilter(sprintf('отбор «%s» сравнивается с числом: gt, gte, lt, lte, eq', $filter->column));
            }

            // Сумма чека включает все доступные позиции за выбранный период в выбранных магазинах.
            $warehouseFilters = array_values(array_filter($filters, static fn (AnalyticsFilter $item): bool => $item->column === 'warehouse'));

            return '('.str_replace(
                [':database', ':op', ':value', ':scope'],
                [
                    (string) config('services.clickhouse.database', 'analytics'),
                    $operators[$filter->operator],
                    $this->number((float) $filter->values[0]),
                    $this->compileWhere($table, $period, $warehouseFilters),
                ],
                $derived['document_total_sql'],
            ).')';
        }

        if ($derived !== null && ($derived['rule'] ?? null) === 'virtual_stock') {
            if ($filter->operator !== 'eq' || ! in_array((string) ($filter->values[0] ?? ''), ['1', '0'], true)) {
                throw InvalidAnalyticsQueryException::invalidFilter(sprintf('отбор «%s» принимает только eq 1 или eq 0', $filter->column));
            }

            return $this->virtualStockCondition((string) $filter->values[0] === '1');
        }

        if ($derived !== null && isset($derived['marks'])) {
            $conditions = [];

            foreach ($filter->values as $value) {
                if (! in_array($filter->operator, ['eq', 'in'], true) || ! isset($derived['marks'][(string) $value])) {
                    throw InvalidAnalyticsQueryException::invalidFilter(sprintf('отбор «%s» принимает eq или in: %s', $filter->column, implode(', ', array_keys($derived['marks']))));
                }

                $mark = SqlEscaper::literal($derived['marks'][(string) $value]);
                $others = SqlEscaper::literal(implode('|', array_diff_key($derived['marks'], [(string) $value => true])));

                // Без пометки в названии упаковку называет категория («Сок т/п»).
                $conditions[] = sprintf(
                    '(match(lowerUTF8(product_name), %1$s) OR (match(lowerUTF8(category), %1$s) AND NOT match(lowerUTF8(product_name), %2$s)))',
                    $mark,
                    $others,
                );
            }

            return '('.implode(' OR ', $conditions).')';
        }

        if ($derived !== null && isset($derived['range_sql'])) {
            if ($filter->operator !== 'between' || count($filter->values) !== 2) {
                throw InvalidAnalyticsQueryException::invalidFilter(sprintf('отбор «%s» задаётся двумя датами: оператор between', $filter->column));
            }

            return '('.str_replace(
                [':database', ':from', ':to', ':scope_and'],
                [(string) config('services.clickhouse.database', 'analytics'), "'".SqlEscaper::date((string) $filter->values[0])."'", "'".SqlEscaper::date((string) $filter->values[1])."'", AccessScope::andCondition(AnalyticsSchema::TABLE_SALES)],
                $derived['range_sql'],
            ).')';
        }

        if ($derived !== null && isset($derived['expression'])) {
            // Производная величина строки: сравнивается с числом обычными операторами порядка.
            $operators = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'eq' => '='];

            if (! isset($operators[$filter->operator]) || ! is_numeric($filter->values[0] ?? null)) {
                throw InvalidAnalyticsQueryException::invalidFilter(sprintf('отбор «%s» сравнивается с числом: gt, gte, lt, lte, eq', $filter->column));
            }

            return sprintf('(%s %s %s)', $derived['expression'], $operators[$filter->operator], $this->number((float) $filter->values[0]));
        }

        if ($derived !== null) {
            // Производный отбор принимает только «да» (1) или «нет» (0): сравнивать его не с чем.
            $wanted = $filter->operator === 'eq' ? (string) ($filter->values[0] ?? '') : '';

            if (! in_array($wanted, ['1', '0'], true)) {
                throw InvalidAnalyticsQueryException::invalidFilter(sprintf('отбор «%s» принимает только eq 1 или eq 0', $filter->column));
            }

            $sql = str_replace(
                [':database', ':scope_and'],
                [(string) config('services.clickhouse.database', 'analytics'), AccessScope::andCondition(AnalyticsSchema::TABLE_SALES)],
                $derived['sql'],
            );

            return $wanted === '1' ? "({$sql})" : "NOT ({$sql})";
        }

        $type = $this->schema->columnType($table, $filter->column);

        // Для DateTime сравнение ведётся по календарному дню: пользователь
        // мыслит датами, а не отметками времени.
        $column = $type === 'datetime'
            ? "toDate({$filter->column})"
            : $filter->column;

        $literals = array_map(
            fn (string|int|float $value): string => $this->literal($value, $type),
            $filter->values,
        );

        return match ($filter->operator) {
            'eq' => "{$column} = {$literals[0]}",
            'ne' => "{$column} != {$literals[0]}",
            'in' => "{$column} IN (".implode(', ', $literals).')',
            'not_in' => "{$column} NOT IN (".implode(', ', $literals).')',
            'gt' => "{$column} > {$literals[0]}",
            'gte' => "{$column} >= {$literals[0]}",
            'lt' => "{$column} < {$literals[0]}",
            'lte' => "{$column} <= {$literals[0]}",
            'between' => "{$column} BETWEEN {$literals[0]} AND {$literals[1]}",
            // Регистронезависимый поиск в UTF-8: обычный position() не привёл бы
            // «Шампунь» и «шампунь» к одному результату.
            'contains' => "positionCaseInsensitiveUTF8({$column}, {$literals[0]}) > 0",
            'starts_with' => "positionCaseInsensitiveUTF8({$column}, {$literals[0]}) = 1",
            // Начало слова, а не любое вхождение: «сок» не должен находиться
            // внутри «Колосок». Граница слева — начало строки либо небуква
            // и нецифра; справа границы нет намеренно, иначе «молок»
            // перестало бы находить «Молоко».
            'word_starts' => "match(lowerUTF8({$column}), ".$this->wordStartPattern($filter->values[0]).')',
            // Все названные слова разом, каждое — с начала слова. Отдельные
            // match() через AND, а не один шаблон с перечислением: порядок
            // слов в наименовании произволен («Виски «Виноградник» 0,5 л»),
            // и шаблон, требующий их подряд, не нашёл бы ничего.
            'words_start' => '('.implode(' AND ', array_map(
                fn (string|int|float $value): string => "match(lowerUTF8({$column}), ".$this->wordStartPattern($value).')',
                $filter->values,
            )).')',
            // Отрицательные отборы («без табака»): то же правило границы слова, что и у положительных. «Хоть одно слово» —
            // исключается наименование с любым из них; «все слова» — только наименование, где есть каждое.
            'not_word_starts' => 'NOT ('.implode(' OR ', array_map(
                fn (string|int|float $value): string => "match(lowerUTF8({$column}), ".$this->wordStartPattern($value).')',
                $filter->values,
            )).')',
            'not_words_start' => 'NOT ('.implode(' AND ', array_map(
                fn (string|int|float $value): string => "match(lowerUTF8({$column}), ".$this->wordStartPattern($value).')',
                $filter->values,
            )).')',            // Конец строки проверяется endsWith по приведённым к нижнему
            // регистру значениям, а не позицией вхождения.
            //
            // Позицией было бы неверно: positionCaseInsensitiveUTF8 находит
            // ПЕРВОЕ вхождение, и у наименования, где искомое встречается
            // дважды («Сок 5 л «Бренд» 5 л»), сравнение с длиной не сойдётся,
            // хотя строка на него и заканчивается. lowerUTF8 с обеих сторон
            // даёт ту же нечувствительность к регистру, что и у соседних
            // операторов, и не зависит от того, сколько раз слово встретилось.
            'ends_with' => "endsWith(lowerUTF8({$column}), lowerUTF8({$literals[0]}))",
            default => throw InvalidAnalyticsQueryException::unknownOperator(
                $filter->operator,
                AnalyticsFilter::OPERATORS,
            ),
        };
    }

    /**
     * Тот же шаблон, которым справочник считает совпадения, — общий
     * на оба места намеренно: пока правил было два, счёт и отбор
     * расходились молча.
     *
     * Метасимволы регулярного выражения в шаблон не попадают: WordStart
     * оставляет от значения только буквы и цифры.
     */
    private function wordStartPattern(string|int|float $value): string
    {
        return SqlEscaper::literal(WordStart::pattern(mb_strtolower((string) $value)));
    }

    private function literal(string|int|float $value, string $type): string
    {
        return match ($type) {
            'number' => is_string($value)
                ? $this->numericLiteralFromString($value)
                : SqlEscaper::number($value),
            'date', 'datetime' => "'".SqlEscaper::date((string) $value)."'",
            default => SqlEscaper::literal((string) $value),
        };
    }

    private function numericLiteralFromString(string $value): string
    {
        if (! is_numeric($value)) {
            throw InvalidAnalyticsQueryException::invalidFilter(
                "«{$value}» не является числом",
            );
        }

        return SqlEscaper::number($value + 0);
    }

    private function orderAlias(PivotSpec $spec): string
    {
        if ($spec->orderBy === null) {
            throw InvalidAnalyticsQueryException::invalidFilter('порядок сортировки не задан');
        }

        return in_array($spec->orderBy, $spec->measures, true)
            ? $this->measureAlias($spec->orderBy)
            : $this->dimensionAlias($spec->orderBy);
    }
}

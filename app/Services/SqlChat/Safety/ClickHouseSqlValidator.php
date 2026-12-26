<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Safety;

use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\SqlChat\Catalog\JoinGraph;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\UnsafeSqlException;

final class ClickHouseSqlValidator implements SqlValidator
{
    /**
     * Функции, которые разрешено вызывать модели (регистр учитывается только для показа в подсказке).
     *
     * Список закрытый: функция, которой здесь нет, отклоняется. Чтение файлов, словарей, настроек и сервера сюда не входит.
     *
     * @var list<string>
     */
    public const FUNCTIONS = [
        'count', 'countIf', 'uniq', 'uniqExact', 'uniqIf', 'uniqExactIf', 'sum', 'sumIf', 'sumOrNull', 'avg', 'avgIf', 'min', 'minIf',
        'max', 'maxIf', 'any', 'anyLast', 'argMax', 'argMin', 'argMaxIf', 'argMinIf', 'medianExact', 'quantileExact', 'quantilesExact', 'stddevPop', 'corr',
        'round', 'floor', 'ceil', 'abs', 'sqrt', 'pow', 'exp', 'ln', 'sign', 'intDiv', 'greatest', 'least',
        'if', 'multiIf', 'ifNull', 'nullIf', 'coalesce', 'isNull', 'isNotNull', 'isFinite',
        'toDate', 'toString', 'toFloat64', 'toInt64', 'toUInt32', 'today', 'yesterday', 'now',
        'toStartOfDay', 'toStartOfWeek', 'toStartOfMonth', 'toStartOfQuarter', 'toStartOfYear', 'toMonday', 'toYear', 'toMonth', 'toYYYYMM',
        'toDayOfWeek', 'toDayOfMonth', 'toDayOfYear', 'toWeek', 'toQuarter', 'toHour', 'dateDiff', 'addDays', 'addMonths', 'formatDateTime',
        'lower', 'upper', 'lowerUTF8', 'upperUTF8', 'length', 'lengthUTF8', 'trim', 'trimBoth', 'replaceAll', 'concat', 'substringUTF8',
        'position', 'positionUTF8', 'positionCaseInsensitiveUTF8', 'match', 'startsWith', 'endsWith',
        'row_number', 'rank', 'dense_rank', 'ntile', 'lagInFrame', 'leadInFrame', 'first_value', 'last_value',
    ];

    private const WORDS = [
        'distinct', 'as', 'and', 'or', 'not', 'in', 'between', 'is', 'null', 'true', 'false', 'like', 'ilike',
        'case', 'when', 'then', 'else', 'end', 'where', 'group', 'by', 'having', 'order', 'asc', 'desc', 'nulls',
        'first', 'last', 'limit', 'over', 'partition', 'qualify',
    ];

    /** Слова, которыми кончается список источников FROM. */
    private const CLAUSES = ['where', 'group', 'having', 'order', 'qualify', 'limit'];

    /** Слова соединения: не могут быть псевдонимом таблицы. */
    private const JOIN_WORDS = ['join', 'inner', 'left', 'outer', 'on', 'using', 'union'];

    /** Виды соединений, которые запрещены: без условия, с произведением и «умные» ClickHouse. */
    private const JOIN_FORBIDDEN = ['cross', 'full', 'right', 'asof', 'any', 'all', 'semi', 'anti', 'array', 'global', 'paste', 'natural'];

    /** Форма последнего разобранного SELECT: по каким столбцам он сгруппирован (нужно, чтобы понять зерно подзапроса при соединении). */
    private array $lastShape = ['group' => []];

    /** Форма (столбцы группировки) блоков WITH: нужна, чтобы понять зерно блока при соединении. @var array<string, array{group: list<string>}> */
    private array $cteShape = [];

    /** Соединения последнего разобранного SELECT: число и источники (для контрольной сверки после выполнения). */
    private array $lastJoin = ['joins' => 0, 'sources' => []];

    public function __construct(private readonly SemanticCatalog $catalog, private readonly ReadOnlyQueryGuard $guard) {}

    public function validate(string $sql): ValidatedSql
    {
        $tokens = $this->normalizeFunctions(SqlTokens::split($sql));
        $sql = implode(' ', $tokens);
        if (! $this->guard->isReadOnly($sql)) {
            throw new UnsafeSqlException('Разрешён только запрос чтения без настроек и внешних источников.');
        }
        $columns = [];
        $this->cteShape = [];
        $limit = max(1, min(1000, (int) config('sqlchat.row_limit')));
        $cte = null;
        if (strtolower($tokens[0]) === 'with') {
            ['cte' => $cte, 'end' => $definitionsEnd] = $this->definitions($tokens, $columns);
            $prefix = array_splice($tokens, 0, $definitionsEnd);
        }

        if (count(array_filter($tokens, static fn (string $token): bool => strtolower($token) === 'select')) > max(1, (int) config('sqlchat.max_subqueries', 6)) + 1) {
            throw new UnsafeSqlException('Слишком много вложенных запросов: не больше '.config('sqlchat.max_subqueries', 6).' подзапросов.');
        }

        $branches = $this->splitUnion($tokens);
        $this->lastJoin = ['joins' => 0, 'sources' => []];
        $this->statement($tokens, $columns, $cte ?? []);
        $join = count($branches) === 1 ? $this->lastJoin : ['joins' => 0, 'sources' => []];

        // Объединение оборачивается в подзапрос: предел строк тогда относится ко всему результату, а не к последней ветке.
        if (count($branches) > 1) {
            [$body, $tail] = $this->unionTail($branches, $tokens);
            $tokens = ['SELECT', '*', 'FROM', '(', ...$body, ')', ...$tail];
        }

        $last = count($tokens) - 1;
        if (strtolower($tokens[$last - 1] ?? '') === 'limit') {
            $limit = min($limit, (int) $tokens[$last]);
            $tokens[$last] = (string) $limit;
        } else {
            $tokens[] = 'LIMIT';
            $tokens[] = (string) $limit;
        }

        return new ValidatedSql(implode(' ', [...($prefix ?? []), ...$tokens]), array_keys($columns), $columns, $limit, $join['joins'], $join['sources']);
    }

    /**
     * Блоки WITH name AS (SELECT …), … в начале запроса: каждый — полный запрос к представлениям каталога или к блокам,
     * объявленным выше (читать блок, объявленный ниже, нельзя: он ещё неизвестен). Скалярные выражения WITH и рекурсия не допускаются.
     *
     * @param  list<string>  $tokens
     * @param  array<string,list<string>>  $columns
     * @return array{cte: array<string,list<string>>, end: int} поля каждого блока и позиция первого слова после всех блоков
     */
    private function definitions(array $tokens, array &$columns): array
    {
        if (! config('sqlchat.allow_with')) {
            throw new UnsafeSqlException('Используй один SELECT без WITH.');
        }

        $maximum = max(1, (int) config('sqlchat.max_ctes', 4));
        $cte = [];
        $position = 1;

        while (true) {
            if (strtolower($tokens[$position] ?? '') === 'recursive') {
                throw new UnsafeSqlException('Рекурсивный WITH не допускается: нужны обычные блоки WITH имя AS (SELECT …).');
            }
            if (strtolower($tokens[$position + 1] ?? '') !== 'as' || ($tokens[$position + 2] ?? '') !== '(') {
                throw new UnsafeSqlException('Блок WITH пишется так: WITH имя AS (SELECT …), следующий_блок AS (SELECT …) SELECT …');
            }

            $name = $this->alias($tokens[$position]);
            if (isset($cte[$name])) {
                throw new UnsafeSqlException("Блок WITH «{$name}» объявлен дважды: дай блокам разные имена.");
            }
            if (count($cte) >= $maximum) {
                throw new UnsafeSqlException("Блоков WITH не больше {$maximum}: объедини промежуточные запросы.");
            }

            $end = $this->closing($tokens, $position + 2);
            $cte[$name] = $this->statement(array_slice($tokens, $position + 3, $end - $position - 3), $columns, $cte);
            $this->cteShape[$name] = $this->lastShape;
            $position = $end + 1;

            if (($tokens[$position] ?? '') !== ',') {
                break;
            }
            $position++;
        }

        return ['cte' => $cte, 'end' => $position];
    }

    /**
     * Медиана и квантили — только точные. ClickHouse по умолчанию считает приблизительно (медиана 42,45 вместо 41,45),
     * поэтому median, quantile и семейство TDigest/Timing/Deterministic заменяются на точные варианты.
     *
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private function normalizeFunctions(array $tokens): array
    {
        foreach ($tokens as $index => $token) {
            if (($tokens[$index + 1] ?? '') !== '(') {
                continue;
            }

            if (in_array(strtolower($token), ['tostartofweek', 'toweek'], true)) {
                $end = $this->closing($tokens, $index + 1);
                if ($end !== $index + 5 || $tokens[$index + 3] !== ',' || $tokens[$index + 4] !== '1') {
                    throw new UnsafeSqlException('Начинай неделю с понедельника. Используй toMonday(date) или toStartOfWeek(date, 1).');
                }
            }

            $tokens[$index] = match (strtolower($token)) {
                'median', 'mediantdigest', 'mediantiming', 'mediandeterministic', 'medianexactlow', 'medianexacthigh' => 'medianExact',
                'quantile', 'quantiletdigest', 'quantiletiming', 'quantiledeterministic', 'quantilebfloat16', 'quantileddsketch' => 'quantileExact',
                'quantiles', 'quantilestdigest', 'quantilestiming' => 'quantilesExact',
                default => $token,
            };
        }

        return $tokens;
    }

    /**
     * Запрос или объединение запросов (UNION ALL) из представлений каталога; наружу видны выходные поля первой ветки.
     *
     * @param  list<string>  $tokens
     * @param  array<string,list<string>>  $columns
     * @param  array<string,list<string>>  $cte
     * @return list<string>
     */
    private function statement(array $tokens, array &$columns, array $cte = []): array
    {
        $fields = null;

        $branches = $this->splitUnion($tokens);

        foreach ($branches as $branch) {
            $branchFields = $this->select($branch, $columns, $cte);
            $fields ??= $branchFields;
        }

        // Объединение не даёт одной строки на ключ, даже если последняя ветка сгруппирована.
        if (count($branches) > 1) {
            $this->lastShape = ['group' => []];
        }

        return $fields ?? [];
    }

    /**
     * `ORDER BY` после объединения пишут про весь результат, а ClickHouse относит его к последней ветке: там имя колонки
     * читается как столбец источника, и запрос падает. Такая сортировка выносится за объединение.
     *
     * Только простые имена колонок и только когда остальные ветки сами не сортируются и не ограничиваются.
     *
     * @param  list<list<string>>  $branches
     * @param  list<string>  $tokens
     * @return array{0: list<string>, 1: list<string>} само объединение и вынесенный хвост
     */
    private function unionTail(array $branches, array $tokens): array
    {
        $topLevel = static function (array $branch): ?int {
            $depth = 0;

            foreach ($branch as $index => $token) {
                $depth += $token === '(' ? 1 : ($token === ')' ? -1 : 0);

                if ($depth === 0 && in_array(strtolower($token), ['order', 'limit'], true)) {
                    return $index;
                }
            }

            return null;
        };
        $last = $branches[count($branches) - 1];
        $at = $topLevel($last);

        if ($at === null || strtolower($last[$at]) !== 'order'
            || array_filter(array_slice($branches, 0, -1), static fn (array $branch): bool => $topLevel($branch) !== null) !== []) {
            return [$tokens, []];
        }

        $tail = array_slice($last, $at);

        // Смещение и «LIMIT a, b» после выноса дали бы два предела подряд: такой хвост остаётся на месте.
        if (array_filter($tail, static fn (string $token): bool => preg_match('/^(?:[A-Za-z_]\w*|\d+|,)$/D', $token) !== 1) !== []
            || preg_match('/(?:^| )offset(?: |$)|(?:^| )limit \d+ ,/i', implode(' ', $tail)) === 1) {
            return [$tokens, []];
        }

        return [array_slice($tokens, 0, count($tokens) - count($tail)), $tail];
    }

    /**
     * Ветки верхнего уровня, соединённые UNION ALL; голый UNION и больше четырёх веток отвергаются.
     *
     * @param  list<string>  $tokens
     * @return list<list<string>>
     */
    private function splitUnion(array $tokens): array
    {
        $branches = [];
        $current = [];
        $depth = 0;

        for ($i = 0; $i < count($tokens); $i++) {
            $depth += $tokens[$i] === '(' ? 1 : ($tokens[$i] === ')' ? -1 : 0);

            if ($depth === 0 && strtolower($tokens[$i]) === 'union') {
                if (strtolower($tokens[$i + 1] ?? '') !== 'all') {
                    throw new UnsafeSqlException('Допустим только UNION ALL между запросами к представлениям.');
                }

                $branches[] = $current;
                $current = [];
                $i++;

                continue;
            }

            $current[] = $tokens[$i];
        }

        $branches[] = $current;

        if (count($branches) > 4 || in_array([], $branches, true)) {
            throw new UnsafeSqlException('В объединении от двух до четырёх запросов, и каждый — полный SELECT.');
        }

        return $branches;
    }

    /**
     * Один SELECT: источники FROM (представление, проверенный подзапрос, CTE) и соединения между ними.
     *
     * Соединяются только источники каталога: права роли вшиты в каждое представление. Разрешены INNER и LEFT JOIN с условием
     * ON (хотя бы одно равенство столбцов разных источников) или USING; при соединении у каждого источника свой псевдоним,
     * столбцы пишутся как `псевдоним.колонка`.
     *
     * @param  list<string>  $tokens
     * @param  array<string,list<string>>  $columns
     * @param  array<string,list<string>>  $cte
     * @return list<string>
     */
    private function select(array $tokens, array &$columns, array $cte = []): array
    {
        if (strtolower($tokens[0] ?? '') !== 'select') {
            throw new UnsafeSqlException('Нужен SELECT из представления каталога.');
        }

        $words = array_map('strtolower', $tokens);
        $from = null;
        $aliases = [];
        $skip = [];
        $subFields = [];
        $subShape = [];
        $level = 0;
        $group = [];
        $aggregateQuantity = false;
        $aggregated = [];
        $selectsUnit = false;
        $insideGroup = false;
        $aggregates = [];
        $conditional = [];
        $aliasExpression = [];
        $itemStart = ($words[1] ?? '') === 'distinct' ? 2 : 1;
        for ($i = 1; $i < count($tokens); $i++) {
            $word = $words[$i];
            if ($word === '(' && ($words[$i + 1] ?? '') === 'select') {
                $end = $this->closing($tokens, $i);
                $subFields[$i] = $this->statement(array_slice($tokens, $i + 1, $end - $i - 1), $columns, $cte);
                $subShape[$i] = $this->lastShape;
                $skip[$i] = $end;
                $i = $end;

                continue;
            }
            if ($word === '(') {
                $level++;
                $conditional[$level] = in_array($words[$i - 1], ['sumif', 'avgif'], true);
                $aggregates[$level] = in_array($words[$i - 1], ['sum', 'sumif', 'sumornull', 'avg', 'avgif'], true);
            }
            // У sumIf и avgIf проверяем единицы значения. Второй аргумент только отбирает строки.
            if ($word === ',' && ($conditional[$level] ?? false)) {
                $aggregates[$level] = false;
            }
            if ($word === ')') {
                unset($conditional[$level]);
                unset($aggregates[$level--]);
            }
            $field = str_contains($word, '.') ? explode('.', $word, 2)[1] : $word;
            if (in_array($field, ['quantity', 'quantity_real', 'available_real', 'reserved', 'daily_sales'], true) && in_array(true, $aggregates, true)) {
                $aggregateQuantity = true;
            }
            if (in_array(true, $aggregates, true)) {
                $aggregated[$field] = true;
            }
            if ($field === 'unit' && $from === null) {
                $selectsUnit = true;
            }
            if ($level !== 0) {
                continue;
            }
            if ($word === 'from') {
                if ($from !== null || $i === 1) {
                    throw new UnsafeSqlException('Один FROM на SELECT.');
                }
                $from = $i;
            }
            if ($word === ',' && $from === null) {
                $itemStart = $i + 1;
            }
            if ($word === 'as' && $from === null) {
                $aliases[] = $this->alias($tokens[$i + 1] ?? '');
                $aliasExpression[$tokens[$i + 1]] = array_slice($tokens, $itemStart, $i - $itemStart);
            }
            if ($word === 'limit' && ($i !== count($tokens) - 2 || ! ctype_digit($tokens[$i + 1]) || (int) $tokens[$i + 1] < 1)) {
                throw new UnsafeSqlException('LIMIT должен быть последним и содержать одно положительное целое.');
            }
            if ($word === 'group' && ($words[$i + 1] ?? '') === 'by') {
                $insideGroup = true;
            } elseif (in_array($word, ['having', 'order', 'limit'], true)) {
                $insideGroup = false;
            } elseif ($insideGroup) {
                $group[] = $word;
            }
        }
        $groupFields = array_map(static fn (string $token): string => substr($token, (int) strrpos('.'.$token, '.')), $group);
        // У одного товара одна единица: группа по товару с его единицей в SELECT кг и штуки не смешивает.
        $perItem = $selectsUnit && array_intersect(['sku', 'product_name'], $groupFields) !== [];
        $unitsApart = $perItem || in_array('unit', $groupFields, true);
        if ($aggregateQuantity && ! $unitsApart) {
            throw new UnsafeSqlException('Не смешивай кг и штуки. Используй GROUP BY unit или раздельные колонки _pcs и _kg.');
        }
        if ($from === null) {
            throw new UnsafeSqlException('FROM допускает только представление каталога или проверенный подзапрос.');
        }

        // Источники FROM и соединения.
        $ignore = [];
        $sources = [];
        $using = [];
        $onColumns = [];
        $position = $from + 1;
        $sources[] = $this->source($tokens, $words, $subFields, $subShape, $position, $columns, $cte, $ignore);
        $joins = 0;

        while (true) {
            $word = $words[$position] ?? '';
            $kind = $word;

            if (in_array($word, ['inner', 'left'], true)) {
                $ignore[$position++] = true;
                if (($words[$position] ?? '') === 'outer') {
                    $ignore[$position++] = true;
                }
                $word = $words[$position] ?? '';
            }

            if ($word === ',' || in_array($word, self::JOIN_FORBIDDEN, true) || ($word !== 'join' && $kind !== $word)) {
                throw new UnsafeSqlException('Допустимы только INNER JOIN и LEFT JOIN с условием ON или USING между представлениями каталога.');
            }

            if ($word !== 'join') {
                break;
            }

            if (++$joins > max(0, (int) config('sqlchat.max_joins', 3))) {
                throw new UnsafeSqlException('Слишком много соединений: не больше '.config('sqlchat.max_joins', 3).'.');
            }

            $ignore[$position++] = true;
            $joined = $this->source($tokens, $words, $subFields, $subShape, $position, $columns, $cte, $ignore);
            $joined['type'] = $kind === 'left' ? 'left' : 'inner';
            $known = array_merge(...array_map(static fn (array $source): array => $source['cols'], $sources));

            if (($words[$position] ?? '') === 'on') {
                $ignore[$position] = true;
                $start = ++$position;

                while ($position < count($tokens) && ! in_array($words[$position], [...self::CLAUSES, 'inner', 'left', 'join'], true) && ! isset($skip[$position])) {
                    $position++;
                }

                if (isset($skip[$position]) && $position !== $start) {
                    // подзапрос внутри условия ON не нужен и не допускается
                    throw new UnsafeSqlException('В условии ON не нужны подзапросы: соединяй по столбцам.');
                }

                $this->assertJoinKey($tokens, $start, $position, [...$sources, $joined]);

                foreach ($this->joinPairs($tokens, $start, $position) as [$leftAlias, $leftColumn, $rightAlias, $rightColumn]) {
                    if (! JoinGraph::allowsPair($leftColumn, $rightColumn)) {
                        throw new UnsafeSqlException("Соединять по {$leftAlias}.{$leftColumn} = {$rightAlias}.{$rightColumn} нельзя: ключи соединения — ".implode(', ', array_keys(JoinGraph::KEYS)).' (одно и то же имя с обеих сторон; перемещения: store_number с from_store_number и to_store_number).');
                    }

                    $onColumns[$leftAlias][] = $leftColumn;
                    $onColumns[$rightAlias][] = $rightColumn;
                }
            } elseif (($words[$position] ?? '') === 'using') {
                $ignore[$position++] = true;

                if (($tokens[$position] ?? '') !== '(') {
                    throw new UnsafeSqlException('После USING нужен список столбцов в скобках.');
                }

                $end = $this->closing($tokens, $position);
                if ($end === $position + 1 || ($end - $position) % 2 !== 0) {
                    throw new UnsafeSqlException('В USING нужен непустой список общих столбцов.');
                }

                for ($k = $position; $k <= $end; $k++) {
                    $ignore[$k] = true;

                    if ($k === $position || $k === $end) {
                        continue;
                    }
                    if (($k - $position) % 2 === 1 && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tokens[$k]) === 1) {
                        if (! in_array($tokens[$k], $known, true) || ! in_array($tokens[$k], $joined['cols'], true)) {
                            throw new UnsafeSqlException("Столбец {$tokens[$k]} в USING должен быть в обоих соединяемых источниках.");
                        }
                        if (! JoinGraph::isKey($tokens[$k])) {
                            throw new UnsafeSqlException("Столбец {$tokens[$k]} не ключ соединения: ключи — ".implode(', ', array_keys(JoinGraph::KEYS)).'.');
                        }
                        $using[] = $tokens[$k];
                    } elseif (($k - $position) % 2 === 1 || $tokens[$k] !== ',') {
                        throw new UnsafeSqlException('В USING допустимы только имена общих столбцов через запятую.');
                    }
                }

                $position = $end + 1;
            } else {
                throw new UnsafeSqlException('Соединение без условия запрещено: нужен ON a.ключ = b.ключ или USING (ключ).');
            }

            $sources[] = $joined;
        }

        if (isset($words[$position]) && ! in_array($words[$position], self::CLAUSES, true)) {
            throw new UnsafeSqlException('Неверная форма FROM: источник, псевдоним и соединения по правилам, без запятых между источниками.');
        }

        if (count($sources) > 1 && array_filter($sources, static fn (array $source): bool => $source['named'] !== true) !== []) {
            throw new UnsafeSqlException('При соединении у каждого источника нужен псевдоним (AS a, AS b), столбцы пишутся как a.колонка.');
        }

        $byAlias = [];
        foreach ($sources as $source) {
            if (isset($byAlias[$source['alias']])) {
                throw new UnsafeSqlException('Для каждого источника нужен отдельный псевдоним.');
            }
            $byAlias[$source['alias']] = $source;
        }
        // Остальные количества без единицы («заказано», «пришло») каталог помечает сам: их суммы тоже нельзя складывать вперемешку.
        foreach ($unitsApart ? [] : array_filter(array_column($sources, 'view')) as $view) {
            foreach (array_intersect($this->catalog->columnsOf($view), array_keys($aggregated)) as $field) {
                if ($this->catalog->measureInfo($view, $field)['mixed_units'] ?? false) {
                    throw new UnsafeSqlException("Не смешивай кг и штуки: в {$field} у одних товаров штуки, у других килограммы. Используй GROUP BY unit или раздельные колонки _pcs и _kg.");
                }
            }
        }

        $available = array_values(array_unique(array_merge(...array_map(static fn (array $source): array => $source['cols'], $sources))));
        $single = count($sources) === 1 ? $sources[0] : null;

        if (count($sources) > 1) {
            $this->assertGrain($sources, $onColumns, $using);
            $this->assertAliasResolution($tokens, $words, $from, $skip, $sources, $aliasExpression);
        }

        $output = $aliases;
        for ($i = 1; $i < count($tokens); $i++) {
            if (isset($skip[$i])) {
                $i = $skip[$i];

                continue;
            }
            if ($i === $from || isset($ignore[$i])) {
                continue;
            }
            $token = $tokens[$i];
            $word = $words[$i];
            $next = $tokens[$i + 1] ?? '';
            if ($word === 'in' && $next !== '(') {
                throw new UnsafeSqlException('После IN нужен список или подзапрос в скобках.');
            }
            // Имя после AS — псевдоним столбца (он уже проверен при чтении списка выбора), а не обращение к источнику.
            if (($words[$i - 1] ?? '') === 'as' && $i < $from) {
                continue;
            }
            if ($word === '*' && $i === 1) {
                $output = [...$output, ...$available];
                foreach ($sources as $source) {
                    if ($source['view'] !== null) {
                        $columns[$source['view']] = $source['cols'];
                    }
                }
            }
            if (! preg_match('/^[A-Za-z_]/', $token) || in_array($word, self::WORDS, true)) {
                continue;
            }
            if ($next === '(') {
                if (! in_array($word, array_map('strtolower', self::FUNCTIONS), true)) {
                    throw new UnsafeSqlException("Функция {$token} недоступна.");
                }

                continue;
            }
            if (str_contains($token, '.')) {
                [$qualifier, $name] = explode('.', $token, 2);

                if (! isset($byAlias[$qualifier]) || ! in_array($name, $byAlias[$qualifier]['cols'], true)) {
                    throw new UnsafeSqlException("Неизвестное поле {$token}: перед точкой допустим только псевдоним источника из FROM/JOIN, после — его колонка.");
                }
                if ($byAlias[$qualifier]['view'] !== null && ! in_array($name, $columns[$byAlias[$qualifier]['view']] ?? [], true)) {
                    $columns[$byAlias[$qualifier]['view']][] = $name;
                }
                if ($i < $from && in_array($words[$i - 1], ['select', 'distinct', ','], true) && in_array(strtolower($next), [',', 'from'], true)) {
                    $output[] = $name;
                }

                continue;
            }
            if (in_array($token, $available, true)) {
                $owners = array_filter($sources, static fn (array $source): bool => in_array($token, $source['cols'], true));

                if (count($owners) > 1 && ! in_array($token, $using, true) && ! in_array($token, $aliases, true)) {
                    throw new UnsafeSqlException("Колонка {$token} есть в нескольких источниках: напиши её с псевдонимом (a.{$token}).");
                }

                foreach ($owners as $source) {
                    if ($source['view'] !== null && ! in_array($token, $columns[$source['view']], true)) {
                        $columns[$source['view']][] = $token;
                    }
                }
                if ($i < $from && in_array($words[$i - 1], ['select', 'distinct', ','], true) && in_array(strtolower($next), [',', 'from'], true)) {
                    $output[] = $token;
                }
            } elseif (! in_array($token, $aliases, true)) {
                throw new UnsafeSqlException("Неизвестное поле {$token}. Доступны: ".implode(', ', $available));
            }
        }

        unset($single);

        $this->lastShape = ['group' => array_values(array_filter($group, static fn (string $item): bool => $item !== 'by' && preg_match('/^[a-z_][a-z0-9_.]*$/', $item) === 1))];
        $this->lastJoin = ['joins' => $joins, 'sources' => $joins === 0 ? [] : array_map(static fn (array $source): array => [
            'alias' => $source['alias'],
            'text' => $source['text'],
            'cols' => $source['cols'],
            'many' => $source['many'] ?? false,
            'type' => $source['type'] ?? 'first',
            'keys' => array_values(array_unique($source['keys'] ?? [])),
        ], $sources)];

        return array_unique($output);
    }

    /**
     * Один источник: представление каталога, CTE или проверенный подзапрос, с псевдонимом или без.
     *
     * @param  list<string>  $tokens
     * @param  list<string>  $words
     * @param  array<int, list<string>>  $subFields  поля уже проверенных подзапросов по номеру открывающей скобки
     * @param  array<string,list<string>>  $columns
     * @param  array<string,list<string>>  $cte
     * @param  array<int,bool>  $ignore
     * @param  array<int, array{group: list<string>}>  $subShape  форма проверенных подзапросов
     * @return array{alias: string, cols: list<string>, view: string|null, named: bool, text: string, group: list<string>, derived: bool}
     */
    private function source(array $tokens, array $words, array $subFields, array $subShape, int &$position, array &$columns, array $cte, array &$ignore): array
    {
        $token = $tokens[$position] ?? '';
        $view = null;
        $name = '';
        $text = '';
        $group = [];
        $derived = false;

        if ($token === '(') {
            if (! isset($subFields[$position])) {
                throw new UnsafeSqlException('FROM допускает только представление каталога или проверенный подзапрос.');
            }

            $end = $this->closing($tokens, $position);
            $cols = array_values($subFields[$position]);
            $text = implode(' ', array_slice($tokens, $position, $end - $position + 1));
            $group = $subShape[$position]['group'] ?? [];
            $derived = true;

            for ($k = $position; $k <= $end; $k++) {
                $ignore[$k] = true;
            }

            $position = $end + 1;
        } elseif ($this->catalog->hasView($token)) {
            $view = $token;
            $name = $token;
            $text = $token;
            $cols = $this->catalog->columnsOf($token);
            $columns[$token] ??= [];
            $ignore[$position++] = true;
        } elseif (isset($cte[$token])) {
            $name = $token;
            $text = $token;
            $derived = true;
            $cols = $cte[$token];
            $group = $this->cteShape[$token]['group'] ?? [];
            $ignore[$position++] = true;
        } else {
            throw new UnsafeSqlException('FROM допускает только представление каталога или проверенный подзапрос.');
        }

        $alias = null;

        if (($words[$position] ?? '') === 'as') {
            $alias = $this->alias($tokens[$position + 1] ?? '');
            $ignore[$position] = $ignore[$position + 1] = true;
            $position += 2;
        } elseif (isset($tokens[$position]) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tokens[$position]) === 1
            && ! in_array($words[$position], [...self::CLAUSES, ...self::JOIN_WORDS, ...self::JOIN_FORBIDDEN], true)) {
            $alias = $this->alias($tokens[$position]);
            $ignore[$position++] = true;
        }

        return ['alias' => $alias ?? $name, 'cols' => array_values($cols), 'view' => $view, 'named' => $alias !== null, 'text' => $text, 'group' => array_map('strtolower', $group), 'derived' => $derived];
    }

    /**
     * В условии ON должно быть равенство столбцов двух разных источников (`a.ключ = b.ключ`): без него соединение — произведение.
     *
     * @param  list<string>  $tokens
     * @param  list<array{alias: string, cols: list<string>, view: string|null, named: bool}>  $sources
     */
    private function assertJoinKey(array $tokens, int $start, int $end, array $sources): void
    {
        $known = array_column($sources, 'alias');
        $joined = array_pop($known);
        $valid = $start < $end && ($end - $start) % 4 === 3;

        for ($i = $start; $valid && $i < $end; $i += 4) {
            $left = explode('.', $tokens[$i], 2);
            $right = explode('.', $tokens[$i + 2], 2);
            $valid = isset($left[1], $right[1]) && $tokens[$i + 1] === '='
                && ($i === $start || strtolower($tokens[$i - 1]) === 'and')
                && (($left[0] === $joined && in_array($right[0], $known, true))
                    || ($right[0] === $joined && in_array($left[0], $known, true)));
        }

        if ($valid) {
            return;
        }

        throw new UnsafeSqlException('Соединение без условия запрещено: в ON нужно равенство столбцов двух источников (a.ключ = b.ключ).');
    }

    /**
     * Пары столбцов из ON (структура уже проверена assertJoinKey): [псевдоним, столбец, псевдоним, столбец].
     *
     * @param  list<string>  $tokens
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private function joinPairs(array $tokens, int $start, int $end): array
    {
        $pairs = [];

        for ($i = $start; $i < $end; $i += 4) {
            [$leftAlias, $leftColumn] = explode('.', $tokens[$i], 2);
            [$rightAlias, $rightColumn] = explode('.', $tokens[$i + 2], 2);
            $pairs[] = [$leftAlias, $leftColumn, $rightAlias, $rightColumn];
        }

        return $pairs;
    }

    /**
     * Псевдоним столбца в GROUP BY, HAVING и ORDER BY при соединении.
     *
     * Витрина читает голое имя как колонку источника, а не как псевдоним (prefer_column_name_to_alias). Если псевдоним повторяет имя колонки,
     * а определён иначе (другой источник, вычисление), ClickHouse группирует по колонке и отвечает «не под агрегатом». Такой запрос
     * возвращается модели сразу, с готовым исправлением, а не после отказа витрины.
     *
     * @param  list<string>  $tokens
     * @param  list<string>  $words
     * @param  array<int, int>  $skip
     * @param  list<array<string, mixed>>  $sources
     * @param  array<string, list<string>>  $aliasExpression
     */
    private function assertAliasResolution(array $tokens, array $words, int $from, array $skip, array $sources, array $aliasExpression): void
    {
        $grouped = false;
        $clause = null;

        for ($i = $from + 1; $i < count($tokens); $i++) {
            if (isset($skip[$i])) {
                $i = $skip[$i];

                continue;
            }

            if (($words[$i] === 'group' || $words[$i] === 'order') && ($words[$i + 1] ?? '') === 'by') {
                $clause = $words[$i];
                $grouped = $grouped || $clause === 'group';
            } elseif ($words[$i] === 'having') {
                $clause = 'having';
            } elseif (in_array($words[$i], ['limit', 'qualify', 'window'], true)) {
                $clause = null;
            }

            if ($clause === null || ! isset($aliasExpression[$tokens[$i]]) || ($tokens[$i + 1] ?? '') === '(' || ($tokens[$i - 1] ?? '') === '.') {
                continue;
            }

            $owners = array_values(array_filter($sources, static fn (array $source): bool => in_array($tokens[$i], $source['cols'], true)));

            if ($owners === [] || ($clause !== 'group' && ! $this->hasGroupBy($words, $from))) {
                continue;
            }

            if ($aliasExpression[$tokens[$i]] !== [$owners[0]['alias'].'.'.$tokens[$i]]) {
                throw new UnsafeSqlException("Псевдоним {$tokens[$i]} совпадает с именем колонки источника: в ".strtoupper($clause)." BY витрина читает голое имя как колонку {$owners[0]['alias']}.{$tokens[$i]}, а не как псевдоним, и ответит ошибкой. "
                    ."Дай псевдониму другое имя (например product_{$tokens[$i]}) либо напиши в ".strtoupper($clause).' BY выражение целиком: '.implode(' ', $aliasExpression[$tokens[$i]]).'.');
            }
        }
    }

    /**
     * @param  list<string>  $words
     */
    private function hasGroupBy(array $words, int $from): bool
    {
        foreach ($words as $index => $word) {
            if ($index > $from && $word === 'group' && ($words[$index + 1] ?? '') === 'by') {
                return true;
            }
        }

        return false;
    }

    /**
     * Зерно соединения: «много» может быть не больше одной стороны.
     *
     * Справочник (товары, поставщики, магазины) даёт одну строку на ключ при соединении по своему ключу. Подзапрос с GROUP BY даёт одну
     * строку на ключ, если все столбцы группировки входят в ключи соединения. Всё остальное — «много»; две стороны «много» — это
     * произведение строк (многие-ко-многим), его требуют свести подзапросом GROUP BY до ключа.
     *
     * @param  list<array<string, mixed>>  $sources
     * @param  array<string, list<string>>  $onColumns
     * @param  list<string>  $using
     */
    private function assertGrain(array &$sources, array $onColumns, array $using): void
    {
        $many = [];

        foreach ($sources as $index => $source) {
            $keys = array_values(array_unique([...($onColumns[$source['alias']] ?? []), ...$using]));
            $lowerKeys = array_map('strtolower', $keys);
            $one = false;

            if ($source['view'] !== null && ($dimension = JoinGraph::dimensionKey($source['view'])) !== null) {
                $one = in_array($dimension, $keys, true);
            } elseif ($source['derived'] && $source['group'] !== []) {
                $one = array_diff($source['group'], $lowerKeys) === [];
            }

            $sources[$index]['keys'] = $keys;
            $sources[$index]['many'] = ! $one;

            if (! $one) {
                $many[] = $source['alias'];
            }
        }

        if (count($many) > 1) {
            throw new UnsafeSqlException('Соединение многие-ко-многим запрещено (строки размножатся): источники '.implode(' и ', $many)
                .' дают много строк на ключ. Сведи каждый подзапросом SELECT ключ, агрегат … GROUP BY ключ(и соединения) и соединяй результаты; справочники products, suppliers, stores соединяются по своему ключу напрямую.');
        }
    }

    private function alias(string $name): string
    {
        if (! preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,62}$/D', $name)
            || in_array(strtolower($name), [...self::WORDS, 'select', 'from', 'join', 'union', 'with', 'array', 'prewhere', 'final', 'sample', 'global', 'except', 'intersect', 'on', 'using', 'inner', 'left', 'right', 'outer', 'cross', 'full'], true)
            || $this->catalog->hasView(strtolower($name))) {
            throw new UnsafeSqlException('Выбери простой псевдоним латиницей после AS.');
        }

        return $name;
    }

    /** @param list<string> $tokens */
    private function closing(array $tokens, int $start): int
    {
        $depth = 0;
        for ($i = $start; $i < count($tokens); $i++) {
            if ($tokens[$i] === '(') {
                $depth++;
            } elseif ($tokens[$i] === ')' && --$depth === 0) {
                return $i;
            }
        }

        throw new UnsafeSqlException('Незакрытая скобка.');
    }
}

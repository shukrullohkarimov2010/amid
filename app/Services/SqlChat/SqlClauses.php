<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Safety\SqlTokens;

/**
 * Разбор верхнего уровня запроса модели по токенам: условия WHERE, HAVING и «хвост» запроса.
 *
 * Нужен для проверок и перезапусков, которые делает код: заземление отборов по названиям, снятие лишнего условия,
 * зонд оговорки о себестоимости (те же отборы и период), итог «из скольких групп» при пустом отборе по итогам.
 * Подзапросы остаются нетронутыми внутри своих скобок; верхнее ИЛИ делает WHERE неразбираемым (условия не режутся).
 */
final class SqlClauses
{
    private const WHERE_END = ['group', 'order', 'having', 'qualify', 'limit', 'union', 'settings', 'format'];

    /**
     * `max(days_without_sales)` по товару — это самое простаивающее место, а не товар, который продаётся в других.
     * Возвращает запрос с `min`; null — исправлять нечего (группировка по магазинам или нет товара).
     */
    public static function idleByPlaceMaximum(string $sql): ?string
    {
        $maximum = '/\bmax\s*\(\s*((?:\w+\.)?days_without_sales)\s*\)/i';
        $inGroup = '/\bGROUP\s+BY\b(?:(?!\b(?:ORDER|HAVING|LIMIT|QUALIFY|UNION|WINDOW)\b)[^()])*?\b(?:store|store_number|warehouse)\b/is';

        if (preg_match($maximum, $sql) !== 1 || preg_match('/\b(?:sku|product_name)\b/i', $sql) !== 1
            || preg_match('/\bGROUP\s+BY\b/i', $sql) !== 1 || preg_match($inGroup, $sql) === 1) {
            return null;
        }

        return preg_replace($maximum, 'min($1)', $sql);
    }

    /**
     * Прошлый период взят через lag по текстовой подписи: порядок алфавитный («Декабрь» раньше «Ноябрь»),
     * и изменение выходит задом наперёд.
     */
    public static function lagsOverTextLabel(string $sql): bool
    {
        preg_match_all('/\b(?:lagInFrame|leadInFrame|neighbor)\b[^;]*?\bOVER\s*\(\s*(?:PARTITION\s+BY\s+[\w.]+\s+)?ORDER\s+BY\s+(?:\w+\.)?(\w+)/is', $sql, $found);

        foreach ($found[1] as $column) {
            if (preg_match('/\'\p{L}[^\']*\'\s*(?:\)|\bEND)\s*AS\s+'.preg_quote($column, '/').'\b/iu', $sql) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function ranksDifferentUnitsTogether(string $sql): bool
    {
        $parsed = self::parse($sql);
        if (! $parsed || $parsed['from'] !== 'sales') {
            return false;
        }
        $query = strtolower(implode(' ', $parsed['tokens']));
        if (! str_contains($query, ' limit ') || ! str_contains($query, ' group by ')
            || preg_match('/\bpartition by (?:\w+\.)?unit\b/', $query)
            || preg_match("/\bunit\s*=\s*'(?:шт|кг)'/u", (string) self::whereText($sql))) {
            return false;
        }
        $amount = 'sum \( (?:\w+\.)?quantity \)';
        if (preg_match('/\border by '.$amount.'/', $query)) {
            return true;
        }
        if (preg_match_all('/'.$amount.'(?: , \d+ \))? as (\w+)/', $query, $aliases)) {
            foreach ($aliases[1] as $alias) {
                if (preg_match('/\border by '.preg_quote($alias, '/').'\b/', $query)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Колонки в условиях всех уровней запроса, включая условные агрегаты.
     * Одно упоминание в SELECT, GROUP BY или строковом литерале не означает, что отбор применён.
     *
     * @return list<string>
     */
    public static function predicateColumns(string $sql): array
    {
        $tokens = array_map('strtolower', SqlTokens::split($sql));
        $columns = [];
        $depth = 0;
        $predicates = [];
        $functions = [];
        foreach ($tokens as $index => $token) {
            if ($token === '(') {
                $depth++;
                $functions[$depth] = $tokens[$index - 1] ?? '';
                if (in_array($functions[$depth], ['countif', 'if', 'multiif'], true)) {
                    $predicates[$depth] = true;
                }
            } elseif ($token === ')') {
                unset($functions[$depth], $predicates[$depth]);
                $depth--;
            } elseif ($token === ',') {
                if (in_array($functions[$depth] ?? '', ['sumif', 'avgif', 'minif', 'maxif', 'uniqexactif'], true)) {
                    $predicates[$depth] = true;
                } elseif (($functions[$depth] ?? '') === 'if') {
                    unset($predicates[$depth]);
                }
            } elseif (in_array($token, ['where', 'having', 'qualify', 'when'], true)) {
                $predicates[$depth] = true;
            } elseif (in_array($token, [...self::WHERE_END, 'then'], true)) {
                unset($predicates[$depth]);
            } elseif ($predicates !== [] && preg_match('/^(?:[a-z_]\w*\.)?([a-z_]\w*)$/D', $token, $match) && ($tokens[$index + 1] ?? '') !== '(') {
                $columns[] = $match[1];
            }
        }

        return array_values(array_unique($columns));
    }

    /**
     * Верхний уровень запроса или null, если запрос не разобрать.
     *
     * @return array{tokens: list<string>, where: array{start: int, end: int}|null, conditions: list<array{text: string, from: int, to: int}>, splittable: bool, having: array{start: int, end: int}|null, from: string|null}|null
     */
    public static function parse(string $sql): ?array
    {
        try {
            $tokens = SqlTokens::split($sql);
        } catch (UnsafeSqlException) {
            return null;
        }

        $depths = [];
        $depth = 0;

        foreach ($tokens as $token) {
            $depth += $token === ')' ? -1 : 0;
            $depths[] = $depth;
            $depth += $token === '(' ? 1 : 0;
        }

        $words = array_map('strtolower', $tokens);
        $count = count($tokens);
        $whereAt = self::topLevel($words, $depths, 'where');
        $havingAt = self::topLevel($words, $depths, 'having');
        $fromAt = self::topLevel($words, $depths, 'from');
        $from = $fromAt !== null && isset($tokens[$fromAt + 1]) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tokens[$fromAt + 1]) === 1 ? $tokens[$fromAt + 1] : null;

        $where = null;
        $conditions = [];
        $splittable = true;

        if ($whereAt !== null) {
            $end = $count;

            for ($i = $whereAt + 1; $i < $count; $i++) {
                if ($depths[$i] === 0 && in_array($words[$i], self::WHERE_END, true)) {
                    $end = $i;

                    break;
                }
            }

            $where = ['start' => $whereAt, 'end' => $end];
            [$conditions, $splittable] = self::split($tokens, $words, $depths, $whereAt + 1, $end);
        }

        $having = null;

        if ($havingAt !== null) {
            $end = $count;

            for ($i = $havingAt + 1; $i < $count; $i++) {
                if ($depths[$i] === 0 && in_array($words[$i], ['order', 'qualify', 'limit', 'union', 'settings', 'format'], true)) {
                    $end = $i;

                    break;
                }
            }

            $having = ['start' => $havingAt, 'end' => $end];
        }

        return ['tokens' => $tokens, 'where' => $where, 'conditions' => $conditions, 'splittable' => $splittable, 'having' => $having, 'from' => $from];
    }

    /**
     * Текст предложения FROM со всеми соединениями (без слова FROM) или null.
     */
    public static function fromClause(string $sql): ?string
    {
        $parsed = self::parse($sql);

        if ($parsed === null) {
            return null;
        }

        $tokens = $parsed['tokens'];
        $words = array_map('strtolower', $tokens);
        $depth = 0;
        $fromAt = null;
        $end = count($tokens);

        foreach ($tokens as $index => $token) {
            $depth += $token === ')' ? -1 : 0;

            if ($depth === 0 && $fromAt === null && $words[$index] === 'from') {
                $fromAt = $index;
            } elseif ($depth === 0 && $fromAt !== null && in_array($words[$index], ['where', ...self::WHERE_END, 'having'], true)) {
                $end = $index;

                break;
            }

            $depth += $token === '(' ? 1 : 0;
        }

        return $fromAt === null ? null : self::join(array_slice($tokens, $fromAt + 1, $end - $fromAt - 1));
    }

    /**
     * Текст условия WHERE целиком (без слова WHERE) или null, если условия нет.
     */
    public static function whereText(string $sql): ?string
    {
        $parsed = self::parse($sql);

        if ($parsed === null || $parsed['where'] === null) {
            return null;
        }

        return self::join(array_slice($parsed['tokens'], $parsed['where']['start'] + 1, $parsed['where']['end'] - $parsed['where']['start'] - 1));
    }

    /**
     * Запрос без одного условия WHERE; null — условие не вырезать (верхнее ИЛИ, нет такого).
     */
    public static function withoutCondition(string $sql, int $index): ?string
    {
        $parsed = self::parse($sql);

        if ($parsed === null || ! $parsed['splittable'] || ! isset($parsed['conditions'][$index]) || $parsed['where'] === null) {
            return null;
        }

        $tokens = $parsed['tokens'];
        $remaining = $parsed['conditions'];
        unset($remaining[$index]);
        $where = $remaining === [] ? [] : ['WHERE', implode(' AND ', array_map(static fn (array $condition): string => '('.$condition['text'].')', array_values($remaining)))];

        return self::join([
            ...array_slice($tokens, 0, $parsed['where']['start']),
            ...$where,
            ...array_slice($tokens, $parsed['where']['end']),
        ]);
    }

    /**
     * Запрос без HAVING (для подсчёта групп до отбора по итогам); null — HAVING нет.
     */
    public static function withoutHaving(string $sql): ?string
    {
        $parsed = self::parse($sql);

        if ($parsed === null || $parsed['having'] === null) {
            return null;
        }

        return self::join([
            ...array_slice($parsed['tokens'], 0, $parsed['having']['start']),
            ...array_slice($parsed['tokens'], $parsed['having']['end']),
        ]);
    }

    /**
     * Запрос-зонд для пустого отбора по итогам: сколько групп было до HAVING и какие значения у проверяемой величины.
     *
     * Условие вида «величина <знак> число»: величина — псевдоним столбца или выражение (sum(revenue)); выражение добавляется к списку
     * выбора под именем having_value, сам HAVING и хвост запроса снимаются. null — запрос или условие этой формы не разобрать.
     *
     * @return array{sql: string, condition: string}|null
     */
    public static function havingProbe(string $sql): ?array
    {
        $parsed = self::parse($sql);
        $condition = self::havingText($sql);

        if ($parsed === null || $condition === null || $parsed['having'] === null || preg_match('/^(.+?)\s*(?:<=|>=|<|>|!=|=)\s*-?[0-9][0-9.]*$/', $condition, $match) !== 1) {
            return null;
        }

        $tokens = $parsed['tokens'];
        $words = array_map('strtolower', $tokens);
        $depth = 0;
        $fromAt = null;

        foreach ($tokens as $index => $token) {
            $depth += $token === ')' ? -1 : 0;

            if ($depth === 0 && $words[$index] === 'from') {
                $fromAt = $index;

                break;
            }

            $depth += $token === '(' ? 1 : 0;
        }

        if ($fromAt === null) {
            return null;
        }

        $head = array_slice($tokens, 0, $fromAt);
        $middle = array_slice($tokens, $fromAt, $parsed['having']['start'] - $fromAt);
        $base = self::join([...$head, ',', '(', trim($match[1]), ')', 'AS', 'having_value', ...$middle]);

        return ['sql' => 'SELECT count() AS group_count, min(having_value) AS lowest, max(having_value) AS highest FROM ('.$base.')', 'condition' => $condition];
    }

    /**
     * Текст HAVING без слова HAVING или null.
     */
    public static function havingText(string $sql): ?string
    {
        $parsed = self::parse($sql);

        return $parsed === null || $parsed['having'] === null
            ? null
            : self::join(array_slice($parsed['tokens'], $parsed['having']['start'] + 1, $parsed['having']['end'] - $parsed['having']['start'] - 1));
    }

    /**
     * Запрос без завершающего LIMIT/ORDER BY верхнего уровня (его оборачивают подсчётами).
     */
    public static function withoutTail(string $sql): ?string
    {
        $parsed = self::parse($sql);

        if ($parsed === null) {
            return null;
        }

        $words = array_map('strtolower', $parsed['tokens']);
        $depth = 0;

        foreach ($parsed['tokens'] as $index => $token) {
            $depth += $token === ')' ? -1 : 0;

            if ($depth === 0 && in_array($words[$index], ['order', 'limit'], true)) {
                return self::join(array_slice($parsed['tokens'], 0, $index));
            }

            $depth += $token === '(' ? 1 : 0;
        }

        return self::join($parsed['tokens']);
    }

    /**
     * Запрос «сколько всего строк» от запроса без сортировки и предела. WITH остаётся впереди: внутри FROM его нельзя.
     */
    public static function rowCount(string $base): string
    {
        $parsed = preg_match('/^\s*with\b/i', $base) === 1 ? self::parse($base) : null;
        $depth = 0;

        foreach ($parsed['tokens'] ?? [] as $index => $token) {
            $depth -= $token === ')' ? 1 : 0;

            if ($depth === 0 && strtolower($token) === 'select') {
                return self::join(array_slice($parsed['tokens'], 0, $index)).' SELECT count() AS total_rows FROM ('.self::join(array_slice($parsed['tokens'], $index)).')';
            }

            $depth += $token === '(' ? 1 : 0;
        }

        return 'SELECT count() AS total_rows FROM ('.$base.')';
    }

    /**
     * Общее число посчитано окном во вложенном запросе, а внешний запрос после этого ещё отбирает строки.
     */
    public static function countsBeforeFilter(string $sql): bool
    {
        preg_match_all('/\'(?:[^\'\\\\]|\\\\.)*\'|[A-Za-z_]\w*|[(),]|[^\s\'A-Za-z_(),]+/u', $sql, $found);
        $tokens = array_map('strtolower', $found[0]);
        $count = count($tokens);

        for ($start = 0; $start < $count - 1; $start++) {
            if ($tokens[$start] !== '(' || $tokens[$start + 1] !== 'select') {
                continue;
            }

            for ($end = $start, $depth = 0; $end < $count; $end++) {
                $depth += ($tokens[$end] === '(' ? 1 : 0) - ($tokens[$end] === ')' ? 1 : 0);

                if ($depth === 0) {
                    break;
                }
            }

            if (preg_match('/\bcount \( \) over \( \)/', implode(' ', array_slice($tokens, $start, $end - $start))) !== 1) {
                continue;
            }

            // WHERE того уровня, который читает этот подзапрос.
            for ($index = $end + 1, $depth = 0; $index < $count; $index++) {
                $depth += ($tokens[$index] === '(' ? 1 : 0) - ($tokens[$index] === ')' ? 1 : 0);

                if ($depth < 0) {
                    break;
                }

                if ($depth === 0 && $tokens[$index] === 'where') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     */
    private static function join(array $tokens): string
    {
        return trim(implode(' ', $tokens));
    }

    /**
     * @param  list<string>  $words
     * @param  list<int>  $depths
     */
    private static function topLevel(array $words, array $depths, string $word): ?int
    {
        foreach ($words as $index => $candidate) {
            if ($candidate === $word && $depths[$index] === 0) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Условия верхнего уровня по AND; BETWEEN … AND … не режется; верхнее OR — одно неделимое условие.
     *
     * @param  list<string>  $tokens
     * @param  list<string>  $words
     * @param  list<int>  $depths
     * @return array{0: list<array{text: string, from: int, to: int}>, 1: bool}
     */
    private static function split(array $tokens, array $words, array $depths, int $from, int $to): array
    {
        $conditions = [];
        $startAt = $from;
        $between = false;

        for ($i = $from; $i < $to; $i++) {
            if ($depths[$i] !== 0) {
                continue;
            }

            if ($words[$i] === 'or') {
                return [[['text' => self::join(array_slice($tokens, $from, $to - $from)), 'from' => $from, 'to' => $to]], false];
            }

            if ($words[$i] === 'between') {
                $between = true;
            } elseif ($words[$i] === 'and') {
                if ($between) {
                    $between = false;

                    continue;
                }

                $conditions[] = ['text' => self::join(array_slice($tokens, $startAt, $i - $startAt)), 'from' => $startAt, 'to' => $i];
                $startAt = $i + 1;
            }
        }

        $conditions[] = ['text' => self::join(array_slice($tokens, $startAt, $to - $startAt)), 'from' => $startAt, 'to' => $to];

        return [array_values(array_filter($conditions, static fn (array $condition): bool => $condition['text'] !== '')), true];
    }

    /**
     * Общие итоги, повторённые в каждой строке (`sum(x) OVER ()`, скалярный подзапрос): это не показатель строки, а один факт
     * обо всём отборе. Колонка с обычным выражением сюда не входит, даже если значения совпали («94 дня» у всех строк).
     * `matches_total` не входит: у него своя обработка.
     *
     * @return array<string, scalar> колонка => значение
     */
    public static function constantTotals(string $sql, SqlResult $result): array
    {
        $count = count($result->rows);

        if ($count < 2) {
            return [];
        }

        $global = self::globalAliases(self::selectItems($sql), self::innerGlobals($sql));
        $totals = [];

        foreach (array_diff($result->columns, ['matches_total']) as $name) {
            $values = array_column($result->rows, $name);

            if (count($values) === $count && count(array_unique(array_map('strval', $values))) === 1 && isset($global[$name])) {
                $totals[$name] = $values[0];
            }
        }

        return $totals;
    }

    /**
     * Общие итоги, посчитанные во вложенных запросах: внешний запрос берёт их по имени.
     *
     * @return array<string, true>
     */
    private static function innerGlobals(string $sql): array
    {
        preg_match_all('/\'(?:[^\'\\\\]|\\\\.)*\'|[A-Za-z_]\w*|[(),]|[^\s\'A-Za-z_(),]+/u', $sql, $found);
        $tokens = $found[0];
        $globals = [];

        // Глубокие запросы начинаются позже внешних: обход с конца отдаёт имена снизу вверх.
        for ($start = count($tokens) - 2; $start >= 0; $start--) {
            if ($tokens[$start] !== '(' || strtolower($tokens[$start + 1]) !== 'select') {
                continue;
            }

            for ($end = $start, $depth = 0; $end < count($tokens); $end++) {
                $depth += ($tokens[$end] === '(' ? 1 : 0) - ($tokens[$end] === ')' ? 1 : 0);

                if ($depth === 0) {
                    break;
                }
            }

            $globals += self::globalAliases(self::selectItems(self::join(array_slice($tokens, $start + 1, $end - $start - 1))), $globals);
        }

        return $globals;
    }

    /**
     * Колонки, не зависящие от строки: окно по всему отбору, скалярный подзапрос — и всё, что посчитано только из таких
     * (`total_nov - total_oct AS total_change`).
     *
     * @param  array<string, string>  $expressions  имя колонки => её выражение словами через пробел
     * @param  array<string, true>  $inherited  итоги вложенных запросов
     * @return array<string, true>
     */
    private static function globalAliases(array $expressions, array $inherited = []): array
    {
        $global = [];

        do {
            $found = false;

            foreach ($expressions as $name => $expression) {
                if (isset($global[$name])) {
                    continue;
                }

                // Имя после AS — это сама колонка; слово перед скобкой — функция.
                $body = preg_replace(['/ as \S+$/i', '/\b[A-Za-z_]\w* \. /'], '', $expression);
                preg_match_all('/(?<![\w\'])[A-Za-z_]\w*(?![\w\']| \()/', (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", (string) $body), $words);
                $referenced = array_diff(array_map('strtolower', $words[0]), ['as', 'and', 'or', 'not', 'null', 'over']);

                if (preg_match('/\bover \( \)|\( select\b/i', (string) $body) === 1
                    || ($referenced !== [] && array_diff($referenced, array_map('strtolower', array_keys($global + $inherited))) === [])) {
                    $global[$name] = true;
                    $found = true;
                }
            }
        } while ($found);

        return $global;
    }

    /**
     * Выражения списка SELECT верхнего уровня по их именам в результате.
     *
     * @return array<string, string>
     */
    private static function selectItems(string $sql): array
    {
        // Свой простой разбор: запрос уже проверен, а строка с запятой или скобкой остаётся одним словом.
        preg_match_all('/\'(?:[^\'\\\\]|\\\\.)*\'|[A-Za-z_]\w*|[(),]|[^\s\'A-Za-z_(),]+/u', $sql, $found);
        $tokens = $found[0];
        $depth = 0;
        $inList = false;
        $item = [];
        $items = [];

        foreach ([...$tokens, 'from'] as $token) {
            $depth -= $token === ')' ? 1 : 0;
            $word = strtolower($token);

            if (! $inList) {
                $inList = $depth === 0 && $word === 'select';
            } elseif ($depth === 0 && ($word === ',' || $word === 'from')) {
                if ($item !== []) {
                    $items[trim($item[count($item) - 1], '`"')] = self::join($item);
                }

                $item = [];

                if ($word === 'from') {
                    break;
                }
            } else {
                $item[] = $token;
            }

            $depth += $token === '(' ? 1 : 0;
        }

        return $items;
    }
}

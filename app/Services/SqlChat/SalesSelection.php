<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Analytics\SqlEscaper;

final class SalesSelection
{
    private const COLUMNS = ['sku', 'product_name', 'category', 'store', 'store_number', 'unit'];

    /**
     * Условия отбора для запроса. Несколько «=» по одной колонке означают «любая из них» — так задаётся группа
     * из нескольких категорий («напитки»): соединённые через «и», они не нашли бы ни одной строки.
     *
     * @param  list<array{column:string,op:string,value:mixed}>  $filters
     * @return list<string>
     */
    public static function conditions(array $filters): array
    {
        $conditions = [];
        $equal = [];
        foreach ($filters as $filter) {
            $column = $filter['column'];
            $value = $filter['value'];
            $op = strtolower($filter['op']);
            if (! in_array($column, self::COLUMNS, true)
                || (! is_string($value) && ! is_int($value)) || trim((string) $value) === '') {
                throw new PlanFormatException('Нужен один текст или номер на каждый фильтр товара, категории, единицы или магазина. Даты только в period.');
            }
            // Название магазина в представлениях записано без пробела после «Амид-».
            $literal = SqlEscaper::literal($column === 'store' ? (string) preg_replace('/Амид- +/u', 'Амид-', (string) $value) : (string) $value);
            if ($column === 'store_number') {
                if (! ctype_digit((string) $value) || $op === 'contains') {
                    throw new PlanFormatException('Для store_number нужен целый номер и знак сравнения.');
                }
                $literal = (string) (int) $value;
            }
            if ($op === '=') {
                // Место условия — по первому значению колонки, остальные добавляются к нему.
                $equal[$column][$literal] = $literal;
                $conditions['= '.$column] = count($equal[$column]) === 1
                    ? "{$column} = {$literal}" : "{$column} IN (".implode(', ', $equal[$column]).')';

                continue;
            }
            $conditions[] = match ($op) {
                '!=' => "{$column} != {$literal}",
                'contains' => "positionCaseInsensitiveUTF8({$column}, {$literal}) > 0",
                default => throw new PlanFormatException('Допустимые операции фильтров: =, !=, contains.'),
            };
        }

        return array_values($conditions);
    }

    /**
     * Только идентификаторы из полного результата на сервере. Связки товара, единицы
     * и магазина остаются вместе, даже если в таблице несколько магазинов.
     *
     * @param  array<string,mixed>  $meta
     * @return array{rows:list<array<string,string|int>>,filters:list<array{column:string,op:string,value:mixed}>,shops_only?:bool}|null
     */
    public static function previous(array $meta): ?array
    {
        if (isset($meta['sql_turn']['selection'])) {
            return $meta['sql_turn']['selection'];
        }
        $data = $meta['tool_calls'][0]['result']['data'] ?? [];
        if (isset($data['consultation_selection'])) {
            return $data['consultation_selection'];
        }
        $rows = $data['rows'] ?? [];
        if (! is_array($rows) || $rows === [] || count($rows) > 100 || count($rows) !== ($data['row_count'] ?? null)
            || count($rows) !== ($data['total_rows'] ?? null)) {
            return null;
        }
        $parsed = SqlClauses::parse((string) ($meta['sql_turn']['sql'] ?? ''));
        if (! $parsed || ! $parsed['splittable'] || ! in_array($parsed['from'], ['sales', 'stock', 'stock_coverage', 'products'], true)
            || array_intersect(['union', 'join'], array_map('strtolower', $parsed['tokens']))) {
            return null;
        }

        $keys = self::dimensions($parsed['tokens']);
        $selected = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($keys as $key => $alias) {
                $value = $row[$alias] ?? null;
                if ((! is_string($value) && ! is_int($value)) || trim((string) $value) === '') {
                    return null;
                }
                $values[$key] = $value;
            }
            if ($values !== []) {
                $selected[] = $values;
            }
        }

        $filters = [];
        $shopsOnly = false;
        foreach ($parsed['conditions'] as $condition) {
            $tokens = array_slice($parsed['tokens'], $condition['from'], $condition['to'] - $condition['from']);
            $name = static fn (string $token): string => strtolower((string) preg_replace('/^\w+\./', '', $token));
            $column = $name($tokens[0]);
            $op = strtolower($tokens[1] ?? '');
            if ($column === 'store_number' && strtolower(implode(' ', array_slice($tokens, 1))) === 'is not null') {
                $shopsOnly = true;

                continue;
            }
            if (($column === 'date' && in_array($op, ['>=', '>', '<', '<=', '=', 'between'], true))
                || (in_array($column, ['day_complete', 'is_virtual_layer'], true) && $op === '=' && ($tokens[2] ?? '') === ($column === 'day_complete' ? '1' : '0'))) {
                continue;
            }
            if (isset($keys[$column]) && $op === 'in' && ($tokens[2] ?? '') === '(' && end($tokens) === ')') {
                continue;
            }
            if ($column === 'positioncaseinsensitiveutf8' && count($tokens) === 8 && implode('', array_slice($tokens, 5)) === ')>0') {
                $column = $name($tokens[2]);
                $op = 'contains';
                $literals = [$tokens[4]];
            } elseif (count($tokens) === 3 && in_array($op, ['=', '!='], true)) {
                $literals = [$tokens[2]];
            } elseif ($op === 'in' && ($tokens[2] ?? '') === '(' && end($tokens) === ')') {
                // Группа («напитки» — это список категорий): каждое значение становится отдельным «=».
                $op = '=';
                $literals = array_values(array_filter(array_slice($tokens, 3, -1), static fn (string $token): bool => $token !== ','));
            } else {
                return null;
            }
            if (! in_array($column, self::COLUMNS, true)) {
                return null;
            }
            foreach ($literals as $literal) {
                if (str_starts_with($literal, "'")) {
                    $literal = strtr(substr($literal, 1, -1), ["''" => "'", "\\'" => "'", '\\\\' => '\\']);
                } elseif (! ctype_digit($literal)) {
                    return null;
                }
                $filters[] = ['column' => $column, 'op' => $op, 'value' => $literal];
            }
        }

        if (! array_diff(array_keys($keys), ['unit'])
            && (count($rows) !== 1 || ! array_diff(array_column($filters, 'column'), ['unit']))) {
            return null;
        }

        return ['rows' => $selected, 'filters' => $filters, 'shops_only' => $shopsOnly];
    }

    public static function quantityPlan(SqlPlanRequest $request): ?SqlPlan
    {
        if (! preg_match('/^(?:а\s+)?сколько\s+(?:они\s+продались|их\s+продали|продали\s+их|продано\s+этих\s+товаров)[?.! ]*$/iu', trim($request->question))) {
            return null;
        }
        $last = $request->turns[array_key_last($request->turns)] ?? [];
        $selection = $last['selection'] ?? null;
        $period = $request->periodOverride ?? $last['period'] ?? null;
        if (empty($selection['rows']) || $period === null || ! array_intersect(['sku', 'product_name'], array_keys($selection['rows'][0]))) {
            return null;
        }
        $conditions = self::conditions($selection['filters']);
        if ($selection['shops_only'] ?? false) {
            $conditions[] = 'store_number IS NOT NULL';
        }
        $conditions[] = 'date >= '.SqlEscaper::literal($period['start']);
        $conditions[] = 'date <= '.SqlEscaper::literal($period['end']);
        $conditions[] = self::rowCondition($selection['rows']);
        $keys = implode(', ', array_unique([...array_keys($selection['rows'][0]), 'product_name', 'unit']));
        $sql = "SELECT {$keys}, round(sum(quantity), 3) AS sold_quantity, round(sum(revenue), 2) AS total_revenue FROM sales WHERE "
            .implode(' AND ', $conditions)." GROUP BY {$keys} ORDER BY total_revenue, {$keys}";

        return new SqlPlan(
            interpretation: 'Продажи товаров из предыдущего списка по единицам измерения.',
            sql: $sql, period: $period + ['named' => null], filters: $selection['filters'],
            assumptions: ['Сохранён список из прошлого ответа.'],
            resultColumns: [
                ['name' => 'sold_quantity', 'source' => 'sales.quantity', 'kind' => 'quantity', 'title' => 'Продано'],
                ['name' => 'total_revenue', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Выручка'],
            ],
            clarification: null, refusal: null, selection: $selection,
        );
    }

    public static function boundRanking(SqlPlan $plan, string $question): SqlPlan
    {
        if (! $plan->hasQuery() || $plan->forecast !== null
            || ! preg_match('/\b(?:меньше|больше|хуже|лучше|чаще|реже)\s+всего\s+прода\p{L}*/iu', $question)
            || preg_match('/\b(?:все|весь|полн\p{L}*|кажд\p{L}*|без\s+ограничений|топ|количеств\p{L}*|штук\p{L}*|кг|шт)\b|\b\d+\s+товар/iu', $question)
            || ! preg_match('/\bfrom\s+sales\b.*\bgroup\s+by\b.*\bproduct_name\b.*\border\s+by\b/is', $plan->sql)
            || preg_match('/\b(?:limit|qualify|union|partition)\b/i', $plan->sql)) {
            return $plan;
        }

        return $plan->withSql($plan->sql.' LIMIT 20')->withLead('Показываю первые 20 позиций рейтинга среди товаров с продажами. '.($plan->lead ?? ''));
    }

    /**
     * @param  list<string>  $tokens
     * @return array<string,string>
     */
    private static function dimensions(array $tokens): array
    {
        $fields = [];
        $depth = 0;
        foreach ($tokens as $i => $token) {
            $depth += (int) ($token === '(') - (int) ($token === ')');
            if ($depth === 0 && strtolower($token) === 'from') {
                break;
            }
            if ($depth !== 0 || ! in_array(strtolower($tokens[$i - 1] ?? ''), ['select', 'distinct', ','], true)) {
                continue;
            }
            $column = (string) preg_replace('/^\w+\./', '', $token);
            if (! in_array($column, self::COLUMNS, true)) {
                continue;
            }
            $next = strtolower($tokens[$i + 1] ?? '');
            if (in_array($next, ['as', ',', 'from'], true)) {
                $fields[$column] = $next === 'as' ? $tokens[$i + 2] : $column;
            }
        }

        return $fields;
    }

    /**
     * @param  list<array<string,string|int>>  $rows
     */
    public static function rowCondition(array $rows): string
    {
        $alternatives = [];
        foreach ($rows as $row) {
            $filters = [];
            foreach ($row as $column => $value) {
                $filters[] = ['column' => $column, 'op' => '=', 'value' => $value];
            }
            $alternatives[] = '('.implode(' AND ', self::conditions($filters)).')';
        }

        return '('.implode(' OR ', array_unique($alternatives)).')';
    }
}

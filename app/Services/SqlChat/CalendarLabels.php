<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;

/**
 * Номера дней недели и месяцев в результате заменяются названиями: таблица «7, 6, 5» человеку ничего не говорит,
 * а модель пишет `toDayOfWeek(date)` и `toMonth(date)` постоянно. Заменяются только колонки, которые сам запрос
 * так посчитал.
 */
final class CalendarLabels
{
    private const NAMES = [
        'todayofweek' => ['понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота', 'воскресенье'],
        'tomonth' => ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'],
    ];

    public static function apply(SqlRun $run, string $language): SqlRun
    {
        $result = $run->result;

        if ($result === null || preg_match_all('/\b(toDayOfWeek|toMonth)\s*\(\s*(?:\w+\s*\.\s*)?\w+\s*\)\s+AS\s+(\w+)/i', (string) $run->plan->sql, $found, PREG_SET_ORDER) === 0) {
            return $run;
        }

        $rows = $result->rows;
        $types = $result->types;
        $columns = $run->plan->resultColumns;
        $renamed = false;

        foreach ($found as [, $function, $alias]) {
            $names = self::NAMES[strtolower($function)];
            $index = array_search($alias, $result->columns, true);
            $values = array_column($rows, $alias);

            if ($index === false || $values === [] || array_filter($values, static fn (mixed $value): bool => ! ctype_digit((string) $value) || (int) $value < 1 || (int) $value > count($names)) !== []) {
                continue;
            }

            foreach ($rows as $number => $row) {
                $name = __($names[(int) $row[$alias] - 1], [], $language);
                $rows[$number][$alias] = mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
            }

            $types[$index] = 'String';
            $renamed = true;

            foreach ($columns as $number => $column) {
                if ($column['name'] === $alias) {
                    $columns[$number]['kind'] = ColumnMeaning::LABEL;
                    // «День недели (1 — пн, 7 — вс)»: пояснение к номерам больше не нужно.
                    $columns[$number]['title'] = $column['title'] === null ? null : trim((string) preg_replace('/\s*\([^()]*\d\s*[—–=-][^()]*\)/u', '', $column['title']));
                }
            }
        }

        if (! $renamed) {
            return $run;
        }

        return new SqlRun(...array_merge(get_object_vars($run), [
            'plan' => $run->plan->withResultColumns($columns),
            'result' => new SqlResult($result->columns, $types, $rows, $result->seconds, $result->truncated),
        ]));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Diagnostics;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\DiagnosesEmptyResults;
use App\Services\SqlChat\JoinCheck;
use App\Services\SqlChat\Safety\SqlTokens;
use App\Services\SqlChat\SqlClauses;
use App\Services\SqlChat\SqlExecutionException;
use App\Services\SqlChat\UnsafeSqlException;

final class EmptyResultDiagnostics implements DiagnosesEmptyResults
{
    public function __construct(
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
        private readonly SemanticCatalog $catalog,
    ) {}

    /**
     * Проверяем именно условия выполненного SELECT. Повторяем их в одном запросе как нарастающий ряд countIf.
     * Подзапросы и сложные логические выражения не разбираем по частям.
     */
    public function diagnose(ValidatedSql $sql, SqlResult $result, ?AccessScope $scope): array
    {
        $fallback = [$result->isEmpty()
            ? 'Запрос не вернул строк. По этому результату нельзя судить об отсутствии товара или магазина.'
            : 'Нулевой итог сам по себе не означает отсутствия записей.'];
        if ($result->isEmpty() && $sql->joins > 0 && ($joinFacts = $this->joinFacts($sql, $scope)) !== []) {
            return $joinFacts;
        }

        $tokens = SqlTokens::split($sql->sql);
        $words = array_map('strtolower', $tokens);
        $where = array_search('where', $words, true);
        $hasHaving = in_array('having', $words, true);
        if (count($sql->views) !== 1 || count(array_keys($words, 'select')) !== 1 || ($where === false && ! $hasHaving)) {
            return $fallback;
        }

        $conditions = $where === false ? [] : $this->conditions(array_slice($tokens, $where + 1));
        if ($conditions === []) {
            return $hasHaving && $result->isEmpty() ? ($this->havingFacts($sql, $scope) ?: $fallback) : $fallback;
        }
        $tests = ['count() AS base_count'];
        $prefix = [];
        foreach ($conditions as $condition) {
            $prefix[] = '('.$condition.')';
            $tests[] = 'countIf('.implode(' AND ', $prefix).') AS matched_'.count($prefix);
        }

        try {
            $probe = $this->validator->validate('SELECT '.implode(', ', $tests).' FROM '.$sql->views[0]);
            $counts = $this->executor->run($probe, $scope)->rows[0] ?? [];
        } catch (UnsafeSqlException|SqlExecutionException) {
            return $fallback;
        }

        if (! isset($counts['base_count'])) {
            return $fallback;
        }
        if ((int) $counts['base_count'] === 0) {
            return ['В доступной части этого источника нет строк.'];
        }
        foreach ($conditions as $index => $condition) {
            if (($counts['matched_'.($index + 1)] ?? null) === 0) {
                return [
                    'После применения условия «'.self::readable($condition).'» с учётом предыдущих фильтров подходящих строк не осталось.',
                    ...$this->explain($sql->views[0], $condition, array_slice($conditions, 0, $index), $scope),
                ];
            }
        }

        if ($result->isEmpty() && $hasHaving) {
            return $this->havingFacts($sql, $scope) ?: ['Исходные строки есть, но после отбора по итогам не осталось ни одной группы.'];
        }

        return $result->isEmpty() ? $fallback : ['Нулевой итог получен по существующим записям.'];
    }

    /**
     * Пустой отбор по итогам (HAVING): сколько групп было до него и в каких пределах лежит проверяемая величина.
     * Так вместо «ничего нет» видно «0 из 20 групп проходят условие, наибольшее значение — …».
     *
     * @return list<string>
     */
    private function havingFacts(ValidatedSql $sql, ?AccessScope $scope): array
    {
        $probe = SqlClauses::havingProbe($sql->sql);

        if ($probe === null) {
            return [];
        }

        try {
            $row = $this->executor->run($this->validator->validate($probe['sql']), $scope)->rows[0] ?? [];
        } catch (UnsafeSqlException|SqlExecutionException) {
            return [];
        }

        if (! isset($row['group_count']) || ! is_numeric($row['group_count'])) {
            return [];
        }

        $groups = (int) $row['group_count'];

        if ($groups === 0) {
            return ['До отбора по итогам не нашлось ни одной группы: по условиям выборки данных нет.'];
        }

        $fact = 'До отбора по итогам групп '.$groups.'; условию «'.self::readable($probe['condition']).'» не удовлетворяет ни одна из них (0 из '.$groups.').';

        if (is_numeric($row['lowest'] ?? null) && is_numeric($row['highest'] ?? null)) {
            $fact .= ' Значение этой величины у групп — от '.$this->plain((float) $row['lowest']).' до '.$this->plain((float) $row['highest']).'.';
        }

        return [$fact];
    }

    /**
     * Условие из разобранных токенов без лишних пробелов у скобок и запятых: sum(revenue) > 1000, а не sum ( revenue ) > 1000.
     */
    private static function readable(string $condition): string
    {
        return (string) preg_replace(['/(\w) \( /u', '/ \)/', '/ ,/'], ['$1(', ')', ','], $condition);
    }

    private function plain(float $value): string
    {
        return number_format($value, floor($value) === $value ? 0 : 2, ',', ' ');
    }

    /**
     * Пустое соединение: у каждой стороны по отдельности строки есть, а по ключу они не сходятся — вероятнее всего, ключ записан по-разному.
     * Если строки после соединения есть, пустой результат вызван чем-то другим, и пояснение не даём.
     *
     * @return list<string>
     */
    private function joinFacts(ValidatedSql $sql, ?AccessScope $scope): array
    {
        $from = SqlClauses::fromClause($sql->sql);

        if ($from === null || count($sql->joinSources) < 2) {
            return [];
        }

        $where = SqlClauses::whereText($sql->sql);

        try {
            if ($this->count('SELECT count() AS rows_count FROM '.$from.($where === null ? '' : ' WHERE '.$where), $scope) !== 0) {
                return [];
            }

            $sides = [];

            foreach ($sql->joinSources as $source) {
                $own = JoinCheck::ownConditions($sql, $source) ?? [];
                $filter = $own === [] ? '' : ' WHERE '.implode(' AND ', array_map(static fn (string $text): string => '('.$text.')', $own));
                $rows = $this->count('SELECT count() AS rows_count FROM '.$source['text'].$filter, $scope);
                $key = $source['keys'][0] ?? null;

                $sides[] = [
                    'label' => $this->sideLabel($source),
                    'rows' => $rows,
                    'key' => $key,
                    'examples' => $rows > 0 && $key !== null ? $this->keyExamples($source['text'], $key, $filter, $scope) : [],
                ];
            }
        } catch (UnsafeSqlException|SqlExecutionException) {
            return [];
        }

        $empty = array_values(array_filter($sides, static fn (array $side): bool => ($side['rows'] ?? 0) === 0));

        if ($empty !== []) {
            return array_map(static fn (array $side): string => 'Источник «'.$side['label'].'» сам по себе не даёт строк при этих отборах, поэтому соединение пустое.', $empty);
        }

        $facts = ['Каждая сторона соединения даёт строки по отдельности ('.implode('; ', array_map(static fn (array $side): string => $side['label'].': '.$side['rows'], $sides)).'), но по ключу они не пересекаются: вероятно, ключ записан по-разному.'];

        foreach ($sides as $side) {
            if ($side['examples'] !== []) {
                $facts[] = 'Примеры ключа «'.$side['key'].'» у «'.$side['label'].'»: '.implode(', ', $side['examples']).'.';
            }
        }

        return $facts;
    }

    /**
     * @param  array{text: string, alias: string}  $source
     */
    private function sideLabel(array $source): string
    {
        return in_array($source['text'], $this->catalog->viewNames(), true) ? $this->catalog->viewTitle($source['text']) : 'подзапрос '.$source['alias'];
    }

    /**
     * @return list<string>
     */
    private function keyExamples(string $source, string $key, string $filter, ?AccessScope $scope): array
    {
        $rows = $this->executor->run($this->validator->validate("SELECT {$key} AS key_value FROM {$source}{$filter} GROUP BY key_value ORDER BY key_value LIMIT 3"), $scope)->rows;

        return array_values(array_map(static fn (array $row): string => '«'.(string) ($row['key_value'] ?? '').'»', $rows));
    }

    private function count(string $sql, ?AccessScope $scope): int
    {
        return (int) ($this->executor->run($this->validator->validate($sql), $scope)->rows[0]['rows_count'] ?? 0);
    }

    /**
     * Что в данных есть вместо искомого: окно дат либо ближайшие значения колонки. Только для простого условия
     * «колонка оператор значение»; сложные выражения остаются без пояснения, чтобы не угадывать.
     *
     * @param  list<string>  $prior  условия, которые вместе с отобранными строками ещё что-то давали
     * @return list<string>
     */
    private function explain(string $view, string $condition, array $prior, ?AccessScope $scope): array
    {
        if (preg_match('/^([a-z_][a-z0-9_]*) (=|!=|<>|>=|<=|>|<|LIKE|ILIKE|IN|BETWEEN) (.+)$/is', $condition, $parts) !== 1
            || ! in_array($parts[1], $this->catalog->columnsOf($view), true)) {
            return [];
        }

        [, $column, , $operand] = $parts;
        $where = $prior === [] ? '' : ' WHERE '.implode(' AND ', array_map(static fn (string $item): string => '('.$item.')', $prior));

        try {
            if ($column === 'date' || str_ends_with($column, '_date')) {
                return $this->dateFact($view, $column, $where, $scope);
            }

            return $this->valueFact($view, $column, trim($operand), $where, $scope);
        } catch (UnsafeSqlException|SqlExecutionException) {
            return [];
        }
    }

    /**
     * @return list<string>
     */
    private function dateFact(string $view, string $column, string $where, ?AccessScope $scope): array
    {
        $row = $this->executor->run($this->validator->validate("SELECT min({$column}) AS first_day, max({$column}) AS last_day FROM {$view}{$where}"), $scope)->rows[0] ?? [];

        if (! isset($row['first_day'], $row['last_day']) || $row['last_day'] === '1970-01-01') {
            return [];
        }

        return [sprintf(
            'В доступных данных записи по этому условию есть за период с %s по %s; запрошенные даты вне этого периода или попадают в пропуск.',
            date('d.m.Y', (int) strtotime((string) $row['first_day'])),
            date('d.m.Y', (int) strtotime((string) $row['last_day'])),
        )];
    }

    /**
     * @return list<string>
     */
    private function valueFact(string $view, string $column, string $operand, string $where, ?AccessScope $scope): array
    {
        $result = $this->executor->run($this->validator->validate(
            "SELECT {$column} AS found_value, count() AS found_rows FROM {$view}{$where} GROUP BY found_value ORDER BY found_rows DESC LIMIT 1000",
        ), $scope);

        $values = [];

        foreach ($result->rows as $row) {
            if (array_key_exists('found_value', $row) && $row['found_value'] !== null && $row['found_value'] !== '') {
                $values[] = (string) $row['found_value'];
            }
        }

        if ($values === []) {
            return [];
        }

        $wanted = trim(str_replace('%', '', (string) preg_replace('/^[(]?\s*\'|\'\s*[)]?$/u', '', $operand)), " '()");

        if ($wanted === '') {
            return [];
        }

        if (is_numeric($wanted) && count(array_filter($values, 'is_numeric')) === count($values)) {
            $numbers = array_map('floatval', $values);
            sort($numbers);
            usort($numbers, static fn (float $left, float $right): int => abs($left - (float) $wanted) <=> abs($right - (float) $wanted));
            $near = array_slice($numbers, 0, 3);
            sort($near);

            return [sprintf(
                'Значения %s = %s в данных нет. Есть значения от %s до %s; ближайшие: %s.',
                $column,
                $wanted,
                $this->number(min($numbers)),
                $this->number(max($numbers)),
                implode(', ', array_map($this->number(...), $near)),
            )];
        }

        $needle = mb_strtolower($wanted);
        $similar = array_values(array_filter($values, static fn (string $value): bool => str_contains(mb_strtolower($value), $needle) || str_contains($needle, mb_strtolower($value))));

        if ($similar === []) {
            $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $needle) ?: [], static fn (string $word): bool => mb_strlen($word) >= 4);
            $similar = array_values(array_filter($values, static function (string $value) use ($words, $needle): bool {
                $lower = mb_strtolower($value);

                foreach ($words as $word) {
                    if (str_contains($lower, mb_substr($word, 0, max(4, mb_strlen($word) - 2)))) {
                        return true;
                    }
                }

                return levenshtein(mb_substr($lower, 0, 60), mb_substr($needle, 0, 60)) <= 3;
            }));
        }

        return [$similar === []
            ? sprintf('Значения «%s» в колонке %s в данных нет, и похожих значений не найдено.', $wanted, $column)
            : sprintf('Значения «%s» в колонке %s в данных нет. Похожие значения: %s.', $wanted, $column, implode('; ', array_slice($similar, 0, 5)))];
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * Делим только верхний уровень AND. Внутри скобок сохраняем условие целиком.
     *
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private function conditions(array $tokens): array
    {
        $depth = 0;
        $between = false;
        $parts = [];
        $current = [];
        foreach ($tokens as $token) {
            $word = strtolower($token);
            if ($depth === 0) {
                if (in_array($word, ['group', 'order', 'having', 'qualify', 'limit'], true)) {
                    break;
                }
                if ($word === 'or') {
                    return [];
                }
                if ($word === 'between') {
                    $between = true;
                } elseif ($word === 'and') {
                    if (! $between) {
                        $parts[] = implode(' ', $current);
                        $current = [];

                        continue;
                    }
                    $between = false;
                }
            }
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            $current[] = $token;
        }
        $parts[] = implode(' ', $current);

        return count($parts) <= 8 && ! in_array('', $parts, true) ? $parts : [];
    }
}

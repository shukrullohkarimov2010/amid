<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Safety;

use App\Services\Data\ReadOnlyQueryGuard;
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
        'max', 'maxIf', 'any', 'anyLast', 'argMax', 'argMin', 'argMaxIf', 'argMinIf', 'median', 'quantile', 'quantileExact', 'stddevPop', 'corr',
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

    public function __construct(private readonly SemanticCatalog $catalog, private readonly ReadOnlyQueryGuard $guard) {}

    public function validate(string $sql): ValidatedSql
    {
        $tokens = SqlTokens::split($sql);
        if (! $this->guard->isReadOnly($sql)) {
            throw new UnsafeSqlException('Разрешён только запрос чтения без настроек и внешних источников.');
        }
        $columns = [];
        $limit = max(1, min(1000, (int) config('sqlchat.row_limit')));
        $cte = null;
        if (strtolower($tokens[0]) === 'with') {
            if (! config('sqlchat.allow_with') || strtolower($tokens[2] ?? '') !== 'as' || ($tokens[3] ?? '') !== '(') {
                throw new UnsafeSqlException('Используй один SELECT без WITH.');
            }
            $name = $this->alias($tokens[1]);
            $end = $this->closing($tokens, 3);
            $cte = [$name => $this->select(array_slice($tokens, 4, $end - 4), $columns)];
            $prefix = array_splice($tokens, 0, $end + 1);
        }

        $this->select($tokens, $columns, $cte ?? []);
        $last = count($tokens) - 1;
        if (strtolower($tokens[$last - 1] ?? '') === 'limit') {
            $limit = min($limit, (int) $tokens[$last]);
            $tokens[$last] = (string) $limit;
        } else {
            $tokens[] = 'LIMIT';
            $tokens[] = (string) $limit;
        }

        return new ValidatedSql(implode(' ', [...($prefix ?? []), ...$tokens]), array_keys($columns), $columns, $limit);
    }

    /**
     * Один источник на SELECT. Вложенный запрос проверяется отдельно, наружу видны только его выходные поля.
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
        $level = 0;
        $group = [];
        $aggregateQuantity = false;
        $insideGroup = false;
        $aggregates = [];
        for ($i = 1; $i < count($tokens); $i++) {
            $word = $words[$i];
            if ($word === '(' && ($words[$i + 1] ?? '') === 'select') {
                $end = $this->closing($tokens, $i);
                $fields = $this->select(array_slice($tokens, $i + 1, $end - $i - 1), $columns, $cte);
                $skip[$i] = $end;
                if ($from === $i - 1) {
                    $derived = $fields;
                }
                $i = $end;

                continue;
            }
            if ($word === '(') {
                $level++;
                $aggregates[$level] = in_array($words[$i - 1], ['sum', 'sumif', 'sumornull', 'avg', 'avgif'], true);
            }
            if ($word === ')') {
                unset($aggregates[$level--]);
            }
            if (in_array($word, ['quantity', 'quantity_real', 'available_real', 'reserved', 'daily_sales'], true) && in_array(true, $aggregates, true)) {
                $aggregateQuantity = true;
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
            if ($word === 'as' && $from === null) {
                $aliases[] = $this->alias($tokens[$i + 1] ?? '');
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
        if ($aggregateQuantity && ! in_array('unit', $group, true)) {
            throw new UnsafeSqlException('Не смешивай кг и штуки. Используй GROUP BY unit или раздельные колонки _pcs и _kg.');
        }
        $source = $tokens[($from ?? -2) + 1] ?? '';
        $base = in_array($source, $this->catalog->viewNames(), true);
        if ($base) {
            $available = $this->catalog->columnsOf($source);
            $columns[$source] ??= [];
        } else {
            $available = $derived ?? $cte[$source] ?? throw new UnsafeSqlException('FROM допускает только представление каталога или проверенный подзапрос.');
        }
        $after = ($skip[$from + 1] ?? ($from + 1)) + 1;
        if (isset($words[$after]) && ! in_array($words[$after], ['where', 'group', 'having', 'order', 'qualify', 'limit'], true)) {
            throw new UnsafeSqlException('Используй один источник без JOIN и псевдонима таблицы.');
        }

        $output = $aliases;
        for ($i = 1; $i < count($tokens); $i++) {
            if (isset($skip[$i])) {
                $i = $skip[$i];

                continue;
            }
            if ($i === $from || $i === $from + 1) {
                continue;
            }
            $token = $tokens[$i];
            $word = $words[$i];
            $next = $tokens[$i + 1] ?? '';
            if ($word === 'in' && $next !== '(') {
                throw new UnsafeSqlException('После IN нужен список или подзапрос в скобках.');
            }
            if ($word === '*' && $i === 1) {
                $output = [...$output, ...$available];
                if ($base) {
                    $columns[$source] = $available;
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
            if (in_array($token, $available, true)) {
                if ($base && ! in_array($token, $columns[$source], true)) {
                    $columns[$source][] = $token;
                }
                if ($i < $from && in_array($words[$i - 1], ['select', 'distinct', ','], true) && in_array(strtolower($next), [',', 'from'], true)) {
                    $output[] = $token;
                }
            } elseif (! in_array($token, $aliases, true)) {
                throw new UnsafeSqlException("Неизвестное поле {$token}. Доступны: ".implode(', ', $available));
            }
        }

        return array_unique($output);
    }

    private function alias(string $name): string
    {
        if (! preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,62}$/D', $name)
            || in_array(strtolower($name), [...self::WORDS, ...$this->catalog->viewNames(), 'select', 'from', 'join', 'union', 'with', 'array', 'prewhere', 'final', 'sample', 'global', 'except', 'intersect'], true)) {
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

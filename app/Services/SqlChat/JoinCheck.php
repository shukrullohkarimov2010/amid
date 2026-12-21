<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;

/**
 * Контрольная сверка соединения: не размножило ли оно строки.
 *
 * Валидатор не пускает соединение «многие-ко-многим», но ключ справочника может оказаться не уникальным в самих данных (два товара
 * с одним артикулом, два магазина с одним номером). Тогда сумма «много»-стороны после соединения вырастет. Код считает два числа при тех
 * же отборах: строки соединения и строки стороны «много» без соединения. Строк после соединения больше — суммы неверны, ответ как есть
 * отдавать нельзя. Проверка применяется там, где рост строк возможен только от размножения: сторона «много» стоит первой в FROM
 * либо все соединения внутренние. Любой сбой проверки — «не размножено»: решение принимает сам запрос, а не его проверка.
 */
final class JoinCheck
{
    public function __construct(
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    /**
     * @return array{joined: int, base: int, source: string}|null строки до и после соединения, если они размножились
     */
    public function multiplication(ValidatedSql $validated, ?AccessScope $scope): ?array
    {
        if ($validated->joins === 0 || $validated->joinSources === []) {
            return null;
        }

        $many = array_values(array_filter($validated->joinSources, static fn (array $source): bool => $source['many']));

        if (count($many) !== 1) {
            return null;
        }

        $source = $many[0];
        $allInner = array_filter($validated->joinSources, static fn (array $item): bool => ($item['type'] ?? 'first') === 'left') === [];

        if (! $allInner && ($validated->joinSources[0]['alias'] ?? null) !== $source['alias']) {
            return null;
        }

        $from = SqlClauses::fromClause($validated->sql);
        $own = self::ownConditions($validated, $source);

        if ($from === null || $own === null) {
            return null;
        }

        $where = SqlClauses::whereText($validated->sql);

        try {
            $joined = $this->count('SELECT count() AS rows_count FROM '.$from.($where === null ? '' : ' WHERE '.$where), $scope);
            $base = $this->count('SELECT count() AS rows_count FROM '.$source['text'].($own === [] ? '' : ' WHERE '.implode(' AND ', array_map(static fn (string $text): string => '('.$text.')', $own))), $scope);
        } catch (\Throwable) {
            return null;
        }

        return $joined !== null && $base !== null && $joined > $base ? ['joined' => $joined, 'base' => $base, 'source' => $source['alias']] : null;
    }

    /**
     * Отборы WHERE, которые относятся только к одному источнику соединения (с псевдонимом источника вычеркнутым). null — WHERE не разобрать.
     *
     * @param  array{alias: string, cols: list<string>}  $source
     * @return list<string>|null
     */
    public static function ownConditions(ValidatedSql $validated, array $source): ?array
    {
        $parsed = SqlClauses::parse($validated->sql);

        if ($parsed === null || ! $parsed['splittable']) {
            return null;
        }

        $others = array_values(array_filter($validated->joinSources, static fn (array $item): bool => $item['alias'] !== $source['alias']));
        $own = [];

        foreach ($parsed['conditions'] as $condition) {
            $stripped = self::ownCondition($condition['text'], $source, $others);

            if ($stripped !== null) {
                $own[] = $stripped;
            }
        }

        return $own;
    }

    private function count(string $sql, ?AccessScope $scope): ?int
    {
        $row = $this->executor->run($this->validator->validate($sql), $scope)->rows[0] ?? null;

        return is_numeric($row['rows_count'] ?? null) ? (int) $row['rows_count'] : null;
    }

    /**
     * Условие, которое относится только к стороне «много» (с псевдонимом стороны вычеркнутым), иначе null.
     *
     * @param  array{alias: string, cols: list<string>}  $source
     * @param  list<array{alias: string, cols: list<string>}>  $others
     */
    private static function ownCondition(string $condition, array $source, array $others): ?string
    {
        $tokens = explode(' ', $condition);
        $touched = false;
        $result = [];

        foreach ($tokens as $token) {
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\.([A-Za-z_][A-Za-z0-9_]*)$/', $token, $match) === 1) {
                if ($match[1] !== $source['alias']) {
                    return null;
                }

                $touched = true;
                $result[] = $match[2];

                continue;
            }

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $token) === 1) {
                $inOthers = array_filter($others, static fn (array $other): bool => in_array($token, $other['cols'], true)) !== [];

                if ($inOthers) {
                    return null;
                }

                $touched = $touched || in_array($token, $source['cols'], true);
            }

            $result[] = $token;
        }

        return $touched ? implode(' ', $result) : null;
    }
}

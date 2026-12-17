<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Поставщики-«семейства»: «Таджеро Микс», «Таджеро Нестле», «Таджеро ЕЖК» — в учёте это отдельные контрагенты,
 * а для хозяина сети — один поставщик «Таджеро».
 *
 * В рейтинге семейство, разбитое на четырнадцать строк, прячется: «Таджеро Микс» стоял седьмым, хотя все «Таджеро» вместе
 * закупили больше любого одиночного поставщика. Поэтому строки с одинаковым первым словом названия сводятся в одну,
 * а состав группы остаётся рядом, чтобы читатель видел, из чего сложена сумма.
 *
 * Группой считается первое слово, которое стоит в начале не менее двух названий. Организационные формы («ООО», «ЧП»)
 * и слова из config('chat.supplier_groups.not_a_group') группу не образуют: за ними стоят не связанные между собой компании.
 */
final class SupplierGroups
{
    /**
     * Свернуть строки результата по группам.
     *
     * Складываются только показатели, перечисленные в $additiveAliases; вызывающий отвечает за то, чтобы это были суммы,
     * а не средние и не счётчики уникальных.
     *
     * @param  list<array<string, mixed>>  $rows  строки запроса с разрезом «поставщик» (ключи — псевдонимы колонок)
     * @param  list<string>  $additiveAliases
     * @return array{rows: list<array<string, mixed>>, groups: array<string, array{word: string, members: list<array<string, mixed>>}>}
     */
    public function fold(array $rows, string $dimensionAlias, array $additiveAliases, string $orderAlias, string $direction, ?string $onlyGroup = null): array
    {
        $buckets = [];

        foreach ($rows as $row) {
            $name = trim((string) ($row[$dimensionAlias] ?? ''));
            $word = $this->groupWord($name);
            $group = $word !== null && ($onlyGroup === null || mb_strtolower($word) === mb_strtolower($onlyGroup));
            $key = $group ? 'g:'.mb_strtolower($word) : 'n:'.$name;
            $buckets[$key][] = $row;
        }

        $folded = [];
        $groups = [];
        foreach ($buckets as $members) {
            if (count($members) === 1) {
                $folded[] = $members[0];

                continue;
            }

            usort($members, fn (array $a, array $b): int => $this->compare($a, $b, $orderAlias, 'desc', $dimensionAlias));

            $word = (string) $this->groupWord(trim((string) ($members[0][$dimensionAlias] ?? '')));
            $label = sprintf('%s (%d %s)', $word, count($members), self::plural(count($members)));

            $row = [$dimensionAlias => $label];

            foreach (array_keys($members[0]) as $alias) {
                if ($alias === $dimensionAlias) {
                    continue;
                }

                $row[$alias] = in_array($alias, $additiveAliases, true)
                    ? array_sum(array_map(static fn (array $member): float => (float) ($member[$alias] ?? 0), $members))
                    : ($members[0][$alias] ?? null);
            }

            $folded[] = $row;
            $groups[$label] = [
                'word' => $word,
                'members' => $members,
            ];
        }

        usort($folded, fn (array $a, array $b): int => $this->compare($a, $b, $orderAlias, $direction, $dimensionAlias));

        return ['rows' => $folded, 'groups' => $groups];
    }

    /**
     * Первое слово названия, если оно может назвать группу; иначе null.
     */
    public function groupWord(string $name): ?string
    {
        $first = preg_split('/\s+/u', trim($name))[0] ?? '';
        $word = (string) preg_replace('/^[\p{P}\s]+|[\p{P}\s]+$/u', '', $first);

        if (mb_strlen($word) < 3 || preg_match('/\p{L}/u', $word) !== 1) {
            return null;
        }

        $excluded = array_map(
            static fn (mixed $item): string => mb_strtolower((string) $item),
            (array) config('chat.supplier_groups.not_a_group', []),
        );

        return in_array(mb_strtolower($word), $excluded, true) ? null : $word;
    }

    /**
     * «поставщик» с нужным окончанием.
     */
    public static function plural(int $count): string
    {
        $tail = $count % 100;

        if ($tail >= 11 && $tail <= 19) {
            return 'поставщиков';
        }

        return match ($count % 10) {
            1 => 'поставщик',
            2, 3, 4 => 'поставщика',
            default => 'поставщиков',
        };
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function compare(array $a, array $b, string $orderAlias, string $direction, string $dimensionAlias): int
    {
        $left = $a[$orderAlias] ?? null;
        $right = $b[$orderAlias] ?? null;

        // Строки без значения — в конец при любом порядке: так же, как NULLS LAST в запросе.
        if (($left === null) !== ($right === null)) {
            return $left === null ? 1 : -1;
        }

        $byValue = $direction === 'asc'
            ? (float) $left <=> (float) $right
            : (float) $right <=> (float) $left;

        return $byValue !== 0 ? $byValue : strcmp((string) ($a[$dimensionAlias] ?? ''), (string) ($b[$dimensionAlias] ?? ''));
    }
}

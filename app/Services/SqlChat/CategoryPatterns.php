<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Analytics\SqlEscaper;

/**
 * Отбор категорий по куску названия (`match`, `LIKE`, `position`).
 *
 * Названия категорий слова группы не повторяют: шаблон «фрукт|овощ» берёт газировку «Ягодно-фруктовые газированные»
 * и овощерезки, а бананы и помидоры пропускает. Модель при этом каждый раз придумывает шаблон заново, и один и тот же
 * вопрос даёт разные числа. Здесь такие условия достаются из SQL, чтобы приложение посмотрело, что под них попало.
 */
final class CategoryPatterns
{
    private const COLUMN = '(?:lower(?:UTF8)?\s*\(\s*)?(?:\b\w+\.)?\bcategory\b(?:\s*\))?';

    private const LITERAL = "'(?<literal>(?:[^'\\\\]|\\\\.)*)'";

    /**
     * @return list<array{negated: bool, condition: string, literal: string}> condition — условие без отрицания и без псевдонима таблицы
     */
    public static function in(string $sql): array
    {
        $found = [];
        $forms = [
            '/(?<not>\bNOT\s+)?(?<condition>\b(?:match|multiSearchAny|position(?:CaseInsensitive)?(?:UTF8)?)\s*\(\s*'.self::COLUMN.'\s*,\s*\[?\s*'.self::LITERAL.'(?:\s*,\s*'."'(?:[^'\\\\]|\\\\.)*'".')*\s*\]?\s*\))(?<zero>\s*=\s*0)?/iu',
            '/(?<condition>'.self::COLUMN.'\s+(?<not>NOT\s+)?I?LIKE\s+'.self::LITERAL.')/iu',
        ];

        foreach ($forms as $form) {
            preg_match_all($form, $sql, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $negated = trim($match['not'] ?? '') !== '' || trim($match['zero'] ?? '') !== '';
                $condition = (string) preg_replace(['/\b\w+\.(?=category\b)/i', '/\bNOT\s+(?=I?LIKE\b)/i'], '', $match['condition']);
                $found[] = ['negated' => $negated, 'condition' => $condition, 'literal' => $match['literal']];
            }
        }

        return $found;
    }

    /**
     * Группа, склеенная моделью из нескольких корней: «фрукт|овощ|зелень» или два положительных шаблона сразу.
     *
     * @param  list<array{negated: bool, condition: string, literal: string}>  $patterns
     */
    public static function isHomeMadeGroup(array $patterns): bool
    {
        $positive = array_values(array_filter($patterns, static fn (array $pattern): bool => ! $pattern['negated']));

        if (count(array_unique(array_column($positive, 'literal'))) >= 2) {
            return true;
        }

        foreach ($positive as $pattern) {
            if (str_contains($pattern['literal'], '|') || preg_match('/^\s*multiSearchAny\s*\([^\]]*,\s*\[[^\]]*,/iu', $pattern['condition']) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Запрос категорий, попавших под эти шаблоны; null — положительных шаблонов нет.
     * По продажам — крупнейшие по выручке первыми; без продаж в запросе — по справочнику товаров, по числу позиций.
     *
     * @param  list<array{negated: bool, condition: string, literal: string}>  $patterns
     * @param  array{start: string, end: string}|null  $period
     */
    public static function probe(array $patterns, ?array $period, int $limit, bool $sales = true): ?string
    {
        $positive = array_column(array_filter($patterns, static fn (array $pattern): bool => ! $pattern['negated']), 'condition');

        if ($positive === []) {
            return null;
        }

        $where = ['('.implode(' OR ', array_unique($positive)).')'];

        foreach (array_filter($patterns, static fn (array $pattern): bool => $pattern['negated']) as $pattern) {
            $where[] = 'NOT ('.$pattern['condition'].')';
        }

        if ($sales && $period !== null) {
            $where[] = 'date >= '.SqlEscaper::literal($period['start']).' AND date <= '.SqlEscaper::literal($period['end']);
        }

        [$weight, $view] = $sales ? ['sum(revenue)', 'sales'] : ['count()', 'products'];

        return 'SELECT category, '.$weight.' AS category_weight FROM '.$view.' WHERE '.implode(' AND ', $where)
            .' GROUP BY category ORDER BY category_weight DESC LIMIT '.$limit;
    }
}

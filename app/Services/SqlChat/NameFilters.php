<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

/**
 * Заземление отборов по названиям.
 *
 * Условие вроде `positionCaseInsensitiveUTF8(product_name, 'карт') > 0` допустимо, только если слово подтверждено:
 * это кандидат из справочников (`EntityHints`) либо целое слово самого вопроса. Обрезок слова вопроса («карт» из «картам»),
 * слово формы («банка», «упаковка», «штука») и общее слово («товар», «продажи») подстрокой в названии не ищутся:
 * такой отбор молча меняет вопрос (карты — это не «Картон», банка — не часть названия товара).
 *
 * Равенство целому значению (`category = '…'`, `store = '…'`) здесь не проверяется: неверное значение вернёт пустой результат,
 * и диагностика назовёт похожие. Отрицания («кроме молока») тоже не трогаются.
 */
final class NameFilters
{
    /** Колонки, по названию в которых модель любит искать подстроку. */
    private const NAME_COLUMNS = ['product_name', 'category', 'store', 'from_store', 'to_store', 'supplier', 'supplier_family'];

    /** Основы слов формы и общих слов: сами они название товара не называют. */
    private const NOT_NAMES = [
        'банк', 'бутыл', 'упаков', 'пачк', 'штук', 'шт', 'коробк', 'литр', 'единиц', 'бренд', 'марк', 'товар', 'продукт', 'продукц',
        'позици', 'наименован', 'размер', 'фасовк', 'магазин', 'склад', 'цена', 'цены', 'стоим', 'стоит', 'выручк', 'продаж', 'продан',
        'остат', 'чек', 'сколько', 'какой', 'какие', 'покажи', 'все', 'каждый', 'вид', 'тип', 'разн',
    ];

    /**
     * Слово формы или общее слово: названием товара, поставщика или категории оно не бывает.
     */
    public static function isNotName(string $word): bool
    {
        foreach (self::NOT_NAMES as $stem) {
            if ($word === $stem || str_starts_with($word, $stem)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Основа русского слова: без падежного окончания (по-русски «Молочной радости» и «Молочная радость» имеют общие основы).
     */
    public static function stem(string $word): string
    {
        $word = str_replace('ё', 'е', mb_strtolower($word));
        $endings = ['ами', 'ями', 'ого', 'его', 'ому', 'ему', 'ыми', 'ими', 'ой', 'ей', 'ом', 'ем', 'ам', 'ям', 'ах', 'ях', 'ую', 'юю', 'ая', 'яя', 'ое', 'ее', 'ые', 'ие', 'ый', 'ий', 'ов', 'ев', 'ы', 'и', 'а', 'я', 'о', 'е', 'у', 'ю', 'ь'];

        foreach ($endings as $ending) {
            if (str_ends_with($word, $ending) && mb_strlen($word) - mb_strlen($ending) >= 4) {
                return mb_substr($word, 0, mb_strlen($word) - mb_strlen($ending));
            }
        }

        return $word;
    }

    /**
     * Что не так с отборами по названиям.
     *
     * Вид слова: `form` — слово формы или общее, `cut` — обрезок слова вопроса, `stem` — основа слова вопроса достаточной длины,
     * `foreign` — слова нет ни в вопросе, ни среди кандидатов. Плохими считаются `form` и `cut`; остальное — слабые слова
     * (их снимает перезапуск пустого результата).
     *
     * @param  list<string>  $candidates  слова и названия-кандидаты из справочников
     * @return list<array{index: int, condition: string, column: string, bad: list<array{word: string, kind: string}>, weak: list<string>, foreign: list<string>, strong: list<string>}>
     */
    public static function assess(string $sql, string $question, array $candidates): array
    {
        $parsed = SqlClauses::parse($sql);

        if ($parsed === null || ! $parsed['splittable']) {
            return [];
        }

        $questionWords = self::words($question);
        $candidateWords = [];

        foreach ($candidates as $candidate) {
            foreach (self::words($candidate) as $word) {
                $candidateWords[$word] = true;
            }
        }

        $found = [];

        foreach ($parsed['conditions'] as $index => $condition) {
            $column = self::nameColumnIn($condition['text']);

            if ($column === null || self::isNegated($condition['text']) || self::isEquality($condition['text'])) {
                continue;
            }

            $kinds = [];

            foreach (self::literalWords($condition['text']) as $word) {
                $kinds[$word] = self::kindOf($word, $questionWords, array_map('strval', array_keys($candidateWords)));
            }

            $found[] = ['index' => $index, 'condition' => $condition['text'], 'column' => $column, 'kinds' => $kinds];
        }

        $hasContent = false;

        foreach ($found as $finding) {
            foreach ($finding['kinds'] as $kind) {
                $hasContent = $hasContent || in_array($kind, ['strong', 'stem'], true);
            }
        }

        $result = [];

        foreach ($found as $finding) {
            $bad = [];
            $weak = [];
            $foreign = [];
            $strong = [];

            foreach ($finding['kinds'] as $word => $kind) {
                if ($kind === 'cut' || ($kind === 'form' && $hasContent)) {
                    $bad[] = ['word' => (string) $word, 'kind' => $kind];
                } elseif (in_array($kind, ['stem', 'foreign'], true)) {
                    $weak[] = (string) $word;
                    $foreign = $kind === 'foreign' ? [...$foreign, (string) $word] : $foreign;
                } else {
                    $strong[] = (string) $word;
                }
            }

            if ($bad !== [] || $weak !== []) {
                $result[] = ['index' => $finding['index'], 'condition' => $finding['condition'], 'column' => $finding['column'], 'bad' => $bad, 'weak' => $weak, 'foreign' => $foreign, 'strong' => $strong];
            }
        }

        return $result;
    }

    /**
     * Условия WHERE, которые ищут подстроку в названии товара или категории (position…, LIKE, match), без отрицаний.
     *
     * @return list<string> тексты условий
     */
    public static function substringConditions(string $sql): array
    {
        $parsed = SqlClauses::parse($sql);

        if ($parsed === null) {
            return [];
        }

        $found = [];

        foreach ($parsed['conditions'] as $condition) {
            $column = self::nameColumnIn($condition['text']);

            if (in_array($column, ['product_name', 'category'], true) && ! self::isNegated($condition['text']) && ! self::isEquality($condition['text'])) {
                $found[] = $condition['text'];
            }
        }

        return $found;
    }

    /**
     * Слова вопроса и кандидатов: строчные, «ё» → «е», без коротких.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($text));
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);

        return array_values(array_unique(array_filter($matches[0], static fn (string $word): bool => mb_strlen($word) >= 2)));
    }

    /**
     * Целое название в вопросе с учётом падежей. Сохраняем порядок, повторы и короткие части имени.
     */
    public static function mentionsFullName(string $question, string $name): bool
    {
        $normalize = static function (string $text): string {
            preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);

            return implode(' ', array_map(self::stem(...), $matches[0]));
        };
        $needle = $normalize($name);

        return $needle !== '' && str_contains(' '.$normalize($question).' ', ' '.$needle.' ');
    }

    /**
     * @param  list<string>  $questionWords
     * @param  list<string>  $candidates
     */
    private static function kindOf(string $word, array $questionWords, array $candidates): string
    {
        $length = mb_strlen($word);

        foreach ($candidates as $candidate) {
            $related = $candidate === $word
                || ($length >= 4 && mb_strlen($candidate) >= 4 && (str_starts_with($candidate, $word) || str_starts_with($word, $candidate)));

            if ($related) {
                return 'strong';
            }
        }

        foreach (self::NOT_NAMES as $stem) {
            if ($word === $stem || str_starts_with($word, $stem)) {
                return 'form';
            }
        }

        $kind = 'foreign';

        foreach ($questionWords as $questionWord) {
            if ($questionWord === $word) {
                return 'strong';
            }

            $common = self::commonPrefix($word, $questionWord);
            $shorter = min($length, mb_strlen($questionWord));

            if (str_starts_with($questionWord, $word) && $length < 5) {
                $kind = 'cut';
            } elseif ($common >= 5 && $common >= $shorter - 2) {
                $kind = $kind === 'cut' ? 'cut' : 'stem';
            }
        }

        return $kind;
    }

    private static function commonPrefix(string $first, string $second): int
    {
        $max = min(mb_strlen($first), mb_strlen($second));

        for ($i = 0; $i < $max; $i++) {
            if (mb_substr($first, $i, 1) !== mb_substr($second, $i, 1)) {
                return $i;
            }
        }

        return $max;
    }

    private static function nameColumnIn(string $condition): ?string
    {
        foreach (self::NAME_COLUMNS as $column) {
            if (preg_match('/(?<![A-Za-z0-9_])'.$column.'(?![A-Za-z0-9_])/', $condition) === 1) {
                return $column;
            }
        }

        return null;
    }

    private static function isNegated(string $condition): bool
    {
        return preg_match('/(?<![A-Za-z_])not(?![A-Za-z_])|!=|<>|=\s*0\s*$/i', $condition) === 1;
    }

    /**
     * Равенство или список значений (`= 'x'`, `IN ('a', 'b')`): значение целиком, а не подстрока.
     */
    private static function isEquality(string $condition): bool
    {
        return preg_match('/^\s*\(?\s*(?:lower\w*\s*\(\s*)?[a-z_]+\s*\)?\s*(?:=|in)\s/i', $condition) === 1;
    }

    /**
     * Слова из строковых литералов условия (шаблоны LIKE и регулярные выражения очищены от служебных знаков).
     *
     * @return list<string>
     */
    private static function literalWords(string $condition): array
    {
        preg_match_all("/'((?:[^'\\\\]|''|\\\\.)*)'/u", $condition, $literals);
        $words = [];

        foreach ($literals[1] as $literal) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $literal) === 1) {
                continue;
            }

            $clean = (string) preg_replace(['/\\\\[a-zA-Z]\\{?[A-Za-z]*\\}?/', '/\(\?[a-z]+\)/i', '/\[[^\]]*\]/', '/[%_^$|().*+?\\\\]/'], ' ', $literal);

            foreach (self::words($clean) as $word) {
                if (mb_strlen($word) >= 3 && preg_match('/\d/', $word) !== 1) {
                    $words[$word] = $word;
                }
            }
        }

        return array_values($words);
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Написания одного слова в другом алфавите.
 *
 * Бренд в справочнике записан то латиницей, то кириллицей: вопрос про «Ramis»
 * не находил «Гель для стирки Рамис 3л», хотя это тот же товар, и ответ
 * выходил про другой — единственный, где бренд записан латиницей.
 *
 * Перевод буквами неоднозначен («c» — «к» или «с», «е» — «e» или «э»), поэтому
 * возвращается несколько вариантов, а не один. Их число ограничено: каждый
 * вариант — ещё одна ветка в запросе к витрине.
 */
final class Transliteration
{
    /**
     * Сколько написаний возвращается сверх исходного.
     */
    private const MAX_VARIANTS = 4;

    /**
     * С какой длины слово переводится. Короткие слова («сок», «tea»)
     * при переводе совпадают с чужими и ничего не уточняют.
     */
    private const MIN_LENGTH = 4;

    /**
     * Латиница → кириллица. Сочетания идут раньше одиночных букв.
     *
     * @var array<string, list<string>>
     */
    private const LATIN_TO_CYRILLIC = [
        'sch' => ['щ'], 'sh' => ['ш'], 'ch' => ['ч'], 'zh' => ['ж'], 'kh' => ['х'], 'ts' => ['ц'],
        'ya' => ['я'], 'yu' => ['ю'], 'ph' => ['ф'], 'ck' => ['к'],
        'a' => ['а'], 'b' => ['б'], 'c' => ['к', 'с'], 'd' => ['д'], 'e' => ['е', 'э'], 'f' => ['ф'],
        'g' => ['г'], 'h' => ['х'], 'i' => ['и'], 'j' => ['ж'], 'k' => ['к'], 'l' => ['л'],
        'm' => ['м'], 'n' => ['н'], 'o' => ['о'], 'p' => ['п'], 'q' => ['к'], 'r' => ['р'],
        's' => ['с'], 't' => ['т'], 'u' => ['у'], 'v' => ['в'], 'w' => ['в'], 'x' => ['кс'],
        'y' => ['и', 'й'], 'z' => ['з'],
    ];

    /**
     * Кириллица → латиница.
     *
     * @var array<string, list<string>>
     */
    private const CYRILLIC_TO_LATIN = [
        'а' => ['a'], 'б' => ['b'], 'в' => ['v'], 'г' => ['g'], 'д' => ['d'], 'е' => ['e'], 'ё' => ['e'],
        'ж' => ['zh'], 'з' => ['z'], 'и' => ['i', 'y'], 'й' => ['y', 'i'], 'к' => ['k', 'c'], 'л' => ['l'],
        'м' => ['m'], 'н' => ['n'], 'о' => ['o'], 'п' => ['p'], 'р' => ['r'], 'с' => ['s', 'c'],
        'т' => ['t'], 'у' => ['u'], 'ф' => ['f'], 'х' => ['h', 'kh'], 'ц' => ['ts', 'c'], 'ч' => ['ch'],
        'ш' => ['sh'], 'щ' => ['sch'], 'ъ' => [''], 'ы' => ['y', 'i'], 'ь' => [''], 'э' => ['e'],
        'ю' => ['yu', 'u'], 'я' => ['ya', 'a'],
    ];

    /**
     * Написания слова в другом алфавите, без самого слова.
     *
     * Слово из букв одного алфавита переводится в другой; смешанное, с цифрами
     * и короткое — нет: перевод такого был бы выдумкой.
     *
     * @return list<string>
     */
    public static function variants(string $word): array
    {
        $word = mb_strtolower(trim($word));

        if (mb_strlen($word) < self::MIN_LENGTH) {
            return [];
        }

        if (preg_match('/^[a-z]+$/', $word) === 1) {
            return self::expand($word, self::LATIN_TO_CYRILLIC, 3);
        }

        if (preg_match('/^[а-яё]+$/u', $word) === 1) {
            return self::expand($word, self::CYRILLIC_TO_LATIN, 3);
        }

        return [];
    }

    /**
     * @param  array<string, list<string>>  $map
     * @param  int  $longest  самое длинное сочетание в таблице
     * @return list<string>
     */
    private static function expand(string $word, array $map, int $longest): array
    {
        $letters = mb_str_split($word);
        $variants = [''];

        for ($i = 0, $count = count($letters); $i < $count;) {
            $options = null;
            $consumed = 1;

            for ($length = min($longest, $count - $i); $length >= 1; $length--) {
                $chunk = implode('', array_slice($letters, $i, $length));

                if (isset($map[$chunk])) {
                    $options = $map[$chunk];
                    $consumed = $length;

                    break;
                }
            }

            if ($options === null) {
                return [];
            }

            $next = [];

            foreach ($variants as $prefix) {
                foreach ($options as $option) {
                    $next[] = $prefix.$option;
                }
            }

            // Первые варианты — самые вероятные: таблица перечисляет написания по убыванию частоты.
            $variants = array_slice($next, 0, self::MAX_VARIANTS);
            $i += $consumed;
        }

        return array_values(array_filter(
            array_unique($variants),
            static fn (string $variant): bool => $variant !== $word && $variant !== '',
        ));
    }
}

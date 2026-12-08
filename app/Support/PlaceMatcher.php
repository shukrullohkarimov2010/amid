<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Узнаёт в вопросе название города, формата или магазина — с учётом падежа.
 *
 * Каждое слово названия должно найтись среди слов вопроса как начало слова
 * основы плюс падежное окончание: «Москва» узнаётся в «в Москве», «Химки» —
 * в «в Химках», «Нижний Новгород» — в «в Нижнем Новгороде». «Москвич» и
 * «уфимский» названием города не считаются: их окончания в перечне нет.
 */
final class PlaceMatcher
{
    /**
     * Окончания, которыми слово названия может изменяться по падежам и числам.
     *
     * Перечень закрытый: «москв» + «ич» — это москвич, а не Москва, и «уф» +
     * «имский» — не Уфа. Предел по длине такого различия не давал.
     */
    private const ENDINGS = '/^(?:|а|у|ы|е|о|и|ю|я|ь|ой|ою|ей|ью|ом|ем|ём|им|ым|ам|ям|ах|ях|ов|ев|ами|ями|ыми|ими|ий|ый|ие|ые|ых|их|ого|его|ому|ему|ая|яя|ую|юю|ое|ее)$/u';

    /**
     * Слова текста.
     *
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        return preg_split('/[^\p{L}\d]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Позиция в вопросе, с которой начинается упоминание названия, или null.
     *
     * @param  list<string>  $tokens
     */
    public static function find(array $tokens, string $name): ?int
    {
        $parts = self::tokens($name);

        if ($parts === []) {
            return null;
        }

        $first = null;

        foreach ($parts as $part) {
            $stem = self::stem($part);
            $at = null;

            foreach ($tokens as $index => $token) {
                $same = mb_strlen($part) <= 2
                    ? $token === $part
                    : str_starts_with($token, $stem) && preg_match(self::ENDINGS, mb_substr($token, mb_strlen($stem))) === 1;

                if ($same) {
                    $at = $index;

                    break;
                }
            }

            if ($at === null) {
                return null;
            }

            $first = $first === null ? $at : min($first, $at);
        }

        return $first;
    }

    /**
     * Упомянуто ли название в вопросе.
     *
     * @param  list<string>  $tokens
     */
    public static function mentions(array $tokens, string $name): bool
    {
        return self::find($tokens, $name) !== null;
    }

    private static function stem(string $word): string
    {
        $length = mb_strlen($word);

        if ($length >= 5 && preg_match('/(ий|ый|ой)$/u', $word) === 1) {
            return mb_substr($word, 0, $length - 2);
        }

        if ($length >= 3 && preg_match('/[аяыиеуюоьй]$/u', $word) === 1) {
            return mb_substr($word, 0, $length - 1);
        }

        return $word;
    }
}

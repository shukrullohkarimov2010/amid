<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * Язык вопроса без обращения к модели: русский, таджикский или английский.
 *
 * Решают алфавит и служебные слова. Латиница с английскими словами — английский; кириллица с буквами ғ ӣ қ ӯ ҳ ҷ,
 * которых в русском нет, — таджикский; таджикские слова без этих букв («чанд аст») считаются по словарю признаков
 * (`language_markers` в `lang/<язык>/lexicon.php`). Всё остальное — русский: сомнение решается в пользу русского, как и
 * было, а название товара латиницей внутри русского вопроса языка не меняет.
 *
 * Ответ идёт на языке вопроса (`AgentService`), а разбор понимает слова всех трёх языков сразу (`QuestionLexicon`).
 */
final class LanguageDetector
{
    public const RUSSIAN = 'ru';

    public const TAJIK = 'tg';

    public const ENGLISH = 'en';

    /** Буквы таджикского алфавита, которых нет в русском. */
    private const TAJIK_LETTERS = '/[ғӣқӯҳҷ]/u';

    /**
     * Язык текста: `ru`, `tg` или `en`.
     */
    public function detect(string $text): string
    {
        $lower = mb_strtolower($text);

        if (preg_match(self::TAJIK_LETTERS, $lower) === 1) {
            return self::TAJIK;
        }

        $words = preg_split('/[^\p{L}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return self::RUSSIAN;
        }

        $cyrillic = $latin = 0;

        foreach ($words as $word) {
            if (preg_match('/^[a-z]+$/u', $word) === 1) {
                $latin++;
            } elseif (preg_match('/\p{Cyrillic}/u', $word) === 1) {
                $cyrillic++;
            }
        }

        $markers = QuestionLexicon::languageMarkers();

        if ($latin > 0 && $latin >= $cyrillic) {
            // Латиница: английский, если есть его служебные слова. Одно название товара («KOLA») языка не задаёт.
            return $this->hits($words, $markers[self::ENGLISH] ?? [], true) >= (count($words) > 2 ? 2 : 1) && $cyrillic === 0
                ? self::ENGLISH
                : self::RUSSIAN;
        }

        // Кириллица без особых букв: таджикский, если его слов больше, чем признаков русского, и их не меньше двух.
        $tajik = $this->hits($words, $markers[self::TAJIK] ?? [], false);

        return $tajik >= 2 && $tajik * 2 >= $cyrillic ? self::TAJIK : self::RUSSIAN;
    }

    /**
     * Сколько слов вопроса — признаки языка.
     *
     * @param  list<string>  $words
     * @param  list<string>  $markers
     */
    private function hits(array $words, array $markers, bool $latinOnly): int
    {
        $single = array_flip(array_filter($markers, static fn (string $marker): bool => ! str_contains($marker, ' ')));
        $count = 0;

        foreach ($words as $word) {
            if (isset($single[$word]) && (! $latinOnly || preg_match('/^[a-z]+$/', $word) === 1)) {
                $count++;
            }
        }

        return $count;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Support\EditDistance;

/**
 * Словарь понимания вопросов: сокращения, разговорные формы показателей, служебные слова.
 *
 * Все слова лежат в данных (`lang/<язык>/lexicon.php`), а не в логике: правило «слово без совпадения в каталоге
 * не становится фильтром» и подстановка «ср.чек → средний чек» одинаковы для любого языка, меняется только файл.
 * Файлы всех языков объединяются: вопрос может смешивать языки.
 */
final class QuestionLexicon
{
    /** @var array<string, mixed>|null */
    private static ?array $loaded = null;

    /**
     * Фраза в каноническом виде и список сделанных замен.
     *
     * Названия в кавычках не трогаются. Замена идемпотентна: канонические формы сами под правила не подпадают.
     *
     * @return array{text: string, replacements: list<array{from: string, to: string}>}
     */
    public static function expand(string $question): array
    {
        $replacements = [];
        $parts = preg_split('/(«[^»]*»|"[^"]*")/u', $question, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$question];
        $lower = mb_strtolower($question);

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                continue;
            }

            foreach (self::phrases() as $rule) {
                // Правило, которому мешает названный в вопросе предмет («остатки в деньгах» — не выручка), не применяется.
                if (isset($rule['unless']) && preg_match('/'.$rule['unless'].'/iu', $lower) === 1) {
                    continue;
                }

                $part = (string) preg_replace_callback(
                    '/'.$rule['pattern'].'/iu',
                    static function (array $match) use ($rule, &$replacements): string {
                        $to = $rule['to'];

                        foreach ($match as $i => $group) {
                            if ($i > 0) {
                                $to = str_replace('$'.$i, $group, $to);
                            }
                        }

                        // Перевод слов другого языка в слова разбора («revenue» → «выручка») — не исправление опечатки: он молчит.
                        if (! ($rule['silent'] ?? false) && mb_strtolower($match[0]) !== mb_strtolower($to)) {
                            $replacements[] = ['from' => $match[0], 'to' => $to];
                        }

                        return $to;
                    },
                    $part,
                );
            }

            $parts[$index] = self::withMeasureTyposFixed($part, $replacements);
        }

        return ['text' => implode('', $parts), 'replacements' => $replacements];
    }

    /**
     * Служебное ли слово: оно не называет товар, и фильтром по названию товара ему не быть.
     *
     * @param  string  $kind  ключ группы в словаре: `service`, `presentation`
     */
    public static function isServiceWord(string $word, string $kind = 'service'): bool
    {
        $word = mb_strtolower(str_replace('ё', 'е', $word));

        foreach (self::group($kind) as $stem) {
            if ($word === $stem || (str_ends_with($stem, '*') && str_starts_with($word, rtrim($stem, '*')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Вопрос без слов «отдельно», «по отдельности», «раздельно»: они просят не склеивать результаты и не называют разрез.
     *
     * Без этого «отдельно» читалось как начало слова «отдел», и вопрос «выручка по магазинам отдельно за октябрь и за
     * ноябрь» терял разрез по магазинам, получая взамен разрез по категориям. Несколько периодов разбирает планировщик
     * независимо от этих слов.
     */
    public static function withoutSeparatelyWords(string $question): string
    {
        $words = array_map(static fn (string $word): string => preg_quote($word, '/'), self::group('separately'));

        if ($words === []) {
            return $question;
        }

        $pattern = '/(?<![\p{L}\d])(?:по\s+)?(?:'.implode('|', $words).')(?![\p{L}\d])/iu';

        if (preg_match($pattern, $question) !== 1) {
            return $question;
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace($pattern, ' ', $question)));
    }

    /**
     * Какое понятие называет слово в исключении: `returns` для «возвратов» и так далее; null, если слово не из словаря.
     */
    public static function conceptOf(string $word): ?string
    {
        $word = mb_strtolower(str_replace('ё', 'е', $word));

        foreach (self::data()['concepts'] as $concept => $stems) {
            foreach ($stems as $stem) {
                $stem = str_replace('ё', 'е', $stem);

                if ($word === $stem || (str_ends_with($stem, '*') && str_starts_with($word, rtrim($stem, '*')))) {
                    return (string) $concept;
                }
            }
        }

        return null;
    }

    /**
     * Показатель с модификатором («чистая выручка», «выручка нетто»), которого в данных нет.
     *
     * Правила лежат в данных (`modified_measures` в `lang/<язык>/lexicon.php`), код только применяет их. Названия в
     * кавычках не трогаются.
     *
     * @return array{label: string, nearest: string, fact: string, language: string}|null
     */
    public static function modifiedMeasureIn(string $question): ?array
    {
        $text = (string) preg_replace('/(«[^»]*»|"[^"]*")/u', ' ', $question);

        foreach (self::data()['modified_measures'] as $rule) {
            if (preg_match('/'.$rule['pattern'].'/iu', $text, $match) !== 1) {
                continue;
            }

            $label = mb_strtolower(trim($match[0]));

            return ['label' => $label, 'nearest' => $rule['nearest'], 'fact' => sprintf($rule['fact'], $label), 'language' => $rule['language'] ?? 'ru'];
        }

        return null;
    }

    /**
     * Слова-признаки языков: язык → слова (`language_markers` в `lang/<язык>/lexicon.php`).
     *
     * @return array<string, list<string>>
     */
    public static function languageMarkers(): array
    {
        return self::data()['language_markers'];
    }

    /**
     * Группа слов словаря: `service`, `presentation`, `exclusion` и другие списки.
     *
     * @return list<string>
     */
    public static function group(string $kind): array
    {
        return self::data()['groups'][$kind] ?? [];
    }

    /**
     * Правила сдвига периода в продолжении диалога (`period_shifts` в `lang/<язык>/lexicon.php`).
     *
     * @return list<array{pattern: string, mode: string, n?: string, unit?: string}>
     */
    public static function periodShifts(): array
    {
        return self::data()['period_shifts'];
    }

    /**
     * Слова просьбы выбрать язык ответа («отвечай по-английски»): глаголы, предлоги, названия языков, вежливые слова.
     * Склеены из словарей всех языков; названия языков — по коду языка, на который они указывают (`ru`, `en`, `tg`, `auto`).
     *
     * @return array{verbs: list<string>, prepositions: list<string>, fillers: list<string>, names: array<string, list<string>>}
     */
    public static function languageChoice(): array
    {
        return self::data()['language_choice'];
    }

    /**
     * Язык, на котором записана фраза в группе словаря: `en`, `tg` или `ru`. Нужен там, где язык не определить по самой
     * реплике: «hello» и «салом» — одно слово, признаков языка в нём нет, зато фраза записана в словаре своего языка.
     * null — фразы нет ни в одном словаре.
     */
    public static function languageOfPhrase(string $kind, string $phrase): ?string
    {
        return self::data()['group_languages'][$kind][$phrase] ?? null;
    }

    /**
     * Сбросить прочитанный словарь (для тестов).
     */
    public static function reset(): void
    {
        self::$loaded = null;
    }

    /**
     * @return list<array{pattern: string, to: string, unless?: string}>
     */
    private static function phrases(): array
    {
        return self::data()['phrases'];
    }

    /**
     * @param  list<array{from: string, to: string}>  $replacements
     */
    private static function withMeasureTyposFixed(string $text, array &$replacements): string
    {
        $forms = [];
        $canonicalOf = [];

        foreach (self::data()['measure_words'] as $canonical => $variants) {
            foreach ($variants as $variant) {
                $forms[$variant] = true;
                $canonicalOf[$variant] = $canonical;
            }
        }

        $real = array_flip(self::data()['real_words']);

        return (string) preg_replace_callback(
            '/(?<![\p{L}\d\-])[а-яё]{6,}(?![\p{L}\d\-])/iu',
            static function (array $match) use ($forms, $canonicalOf, $real, &$replacements): string {
                $word = mb_strtolower($match[0]);

                if (isset($forms[$word]) || isset($real[$word])) {
                    return $match[0];
                }

                $candidates = [];

                foreach ($forms as $form => $_) {
                    $form = (string) $form;

                    if (mb_substr($form, 0, 1) !== mb_substr($word, 0, 1) || abs(mb_strlen($form) - mb_strlen($word)) > 1) {
                        continue;
                    }

                    if (EditDistance::between($word, $form) === 1) {
                        $candidates[$canonicalOf[$form]][] = $form;
                    }
                }

                if (count($candidates) !== 1) {
                    return $match[0];
                }

                $canonical = array_key_first($candidates);
                $replacements[] = ['from' => $match[0], 'to' => $canonical];

                return $canonical;
            },
            $text,
        );
    }

    /**
     * Словарь всех языков, объединённый.
     *
     * @return array{phrases: list<array{pattern: string, to: string, unless?: string, silent?: bool}>, measure_words: array<string, list<string>>, real_words: list<string>, groups: array<string, list<string>>, concepts: array<string, list<string>>, modified_measures: list<array{pattern: string, nearest: string, fact: string, language?: string}>, language_markers: array<string, list<string>>, group_languages: array<string, array<string, string>>, period_shifts: list<array{pattern: string, mode: string, n?: string, unit?: string}>, language_choice: array{verbs: list<string>, prepositions: list<string>, fillers: list<string>, names: array<string, list<string>>}}
     */
    private static function data(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $merged = ['phrases' => [], 'measure_words' => [], 'real_words' => [], 'groups' => [], 'concepts' => [], 'modified_measures' => [], 'language_markers' => [], 'group_languages' => [], 'period_shifts' => [], 'language_choice' => ['verbs' => [], 'prepositions' => [], 'fillers' => [], 'names' => []]];

        foreach (glob(lang_path('*/lexicon.php')) ?: [] as $file) {
            $lexicon = require $file;

            if (! is_array($lexicon)) {
                continue;
            }

            $merged['phrases'] = [...$merged['phrases'], ...($lexicon['phrases'] ?? [])];
            $merged['real_words'] = [...$merged['real_words'], ...($lexicon['real_words'] ?? [])];
            $merged['period_shifts'] = [...$merged['period_shifts'], ...(array) ($lexicon['period_shifts'] ?? [])];

            $choice = (array) ($lexicon['language_choice'] ?? []);

            foreach (['verbs', 'prepositions', 'fillers'] as $part) {
                $merged['language_choice'][$part] = [...$merged['language_choice'][$part], ...(array) ($choice[$part] ?? [])];
            }

            foreach ((array) ($choice['names'] ?? []) as $code => $names) {
                $merged['language_choice']['names'][$code] = [...($merged['language_choice']['names'][$code] ?? []), ...$names];
            }

            foreach ((array) ($lexicon['language_markers'] ?? []) as $language => $words) {
                $merged['language_markers'][$language] = [...($merged['language_markers'][$language] ?? []), ...$words];
            }
            $merged['modified_measures'] = [...$merged['modified_measures'], ...array_map(
                static fn (array $rule): array => ['language' => basename(dirname($file))] + $rule,
                (array) ($lexicon['modified_measures'] ?? []),
            )];

            foreach (($lexicon['measure_words'] ?? []) as $canonical => $variants) {
                $merged['measure_words'][$canonical] = [...($merged['measure_words'][$canonical] ?? []), ...$variants];
            }

            foreach (($lexicon['groups'] ?? []) as $kind => $words) {
                $merged['groups'][$kind] = [...($merged['groups'][$kind] ?? []), ...$words];

                foreach ($words as $word) {
                    $merged['group_languages'][$kind][$word] ??= basename(dirname($file));
                }
            }

            foreach (($lexicon['concepts'] ?? []) as $concept => $stems) {
                $merged['concepts'][$concept] = [...($merged['concepts'][$concept] ?? []), ...$stems];
            }
        }

        return self::$loaded = $merged;
    }
}

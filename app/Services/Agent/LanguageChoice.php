<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * Явный выбор языка ответа: «отвечай по-английски», «на таджикском», «answer in Russian», «ба забони русӣ ҷавоб деҳ».
 *
 * Выбор сильнее определения языка по вопросу и держится до конца разговора: пока человек не назвал другой язык
 * или не попросил «отвечай на языке вопроса» (`auto`). Слова просьбы — в `lang/<язык>/lexicon.php` (`language_choice`):
 * глаголы, предлоги, названия языков. Здесь только сборка из них одного выражения.
 *
 * Просьба принимается трёх видов, чтобы обычный вопрос с названием языка («название на русском») её не вызвал:
 *  - глагол, затем предлог и название языка («отвечай по-английски», «reply in Tajik»);
 *  - предлог и название языка, затем глагол («на английском отвечай», «ба забони русӣ ҷавоб деҳ»);
 *  - реплика целиком из предлога и названия языка («по-английски», «in English please»).
 *
 * Просьба вырезается из вопроса: остаток — сам вопрос, который идёт в разбор. Пустой остаток — реплика была только
 * просьбой, и ей отвечает короткое подтверждение без обращения к данным.
 */
final class LanguageChoice
{
    /** Вернуться к языку вопроса. */
    public const AUTO = 'auto';

    /** Коды, которые принимает ответ. */
    public const LANGUAGES = [LanguageDetector::RUSSIAN, LanguageDetector::TAJIK, LanguageDetector::ENGLISH];

    /** Знаки между просьбой и вопросом, которые остаются после вырезания. */
    private const EDGE = '/^[\s,;:.!?\-—–«»"\'()]+|[\s,;:\-—–«»"\'()]+$/u';

    /** Сколько знаков допустимо между глаголом и названием языка. */
    private const GAP = 30;

    /**
     * Найти просьбу в реплике.
     *
     * @return array{language: string, rest: string, only: bool}|null язык (`ru`, `tg`, `en` или `auto`), реплика без просьбы,
     *                                                                была ли реплика одной просьбой; null — просьбы нет
     */
    public static function in(string $text): ?array
    {
        $vocabulary = QuestionLexicon::languageChoice();

        if ($vocabulary['verbs'] === [] || $vocabulary['prepositions'] === [] || $vocabulary['names'] === []) {
            return null;
        }

        $verb = '(?<![\p{L}])(?:'.implode('|', $vocabulary['verbs']).')';
        $preposition = '(?<![\p{L}])(?:'.implode('|', $vocabulary['prepositions']).')';
        $fillers = $vocabulary['fillers'] === [] ? '' : '(?:[\s,]+(?:'.implode('|', $vocabulary['fillers']).')(?![\p{L}]))*';
        $lead = $vocabulary['fillers'] === [] ? '' : '(?:(?<![\p{L}])(?:'.implode('|', $vocabulary['fillers']).')[\s,]+)*';
        $name = '(?:'.implode('|', array_map(
            static fn (string $code, array $words): string => '(?<n_'.$code.'>'.implode('|', $words).')',
            array_keys($vocabulary['names']),
            array_values($vocabulary['names']),
        )).')(?![\p{L}])';

        $patterns = [
            '/'.$lead.$verb.'[^.!?\n:;]{0,'.self::GAP.'}?'.$preposition.$name.$fillers.'/iu',
            '/'.$lead.$preposition.$name.$fillers.'[^.!?\n:;]{0,'.self::GAP.'}?'.$verb.'\p{L}*(?:[\s,]+(?:'.implode('|', $vocabulary['fillers'] ?: ['-']).')(?![\p{L}]))*/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                return self::result($text, $match, $vocabulary);
            }
        }

        $bare = '/^[\s,.!?\-—–]*'.$lead.$preposition.$name.$fillers.'[\s,.!?\-—–]*$/iu';

        if (preg_match($bare, $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            return self::result($text, $match, $vocabulary);
        }

        return null;
    }

    /**
     * Язык, названный в ответ допустимым: `ru`, `tg`, `en`; всё остальное — null.
     */
    public static function valid(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::LANGUAGES, true) ? $value : null;
    }

    /**
     * @param  array<int|string, array{0: string, 1: int}>  $match
     * @param  array{names: array<string, list<string>>}  $vocabulary
     * @return array{language: string, rest: string, only: bool}
     */
    private static function result(string $text, array $match, array $vocabulary): array
    {
        $language = self::AUTO;

        foreach (array_keys($vocabulary['names']) as $code) {
            if (isset($match['n_'.$code]) && $match['n_'.$code][0] !== '') {
                $language = $code;

                break;
            }
        }

        $rest = substr($text, 0, $match[0][1]).' '.substr($text, $match[0][1] + strlen($match[0][0]));
        $rest = trim((string) preg_replace(self::EDGE, '', (string) preg_replace('/\s+/u', ' ', $rest)));

        return [
            'language' => $language,
            'rest' => $rest,
            'only' => preg_match('/[\p{L}\p{N}]/u', $rest) !== 1,
        ];
    }
}

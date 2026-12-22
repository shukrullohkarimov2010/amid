<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;

/**
 * Отвечает ли текст на заданный вопрос с первого предложения, и просит ли вопрос совета.
 *
 * Проверяется только то, что код может проверить без догадок: вступление «что посчитано» и отсутствие числа или
 * названия там, где спросили «сколько», «какой» или «кто».
 */
final class TopicCheck
{
    private const PREAMBLE = '(?:Считаю|Посчита(?:л|ла|но)|Сравниваю|Сравнил|Показываю|Разбираю|Взял|Беру|Для расчёта|Результат запроса)(?![\p{L}])';

    /** Вопрос о проблеме или о действиях: к ответу уместен короткий совет. */
    public static function wantsAdvice(string $question): bool
    {
        return preg_match('/что\s+делать|что\s+предпринять|как\s+(?:повыс|подня|увелич|улучш|сократ|уменьш|снизить|избежать|продать|распродать)|посовет|рекоменд|стоит\s+ли|почему|упал|упали|паден|снизил|просел|нехват|не\s+хватает|закончил|заканчива|лежат|залежал|без\s+продаж|неликвид|списани|списывают|убыт/iu', $question) === 1;
    }

    public static function withoutPreamble(string $text): string
    {
        $rest = $text;

        // Вступление снимается, только если после него остаётся другой текст.
        while (preg_match('/^\s*'.self::PREAMBLE.'[^\n]*?(?:[.!?](?=\s+[\p{Lu}«*])|\n)\s*(?=\S)/u', $rest, $match) === 1) {
            $rest = substr($rest, strlen($match[0]));
        }

        return $rest;
    }

    /**
     * @param  array<string, ColumnMeaning>  $meanings
     */
    public static function answers(string $question, string $text, SqlResult $result, array $meanings): bool
    {
        $first = trim((string) (preg_split('/(?<=[.!?])\s+(?=[\p{Lu}«*])|\n/u', trim($text), 2)[0] ?? ''));

        if (preg_match('/^'.self::PREAMBLE.'/u', $first) === 1) {
            return false;
        }

        $question = mb_strtolower($question);
        $hasNumber = preg_match('/\d/', $first) === 1;
        $lower = str_replace('ё', 'е', mb_strtolower($first));
        $denies = preg_match('/(?<![\p{L}])(?:нет|не было|не прода|ни одн|нисколько|никто|ничего)/u', $lower) === 1;

        if (preg_match('/сколько|на какую сумму|какая сумма/u', $question) === 1) {
            return $hasNumber || $denies;
        }

        if (preg_match('/что делать/u', $question) === 1 || preg_match('/(?<![\p{L}])(?:как(?:ой|ая|ие|ое|ую|их|им)|кто|что|где)(?![\p{L}])/u', $question) !== 1) {
            return true;
        }

        return $hasNumber || $denies || self::namesARow($lower, $result, $meanings);
    }

    /**
     * @param  array<string, ColumnMeaning>  $meanings
     */
    private static function namesARow(string $sentence, SqlResult $result, array $meanings): bool
    {
        $labels = array_keys(array_filter($meanings, static fn (ColumnMeaning $meaning): bool => $meaning->kind === ColumnMeaning::LABEL));

        if ($labels === [] || $result->rows === []) {
            return true;
        }

        foreach (array_slice($result->rows, 0, 20) as $row) {
            foreach ($labels as $label) {
                $value = str_replace('ё', 'е', mb_strtolower((string) ($row[$label] ?? '')));

                foreach (preg_split('/[^\p{L}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                    $length = mb_strlen($token);

                    if ($length >= 3 && str_contains($sentence, mb_substr($token, 0, max(3, $length - 2)))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}

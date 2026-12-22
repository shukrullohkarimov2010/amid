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

    /**
     * Утверждение текста, которого таблица не подтверждает; null — не найдено. Текст замечания уходит модели.
     *
     * @param  array<string, ColumnMeaning>  $meanings
     */
    public static function contradiction(string $question, string $text, SqlResult $result, array $meanings): ?string
    {
        return self::falseTrend($text, $result, $meanings) ?? self::wrongLeader($question, $text, $result, $meanings);
    }

    /**
     * «Растёт от месяца к месяцу», когда значения идут не в одну сторону.
     *
     * @param  array<string, ColumnMeaning>  $meanings
     */
    private static function falseTrend(string $text, SqlResult $result, array $meanings): ?string
    {
        $verb = '(?:раст[её]т|растут|росл\p{L}+|(?<![\p{L}])рос(?![\p{L}])|увеличива\p{L}+|снижа\p{L}+|пада\p{L}+|уменьша\p{L}+)';
        $everyPeriod = '(?:от\s+(?:месяца|недели|дня)|из\s+(?:месяца|недели)|кажд(?:ый|ую)\s+(?:месяц|неделю|день)|по\s+(?:месяцам|неделям|дням)(?!\s+недели))';
        $claim = '/'.$verb.'(?:\s+\p{L}+)?\s+'.$everyPeriod.'|'.$everyPeriod.'(?:\s+\p{L}+)?\s+'.$verb.'|(?:стабильн|постоянн|неуклонн)\p{L}*\s+(?:раст|увелич|сниж|пада|уменьш)/iu';

        if (preg_match($claim, $text, $match) !== 1 || count($result->rows) < 3) {
            return null;
        }

        $date = array_key_first(array_filter($meanings, static fn (ColumnMeaning $meaning): bool => $meaning->kind === ColumnMeaning::DATE));
        $measure = array_key_first(array_filter($meanings, static fn (ColumnMeaning $meaning): bool => in_array($meaning->kind, [ColumnMeaning::MONEY, ColumnMeaning::QUANTITY, ColumnMeaning::COUNT, ColumnMeaning::NUMBER], true)));

        if ($measure === null) {
            return null;
        }

        $rows = $result->rows;

        if ($date !== null) {
            usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a[$date] ?? ''), (string) ($b[$date] ?? '')));
        }

        $values = array_map('floatval', array_column($rows, $measure));
        $ordered = $values;
        preg_match('/раст|росл|(?<![\p{L}])рос(?![\p{L}])|увелич/iu', $match[0]) === 1 ? sort($ordered) : rsort($ordered);

        return $values === $ordered ? null
            : 'Значения в таблице идут не в одну сторону: не пиши, что показатель растёт или падает от периода к периоду; назови, где он больше и где меньше.';
    }

    /**
     * Спросили «что сильнее всего», а первым названо не то, что стоит первым в отсортированной таблице.
     *
     * @param  array<string, ColumnMeaning>  $meanings
     */
    private static function wrongLeader(string $question, string $text, SqlResult $result, array $meanings): ?string
    {
        if (preg_match('/(?:сильнее|больше|чаще|меньше|реже|хуже|лучше|дольше)\s+всего|(?<![\p{L}])сам(?:ый|ая|ое|ые)(?![\p{L}])/iu', $question) !== 1 || count($result->rows) < 3
            || array_filter($meanings, static fn (ColumnMeaning $meaning): bool => $meaning->kind === ColumnMeaning::DATE) !== []) {
            return null;
        }

        $label = array_key_first(array_filter($meanings, static fn (ColumnMeaning $meaning): bool => $meaning->kind === ColumnMeaning::LABEL));

        if ($label === null || ! self::isRanked($result, $meanings)) {
            return null;
        }

        $first = trim((string) (preg_split('/(?<=[.!?])\s+(?=[\p{Lu}«*])|\n/u', trim($text), 2)[0] ?? ''));
        $leader = (string) ($result->rows[0][$label] ?? '');

        if ($leader === '' || self::namesARow(str_replace('ё', 'е', mb_strtolower($first)), new SqlResult($result->columns, $result->types, [$result->rows[0]], $result->seconds, $result->truncated), [$label => $meanings[$label]])) {
            return null;
        }

        return "Таблица отсортирована по тому, о чём спросили, и первой в ней стоит «{$leader}»: начни ответ с этой строки.";
    }

    /**
     * @param  array<string, ColumnMeaning>  $meanings
     */
    private static function isRanked(SqlResult $result, array $meanings): bool
    {
        foreach ($meanings as $name => $meaning) {
            if (! $meaning->isNumeric()) {
                continue;
            }

            $values = array_map('floatval', array_column($result->rows, $name));
            $ascending = $values;
            sort($ascending);

            if (count(array_unique($values)) > 1 && ($values === $ascending || $values === array_reverse($ascending))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Список обрезан по одному показателю, а «больше всех» сказано по другому: за пределами списка значение может быть
     * больше, и такое предложение убирается. Оговорка «среди этих …» делает его верным.
     *
     * @param  array<string, ColumnMeaning>  $meanings
     */
    public static function withoutOutsideExtremes(string $text, SqlResult $result, array $meanings): string
    {
        $others = [
            '(?:в\s+процентах|по\s+процент\p{L}*|процентн\p{L}+)' => [ColumnMeaning::PERCENT],
            '(?:в\s+штуках|по\s+количеству|по\s+числу)' => [ColumnMeaning::QUANTITY, ColumnMeaning::COUNT],
        ];
        $unsorted = array_keys(array_filter($others, static fn (array $kinds): bool => ! self::isRanked(
            $result,
            array_filter($meanings, static fn (ColumnMeaning $meaning): bool => in_array($meaning->kind, $kinds, true)),
        )));

        if ($unsorted === []) {
            return $text;
        }

        $measure = '/'.implode('|', $unsorted).'/iu';
        $extreme = '/(?:крупнее|сильнее|больше|выше|быстрее|меньше|ниже|хуже)\s+(?:всех|всего)|(?<![\p{L}])сам(?:ый|ая|ое|ые|ую|ой)(?![\p{L}])|максимальн|минимальн|наибольш|наименьш/iu';
        $bounded = '/среди|из\s+(?:них|этих|показанн|списка)|в\s+(?:этом\s+)?списке/iu';
        $lines = [];

        foreach (explode("\n", $text) as $line) {
            $sentences = preg_split('/(?<=[.!?])\s+(?=[\p{Lu}«*])/u', $line) ?: [$line];
            $kept = array_filter($sentences, static fn (string $sentence): bool => preg_match($measure, $sentence) !== 1
                || preg_match($extreme, $sentence) !== 1 || preg_match($bounded, $sentence) === 1);

            if ($kept !== [] || trim($line) === '') {
                $lines[] = implode(' ', $kept);
            }
        }

        // Заголовок советов без самих советов не остаётся.
        return trim((string) preg_replace(['/Что можно сделать:\s*$/u', '/\n{3,}/'], ['', "\n\n"], trim(implode("\n", $lines))));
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

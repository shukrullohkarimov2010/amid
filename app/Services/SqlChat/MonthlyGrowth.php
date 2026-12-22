<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;

/**
 * Спросили о росте по месяцам, а в таблице только суммы: проценты считает код.
 *
 * Модель их не считает (числа вне таблицы не принимаются), и без этой строки вопрос «какой рост» остаётся без ответа.
 * Неполный месяц с полным не сравнивается.
 */
final class MonthlyGrowth
{
    private const ASKED = '/(?<![\p{L}])(?:рост\p{L}*|прирост\p{L}*|вырос\p{L}*|раст[её]т|растут|динамик\p{L}*|изменил\p{L}*|изменени\p{L}*|сравн\p{L}*)/iu';

    private const MONTHS = [1 => 'январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

    /**
     * @param  array<string, ColumnMeaning>  $meanings
     * @param  string  $from  первый день, с которого есть данные запрошенного отрезка
     * @param  string  $to  последний полностью загруженный день запрошенного отрезка
     */
    public static function line(string $question, SqlResult $result, array $meanings, string $from, string $to, string $language): ?string
    {
        $ofKind = static fn (string ...$kinds): array => array_keys(array_filter($meanings, static fn (ColumnMeaning $meaning): bool => in_array($meaning->kind, $kinds, true)));
        $dates = $ofKind(ColumnMeaning::DATE);
        $money = $ofKind(ColumnMeaning::MONEY);
        $amounts = $ofKind(ColumnMeaning::QUANTITY, ColumnMeaning::COUNT);
        // Спросили о килограммах, штуках или чеках — проценты по ним, а не по деньгам; средний чек остаётся деньгами.
        $counted = preg_match('/средн\p{L}*\s+чек/iu', $question) !== 1
            && preg_match('/(?<![\p{L}])(?:кг|килограмм\p{L}*|штук\p{L}*|шт(?![\p{L}])|количеств\p{L}*|объ[её]м\p{L}*|литр\p{L}*|чек\p{L}*)/iu', $question) === 1;
        $measure = $counted ? ($amounts[0] ?? null) : ($money[0] ?? $amounts[0] ?? null);

        // Разрез по товарам или магазинам и готовая колонка процентов — не этот случай.
        if (preg_match(self::ASKED, $question) !== 1 || count($dates) !== 1 || $measure === null
            || $ofKind(ColumnMeaning::LABEL) !== [] || $ofKind(ColumnMeaning::PERCENT) !== []) {
            return null;
        }

        $months = [];

        foreach ($result->rows as $row) {
            $day = substr((string) ($row[$dates[0]] ?? ''), 0, 10);

            if (preg_match('/^\d{4}-\d{2}-01$/', $day) !== 1 || isset($months[$day])) {
                return null;
            }

            $months[$day] = (float) ($row[$measure] ?? 0);
        }

        ksort($months);
        $complete = array_filter($months, static fn (string $month): bool => $month >= $from && date('Y-m-t', (int) strtotime($month)) <= $to, ARRAY_FILTER_USE_KEY);

        if (count($complete) < 2) {
            return null;
        }

        $name = static fn (string $month): string => __(self::MONTHS[(int) substr($month, 5, 2)], [], $language);
        $percent = static function (float $now, float $before) use ($language): string {
            $value = round(100 * ($now - $before) / $before, 1);

            return ($value > 0 ? '+' : ($value < 0 ? '−' : '')).number_format(abs($value), 1, $language === 'en' ? '.' : ',', '').'%';
        };
        $keys = array_keys($complete);
        $steps = [];

        foreach (array_slice($keys, 1) as $index => $month) {
            $before = $keys[$index];

            // Пропущенный или неполный месяц между соседними строками: это уже не изменение за месяц.
            if ($complete[$before] <= 0 || date('Y-m-01', (int) strtotime($before.' +1 month')) !== $month) {
                continue;
            }

            $steps[] = __(':month — :percent', ['month' => $name($month), 'percent' => $percent($complete[$month], $complete[$before])], $language);
        }

        if ($steps === []) {
            return null;
        }

        $first = $keys[0];
        $last = $keys[count($keys) - 1];
        // Когда величин несколько, сказано, чьё это изменение.
        $line = count($money) + count($amounts) > 1
            ? __('Изменение «:measure» к предыдущему месяцу: :items.', ['measure' => $meanings[$measure]->title, 'items' => implode(', ', $steps)], $language)
            : __('Изменение к предыдущему месяцу: :items.', ['items' => implode(', ', $steps)], $language);

        return count($keys) < 3 || $complete[$first] <= 0 ? $line
            : $line.' '.__('За весь отрезок (:first → :last): :percent.', ['last' => $name($last), 'first' => $name($first), 'percent' => $percent($complete[$last], $complete[$first])], $language);
    }
}

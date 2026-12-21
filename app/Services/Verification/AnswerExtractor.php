<?php

declare(strict_types=1);

namespace App\Services\Verification;

final class AnswerExtractor
{
    /**
     * Единственное определение того, что в тексте считается числом.
     *
     * Раньше таких определений было два — здесь и в проверке происхождения,
     * — и они разошлись: одно перестало принимать артикул за число, второе
     * продолжало, и верные ответы блокировались по-прежнему. Дубликат снят
     * намеренно: две копии одного правила расходятся при первой же правке.
     */
    public const NUMBER_PATTERN = '/(?<![\p{L}\d.,_])(?<!\p{L}\p{Pd})(?:[$€₽]\s*)?('
        .'\d{1,3}(?:[,.\s\x{00A0}]\d{3})+[.,]\d+'   // 1 234 567.89 · 1,234.56 · 1.234,56
        .'|\d{1,3}(?:[,.\s\x{00A0}]\d{3})+'          // 1 036 081 · 1,234
        .'|\d+[.,]\d+'                                // 10368.57 · 0,5
        .'|\d+'                                       // 63
        .')(?![\d])(?:\s*(?:%|руб|€|\$|₽))?/u';

    /** @return array<string, float> */
    public function extractNumbers(string $text): array
    {
        $numbers = [];

        if (preg_match_all(self::NUMBER_PATTERN, $text, $matches) !== false) {
            foreach ($matches[1] as $match) {
                $normalized = $this->normalizeNumber($match);

                if ($normalized !== null) {
                    $numbers[$match] = $normalized;
                }
            }
        }

        return $numbers;
    }

    public function normalizeNumber(string $number): ?float
    {
        // Убираются пробелы всех видов, а не только обычный.
        //
        // Разряды в русском тексте разделяют неразрывным пробелом — его ставит
        // и редактор, и сама модель, и оформление ответа. Прежняя очистка
        // знала только ASCII-пробел, и «13 861 683,80» с неразрывным
        // превращалось в 13: проверка происхождения сравнивала с данными
        // число 13 вместо тринадцати миллионов. Верный ответ при этом
        // выглядел выдумкой, а выдуманное число — совпадающим с данными.
        $original = trim($number);
        $clean = (string) preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]/u', '', $original);

        // Разряды, разделённые пробелом, снимают двусмысленность запятой.
        //
        // Одно число не может делить разряды и пробелом, и запятой сразу:
        // если пробел в нём уже есть, запятая — десятичная, сколько бы цифр
        // за ней ни стояло. Без этого признака «81 005,917» разбиралось
        // по правилу ниже как 81 005 917 — ошибка в тысячу раз, и верный
        // ответ объявлялся выдумкой, потому что такого числа в данных нет.
        //
        // Найдено живым прогоном на рейтинге складов: остаток 81 005,917 ед.
        // превращался в 81 миллион, и ответ блокировался целиком.
        $spacedThousands = preg_match('/\d[\s\x{00A0}\x{202F}\x{2009}]\d/u', $original) === 1;

        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            if (strrpos($clean, ',') > strrpos($clean, '.')) {
                $clean = str_replace('.', '', $clean);
                $clean = str_replace(',', '.', $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }
        } elseif (str_contains($clean, ',')) {
            // Запятая — десятичный разделитель везде, кроме одного случая:
            // ровно три цифры после неё («1,234») с равным правом читаются
            // как разряды, и там сохраняется прежнее прочтение.
            //
            // Прежнее правило признавало десятичной только одну-две цифры,
            // и среднее «102 769 917,0246» из выдачи инструмента разбиралось
            // как 1 027 699 170 246 — числа, которого в данных нет. Проверка
            // происхождения блокировала верный ответ целиком: показатель
            // с четырьмя знаками приходит из витрины как есть.
            $clean = ! $spacedThousands && ! str_starts_with($clean, '0,') && preg_match('/,\d{3}$/', $clean) === 1
                ? str_replace(',', '', $clean)
                : str_replace(',', '.', $clean);
        } elseif (substr_count($clean, '.') > 1) {
            $clean = str_replace('.', '', $clean);
        }

        $value = (float) $clean;

        return is_finite($value) ? $value : null;
    }

    /**
     * Extract only the significant (business) numbers from a tool result,
     * excluding service/technical values that the LLM is not expected to
     * reproduce verbatim (dates, timestamps, limits, counts, ranks, ids).
     *
     * @param  array<string, mixed>  $result
     * @return array<string, float>
     */
    public function extractSignificantNumbers(array $result): array
    {
        $data = $result['data'] ?? $result;
        if (! is_array($data)) {
            return [];
        }

        // Keys that contain service/technical numbers — never verified.
        $ignoredKeys = [
            'total_found', 'limit', 'rank', 'id', 'sku', 'timestamp',
            'data_freshness', 'data_source', 'stale', 'success', 'message',
            'period', 'period_start', 'period_end', 'current_period',
            'comparison_period', 'date', 'created_at', 'updated_at',
            'started_at', 'completed_at', 'execution_time_ms', 'total_orders',
        ];

        $numbers = [];

        foreach ($data as $key => $value) {
            if (is_int($key) && is_array($value)) {
                // Numeric-indexed array (e.g. products list) — recurse into items
                $numbers += $this->extractSignificantNumbers($value);

                continue;
            }

            if (in_array($key, $ignoredKeys, true)) {
                continue;
            }

            if (is_array($value)) {
                $numbers += $this->extractSignificantNumbers($value);

                continue;
            }

            if (is_int($value) || is_float($value)) {
                $numbers[(string) $value] = (float) $value;
            }
        }

        return $numbers;
    }

    /** @return array<string, float> */
    public function extractCurrency(string $text, string $currency = 'USD'): array
    {
        $symbols = match ($currency) {
            'USD' => '\\$',
            'EUR' => '€',
            'RUB' => '₽|руб',
            default => preg_quote($currency, '/'),
        };
        $amounts = [];

        if (preg_match_all("/{$symbols}\\s?([0-9]{1,3}(?:[,\\s][0-9]{3})*(?:[.,][0-9]+)?)/u", $text, $matches) !== false) {
            foreach ($matches[1] as $match) {
                $normalized = $this->normalizeNumber($match);

                if ($normalized !== null) {
                    $amounts[$match] = $normalized;
                }
            }
        }

        return $amounts;
    }

    /** @return array<string, float> */
    public function extractPercentages(string $text): array
    {
        $percentages = [];

        if (preg_match_all('/([0-9]{1,3}(?:[.,][0-9]+)?)\s*%/u', $text, $matches) !== false) {
            foreach ($matches[1] as $match) {
                $normalized = $this->normalizeNumber($match);

                if ($normalized !== null) {
                    $percentages[$match] = $normalized;
                }
            }
        }

        return $percentages;
    }
}

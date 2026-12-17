<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

/**
 * Числа в тексте ответа и их сверка с эталоном.
 *
 * Ответ по-русски пишет «114 143 306,48», «114,1 млн», «15,2%»: разбор понимает пробел (в том числе неразрывный)
 * как разделитель разрядов, запятую как десятичную, суффиксы «тыс», «млн», «млрд» и допускает округление до
 * точности самой записи: «114,1 млн» подтверждает 114 143 306 с допуском в полшага последнего знака.
 */
final class NumberText
{
    private const PATTERN = '/(?<![\p{L}\d.,])(-?\d{1,3}(?:(?:,\d{3})+\.\d+|(?:,\d{3}){2,})|-?\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d+)?|-?\d+(?:[.,]\d+)?)(?!\d|[.,]\d)(?:[ \x{00A0}]?(тыс\.?|млн\.?|млрд\.?|k|m|%))?/u';

    /**
     * Числа текста: значение, допуск округления, исходная запись.
     *
     * @return list<array{value: float, tolerance: float, raw: string}>
     */
    public static function extract(string $text): array
    {
        $text = self::withoutDates($text);
        preg_match_all(self::PATTERN, $text, $matches, PREG_SET_ORDER);
        $numbers = [];

        foreach ($matches as $match) {
            $raw = $match[1];
            $normalized = str_replace(["\u{00A0}", "\u{202F}", ' '], '', $raw);
            if (str_contains($normalized, '.') || substr_count($normalized, ',') > 1) {
                $normalized = str_replace(',', '', $normalized);
            }
            $decimals = 0;

            if (preg_match('/[.,](\d+)$/', $normalized, $d) === 1) {
                $decimals = strlen($d[1]);
                $normalized = str_replace(',', '.', $normalized);
            }

            $value = (float) $normalized;
            $suffix = mb_strtolower((string) ($match[2] ?? ''));
            $scale = match (true) {
                str_starts_with($suffix, 'тыс'), $suffix === 'k' => 1_000.0,
                str_starts_with($suffix, 'млн'), $suffix === 'm' => 1_000_000.0,
                str_starts_with($suffix, 'млрд') => 1_000_000_000.0,
                default => 1.0,
            };
            $tolerance = 0.5 * (10 ** -$decimals) * $scale;
            $numbers[] = ['value' => $value * $scale, 'tolerance' => max($tolerance, 0.0051), 'raw' => $raw.($suffix !== '' ? ' '.$suffix : '')];
        }

        return $numbers;
    }

    /**
     * Подтверждает ли текст значение (с учётом округления записи и допуска оценки).
     */
    public static function contains(string $text, float $expected, float $slack = 0.0): bool
    {
        foreach (self::extract($text) as $number) {
            if (abs($number['value'] - $expected) <= $number['tolerance'] + $slack) {
                return true;
            }

            // Запись без знака тоже подтверждает: «снижение на 8,99%» подтверждает -8.99.
            if (abs(abs($number['value']) - abs($expected)) <= $number['tolerance'] + $slack) {
                return true;
            }
        }

        return false;
    }

    /**
     * Убрать даты и время: цифры дат не числа ответа.
     */
    private static function withoutDates(string $text): string
    {
        $text = (string) preg_replace('/\d{1,2}[.\/]\d{1,2}[.\/]\d{2,4}/u', ' ', $text);
        $text = (string) preg_replace('/\b\d{4}-\d{2}-\d{2}\b/u', ' ', $text);

        return (string) preg_replace('/\b\d{1,2}:\d{2}(?::\d{2})?\b/u', ' ', $text);
    }

    /**
     * Все числовые листья структуры (результат инструмента, виджет) — для сверки.
     *
     * @return list<float>
     */
    public static function leaves(mixed $value, int $limit = 20000): array
    {
        $result = [];
        self::collect($value, $result, $limit, 0);

        return $result;
    }

    /**
     * @param  list<float>  $result
     */
    private static function collect(mixed $value, array &$result, int $limit, int $depth): void
    {
        if (count($result) >= $limit || $depth > 8) {
            return;
        }

        if (is_int($value) || is_float($value)) {
            $result[] = (float) $value;

            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                self::collect($item, $result, $limit, $depth + 1);
            }
        }
    }
}

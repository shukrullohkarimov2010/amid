<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Support\NumberFormat;

/**
 * Значения результата в виде, в котором их читает человек: разряды, десятичный знак языка, даты.
 */
final class SqlValueFormat
{
    public static function display(mixed $value, ColumnMeaning $meaning, string $language): string
    {
        if ($value === null) {
            return '—';
        }

        if ($meaning->isNumeric() && is_numeric($value)) {
            $number = (float) $value;
            $decimals = match (true) {
                in_array($meaning->kind, [ColumnMeaning::MONEY, ColumnMeaning::PERCENT], true) => 2,
                abs($number - round($number)) < 0.0005 => 0,
                default => 3,
            };

            if ($decimals === 3) {
                $text = NumberFormat::number($number, 3, $language, "\u{00A0}");

                return rtrim(rtrim($text, '0'), NumberFormat::decimalSeparator($language));
            }

            return NumberFormat::number($number, $decimals, $language, "\u{00A0}");
        }

        $text = is_scalar($value) ? (string) $value : '';

        if ($meaning->kind === ColumnMeaning::DATE && preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T]00:00:00)?$/', $text, $date) === 1) {
            return NumberFormat::date($date[1], $language);
        }

        return $text;
    }

    /**
     * Дата «18 декабря 2026».
     */
    public static function humanDate(string $iso, string $language): string
    {
        $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
        $parsed = date_create($iso);

        if ($parsed === false) {
            return $iso;
        }

        return __(':day :month :year', [
            'day' => (int) $parsed->format('j'),
            'month' => __($months[(int) $parsed->format('n')], [], $language),
            'year' => $parsed->format('Y'),
        ], $language);
    }

    public static function rangeText(string $from, string $to, string $language): string
    {
        return $from === $to ? self::humanDate($from, $language) : self::humanDate($from, $language).' — '.self::humanDate($to, $language);
    }
}

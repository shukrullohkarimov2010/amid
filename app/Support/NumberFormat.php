<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Числа и даты в ответе — по языку ответа, одним местом.
 *
 * Русский: «1 234,56», дата «07.12.2026». Таджикский — те же знаки (запятая у дробной части, пробел между разрядами,
 * `д.м.г`): так принято в таджикской записи, и числа в ответах на двух языках совпадают по виду. Английский:
 * «1,234.56», дата «2026-12-07» — ISO-запись одинаково читается везде и не путает день с месяцем.
 *
 * Язык берётся из аргумента, иначе из языка приложения (`AgentService` ставит его на каждый вопрос); неизвестный язык —
 * русский. Значение не меняется: расставляются разряды и десятичный знак, ничего не округляется сверх `$decimals`.
 */
final class NumberFormat
{
    public const RUSSIAN = 'ru';

    public const TAJIK = 'tg';

    public const ENGLISH = 'en';

    /**
     * Язык вывода: переданный, иначе язык приложения; вне ru/tg/en — русский.
     */
    public static function language(?string $language = null): string
    {
        // Чистые модульные тесты живут без приложения: языка там нет, и остаётся русский.
        try {
            $language ??= app()->getLocale();
        } catch (\Throwable) {
            $language = self::RUSSIAN;
        }

        return in_array($language, [self::RUSSIAN, self::TAJIK, self::ENGLISH], true) ? $language : self::RUSSIAN;
    }

    /**
     * Число с разрядами и десятичным знаком языка.
     *
     * @param  string  $group  знак между разрядами у русского и таджикского (обычный пробел или неразрывный); у английского всегда запятая
     */
    public static function number(float|int $value, int $decimals = 2, ?string $language = null, string $group = ' '): string
    {
        return self::language($language) === self::ENGLISH
            ? number_format($value, $decimals, '.', ',')
            : number_format($value, $decimals, ',', $group);
    }

    /**
     * Десятичный знак языка: запятая или точка.
     */
    public static function decimalSeparator(?string $language = null): string
    {
        return self::language($language) === self::ENGLISH ? '.' : ',';
    }

    /**
     * Число из текста с точкой («12.5») в записи языка («12,5»); текст без числа возвращается как есть.
     */
    public static function localizedDecimal(string $text, ?string $language = null): string
    {
        return str_replace('.', self::decimalSeparator($language), $text);
    }

    /**
     * Дата `Y-m-d` в записи языка: `д.м.г` у русского и таджикского, `Y-m-d` у английского.
     */
    public static function date(string $iso, ?string $language = null): string
    {
        $day = substr($iso, 0, 10);

        return self::language($language) === self::ENGLISH ? $day : implode('.', array_reverse(explode('-', $day)));
    }

    /**
     * Сумма с валютой подключённой базы: «1 234,56 сомони» / «1,234.56 somoni»; без валюты — просто число.
     */
    public static function money(float|int $value, int $decimals = 2, ?string $language = null): string
    {
        return self::number($value, $decimals, $language).Currency::suffix(self::language($language));
    }
}

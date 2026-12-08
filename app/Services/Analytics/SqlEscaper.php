<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Exceptions\InvalidAnalyticsQueryException;

/**
 * Экранирование значений для литералов ClickHouse.
 *
 * Все значения, попадающие в SQL, обязаны проходить через этот класс.
 * Имена таблиц, колонок и показателей в SQL не экранируются, а берутся
 * из AnalyticsSchema — то есть в запрос попадают только те идентификаторы,
 * которые заранее описаны в коде.
 */
final class SqlEscaper
{
    /**
     * Экранировать строку для одинарных кавычек ClickHouse.
     *
     * ClickHouse использует экранирование обратным слэшем. Нулевой байт
     * удаляется: он не может быть частью осмысленного значения и способен
     * оборвать разбор строки на стороне сервера.
     */
    public static function string(string $value): string
    {
        return str_replace(
            ['\\', "'", "\0"],
            ['\\\\', "\\'", ''],
            $value,
        );
    }

    /**
     * Строковый литерал целиком, вместе с кавычками.
     */
    public static function literal(string $value): string
    {
        return "'".self::string($value)."'";
    }

    /**
     * Проверить и вернуть дату в формате Y-m-d.
     *
     * Дата после проверки безопасна для прямой подстановки в SQL —
     * ничего кроме цифр и дефисов в ней быть не может.
     */
    public static function date(string $value): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw InvalidAnalyticsQueryException::invalidPeriod(
                "«{$value}» не является датой в формате ГГГГ-ММ-ДД",
            );
        }

        return $value;
    }

    /**
     * Числовой литерал.
     */
    public static function number(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (! is_finite($value)) {
            throw InvalidAnalyticsQueryException::invalidFilter(
                'числовое значение должно быть конечным',
            );
        }

        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.') ?: '0';
    }
}

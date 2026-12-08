<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Значения для вставки в ClickHouse форматом TabSeparated.
 *
 * Прежняя запись собирала `INSERT ... VALUES (...)` строкой и была вдвое
 * медленнее, а главное — превращала дробные числа в текст средствами PHP,
 * у которых точность 14 знаков: `123456789.123456` доходило до витрины как
 * `123456789.12346`. Здесь число печатается так, чтобы читаться обратно без
 * потерь: обычная запись, если она возвращает то же число, иначе кратчайшая
 * точная (как у json_encode).
 *
 * Строки экранируются по правилам формата: табуляция, перевод строки и
 * обратный слэш заменяются двухсимвольными последовательностями, иначе имя
 * товара с табуляцией сдвинуло бы все столбцы после него. NULL пишется как
 * `\N`.
 */
final class TabSeparated
{
    /** Пустое значение. */
    public const NULL = '\\N';

    /** Символы, которые обязаны быть экранированы. */
    private const SPECIAL = "\\\t\n\r\0";

    /**
     * Одно значение, готовое к вставке.
     */
    public static function cell(mixed $value): string
    {
        if (is_string($value)) {
            // Почти все строки не содержат служебных символов, и замену
            // для них выполнять незачем: это и есть основное время сборки.
            return strpbrk($value, self::SPECIAL) === false ? $value : self::escape($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            // Бесконечность и «не число» в витрину не кладутся: это не значение.
            return is_finite($value) ? self::float($value) : self::NULL;
        }

        if ($value === null) {
            return self::NULL;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return self::escape((string) $value);
    }

    /**
     * Дробное число без потери знаков.
     */
    public static function float(float $value): string
    {
        if ($value === 0.0) {
            return '0';
        }

        // Обычная запись PHP округляет до 14 знаков; если после этого читается
        // то же число, она точна (денежные суммы — почти всегда так) и в разы
        // быстрее. Иначе — кратчайшее представление, которое возвращает то же
        // число (json_encode при serialize_precision = -1).
        $plain = (string) $value;

        return (float) $plain === $value ? $plain : (string) json_encode($value);
    }

    public static function escape(string $text): string
    {
        // Нулевой байт формат не переносит; служебных символов в данных
        // от него пользы нет.
        return str_replace(
            ['\\', "\t", "\n", "\r", "\0"],
            ['\\\\', '\\t', '\\n', '\\r', ''],
            $text,
        );
    }

    /**
     * Строка таблицы.
     *
     * @param  list<mixed>  $cells
     */
    public static function row(array $cells): string
    {
        $line = '';

        foreach ($cells as $index => $cell) {
            $line .= ($index === 0 ? '' : "\t").self::cell($cell);
        }

        return $line;
    }
}

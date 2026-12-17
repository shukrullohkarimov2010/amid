<?php

declare(strict_types=1);

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * Запрос аналитики не прошёл проверку по схеме витрины.
 *
 * Сообщение намеренно перечисляет допустимые значения: текст исключения
 * возвращается модели как результат вызова инструмента, и по нему она
 * исправляет запрос сама, вместо того чтобы выдумать ответ.
 */
final class InvalidAnalyticsQueryException extends InvalidArgumentException
{
    /**
     * Имя колонки, показателя или разреза, которого нет в схеме: по нему семантический слой узнаёт,
     * что названо то, чего в данных нет вовсе («чистая прибыль»), а не опечатку.
     */
    public ?string $identifier = null;

    private static function naming(string $identifier, string $message): self
    {
        $exception = new self($message);
        $exception->identifier = $identifier;

        return $exception;
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownTable(string $table, array $allowed): self
    {
        return new self(sprintf(
            'Таблица «%s» отсутствует в витрине. Доступны: %s.',
            $table,
            implode(', ', $allowed),
        ));
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownColumn(string $column, string $table, array $allowed): self
    {
        return self::naming($column, sprintf(
            'Колонка «%s» отсутствует в таблице «%s». Доступны: %s.',
            $column,
            $table,
            implode(', ', $allowed),
        ));
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownMeasure(string $measure, string $table, array $allowed): self
    {
        return self::naming($measure, sprintf(
            'Показатель «%s» не определён для таблицы «%s». Доступны: %s.',
            $measure,
            $table,
            implode(', ', $allowed),
        ));
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownDimension(string $dimension, string $table, array $allowed): self
    {
        return self::naming($dimension, sprintf(
            'Разрез «%s» недоступен для таблицы «%s». Доступны: %s.',
            $dimension,
            $table,
            implode(', ', $allowed),
        ));
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownOperator(string $operator, array $allowed): self
    {
        return new self(sprintf(
            'Оператор фильтра «%s» не поддерживается. Доступны: %s.',
            $operator,
            implode(', ', $allowed),
        ));
    }

    public static function invalidFilter(string $reason): self
    {
        return new self("Некорректный фильтр: {$reason}");
    }

    public static function invalidPeriod(string $reason): self
    {
        return new self("Некорректный период: {$reason}");
    }

    public static function emptySelection(): self
    {
        return new self('Нужно указать хотя бы один показатель (measures).');
    }

    public static function tooManyDimensions(int $limit): self
    {
        return new self("Слишком много разрезов: максимум {$limit}.");
    }

    public static function tableHasNoDate(string $table): self
    {
        return new self(sprintf(
            'Таблица «%s» не содержит даты, анализ по периодам к ней неприменим.',
            $table,
        ));
    }
}

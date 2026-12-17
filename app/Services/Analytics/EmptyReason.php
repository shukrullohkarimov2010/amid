<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Exceptions\DataSourceUnavailableException;

/**
 * Почему результат пуст (контракт C3).
 *
 * «Данных нет» — не одна ситуация, а десяток разных, и отвечать на них надо
 * по-разному: пустой период — это ответ, пустота из-за опечатки в названии —
 * повод переспросить, а упавший запрос — вообще не пустота. Значение идёт в
 * `provenance.empty_reason` результата инструмента; машинный статус ответа
 * (C1) по нему выбирает Агент №1.
 */
enum EmptyReason: string
{
    /** Результат не пуст. */
    case None = 'none';

    /** Данные за период есть в витрине, но под условие отбора строк нет. */
    case NoRowsInPeriod = 'no_rows_in_period';

    /** Названной сущности (товар, магазин, категория) в данных нет. */
    case EntityNotFound = 'entity_not_found';

    /** Запрос выполнен, ответ — ноль по существу (не продавался, нет остатка). */
    case ZeroValue = 'zero_value';

    /** Истории не хватает для сравнения (база сравнения вне загруженного периода). */
    case HistoryTooShort = 'history_too_short';

    /** Таблицы или столбца в витрине нет. */
    case SchemaMissing = 'schema_missing';

    /** Данные есть, но вне области доступа пользователя. Пользователю — без чисел о чужой области. */
    case ForbiddenScope = 'forbidden_scope';

    /** Показатель или разрез в семантическом слое не определён (`absent`). */
    case NotDefined = 'not_defined';

    /** Данные за период загружены не полностью (неполный последний день, устаревшая витрина). */
    case PartialData = 'partial_data';

    /**
     * Причина по отказу источника: схема — это пробел в данных, остальное — сбой источника и пустотой не считается.
     */
    public static function fromUnavailable(DataSourceUnavailableException $exception): self
    {
        return $exception->reason() === DataSourceUnavailableException::REASON_SCHEMA_MISSING
            ? self::SchemaMissing
            : self::None;
    }

    /**
     * Короткое описание для оператора и подсказки модели.
     */
    public function describe(): string
    {
        return match ($this) {
            self::None => 'Результат не пуст.',
            self::NoRowsInPeriod => 'За выбранный период данные в витрине есть, но под условия отбора строк нет.',
            self::EntityNotFound => 'Названной сущности (товара, магазина, категории) в данных нет.',
            self::ZeroValue => 'Запрос выполнен, и ноль — настоящий ответ.',
            self::HistoryTooShort => 'Загруженной истории не хватает для сравнения.',
            self::SchemaMissing => 'Такого вида данных (таблицы или столбца) в витрине нет.',
            self::ForbiddenScope => 'Данные вне области доступа пользователя.',
            self::NotDefined => 'Показатель или разрез в данных не определён.',
            self::PartialData => 'Данные за период загружены не полностью.',
        };
    }
}

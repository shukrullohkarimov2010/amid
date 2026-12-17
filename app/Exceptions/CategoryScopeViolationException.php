<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Запрос к витрине отправлен без ограничения по категориям пользователя.
 *
 * Бросается вместо отправки: запрос, который не знает про ограничение, не должен получить данные чужих категорий.
 */
final class CategoryScopeViolationException extends RuntimeException
{
    public static function unscopedQuery(): self
    {
        return new self('Запрос к витрине не содержит ограничения по закреплённым категориям и не выполнен.');
    }

    public static function unscopedStores(): self
    {
        return new self('Запрос к витрине не содержит ограничения по доступным пользователю магазинам и не выполнен.');
    }

    public static function tableHasNoStore(string $table): self
    {
        return new self(sprintf(
            'Таблица «%s» не делится по магазинам и не является справочником сети, поэтому при ограничении по магазинам она недоступна.',
            $table,
        ));
    }

    public static function tableHasNoCategory(string $table): self
    {
        return new self(sprintf(
            'Таблица «%s» не делится по категориям, поэтому при ограничении по закреплённым категориям она недоступна.',
            $table,
        ));
    }
}

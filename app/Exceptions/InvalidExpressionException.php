<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Выражение, переданное в калькулятор, невозможно вычислить.
 *
 * Текст исключения читает языковая модель и исправляет вызов, поэтому он
 * по-русски и всегда называет причину — как и сообщения
 * InvalidAnalyticsQueryException.
 */
final class InvalidExpressionException extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self("Выражение не вычислено: {$reason}.");
    }
}

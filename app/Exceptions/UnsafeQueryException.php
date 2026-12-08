<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Запрос к витрине данных отклонён как небезопасный.
 *
 * Бросается ReadOnlyQueryGuard до отправки запроса в ClickHouse.
 * Любой такой случай — это ошибка кода или попытка обхода, а не
 * штатная ситуация: инструменты обязаны строить только SELECT-запросы.
 */
final class UnsafeQueryException extends RuntimeException
{
    public static function notReadOnly(string $reason): self
    {
        return new self("Запрос отклонён политикой read-only: {$reason}");
    }
}

<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Exception thrown when a data source (ClickHouse, 1C, etc.) is unavailable.
 */
final class DataSourceUnavailableException extends \RuntimeException
{
    /** Источник жив, но запрос не уложился в отведённое время: это не «источник недоступен» и не «данных нет». */
    public bool $timedOut = false;

    public static function clickHouseTimeout(): self
    {
        $exception = new self('Запрос выполнялся дольше отведённого времени.');
        $exception->timedOut = true;

        return $exception;
    }

    public static function clickHouse(string $message = ''): self
    {
        return new self($message ?: 'Источник данных временно недоступен. Повторите попытку позже.');
    }

    public static function oneC(string $message = ''): self
    {
        return new self($message ?: 'Источник данных 1С временно недоступен. Повторите попытку позже.');
    }

    public static function userMessage(): string
    {
        return 'Источник данных временно недоступен. Повторите попытку позже.';
    }
}

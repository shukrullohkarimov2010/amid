<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Exception thrown when a data source (ClickHouse, 1C, etc.) is unavailable.
 *
 * У исключения есть машинная причина (`reason()`, контракт C3): «витрина
 * недоступна» — слишком грубо. Таблица, которой нет в витрине, — пробел в
 * данных, а не сбой; лимит строк и память — запрос слишком тяжёлый, а не
 * источник упал; синтаксическая ошибка — дефект кода. Для пользователя и
 * для статуса ответа это разные вещи.
 */
final class DataSourceUnavailableException extends \RuntimeException
{
    /** Таблицы или столбца нет в витрине: данные такого рода в неё не выгружаются. */
    public const REASON_SCHEMA_MISSING = 'schema_missing';

    /** Превышен лимит строк, байт или одновременных запросов. */
    public const REASON_LIMIT_EXCEEDED = 'limit_exceeded';

    public const REASON_MEMORY = 'memory';

    /** Источник жив, но запрос не уложился в отведённое время. */
    public const REASON_TIMEOUT = 'timeout';

    /** Запрос сформирован неверно: ошибка кода, а не данных. */
    public const REASON_SYNTAX = 'syntax';

    /** Источник не отвечает: соединение, DNS, 5xx без кода ошибки. */
    public const REASON_NETWORK = 'network';

    public const REASON_UNKNOWN = 'unknown';

    /**
     * Коды ошибок ClickHouse (имя в скобках в конце текста ответа) и причина, которой они соответствуют.
     *
     * @var array<string, string>
     */
    private const CLICKHOUSE_CODES = [
        'UNKNOWN_TABLE' => self::REASON_SCHEMA_MISSING,
        'UNKNOWN_DATABASE' => self::REASON_SCHEMA_MISSING,
        'NO_SUCH_COLUMN_IN_TABLE' => self::REASON_SCHEMA_MISSING,
        'UNKNOWN_IDENTIFIER' => self::REASON_SCHEMA_MISSING,
        'TOO_MANY_ROWS' => self::REASON_LIMIT_EXCEEDED,
        'TOO_MANY_BYTES' => self::REASON_LIMIT_EXCEEDED,
        'TOO_MANY_ROWS_OR_BYTES' => self::REASON_LIMIT_EXCEEDED,
        'TOO_MANY_SIMULTANEOUS_QUERIES' => self::REASON_LIMIT_EXCEEDED,
        'TOO_MANY_PARTS' => self::REASON_LIMIT_EXCEEDED,
        'MEMORY_LIMIT_EXCEEDED' => self::REASON_MEMORY,
        'TIMEOUT_EXCEEDED' => self::REASON_TIMEOUT,
        'SOCKET_TIMEOUT' => self::REASON_TIMEOUT,
        'SYNTAX_ERROR' => self::REASON_SYNTAX,
        'UNKNOWN_FUNCTION' => self::REASON_SYNTAX,
        'ILLEGAL_AGGREGATION' => self::REASON_SYNTAX,
        'TYPE_MISMATCH' => self::REASON_SYNTAX,
        'ILLEGAL_TYPE_OF_ARGUMENT' => self::REASON_SYNTAX,
        'NUMBER_OF_ARGUMENTS_DOESNT_MATCH' => self::REASON_SYNTAX,
        'BAD_ARGUMENTS' => self::REASON_SYNTAX,
        'ILLEGAL_COLUMN' => self::REASON_SYNTAX,
        'NOT_AN_AGGREGATE' => self::REASON_SYNTAX,
        'CANNOT_PARSE_TEXT' => self::REASON_SYNTAX,
        'NETWORK_ERROR' => self::REASON_NETWORK,
        'ALL_CONNECTION_TRIES_FAILED' => self::REASON_NETWORK,
        'CANNOT_READ_FROM_SOCKET' => self::REASON_NETWORK,
        'CANNOT_WRITE_TO_SOCKET' => self::REASON_NETWORK,
    ];

    /** Источник жив, но запрос не уложился в отведённое время: это не «источник недоступен» и не «данных нет». */
    public bool $timedOut = false;

    /**
     * Отказ мог быть случайным: обрыв соединения, нехватка памяти или мест для запросов под параллельной нагрузкой.
     * Один повтор такого запроса безопасен; таймаут, лимит строк, синтаксис и отсутствие таблицы повтором не лечатся.
     */
    public bool $retryable = false;

    private string $reason = self::REASON_NETWORK;

    public static function clickHouseTimeout(): self
    {
        $exception = new self('Запрос выполнялся дольше отведённого времени.');
        $exception->timedOut = true;
        $exception->reason = self::REASON_TIMEOUT;

        return $exception;
    }

    /**
     * Общий отказ источника. Без явной причины это «не отвечает» (network): так это место
     * использовалось всегда. Любой более точный отказ называет причину сам.
     */
    public static function clickHouse(string $message = '', string $reason = self::REASON_NETWORK): self
    {
        $exception = new self($message ?: 'Источник данных временно недоступен. Повторите попытку позже.');
        $exception->reason = $reason;
        $exception->timedOut = $reason === self::REASON_TIMEOUT;

        return $exception;
    }

    /**
     * Отказ ClickHouse по ответу сервера: причина берётся из кода ошибки, а не из того, что «ответ не 200».
     *
     * @param  string|null  $codeHeader  значение заголовка X-ClickHouse-Exception-Code, если он был
     */
    public static function fromClickHouseResponse(int $status, string $body, ?string $codeHeader = null): self
    {
        $reason = self::classifyClickHouse($status, $body, $codeHeader);

        if ($reason === self::REASON_TIMEOUT) {
            return self::clickHouseTimeout();
        }

        $exception = self::clickHouse(self::messageFor($reason), $reason);
        $exception->retryable = in_array($reason, [self::REASON_NETWORK, self::REASON_MEMORY], true)
            || preg_match('/TOO_MANY_SIMULTANEOUS_QUERIES|Code:\s*202\b/', $body) === 1;

        return $exception;
    }

    /**
     * Причина отказа по HTTP-статусу и тексту ответа ClickHouse.
     */
    public static function classifyClickHouse(int $status, string $body, ?string $codeHeader = null): string
    {
        $names = [];

        if (preg_match_all('/\(([A-Z][A-Z0-9_]{3,})\)/', $body, $matches) > 0) {
            $names = array_reverse($matches[1]);
        }

        foreach ($names as $name) {
            if (isset(self::CLICKHOUSE_CODES[$name])) {
                return self::CLICKHOUSE_CODES[$name];
            }
        }

        $byNumber = [
            '60' => self::REASON_SCHEMA_MISSING, '81' => self::REASON_SCHEMA_MISSING, '16' => self::REASON_SCHEMA_MISSING,
            '47' => self::REASON_SCHEMA_MISSING, '158' => self::REASON_LIMIT_EXCEEDED, '396' => self::REASON_LIMIT_EXCEEDED,
            '307' => self::REASON_LIMIT_EXCEEDED, '202' => self::REASON_LIMIT_EXCEEDED, '241' => self::REASON_MEMORY,
            '159' => self::REASON_TIMEOUT, '62' => self::REASON_SYNTAX, '46' => self::REASON_SYNTAX,
            '184' => self::REASON_SYNTAX, '53' => self::REASON_SYNTAX, '43' => self::REASON_SYNTAX,
        ];

        $number = $codeHeader !== null && $codeHeader !== '' ? trim($codeHeader) : null;

        if ($number === null && preg_match('/^Code:\s*(\d+)\./', ltrim($body), $code) === 1) {
            $number = $code[1];
        }

        if ($number !== null && isset($byNumber[$number])) {
            return $byNumber[$number];
        }

        if ($number === null && in_array($status, [502, 503, 504], true)) {
            return self::REASON_NETWORK;
        }

        return self::REASON_UNKNOWN;
    }

    public static function oneC(string $message = ''): self
    {
        return new self($message ?: 'Источник данных 1С временно недоступен. Повторите попытку позже.');
    }

    /**
     * Машинная причина отказа (C3): schema_missing, limit_exceeded, memory, timeout, syntax, network, unknown.
     */
    public function reason(): string
    {
        return $this->reason;
    }

    public static function userMessage(): string
    {
        return 'Источник данных временно недоступен. Повторите попытку позже.';
    }

    /**
     * Текст по причине: для лога и сообщения инструмента, без технических подробностей сервера.
     */
    public static function messageFor(string $reason): string
    {
        return match ($reason) {
            self::REASON_SCHEMA_MISSING => 'Такой таблицы или столбца в витрине данных нет: этот вид данных в неё не выгружается.',
            self::REASON_LIMIT_EXCEEDED => 'Запрос вернул или прочитал больше данных, чем разрешено лимитом. Сузьте период или отбор.',
            self::REASON_MEMORY => 'Запросу не хватило памяти. Сузьте период или отбор.',
            self::REASON_TIMEOUT => 'Запрос выполнялся дольше отведённого времени.',
            self::REASON_SYNTAX => 'Запрос к витрине сформирован неверно.',
            self::REASON_UNKNOWN => 'Витрина данных ответила ошибкой.',
            default => 'Источник данных временно недоступен. Повторите попытку позже.',
        };
    }
}

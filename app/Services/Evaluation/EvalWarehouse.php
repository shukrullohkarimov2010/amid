<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use GuzzleHttp\Client;
use RuntimeException;

/**
 * Собственное чтение витрины для эталонных расчётов оценки.
 *
 * Намеренно не использует ClickHouseService, QueryCompiler и инструменты приложения: сверка ответа с тем же
 * кодом, который проверяется, доказывала бы лишь равенство инструмента самому себе. Клиент читает витрину
 * только на чтение: запрос обязан быть SELECT/WITH/DESCRIBE/SHOW, а сервер получает настройку readonly=1,
 * поэтому запись невозможна даже при ошибке в самом клиенте.
 *
 * Параметры соединения берутся из конфигурации приложения (адрес и база), а не вводятся в коде.
 */
final class EvalWarehouse implements WarehouseReader
{
    private ?Client $client = null;

    private int $queries = 0;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $password,
        private readonly string $database,
    ) {}

    public static function fromConfig(): self
    {
        $config = (array) config('services.clickhouse');

        return new self(
            (string) ($config['host'] ?? 'localhost'),
            (int) ($config['port'] ?? 8123),
            (string) ($config['username'] ?? 'default'),
            (string) ($config['password'] ?? ''),
            (string) ($config['database'] ?? 'analytics'),
        );
    }

    public function database(): string
    {
        return $this->database;
    }

    public function queryCount(): int
    {
        return $this->queries;
    }

    /**
     * Выполнить читающий запрос.
     *
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException если запрос не читающий или сервер его отклонил
     */
    public function select(string $sql): array
    {
        $this->assertReadOnly($sql);
        $this->queries++;

        $this->client ??= new Client(['connect_timeout' => 5, 'timeout' => 120, 'http_errors' => false]);

        $response = $this->client->post(
            sprintf('http://%s:%d/?%s', $this->host, $this->port, http_build_query([
                'database' => $this->database,
                'default_format' => 'JSONEachRow',
                'readonly' => 1,
                'output_format_json_quote_64bit_integers' => 0,
                'max_execution_time' => 100,
            ])),
            [
                'auth' => [$this->username, $this->password],
                'body' => $sql,
                'headers' => ['Content-Type' => 'text/plain; charset=UTF-8'],
            ],
        );

        $body = (string) $response->getBody();

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Витрина отклонила эталонный запрос: '.mb_substr($body, 0, 300));
        }

        $rows = [];

        foreach (explode("\n", $body) as $line) {
            if (trim($line) === '') {
                continue;
            }

            $decoded = json_decode($line, true);

            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }

        return $rows;
    }

    /**
     * Одно значение: первый столбец первой строки.
     */
    public function scalar(string $sql): mixed
    {
        $rows = $this->select($sql);

        if ($rows === []) {
            return null;
        }

        return array_values($rows[0])[0] ?? null;
    }

    /**
     * Экранирование строкового литерала для эталонных запросов.
     */
    public static function literal(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    private function assertReadOnly(string $sql): void
    {
        $head = strtolower(ltrim($sql));

        if (! preg_match('/^(select|with|describe|show|exists)\b/', $head)) {
            throw new RuntimeException('Эталон читает витрину только на чтение: запрос должен начинаться с SELECT.');
        }

        if (preg_match('/\b(insert|alter|drop|truncate|optimize|create|attach|detach|rename|grant|revoke|kill|system)\b\s/i', $this->withoutLiterals($sql))) {
            throw new RuntimeException('Эталонный запрос содержит команду записи: отклонён.');
        }
    }

    private function withoutLiterals(string $sql): string
    {
        return (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/us", "''", $sql);
    }
}

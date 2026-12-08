<?php

declare(strict_types=1);

namespace App\Services\TestData;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Пакетная запись в ClickHouse для наполнения витрины тестовыми данными.
 *
 * Отдельный класс, а не ClickHouseService::insert(), по двум причинам.
 *
 * 1. insert() собирает один запрос «INSERT … VALUES (…), (…)» из всего массива
 *    сразу. Пять миллионов строк так не загрузить: и массив, и строка запроса
 *    не помещаются в память.
 * 2. insert() возвращает false и на успешной вставке — ClickHouse отвечает
 *    пустым телом, а метод считает пустой ответ неудачей. Для загрузки
 *    миллионов строк нужен честный признак ошибки, иначе половина данных
 *    может потеряться молча.
 *
 * Формат JSONEachRow вместо VALUES выбран потому, что экранирование
 * берёт на себя json_encode: кавычки в наименованиях товаров через
 * addslashes() рано или поздно ломают запрос.
 */
final class ClickHouseBulkWriter
{
    private string $buffer = '';

    private int $buffered = 0;

    private int $written = 0;

    public function __construct(
        private readonly string $table,
        private readonly int $batchSize = 50000,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public function add(array $row): void
    {
        $encoded = json_encode($row, JSON_UNESCAPED_UNICODE);

        if ($encoded === false) {
            throw new RuntimeException("Не удалось закодировать строку для таблицы {$this->table}.");
        }

        $this->buffer .= $encoded."\n";
        $this->buffered++;

        if ($this->buffered >= $this->batchSize) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->buffered === 0) {
            return;
        }

        $database = (string) config('services.clickhouse.database', 'analytics');
        $query = "INSERT INTO {$database}.{$this->table} FORMAT JSONEachRow\n";

        $this->send($query.$this->buffer);

        $this->written += $this->buffered;
        $this->buffer = '';
        $this->buffered = 0;
    }

    public function written(): int
    {
        return $this->written + $this->buffered;
    }

    /**
     * Выполнить произвольный запрос (DDL, TRUNCATE, COUNT) тем же соединением.
     *
     * @return list<array<string, mixed>>
     */
    public static function execute(string $query): array
    {
        $body = self::request($query);

        if (trim($body) === '') {
            return [];
        }

        $rows = [];

        foreach (explode("\n", trim($body)) as $line) {
            if ($line === '') {
                continue;
            }

            $decoded = json_decode($line, true);

            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }

        return $rows;
    }

    private function send(string $payload): void
    {
        self::request($payload);
    }

    private static function request(string $payload): string
    {
        $host = (string) config('services.clickhouse.host', 'localhost');
        $port = (int) config('services.clickhouse.port', 8123);
        $database = (string) config('services.clickhouse.database', 'analytics');

        $url = "http://{$host}:{$port}?".http_build_query([
            'database' => $database,
            'default_format' => 'JSONEachRow',
        ]);

        $response = Http::withBasicAuth(
            (string) config('services.clickhouse.username', 'default'),
            (string) config('services.clickhouse.password', ''),
        )
            ->timeout(300)
            ->withBody($payload, 'text/plain')
            ->post($url);

        if (! $response->successful()) {
            // Тело ответа ClickHouse содержит внятную причину («столбца нет»,
            // «тип не подходит»), и без неё разбираться в отказе загрузки
            // на миллионах строк пришлось бы наугад.
            throw new RuntimeException(
                'ClickHouse отклонил запрос ('.$response->status().'): '.mb_substr($response->body(), 0, 500),
            );
        }

        return $response->body();
    }
}

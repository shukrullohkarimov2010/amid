<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\UnsafeQueryException;
use App\Exceptions\WriteAccessDeniedException;
use App\Services\Analytics\SourceHealth;
use App\Services\Authorization\AccessScope;
use App\Support\TabSeparated;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Сервис для работы с ClickHouse — аналитическая база данных.
 *
 * ТЗ v2.1 — Раздел 4.2 (F2.3): Все цифры из ClickHouse через function calling.
 * ClickHouse выступает как витрина данных, куда ETL-процессом
 * загружаются данные из 1С (ежедневная ночная выгрузка).
 *
 * Читающий и пишущий пути разделены на уровне методов, а не соглашения:
 *  - readQuery() и query() проходят ReadOnlyQueryGuard, и вызвать через них
 *    INSERT или CREATE нельзя ни случайно, ни намеренно;
 *  - command() — единственный путь к записи, и он закрыт для всего, кроме
 *    консольного контекста, где живут команды выгрузки.
 *
 * Разделение сделано так, чтобы новый код по умолчанию оказывался
 * на читающей стороне: query() — самое очевидное имя, и оно безопасно.
 */
class ClickHouseService
{
    /**
     * Признак «сервер отказал в соединении», общий для всех процессов через кэш.
     *
     * Без него каждый запрос к лежащему серверу ждёт отказа отдельно (на Windows
     * отказ по localhost занимает около двух секунд), а вопрос пользователя
     * порождает десяток запросов: ответ «источник недоступен» приходил через полторы минуты.
     */
    private const OUTAGE_CACHE_KEY = 'clickhouse:connection-refused';

    /** Сколько секунд после отказа новые запросы не доходят до сервера, а сразу получают отказ. */
    private const OUTAGE_SECONDS = 10;

    /**
     * Сколько секунд ждать ответа на команду записи (INSERT … SELECT, DDL).
     *
     * Сборка таблицы продаж за три месяца занимает около минуты. Прежние 30 секунд обрывали соединение,
     * когда сервер ещё работал и затем успешно заканчивал: загрузчик считал это ошибкой и бросал готовую выгрузку.
     */
    private const COMMAND_TIMEOUT_SECONDS = 3600;

    /** Потолок ожидания соединения: сервер либо отзывается сразу, либо недоступен. */
    private const CONNECT_TIMEOUT_SECONDS = 3;

    /** Пауза перед единственным повтором чтения после случайного отказа. */
    private const RETRY_PAUSE_MICROSECONDS = 400_000;

    private string $host;

    private int $port;

    private string $username;

    private string $password;

    private string $database;

    private ReadOnlyQueryGuard $guard;

    public function __construct(?ReadOnlyQueryGuard $guard = null)
    {
        $this->host = config('services.clickhouse.host', 'localhost');
        $this->port = (int) config('services.clickhouse.port', 8123);
        $this->username = config('services.clickhouse.username', 'default');
        $this->password = config('services.clickhouse.password', '');
        $this->database = config('services.clickhouse.database', 'analytics');
        $this->guard = $guard ?? new ReadOnlyQueryGuard;
    }

    /**
     * Выполнить читающий SQL-запрос к ClickHouse.
     *
     * Запрос проходит ReadOnlyQueryGuard: INSERT, CREATE и прочая запись
     * отклоняются до отправки. Раньше через этот метод шли и SELECT,
     * и DDL, поэтому инструмент агента, обратившийся сюда вместо readQuery,
     * оказывался и без сторожа, и под учётной записью с правом на запись.
     *
     * Отличается от readQuery() только тем, что сбой источника возвращает
     * пустой массив, а не исключение, — таким этот метод и был, и на это
     * поведение опираются проверки соединения.
     *
     * @param  string  $query  SQL-запрос
     * @param  array<string, mixed>  $params  Параметры запроса (для форматирования)
     * @return array<int, array<string, mixed>>
     *
     * @throws UnsafeQueryException если запрос не только читает
     */
    public function query(string $query, array $params = []): array
    {
        // Только читающей учётной записью. Прежде запрос шёл под учётной записью
        // с правом на запись, и вся защита держалась на одном стороже: ошибка в
        // нём превращалась бы в запись, а не в отказ.
        try {
            return $this->readQuery($query);
        } catch (DataSourceUnavailableException) {
            return [];
        }
    }

    /**
     * Выполнить запрос, изменяющий данные или структуру витрины.
     *
     * Единственный путь к записи — и он закрыт везде, кроме консоли:
     * витрину наполняют команды выгрузки, а веб-запрос, чат и инструменты
     * агента писать не вправе ни при каких аргументах.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws WriteAccessDeniedException если вызов пришёл не из консоли
     * @throws DataSourceUnavailableException если ClickHouse отклонил запрос
     */
    public function command(string $sql): array
    {
        if (! $this->writesAllowed()) {
            Log::critical('Attempt to write to ClickHouse outside the console context', [
                'sql' => mb_substr($sql, 0, 200),
            ]);

            throw WriteAccessDeniedException::outsideConsole('ClickHouse');
        }

        return $this->send($sql, throwOnFailure: true);
    }

    /**
     * Разрешена ли запись в текущем контексте.
     *
     * Вынесено отдельным методом, чтобы условие можно было проверить тестом:
     * подменяется в наследнике, а не подстройкой окружения.
     */
    protected function writesAllowed(): bool
    {
        return app()->runningInConsole() && self::$writeFence === 0;
    }

    /**
     * Глубина «забора»: пока она больше нуля, писать нельзя даже из консоли.
     *
     * Единственное условие записи — «процесс консольный», а консольным бывает и
     * воркер очереди, в котором выполняется чат (ProcessChatJob). Условия
     * «агент сейчас работает» в нём не было: инструмент, ошибочно позвавший
     * запись, был бы обязан получить отказ, но получил бы разрешение.
     */
    private static int $writeFence = 0;

    /**
     * Выполнить действие при закрытой записи.
     *
     * Забор снимается в любом случае, в том числе при исключении, и вложенные
     * вызовы складываются.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    public static function withoutWrites(callable $action): mixed
    {
        self::$writeFence++;

        try {
            return $action();
        } finally {
            self::$writeFence--;
        }
    }

    /**
     * Отправить запрос в ClickHouse под основной учётной записью.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * @param  bool  $throwOnFailure  query() документирует и полагается
     *                                на «пустой массив вместо исключения»
     *                                (см. её докблок и ping()/checkConnection()) —
     *                                этот метод остаётся с false по умолчанию,
     *                                чтобы её контракт не менялся ни в чём.
     *                                command() передаёт true: у INSERT/DDL
     *                                пустой ответ ЗНАЧИТ успех (ClickHouse
     *                                отвечает пустым телом на них всегда),
     *                                и отличить его от настоящего провала
     *                                можно только исключением, а не пустотой.
     */
    private function send(string $query, bool $throwOnFailure = false): array
    {
        try {
            // default_format задаёт формат ответа для запросов, возвращающих
            // данные, и игнорируется для DDL и INSERT — поэтому безопасен здесь,
            // где через один метод проходят и SELECT, и CREATE TABLE.
            //
            // Без него ClickHouse отдаёт TabSeparated, json_decode ниже возвращает
            // null на каждой строке, и вызывающий код получает не ошибку,
            // а молча пустые значения вместо реальных цифр.
            $url = "http://{$this->host}:{$this->port}?".http_build_query([
                'database' => $this->database,
                'default_format' => 'JSONEachRow',
            ]);

            if ($this->outageIsRecent()) {
                if ($throwOnFailure) {
                    throw DataSourceUnavailableException::clickHouse();
                }

                return [];
            }

            $response = $this->http($this->username, $this->password)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::COMMAND_TIMEOUT_SECONDS)
                ->withBody($query, 'text/plain')
                ->post($url);

            if (! $response->successful()) {
                Log::error('ClickHouse query error', [
                    'query' => substr($query, 0, 200),
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                // Найдено живьём: INSERT/DDL, успешно выполненные, тоже
                // отвечают пустым телом — так устроен HTTP-интерфейс
                // ClickHouse. Прежде это место возвращало здесь то же самое
                // [], что и настоящий провал, и insert() ниже не мог
                // отличить одно от другого: его булев результат был
                // бессмысленным (всегда false) с самого начала, просто
                // ни один вызывающий код до сих пор не проверял его —
                // insertChunked() в ETL результат insert() не читает.
                //
                // Различие обязано быть видимым, а не молчаливым: пустой
                // результат УСПЕШНОГО запроса и его ЖЕ провал — разные
                // вещи для insert(), а тишина здесь дважды уже стоила
                // проекту дорого (см. память: «DROP PARTITION IF EXISTS
                // silently no-ops»). query() эту оговорку не получает —
                // её контракт «пустой массив вместо исключения» намеренный
                // и задокументирован отдельно.
                if ($throwOnFailure) {
                    $reason = DataSourceUnavailableException::classifyClickHouse(
                        $response->status(),
                        $response->body(),
                        $response->header('X-ClickHouse-Exception-Code') ?: null,
                    );

                    throw DataSourceUnavailableException::clickHouse(
                        'ClickHouse отклонил запрос (HTTP '.$response->status().'): '
                            .mb_substr($response->body(), 0, 300),
                        $reason,
                    );
                }

                return [];
            }

            // ClickHouse HTTP возвращает NDJSON (JSON Lines)
            $lines = explode("\n", trim($response->body()));
            $results = [];

            foreach ($lines as $line) {
                if (empty($line)) {
                    continue;
                }

                $decoded = $this->decodeRow($line);

                // Неразобранную строку нельзя добавлять как null: вызывающий код
                // примет её за строку данных с пустыми полями и посчитает по ней
                // агрегат. Молчаливый ноль хуже явной ошибки.
                if (! is_array($decoded)) {
                    Log::error('ClickHouse returned an undecodable row', [
                        'line' => mb_substr($line, 0, 200),
                        'query' => mb_substr($query, 0, 200),
                    ]);

                    continue;
                }

                $results[] = $decoded;
            }

            return $results;
        } catch (DataSourceUnavailableException $e) {
            // Брошено чуть выше в этом же блоке — прокидывается как есть,
            // а не гасится общим catch ниже: иначе он вернул бы то же [],
            // от которого всё это и уводили.
            throw $e;
        } catch (\Throwable $e) {
            $this->rememberOutage($e);

            Log::error('ClickHouse connection error', [
                'error' => $e->getMessage(),
            ]);

            if ($throwOnFailure) {
                throw DataSourceUnavailableException::clickHouse($e->getMessage());
            }

            return [];
        }
    }

    /**
     * Выполнить строго читающий запрос — единственная точка входа для
     * инструментов агента.
     *
     * Отличия от query():
     * 1. Запрос проходит ReadOnlyQueryGuard до отправки.
     * 2. Соединение идёт под read-only учётной записью (если она настроена)
     *    и с настройкой readonly=2, то есть запрет держится и на стороне СУБД.
     * 3. Действуют лимиты по времени и объёму результата.
     * 4. Недоступность источника — это исключение, а не пустой массив.
     *    Пустой массив здесь всегда означает «данных нет», и инструменты
     *    вправе трактовать его как достоверный ответ «ничего не найдено».
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws UnsafeQueryException если запрос не только читает
     * @throws DataSourceUnavailableException если ClickHouse недоступен
     */
    public function readQuery(string $query): array
    {
        // Под ограничением по категориям запрос без условия по ним не уходит в витрину вовсе.
        AccessScope::assertScoped($query);

        $safeQuery = $this->guard->assertReadOnly($query).' FORMAT JSONEachRow';

        $url = "http://{$this->host}:{$this->port}?".http_build_query([
            'database' => $this->database,
            // readonly=2 разрешает SELECT и настройки, но запрещает DDL и DML.
            // Выбран вместо readonly=1 именно потому, что позволяет применить
            // лимиты ниже в том же запросе.
            'readonly' => 2,
            'max_execution_time' => (int) config('services.clickhouse.max_execution_time', 30),
            'max_result_rows' => (int) config('services.clickhouse.max_result_rows', 10000),
            'max_rows_to_read' => (int) config('services.clickhouse.max_rows_to_read', 800000000),
            // Память ограничивается отдельно от строк: точный агрегат
            // читает столько же строк, сколько обычная сумма, а памяти
            // просит на порядки больше.
            'max_memory_usage' => (int) config('services.clickhouse.max_memory_usage', 4294967296),
            'result_overflow_mode' => 'throw',
        ]);

        // Учётная запись определяется до обращения: её отсутствие в рабочем окружении
        // должно прийти понятным отказом, а не общим «источник недоступен».
        $user = $this->readonlyUsername();

        if ($this->outageIsRecent()) {
            $failure = DataSourceUnavailableException::clickHouse();
            app(SourceHealth::class)->note($failure);

            throw $failure;
        }

        // Случайный отказ под нагрузкой (обрыв, нехватка памяти, нет места для запроса) не должен менять смысл
        // ответа: поиск сущностей глотает отказ и продолжает «сущности нет». Один повтор, и только для таких отказов.
        try {
            return $this->sendRead($url, $user, $safeQuery);
        } catch (DataSourceUnavailableException $first) {
            $health = app(SourceHealth::class);

            if (! $first->retryable || ! $health->mayRetry() || $this->outageIsRecent()) {
                $health->note($first);

                throw $first;
            }

            $health->retryStarted();
            usleep(self::RETRY_PAUSE_MICROSECONDS);

            try {
                return $this->sendRead($url, $user, $safeQuery);
            } catch (DataSourceUnavailableException $second) {
                app(SourceHealth::class)->note($second);

                throw $second;
            }
        }
    }

    /**
     * Одна попытка чтения: запрос, разбор отказа и ответа.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws DataSourceUnavailableException
     */
    private function sendRead(string $url, string $user, string $safeQuery): array
    {
        return $this->parseJsonEachRow($this->readBody($url, $user, $safeQuery));
    }

    /**
     * Для представлений SQL-чата условия доступа уже включены в каждое определение.
     * Нужны типы полей даже при пустом результате, поэтому запрашиваем JSON с meta.
     *
     * @return array{meta:list<array{name:string,type:string}>,data:list<array<string,mixed>>,statistics?:array<string,mixed>,rows_before_limit_at_least?:int}
     */
    public function readChatResult(string $query): array
    {
        $safeQuery = $this->guard->assertReadOnly($query).' FORMAT JSON';
        $url = "http://{$this->host}:{$this->port}?".http_build_query([
            'database' => config('sqlchat.query_database'),
            'readonly' => 1,
            'max_result_rows' => max(1, min(1000, (int) config('sqlchat.row_limit'))),
            'max_result_bytes' => 8388608,
            'result_overflow_mode' => 'throw',
            'output_format_json_quote_64bit_integers' => 0,
            'prefer_column_name_to_alias' => 1,
            ...config('sqlchat.limits'),
        ]);

        return json_decode($this->readBody($url, $this->readonlyUsername(), $safeQuery), true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /**
     * Соединение с витриной. Имя localhost curl в PHP сначала пробует по IPv6 и ждёт 200 мс, прежде чем перейти на IPv4:
     * на ответе из десятков запросов это лишние секунды. Для localhost IPv4 выбирается сразу.
     */
    private function http(string $user, string $password): PendingRequest
    {
        $request = Http::withBasicAuth($user, $password);

        return strtolower($this->host) === 'localhost' ? $request->withOptions(['force_ip_resolve' => 'v4']) : $request;
    }

    private function readBody(string $url, string $user, string $safeQuery): string
    {
        try {
            $response = $this->http($user, $this->readonlyPassword())
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout((int) config('services.clickhouse.max_execution_time', 15) + 5)
                ->withBody($safeQuery, 'text/plain')
                ->post($url);
        } catch (\Throwable $e) {
            $this->rememberOutage($e);

            Log::error('ClickHouse read query transport failure', [
                'error' => $e->getMessage(),
                'query' => mb_substr($safeQuery, 0, 500),
            ]);

            if (str_contains($e->getMessage(), 'cURL error 28') && ! str_contains($e->getMessage(), 'Connection timed out') && ! str_contains($e->getMessage(), 'Failed to connect')) {
                throw DataSourceUnavailableException::clickHouseTimeout();
            }

            $failure = DataSourceUnavailableException::clickHouse();
            // Сервер не принимает соединений (6, 7) или не успел ответить (28) — повтор ничего не изменит; обрыв посреди ответа — может.
            $failure->retryable = preg_match('/cURL error (6|7|28)\D/', $e->getMessage().' ') !== 1;

            throw $failure;
        }

        if (! $response->successful()) {
            /** Профиль с закреплённым readonly=2 запрещает менять даже сам режим. Оба режима исключают запись. */
            if (str_contains($url, '&readonly=1&')
                && str_contains($response->body(), "Cannot modify 'readonly' setting in readonly mode")
                && (str_contains($response->body(), 'Code: 164.') || $response->header('X-ClickHouse-Exception-Code') === '164')) {
                return $this->readBody(str_replace('&readonly=1&', '&readonly=2&', $url), $user, $safeQuery);
            }

            Log::error('ClickHouse read query rejected', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
                'query' => mb_substr($safeQuery, 0, 500),
            ]);

            // Причина берётся из кода ошибки ClickHouse: нет таблицы, лимит строк, память, таймаут и синтаксис —
            // разные отказы, и «витрина недоступна» верно только для сети.
            throw DataSourceUnavailableException::fromClickHouseResponse(
                $response->status(),
                $response->body(),
                $response->header('X-ClickHouse-Exception-Code') ?: null,
            );
        }

        return $response->body();
    }

    /**
     * Отказал ли сервер в соединении только что — тогда новые запросы к нему не отправляются.
     */
    private function outageIsRecent(): bool
    {
        try {
            return Cache::has(self::OUTAGE_CACHE_KEY);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Запомнить отказ в соединении. Таймаут долгого запроса отказом не считается:
     * сервер при этом жив, и запрещать к нему обращения из-за одного тяжёлого запроса нельзя.
     */
    private function rememberOutage(\Throwable $e): void
    {
        if (! $e instanceof ConnectionException || ! preg_match('/cURL error (6|7)\D/', $e->getMessage().' ')) {
            return;
        }

        try {
            Cache::put(self::OUTAGE_CACHE_KEY, true, self::OUTAGE_SECONDS);
        } catch (\Throwable) {
            // Кэш недоступен — работаем без выключателя.
        }
    }

    /**
     * Разобрать одну строку JSONEachRow, переживая битую кодировку текста.
     *
     * Одна строка с невалидным UTF-8 (имя товара, пришедшее из 1С в чужой кодировке) превращала весь запрос
     * в «источник данных недоступен». Строка сохраняется целиком — числа в ней настоящие, — а негодные байты
     * заменяются знаком U+FFFD; случай пишется в журнал, чтобы источник можно было исправить. Строка, которая
     * не JSON вовсе, по-прежнему не разбирается (вернётся null).
     *
     * @return array<string, mixed>|null
     */
    private function decodeRow(string $line): ?array
    {
        $decoded = json_decode($line, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        if (json_last_error() !== JSON_ERROR_UTF8) {
            return null;
        }

        $repaired = json_decode($line, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);

        if (! is_array($repaired)) {
            return null;
        }

        Log::warning('ClickHouse row contained invalid UTF-8; invalid bytes were replaced', [
            'line' => mb_substr(mb_convert_encoding($line, 'UTF-8', 'UTF-8'), 0, 200),
        ]);

        return $repaired;
    }

    /**
     * Разобрать ответ ClickHouse в формате JSONEachRow (NDJSON).
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseJsonEachRow(string $body): array
    {
        $rows = [];

        foreach (explode("\n", trim($body)) as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $decoded = $this->decodeRow($line);

            // Строку, которую не удалось разобрать, молча пропускать нельзя:
            // это исказило бы агрегаты, на которых агент строит вывод.
            if (! is_array($decoded)) {
                Log::error('ClickHouse returned an undecodable row', [
                    'line' => mb_substr($line, 0, 200),
                ]);

                throw DataSourceUnavailableException::clickHouse();
            }

            $rows[] = $decoded;
        }

        return $rows;
    }

    /**
     * Читающая учётная запись.
     *
     * Если она не настроена, чтение раньше шло под основной — с правом на запись:
     * ошибка в .env тихо снимала защиту базы, и заметить это было нечем. Теперь
     * запасной вход есть только в разработке и в тестах; в рабочем окружении
     * отсутствие читающей учётной записи — отказ, а не молчаливая подмена.
     */
    private function readonlyUsername(): string
    {
        $user = (string) config('services.clickhouse.readonly_username');

        if ($user === '' && ! app()->environment(['local', 'testing'])) {
            throw DataSourceUnavailableException::clickHouse(
                'Не задана читающая учётная запись ClickHouse (CLICKHOUSE_READONLY_USERNAME): чтение под учётной записью с правом записи запрещено.',
            );
        }

        return $user !== '' ? $user : $this->username;
    }

    private function readonlyPassword(): string
    {
        return (string) (config('services.clickhouse.readonly_username')
            ? config('services.clickhouse.readonly_password', '')
            : $this->password);
    }

    /**
     * Выполнить запрос на вставку данных.
     *
     * Доступно только из консольных команд выгрузки — см. command().
     *
     * @param  string  $table  Имя таблицы
     * @param  array<int, array<string, mixed>>  $rows  Данные для вставки
     * @return bool Всегда true при успехе — ClickHouse отвечает на INSERT
     *              пустым телом, и раньше это неотличимо читалось как
     *              провал (см. command()); теперь провал приходит
     *              исключением, а не искажённым false.
     *
     * @throws WriteAccessDeniedException если вызов пришёл не из консоли
     * @throws DataSourceUnavailableException если ClickHouse отклонил вставку
     */
    public function insert(string $table, array $rows): bool
    {
        if (empty($rows)) {
            return true;
        }

        $columns = implode(', ', array_keys($rows[0]));
        $values = [];

        foreach ($rows as $row) {
            $escaped = [];
            foreach ($row as $value) {
                if (is_null($value)) {
                    $escaped[] = 'NULL';
                } elseif (is_int($value) || is_float($value)) {
                    $escaped[] = $value;
                } else {
                    $escaped[] = "'".addslashes((string) $value)."'";
                }
            }
            $values[] = '('.implode(', ', $escaped).')';
        }

        $query = "INSERT INTO {$this->database}.{$table} ({$columns}) VALUES ".implode(', ', $values);

        // command() либо вставляет и молча возвращает [] (так отвечает
        // ClickHouse на INSERT), либо бросает исключение — третьего
        // не дано, и после этой строки успех уже случился.
        $this->command($query);

        return true;
    }

    /**
     * Быстрая вставка: формат TabSeparated, сжатие gzip, пакеты по 100 тысяч строк.
     *
     * Вдвое быстрее insert() и без потери знаков в дробных числах (см.
     * TabSeparated). Право на запись то же — только консоль.
     *
     * Строки — либо списки значений в порядке $columns, либо массивы с ключами-
     * именами столбцов; лишние ключи игнорируются, недостающие пишутся как NULL.
     *
     * @param  list<string>  $columns  имена столбцов таблицы
     * @param  iterable<array<int|string, mixed>>  $rows
     * @return int сколько строк отправлено
     *
     * @throws WriteAccessDeniedException если вызов пришёл не из консоли
     * @throws DataSourceUnavailableException если ClickHouse отклонил вставку
     */
    public function insertTsv(string $table, array $columns, iterable $rows, int $batch = 100000): int
    {
        $this->assertWritable($table);

        $lines = [];
        $sent = 0;

        foreach ($rows as $row) {
            $cells = [];

            foreach ($columns as $index => $column) {
                $cells[] = array_key_exists($column, $row) ? $row[$column] : ($row[$index] ?? null);
            }

            $lines[] = TabSeparated::row($cells);

            // Пачка уходит, как только набралась: миллион строк файла не
            // должен ждать в памяти, пока его дочитают.
            if (count($lines) >= $batch) {
                $sent += $this->insertTsvLines($table, $columns, $lines, $batch);
                $lines = [];
            }
        }

        return $sent + ($lines === [] ? 0 : $this->insertTsvLines($table, $columns, $lines, $batch));
    }

    /**
     * То же, но строки уже собраны (TabSeparated::row): сборка отделена от отправки,
     * чтобы загрузчик мог копить несколько дней и отправлять их одним запросом.
     *
     * @param  list<string>  $columns  имена столбцов таблицы
     * @param  iterable<string>  $lines  строки таблицы в формате TabSeparated, без перевода строки в конце
     * @return int сколько строк отправлено
     *
     * @throws WriteAccessDeniedException если вызов пришёл не из консоли
     * @throws DataSourceUnavailableException если ClickHouse отклонил вставку
     */
    public function insertTsvLines(string $table, array $columns, iterable $lines, int $batch = 100000): int
    {
        $this->assertWritable($table);

        $query = sprintf(
            'INSERT INTO %s.%s (%s) FORMAT TabSeparated',
            $this->database,
            $table,
            implode(', ', array_map(static fn (string $column): string => '`'.str_replace('`', '', $column).'`', $columns)),
        );

        $sent = 0;
        $pending = [];

        foreach ($lines as $line) {
            $pending[] = $line;

            if (count($pending) >= $batch) {
                $this->postTsv($query, implode("\n", $pending));
                $sent += count($pending);
                $pending = [];
            }
        }

        if ($pending !== []) {
            $this->postTsv($query, implode("\n", $pending));
            $sent += count($pending);
        }

        return $sent;
    }

    private function assertWritable(string $table): void
    {
        if (! $this->writesAllowed()) {
            Log::critical('Attempt to write to ClickHouse outside the console context', [
                'table' => $table,
            ]);

            throw WriteAccessDeniedException::outsideConsole('ClickHouse');
        }
    }

    /**
     * Отправить один пакет строк.
     */
    private function postTsv(string $query, string $body): void
    {
        $url = "http://{$this->host}:{$this->port}?".http_build_query(['query' => $query, 'database' => $this->database]);

        try {
            $response = $this->http($this->username, $this->password)
                ->withHeaders(['Content-Encoding' => 'gzip'])
                ->timeout(300)
                ->withBody((string) gzencode($body, 1), 'text/plain')
                ->post($url);
        } catch (\Throwable $exception) {
            throw DataSourceUnavailableException::clickHouse($exception->getMessage());
        }

        if (! $response->successful()) {
            Log::error('ClickHouse insert error', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

            throw DataSourceUnavailableException::clickHouse(
                'ClickHouse отклонил вставку (HTTP '.$response->status().'): '.mb_substr($response->body(), 0, 300),
            );
        }
    }

    /**
     * Создать таблицы для хранения данных 1С, если их нет.
     *
     * Доступно только из консольных команд выгрузки — см. command().
     *
     * @throws WriteAccessDeniedException если вызов пришёл не из консоли
     */
    public function ensureTables(): void
    {
        // Таблица для остатков
        $this->command("
            CREATE TABLE IF NOT EXISTS {$this->database}.stock (
                sku String,
                product_name String,
                category String,
                warehouse String,
                quantity Float64,
                reserved Float64,
                price Float64,
                updated_at DateTime DEFAULT now()
            ) ENGINE = ReplacingMergeTree()
            ORDER BY (sku, warehouse)
        ");

        // Таблица для продаж
        $this->command("
            CREATE TABLE IF NOT EXISTS {$this->database}.sales (
                date Date,
                sku String,
                product_name String,
                category String,
                warehouse String,
                quantity Float64,
                revenue Float64,
                cost Float64,
                margin Float64,
                document_id String,
                line_id UInt64 DEFAULT 0,
                hour Nullable(UInt8)
            ) ENGINE = MergeTree()
            -- Партиция на месяц.
            --
            -- Нужна не ради скорости, а ради повторяемости выгрузки.
            -- Продажи заливаются скользящим окном, и без партиций окно
            -- нельзя перезалить: удаление строк в ClickHouse — мутация,
            -- переписывающая куски целиком, а на миллионах строк это
            -- неприемлемо. Сброс партиции же трогает только метаданные.
            -- Пока партиций не было, повторный прогон ETL просто добавлял
            -- тот же месяц ещё раз, и выручка росла с каждым запуском.
            --
            -- Заодно и скорость: почти каждый запрос агента фильтрует
            -- по датам, и чужие месяцы перестают читаться вовсе.
            -- День, а не месяц.
            --
            -- Перезаливается партиция целиком, и её размер задаёт цену
            -- ночного прогона: с месячной приходилось тянуть из 1С весь
            -- месяц ради одного дня. Даты изменения 1С не публикует,
            -- поэтому день — наименьшая единица, которую можно перезалить
            -- повторяемо.
            PARTITION BY toYYYYMMDD(date)
            ORDER BY (date, sku)
        ");

        // Идентификатор строки в источнике.
        //
        // Нужен для сверки и докачки: одинаковые по содержанию строки продаж
        // в источнике настоящие (две одинаковые позиции в чеке), и удалять
        // дубли по содержанию нельзя, а по Id их можно отличить. Для таблиц,
        // созданных до появления столбца, он добавляется здесь же.
        $this->command("ALTER TABLE {$this->database}.sales ADD COLUMN IF NOT EXISTS line_id UInt64 DEFAULT 0");

        // Час продажи по времени чека (0–23, местное время источника); NULL — источник времени не отдаёт.
        $this->command("ALTER TABLE {$this->database}.sales ADD COLUMN IF NOT EXISTS hour Nullable(UInt8)");

        // Магазины: справочник складов с городом, форматом и площадью.
        $this->command("
            CREATE TABLE IF NOT EXISTS {$this->database}.stores (
                code String,
                name String,
                city String,
                format String,
                area_m2 Float64,
                opened Nullable(Date),
                is_distribution_center UInt8 DEFAULT 0,
                updated_at DateTime DEFAULT now()
            ) ENGINE = MergeTree()
            ORDER BY code
        ");

        // Колонки источника, которых витрина раньше не хранила: выгрузка обязана
        // принести всё, что есть в источнике, а не то, что понадобилось чату.
        $this->command("ALTER TABLE {$this->database}.stores ADD COLUMN IF NOT EXISTS ref_key String DEFAULT ''");
        $this->command("ALTER TABLE {$this->database}.stock ADD COLUMN IF NOT EXISTS line_id UInt64 DEFAULT 0");
        $this->command("ALTER TABLE {$this->database}.stock ADD COLUMN IF NOT EXISTS period Nullable(Date)");

        // Себестоимость единицы остатка из регистра себестоимости 1С; 0 — не известна.
        // Цена продажи (price) остаётся ценой продажи: это разные величины.
        $this->command("ALTER TABLE {$this->database}.stock ADD COLUMN IF NOT EXISTS unit_cost Float64 DEFAULT 0");

        // Справочник отделов обменной базы: код и название, как в источнике.
        $this->command("
            CREATE TABLE IF NOT EXISTS {$this->database}.department_list (
                code String,
                name String,
                ref_key String DEFAULT '',
                updated_at DateTime DEFAULT now()
            ) ENGINE = MergeTree()
            ORDER BY code
        ");

        // Карта «отдел → категория».
        //
        // Отдел есть только в 1С, категория — только в витрине, и связывает
        // их артикул. Сводить их на каждый вопрос значило тянуть из 1С весь
        // склад целиком: 80 342 строки и 37,4 МБ ради одного поля, которого
        // нет в постраничном методе. Карта строится один раз при выгрузке
        // и здесь же хранится — из пути ответа обращение к 1С уходит совсем.
        $this->command("
            CREATE TABLE IF NOT EXISTS {$this->database}.departments (
                department String,
                category String,
                skus UInt32,
                updated_at DateTime DEFAULT now()
            ) ENGINE = ReplacingMergeTree(updated_at)
            ORDER BY (department, category)
        ");

        // Таблица для номенклатуры
        $this->command("
            CREATE TABLE IF NOT EXISTS {$this->database}.nomenclature (
                sku String,
                name String,
                category String,
                unit String,
                price Float64,
                article String,
                is_active UInt8 DEFAULT 1,
                updated_at DateTime DEFAULT now()
            ) ENGINE = ReplacingMergeTree()
            ORDER BY sku
        ");

        $this->command("ALTER TABLE {$this->database}.nomenclature ADD COLUMN IF NOT EXISTS ref_key String DEFAULT ''");
        $this->command("ALTER TABLE {$this->database}.nomenclature ADD COLUMN IF NOT EXISTS is_folder UInt8 DEFAULT 0");

        // Таблица для заказов
        $this->command("
            CREATE TABLE IF NOT EXISTS {$this->database}.orders (
                order_id String,
                customer_name String,
                status String,
                total_amount Float64,
                items_count UInt32,
                warehouse String,
                created_at DateTime,
                updated_at DateTime
            ) ENGINE = MergeTree()
            ORDER BY (order_id, created_at)
        ");

        // Происхождение данных витрины.
        //
        // Витрина — копия 1С, и по самим числам не видно, из КАКОЙ 1С они
        // взяты. Подключение меняется на странице /one-c, а выгрузка после
        // этого может не выполниться ни разу — и тогда агент отвечает
        // числами прежней базы, честно подписывая их «Источник данных: 1С».
        // Числа настоящие, подпись верная по форме, база — другая, и
        // отличить это в ответе нельзя ничем.
        //
        // Отметка живёт рядом с данными, а не в базе приложения, намеренно:
        // она описывает содержимое витрины и обязана переезжать вместе с ним.
        $this->command("
            CREATE TABLE IF NOT EXISTS {$this->database}.etl_runs (
                finished_at DateTime,
                source_base_url String,
                source_odata_url String,
                sales_rows UInt64,
                full_reload UInt8
            ) ENGINE = MergeTree()
            ORDER BY finished_at
        ");
    }

    /**
     * Quick ping to check if ClickHouse is alive.
     *
     * @throws \RuntimeException If connection fails
     */
    public function ping(): void
    {
        $result = $this->query('SELECT 1 AS test');

        if (empty($result)) {
            throw new \RuntimeException('Empty response from ClickHouse');
        }
    }

    /**
     * Проверить подключение к ClickHouse.
     *
     * @return array{connected: bool, message: string}
     */
    public function checkConnection(): array
    {
        try {
            $this->ping();

            return [
                'connected' => true,
                'message' => 'ClickHouse connected',
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'message' => "ClickHouse error: {$e->getMessage()}",
            ];
        }
    }
}

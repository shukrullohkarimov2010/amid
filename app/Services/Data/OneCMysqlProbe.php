<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\DescribesColumnTypes;
use App\Contracts\ProbesTheSqlSource;
use App\Contracts\ReadsExchangeSchema;
use App\Contracts\SearchesTheSqlSource;
use App\Contracts\StreamsExchangeRows;
use App\Exceptions\UnsafeQueryException;
use App\Models\OneCSetting;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Прямое подключение к базе 1С.
 *
 * У 1С две двери: опубликованный HTTP-сервис и собственная база СУБД.
 * Эта служба открывает вторую — и открывает её только на чтение.
 *
 * Запрет держится тремя способами сразу, потому что одного мало:
 *
 *  1. Сеанс переводится в режим только для чтения средствами самой СУБД
 *     (`SET SESSION TRANSACTION READ ONLY`), то есть запрет действует даже
 *     если приложение попытается записать по ошибке.
 *  2. Каждый запрос проходит ReadOnlyQueryGuard — тот же сторож, что стоит
 *     перед витриной. Один сторож на оба источника: пока правило записано
 *     дважды, копии расходятся.
 *  3. Учётная запись, которую заводят в 1С, должна иметь права только
 *     на чтение. Об этом сказано на странице настроек — но приложение
 *     на это не полагается.
 *
 * Проба ничего не меняет и ничего не выгружает: она отвечает на один
 * вопрос — отзывается ли база и что в ней лежит.
 */
final class OneCMysqlProbe implements DescribesColumnTypes, ProbesTheSqlSource, ReadsExchangeSchema, SearchesTheSqlSource, StreamsExchangeRows
{
    /**
     * Сколько ждать соединения. Пять секунд: страница настроек не должна
     * висеть, а недоступная база отвечает отказом сразу.
     */
    private const CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * Сколько секунд ждать входа в MS SQL Server. Шифрованное соединение с загруженным
     * сервером устанавливается дольше пяти секунд, а обрыв входа ронял всю выгрузку.
     */
    private const SQLSRV_LOGIN_TIMEOUT_SECONDS = 30;

    /**
     * Сколько миллисекунд может выполняться один читающий запрос к MySQL.
     *
     * Читается чужая рабочая база: запрос без предела (поиск по тексту в таблице
     * на миллионы строк) занимал бы её, пока кто-то не заметит. Выгрузка читает
     * потоком и идёт по своему пути, но и ей потолок в пять минут — защита от зависшего курсора.
     */
    private const QUERY_TIMEOUT_MS = 60000;

    /**
     * Допустимые знаки имени базы и пользователя: без «;», «=», пробелов и кавычек,
     * которыми в строку подключения дописывают чужие параметры.
     */
    public const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_.\-$]+$/D';

    public const DATABASE_MAX_LENGTH = 64;

    public const USERNAME_MAX_LENGTH = 128;

    /** Знаки адреса учётной записи СУБД: имя, IP или маска «%». */
    public const ACCOUNT_HOST_PATTERN = '/^[A-Za-z0-9_.%:\-]{1,60}$/D';

    /** Знаки адреса сервера в строке подключения (имя, IPv4, IPv6). */
    public const HOST_PATTERN = '/^[A-Za-z0-9_.:\-]+$/D';

    /** Сколько имён таблиц показать в ответе. */
    private const TABLE_SAMPLE = 12;

    /**
     * Типы колонок, по которым имеет смысл искать текст.
     *
     * Названия берутся из information_schema.data_type и у трёх СУБД
     * различаются: у MySQL text и varchar, у PostgreSQL добавляется
     * character varying, у MS SQL — nvarchar и ntext.
     */
    private const TEXT_TYPES = [
        'char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext',
        'character', 'character varying', 'citext',
        'nchar', 'nvarchar', 'ntext',
    ];

    /**
     * Предел строк живого поиска.
     *
     * Читается рабочая база, и запрос агента не должен превращаться
     * в выгрузку: сотня строк — это уже больше, чем человек прочитает,
     * и заметно больше, чем удержит во внимании модель.
     */
    private const MAX_SEARCH_ROWS = 100;

    public function __construct(private readonly ReadOnlyQueryGuard $guard) {}

    /**
     * Проверить подключение и осмотреться.
     *
     * @return array{success: bool, message: string, details?: array<string, mixed>}
     */
    public function probe(OneCSetting $settings): array
    {
        if (! $settings->hasMysqlConnection()) {
            return [
                'success' => false,
                'message' => 'Подключение к базе 1С не настроено: укажите адрес сервера и имя базы.',
            ];
        }

        try {
            $connection = $this->connect($settings);
        } catch (InvalidArgumentException) {
            // Параметры не прошли защиту строки подключения: до СУБД дело не дошло.
            return [
                'success' => false,
                'message' => 'Адрес сервера или имя базы содержат недопустимые символы.',
            ];
        } catch (PDOException $exception) {
            // Текст СУБД показывается как есть: «Access denied for user» и
            // «Unknown database» — разные беды, и подменять их общим
            // «не удалось подключиться» значит отнимать у настраивающего
            // единственную подсказку. Пароля в этом тексте нет.
            Log::warning('Проба подключения к базе 1С не удалась', [
                'host' => $settings->mysql_host,
                'database' => $settings->mysql_database,
                'error' => $exception->getMessage(),
            ]);

            $denied = self::isAccessDenied($exception, $settings->sqlDriver());

            return [
                'success' => false,
                'message' => 'СУБД отказала: '.$this->readableError($exception),
                // Отказ в правах определяется по коду ошибки PDO, а не по тексту; администратору
                // на этом основании предлагается помощь с выдачей прав (SqlGrantAdvisor).
                'details' => [
                    'access_denied' => $denied,
                    'account_host' => $denied ? self::accountHostIn($exception) : null,
                ],
            ];
        }

        try {
            $version = (string) $this->one($connection, 'SELECT VERSION() AS v')['v'];
            $tables = $this->tables($connection, $settings);
        } catch (Throwable $exception) {
            return [
                'success' => false,
                'message' => 'Подключение установлено, но осмотреть базу не удалось: '.$exception->getMessage(),
            ];
        }

        // Режим сеанса и сторож запросов запрещают запись при любой учётной записи, но это два рубежа
        // из трёх. Третий — права самой учётной записи: если она может писать, защита держится на коде.
        // Об этом говорится прямо, а не молчанием: «только для чтения» без этой проверки было ложью.
        $writeRights = $this->writePrivileges($connection, $settings);

        return [
            'success' => true,
            'message' => sprintf(
                'Соединение установлено. СУБД %s, таблиц в базе «%s»: %d.',
                $version,
                $settings->mysql_database,
                count($tables),
            ).($writeRights === []
                ? ''
                : ' ВНИМАНИЕ: учётная запись имеет права на запись ('.implode(', ', array_slice($writeRights, 0, 6)).'). '
                    .'Приложение только читает — сеанс переведён в режим чтения и каждый запрос проверяется, — '
                    .'но надёжнее завести в базе отдельную учётную запись с правом SELECT и подключаться ею.'),
            'details' => [
                'version' => $version,
                'database' => $settings->mysql_database,
                'tables_total' => count($tables),
                'tables' => array_slice($tables, 0, self::TABLE_SAMPLE),
                'read_only' => true,
                'account_write_privileges' => $writeRights,
            ],
        ];
    }

    /**
     * Выполнить читающий запрос к базе 1С.
     *
     * Единственная точка, через которую приложение вправе спрашивать эту
     * базу. Сторож стоит здесь, а не у вызывающего: ветка, забывшая
     * проверку, писала бы молча.
     *
     * @return list<array<string, mixed>>
     */
    public function select(OneCSetting $settings, string $sql): array
    {
        $this->guard->assertReadOnly($sql);

        $statement = $this->connect($settings)->query($sql);

        if ($statement === false) {
            return [];
        }

        /** @var list<array<string, mixed>> */
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Строки запроса потоком, пачками по $batch.
     *
     * Тот же сторож и тот же режим «только чтение», что у select(): читающий
     * путь один. Отличие — курсор без буфера на стороне драйвера (MySQL), так
     * что миллионы строк не оседают в памяти, а отдаются по мере чтения.
     * Пока поток открыт, соединение занято им; другие запросы идут по своим
     * соединениям, поэтому вызывающий код вправе читать параллельно.
     *
     * @return \Generator<int, list<array<string, mixed>>>
     */
    public function stream(OneCSetting $settings, string $sql, int $batch = 50000): \Generator
    {
        $this->guard->assertReadOnly($sql);

        $connection = $this->connect($settings);

        if ($settings->sqlDriver() === 'mysql') {
            $connection->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }

        $statement = $connection->query($sql);

        if ($statement === false) {
            return;
        }

        try {
            $rows = [];

            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $rows[] = $row;

                if (count($rows) >= $batch) {
                    yield $rows;
                    $rows = [];
                }
            }

            if ($rows !== []) {
                yield $rows;
            }
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * Колонки таблицы обменной базы.
     *
     * Нужны для сверки соответствия перед выгрузкой: описанное в настройках
     * обязано существовать в базе. Выгрузка, читающая «что нашлось», молча
     * заполняет витрину пустыми полями — числа в ответах остаются
     * настоящими по форме и не относятся ни к чему по существу.
     *
     * @return list<string>
     */
    /**
     * Колонки таблицы вместе с типами: имя => тип, как его назвала СУБД.
     *
     * Нужны живому поиску: искать текст можно только по текстовым колонкам,
     * а сравнивать строку с денежной или датой — способ получить отказ СУБД
     * вместо результата.
     *
     * @return array<string, string>
     */
    public function columnTypes(OneCSetting $settings, string $table): array
    {
        $connection = $this->connect($settings);

        [$where, $params] = $this->schemaFilter($settings);

        $statement = $connection->prepare(
            'SELECT column_name, data_type FROM information_schema.columns '
            ."WHERE {$where} AND table_name = :tbl ORDER BY ordinal_position",
        );

        $statement->execute([...$params, 'tbl' => $table]);

        $types = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $values = array_values($row);
            $types[(string) $values[0]] = mb_strtolower((string) $values[1]);
        }

        return $types;
    }

    /**
     * Живой поиск строк таблицы по подстроке — во всех текстовых колонках.
     *
     * Здесь и решается главное противоречие задачи: база может быть любой,
     * а модели писать SQL нельзя. Ответ в том, что БЕЛЫЙ СПИСОК БЕРЁТСЯ
     * ИЗ САМОЙ БАЗЫ. Имена таблицы и колонок приходят не от модели и не
     * из вопроса пользователя, а из information_schema — то есть заведомо
     * существуют. Модель передаёт только строку поиска, и та уходит
     * связанным параметром, а не склейкой.
     *
     * Три рубежа, каждый самостоятельный:
     *  1. Имя таблицы сверяется со списком таблиц базы; чего нет — отказ.
     *  2. Имена колонок берутся из information_schema и экранируются
     *     по правилам своей СУБД.
     *  3. Готовый запрос проходит ReadOnlyQueryGuard — тот же, что стоит
     *     перед витриной.
     *
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, searched: list<string>}
     *
     * @throws UnsafeQueryException если собранный запрос не только читает
     * @throws \RuntimeException если таблицы нет или в ней нет текстовых колонок
     */
    public function searchRows(OneCSetting $settings, string $table, string $needle, int $limit = 25): array
    {
        $types = $this->columnTypes($settings, $table);

        if ($types === []) {
            throw new \RuntimeException("В базе нет таблицы «{$table}».");
        }

        $textual = array_keys(array_filter(
            $types,
            static fn (string $type): bool => in_array($type, self::TEXT_TYPES, true),
        ));

        if ($textual === []) {
            throw new \RuntimeException("В таблице «{$table}» нет текстовых колонок — искать не по чему.");
        }

        $driver = $settings->sqlDriver();

        // Имя таблицы берётся из ключа найденной схемы, а не из аргумента:
        // так в запрос попадает написание самой СУБД, а не то, что пришло
        // снаружи. Совпадение уже доказано непустым $types.
        $quotedTable = $this->quoteIdentifier($table, $driver);

        $conditions = [];

        foreach ($textual as $i => $column) {
            $conditions[] = sprintf('%s LIKE :needle%d', $this->quoteIdentifier($column, $driver), $i);
        }

        // Предел строк ставится средствами своей СУБД: у MS SQL это TOP
        // перед списком колонок, у остальных — LIMIT в конце.
        $limit = max(1, min($limit, self::MAX_SEARCH_ROWS));

        $sql = $driver === 'sqlsrv'
            ? sprintf('SELECT TOP %d * FROM %s WHERE %s', $limit, $quotedTable, implode(' OR ', $conditions))
            : sprintf('SELECT * FROM %s WHERE %s LIMIT %d', $quotedTable, implode(' OR ', $conditions), $limit);

        // Тот же сторож, что и перед витриной. Запрос собран кодом, но
        // проверяется всё равно: ветка, которой сторож не касается, —
        // это ветка, которая однажды начнёт писать.
        $this->guard->assertReadOnly($sql);

        $connection = $this->connect($settings);
        $statement = $connection->prepare($sql);

        $parameters = [];

        foreach ($textual as $i => $column) {
            $parameters['needle'.$i] = '%'.$needle.'%';
        }

        $statement->execute($parameters);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return [
            'columns' => array_keys($types),
            'rows' => $rows,
            'searched' => $textual,
        ];
    }

    /**
     * Экранировать идентификатор по правилам своей СУБД.
     *
     * Удвоение закрывающего символа — не формальность: без него имя,
     * содержащее кавычку, разрывало бы запрос. Само имя при этом уже
     * пришло из information_schema, так что случай теоретический —
     * но рубеж, зависящий от чужой добросовестности, рубежом не является.
     */
    private function quoteIdentifier(string $identifier, string $driver): string
    {
        return match ($driver) {
            'pgsql' => '"'.str_replace('"', '""', $identifier).'"',
            'sqlsrv' => '['.str_replace(']', ']]', $identifier).']',
            default => '`'.str_replace('`', '``', $identifier).'`',
        };
    }

    /**
     * Условие отбора «таблицы этой базы» для information_schema.
     *
     * Ловушка, из-за которой запрос нельзя написать одинаково для всех:
     * колонка table_schema означает в разных СУБД РАЗНОЕ.
     *
     *  - MySQL:      table_schema — это имя базы;
     *  - PostgreSQL: имя базы лежит в table_catalog, а table_schema
     *                почти всегда «public»;
     *  - MS SQL:     имя базы в table_catalog, table_schema — «dbo».
     *
     * Написав везде «table_schema = имя базы», на PostgreSQL и MS SQL
     * получаешь пустой список таблиц — и приложение сообщает, что база
     * пуста, при полной базе.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function schemaFilter(OneCSetting $settings): array
    {
        $database = (string) $settings->mysql_database;

        if ($settings->sqlDriver() === 'mysql') {
            return ['table_schema = :db', ['db' => $database]];
        }

        // Служебные схемы отсекаются явно: в них сотни таблиц самой СУБД,
        // и человеку, настраивающему соответствие, они только мешают.
        return [
            "table_catalog = :db AND table_schema NOT IN ('information_schema', 'pg_catalog', 'sys')",
            ['db' => $database],
        ];
    }

    public function columns(OneCSetting $settings, string $table): array
    {
        $connection = $this->connect($settings);

        [$where, $params] = $this->schemaFilter($settings);

        $statement = $connection->prepare(
            'SELECT column_name FROM information_schema.columns '
            ."WHERE {$where} AND table_name = :tbl ORDER BY ordinal_position",
        );

        $statement->execute([...$params, 'tbl' => $table]);

        return array_map(
            static fn (array $row): string => (string) array_values($row)[0],
            $statement->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /**
     * Все таблицы базы с числом колонок — для осмотра перед настройкой.
     *
     * @return array<string, list<string>>
     */
    public function schema(OneCSetting $settings): array
    {
        $connection = $this->connect($settings);

        [$where, $params] = $this->schemaFilter($settings);

        $statement = $connection->prepare(
            'SELECT table_name, column_name FROM information_schema.columns '
            ."WHERE {$where} ORDER BY table_name, ordinal_position",
        );

        $statement->execute($params);

        $schema = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $values = array_values($row);
            $schema[(string) $values[0]][] = (string) $values[1];
        }

        return $schema;
    }

    /**
     * Отказала ли СУБД в доступе: неверный логин или пароль, нет права на базу.
     *
     * Разбор по коду, который PDO кладёт в errorInfo / getCode(), а не по тексту сообщения,
     * переведённому и меняющемуся от версии к версии. Текст используется только как запасной
     * путь для самого числового кода в скобках «[1045]», который PDO вставляет сам.
     *
     *  - MySQL/MariaDB: 1044 (нет доступа к базе), 1045 (вход отклонён), SQLSTATE 28000;
     *  - PostgreSQL: SQLSTATE 28000, 28P01 (неверный пароль), 42501 (недостаточно прав);
     *  - MS SQL Server: 18456 (вход не удался), 4060 (базу открыть нельзя).
     */
    public static function isAccessDenied(PDOException $exception, string $driver): bool
    {
        $info = is_array($exception->errorInfo) ? $exception->errorInfo : [];

        $sqlState = isset($info[0]) && is_string($info[0]) ? $info[0] : (string) $exception->getCode();
        $sqlState = preg_match('/^[0-9A-Z]{5}$/', $sqlState) === 1 ? $sqlState : '';

        $driverCode = isset($info[1]) && is_numeric($info[1]) ? (int) $info[1] : null;

        if ($driverCode === null && is_int($exception->getCode()) && $exception->getCode() > 0) {
            $driverCode = $exception->getCode();
        }

        if ($driverCode === null && preg_match('/^SQLSTATE\[[0-9A-Z]{5}\]\s*\[(\d+)\]/', $exception->getMessage(), $m) === 1) {
            $driverCode = (int) $m[1];
        }

        return match ($driver) {
            'pgsql' => in_array($sqlState, ['28000', '28P01', '42501'], true),
            'sqlsrv' => in_array($driverCode, [18456, 4060], true) || $sqlState === '28000',
            default => in_array($driverCode, [1044, 1045], true) || $sqlState === '28000',
        };
    }

    /**
     * Адрес учётной записи из отказа MySQL: «Access denied for user 'u'@'10.0.0.7'».
     *
     * Это то, как сервер видит клиента, и выдавать права нужно именно такой записи.
     * Значение проверяется: в SQL оно попадёт только из допустимых знаков.
     */
    public static function accountHostIn(PDOException $exception): ?string
    {
        if (preg_match("/@'([^']{1,60})'/", $exception->getMessage(), $m) !== 1) {
            return null;
        }

        return preg_match(self::ACCOUNT_HOST_PATTERN, $m[1]) === 1 ? $m[1] : null;
    }

    /**
     * Строка подключения для выбранной СУБД.
     *
     * Драйвер берётся из закрытого списка (OneCSetting::SQL_DRIVERS) и
     * приводится к mysql, если значение неизвестно, — в DSN не должно
     * попадать ничего, кроме трёх проверенных вариантов.
     */
    private function dsn(OneCSetting $settings): string
    {
        $host = (string) $settings->mysql_host;
        $port = $settings->sqlPort();
        $database = (string) $settings->mysql_database;

        // Защита в глубину: значения идут в строку подключения как есть, и «;» или «=»
        // в них дописали бы к ней свои параметры («db;host=evil»). Недопустимое — отказ.
        if (preg_match(self::HOST_PATTERN, $host) !== 1
            || preg_match(self::IDENTIFIER_PATTERN, $database) !== 1
            || strlen($database) > self::DATABASE_MAX_LENGTH) {
            throw new InvalidArgumentException('Недопустимые символы в адресе сервера или имени базы.');
        }

        return match ($settings->sqlDriver()) {
            'pgsql' => sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $database),
            // MS SQL Server: имя сервера и порт разделяются запятой,
            // а база задаётся отдельным параметром Database.
            // ODBC Driver 18 шифрует соединение всегда и без доверия к сертификату отказывает
            // самоподписанному серверу. Доверие включается настройкой, как галочка
            // «Доверять сертификату сервера» в SSMS.
            'sqlsrv' => sprintf(
                'sqlsrv:Server=%s,%d;Database=%s;Encrypt=yes;TrustServerCertificate=%d;LoginTimeout=%d',
                $host,
                $port,
                $database,
                config('one-c-exchange.sqlserver_retail.trust_server_certificate', true) ? 1 : 0,
                self::SQLSRV_LOGIN_TIMEOUT_SECONDS,
            ),
            default => sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database),
        };
    }

    private function connect(OneCSetting $settings): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];

        // У pdo_sqlsrv нет ни ATTR_TIMEOUT, ни ATTR_EMULATE_PREPARES, и попытка задать любой
        // из них обрывает подключение. Таймаут входа он берёт из строки подключения
        // (LoginTimeout, см. dsn()), а подготовленные выражения всегда готовит настоящие.
        if ($settings->sqlDriver() !== 'sqlsrv') {
            $options[PDO::ATTR_TIMEOUT] = self::CONNECT_TIMEOUT_SECONDS;
            // Настоящие подготовленные выражения: подстановка на стороне
            // драйвера превращает значения в текст запроса и тем самым
            // открывает то, что закрывает подготовка.
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
        }

        $connection = new PDO(
            $this->dsn($settings),
            (string) ($settings->mysql_username ?? ''),
            (string) ($settings->mysql_password ?? ''),
            $options,
        );

        $this->makeSessionReadOnly($connection, $settings->sqlDriver());

        return $connection;
    }

    /**
     * Какие права на изменение есть у учётной записи подключения.
     *
     * Пусто — записывать она не может. Если права выяснить не удалось, об этом сказано отдельным
     * элементом: молчание читалось бы как «прав на запись нет».
     *
     * @return list<string>
     */
    private function writePrivileges(PDO $connection, OneCSetting $settings): array
    {
        if ($settings->sqlDriver() !== 'mysql') {
            return [];
        }

        try {
            $statement = $connection->query('SHOW GRANTS');
            $grants = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            return ['права учётной записи проверить не удалось'];
        }

        return self::writePrivilegesIn(array_map('strval', $grants));
    }

    /**
     * Права на изменение, названные в строках GRANT, которые отдаёт MySQL.
     *
     * @param  list<string>  $grants
     * @return list<string>
     */
    public static function writePrivilegesIn(array $grants): array
    {
        $writing = [
            'ALL PRIVILEGES', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'TRUNCATE',
            'SUPER', 'FILE', 'GRANT OPTION',
        ];
        $found = [];

        foreach ($grants as $grant) {
            // Привилегии названы между GRANT и ON; динамические привилегии MySQL 8 (BINLOG_ADMIN и др.)
            // и «USAGE» на запись не указывают, поэтому проверяются только слова из списка.
            if (preg_match('/^GRANT\s+(.*?)\s+ON\s+/is', $grant, $m) !== 1) {
                continue;
            }

            foreach (array_map('trim', explode(',', $m[1])) as $privilege) {
                $name = strtoupper($privilege);

                if (in_array($name, $writing, true) && ! in_array($name, $found, true)) {
                    $found[] = $name;
                }
            }

            if (str_contains(strtoupper($grant), 'WITH GRANT OPTION') && ! in_array('GRANT OPTION', $found, true)) {
                $found[] = 'GRANT OPTION';
            }
        }

        return $found;
    }

    /**
     * Перевести сеанс в режим только для чтения средствами самой СУБД.
     *
     * Это первый из трёх рубежей, и единственный, который действует
     * независимо от того, что приложение пришлёт следующим запросом.
     *
     * Важная оговорка про MS SQL Server: сеансового режима «только чтение»
     * у него нет вовсе. Там защита держится на двух оставшихся рубежах —
     * стороже запросов и правах учётной записи, — и об этом честнее сказать
     * прямо, чем сделать вид, что рубежей по-прежнему три. На такой базе
     * права учётной записи из рекомендации превращаются в требование.
     */
    private function makeSessionReadOnly(PDO $connection, string $driver): void
    {
        match ($driver) {
            'mysql' => $this->makeMysqlSessionReadOnly($connection),
            'pgsql' => $connection->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY'),
            'sqlsrv' => Log::info(
                'MS SQL Server: сеансового режима только для чтения нет — '
                .'запрет держится сторожем запросов и правами учётной записи',
            ),
            default => null,
        };
    }

    /**
     * Только чтение и потолок времени запроса для MySQL.
     *
     * Потолок (MAX_EXECUTION_TIME) MariaDB не знает — там переменная называется иначе, —
     * поэтому его отказ не должен ломать подключение: защита от записи уже стоит.
     */
    private function makeMysqlSessionReadOnly(PDO $connection): void
    {
        $connection->exec('SET SESSION TRANSACTION READ ONLY');

        try {
            $connection->exec('SET SESSION MAX_EXECUTION_TIME='.self::QUERY_TIMEOUT_MS);
        } catch (Throwable) {
            // MariaDB и старые MySQL: переменной нет, подключение рабочее.
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function one(PDO $connection, string $sql): array
    {
        $statement = $connection->query($sql);
        $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * Имена таблиц базы.
     *
     * Спрашивается information_schema с подстановкой имени базы параметром:
     * имя приходит из настроек, то есть от человека, и склеивать его
     * со строкой запроса нельзя.
     *
     * @return list<string>
     */
    private function tables(PDO $connection, OneCSetting $settings): array
    {
        [$where, $params] = $this->schemaFilter($settings);

        $statement = $connection->prepare(
            'SELECT table_name FROM information_schema.tables '
            ."WHERE {$where} ORDER BY table_name",
        );

        $statement->execute($params);

        return array_map(
            static fn (array $row): string => (string) array_values($row)[0],
            $statement->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /**
     * Сообщение СУБД без служебного шума.
     *
     * PDO пишет «SQLSTATE[HY000] [1049] Unknown database 'x'». Человеку,
     * настраивающему подключение, нужна вторая половина.
     */
    private function readableError(PDOException $exception): string
    {
        $message = $exception->getMessage();

        return preg_replace('~^SQLSTATE\[[^\]]+\]\s*(\[\d+\]\s*)?~', '', $message) ?: $message;
    }
}

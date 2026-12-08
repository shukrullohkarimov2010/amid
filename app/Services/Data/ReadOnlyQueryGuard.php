<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Exceptions\UnsafeQueryException;

/**
 * Статический анализатор SQL, гарантирующий, что запрос только читает данные.
 *
 * Это второй рубеж защиты. Первый — отдельный пользователь ClickHouse
 * с настройкой readonly=2 (см. ClickHouseService::readQuery), третий —
 * whitelist таблиц и колонок в AnalyticsSchema. Ни один из рубежей
 * не считается достаточным сам по себе.
 *
 * Ключевой приём: перед проверкой строковые литералы и закавыченные
 * идентификаторы маскируются. Без этого товар с названием «Набор DROP»
 * или категория «Select» приводили бы к ложному отклонению запроса,
 * а сама проверка ключевых слов оставалась бы обходимой через литерал.
 */
final class ReadOnlyQueryGuard
{
    /**
     * Инструкции, с которых разрешено начинать запрос.
     *
     * Всё остальное (INSERT, ALTER, CREATE, …) отклоняется на первом же шаге,
     * даже если далее в тексте нет запрещённых конструкций.
     */
    private const ALLOWED_PREFIXES = ['SELECT', 'WITH', 'DESCRIBE', 'DESC', 'SHOW', 'EXISTS'];

    /**
     * Ключевые слова, недопустимые в любом месте запроса.
     *
     * FORMAT запрещён намеренно: формат вывода задаёт сам ClickHouseService,
     * иначе инструмент мог бы сломать разбор ответа или выгрузить данные
     * в файл через INTO OUTFILE.
     */
    private const FORBIDDEN_KEYWORDS = [
        'INSERT', 'UPDATE', 'DELETE', 'ALTER', 'DROP', 'CREATE', 'TRUNCATE',
        'RENAME', 'ATTACH', 'DETACH', 'OPTIMIZE', 'GRANT', 'REVOKE', 'KILL',
        'SYSTEM', 'SET', 'SETTINGS', 'EXCHANGE', 'MOVE', 'FREEZE', 'BACKUP',
        'RESTORE', 'WATCH', 'INTO', 'USE', 'FORMAT', 'OUTFILE',
        // Исполнение хранимого кода и блокировки: к чтению данных отношения не имеют.
        'EXEC', 'EXECUTE', 'CALL', 'PREPARE', 'PROCEDURE', 'LOCK',
    ];

    /**
     * Табличные функции, дающие доступ к внешним ресурсам.
     *
     * Формально они «читающие», но открывают SSRF и чтение файлов
     * с хоста ClickHouse, поэтому запрещены наравне с записью.
     */
    private const FORBIDDEN_TABLE_FUNCTIONS = [
        'url', 'urlCluster', 'file', 'fileCluster', 'remote', 'remoteSecure',
        'cluster', 'clusterAllReplicas', 'mysql', 'postgresql', 'mongodb',
        'sqlite', 'redis', 'jdbc', 'odbc', 'hdfs', 'hdfsCluster', 's3',
        's3Cluster', 'gcs', 'azureBlobStorage', 'deltaLake', 'hudi', 'iceberg',
        'input', 'executable', 'executablePool', 'infile',
        // Источники строк без таблицы и функции, расходующие время и память впустую:
        // «numbers(1000000000000)» и «sleep(3)» читающими считаются, но съедают сервер.
        // Витрине они не нужны (исключение — проверка готовности, она сторожа не проходит).
        'numbers', 'numbers_mt', 'zeros', 'zeros_mt', 'generateRandom', 'view', 'merge',
        'sleep', 'sleepEachRow', 'dictGet', 'dictGetOrDefault', 'getSetting', 'hostName', 'currentUser', 'version',
        // Подключённая база 1С бывает MySQL, PostgreSQL и MS SQL: их функции чтения файлов, блокировок
        // и разведки тоже «читающие» по виду, но чтением данных не являются.
        'load_file', 'benchmark', 'get_lock', 'release_lock', 'release_all_locks', 'is_free_lock', 'is_used_lock',
        'pg_sleep', 'pg_read_file', 'pg_read_binary_file', 'pg_ls_dir', 'pg_stat_file', 'lo_import', 'lo_export',
        'dblink', 'dblink_connect', 'generate_series', 'xp_cmdshell', 'openrowset', 'opendatasource', 'openquery',
        'current_user', 'session_user', 'system_user', 'database', 'connection_id', 'user',
    ];

    /**
     * Служебные базы, раскрывающие устройство кластера и его пользователей.
     */
    private const FORBIDDEN_SCHEMAS = ['system', 'information_schema', 'mysql', 'performance_schema', 'sys', 'pg_catalog', 'master', 'msdb'];

    private const MAX_LENGTH = 20000;

    /**
     * Проверить запрос и вернуть его в нормализованном виде.
     *
     * @throws UnsafeQueryException если запрос может изменить данные
     *                              или обратиться к запрещённому источнику
     */
    public function assertReadOnly(string $sql): string
    {
        $normalized = trim($sql);

        if ($normalized === '') {
            throw UnsafeQueryException::notReadOnly('пустой запрос');
        }

        if (mb_strlen($normalized) > self::MAX_LENGTH) {
            throw UnsafeQueryException::notReadOnly('превышена максимальная длина запроса');
        }

        // Маскирование идёт первым шагом, и порядок здесь принципиален.
        // Все последующие проверки работают с замаскированным текстом,
        // потому что содержимое литералов — это данные: категория
        // «Скидка -- финал» или артикул «#123» обязаны проходить.
        // Проверка до маскирования отклоняла бы такие запросы, и защиту
        // отключили бы при первой же жалобе на нерабочий отчёт.
        $masked = $this->maskLiterals($normalized);

        // Незакрытая кавычка означает, что маскирование прошло не полностью
        // и дальнейший анализ ненадёжен — такой запрос доверия не заслуживает.
        if (preg_match('~[\'"`]~', $masked) === 1) {
            throw UnsafeQueryException::notReadOnly('незакрытый строковый литерал');
        }

        // Комментарии вне литералов отклоняются целиком: ни один
        // генерируемый нами запрос их не содержит, поэтому их появление —
        // признак постороннего ввода.
        if (preg_match('~(--|/\*|\#)~', $masked) === 1) {
            throw UnsafeQueryException::notReadOnly('комментарии в запросе запрещены');
        }

        $this->assertSingleStatement($masked);
        $this->assertAllowedPrefix($masked);
        $this->assertNoForbiddenKeywords($masked);
        // Имена в обратных и двойных кавычках — идентификаторы, а не строки: их
        // маскировать нельзя. «`system`.users» после маскировки выглядел как «@.users»
        // и проходил проверку схем, а «`mysql`(...)» — проверку табличных функций.
        $exposed = $this->exposeQuotedIdentifiers($normalized);

        $this->assertNoForbiddenTableFunctions($exposed);
        $this->assertNoForbiddenSchemas($exposed);

        return rtrim($normalized, "; \t\n\r");
    }

    /**
     * Проверить запрос, не бросая исключение.
     */
    public function isReadOnly(string $sql): bool
    {
        try {
            $this->assertReadOnly($sql);

            return true;
        } catch (UnsafeQueryException) {
            return false;
        }
    }

    /**
     * Заменить содержимое строковых литералов и закавыченных идентификаторов
     * на пустышки, сохранив структуру запроса.
     *
     * Обрабатываются три вида кавычек ClickHouse: одинарные (литералы),
     * двойные и обратные (идентификаторы). Экранирование — обратным слэшем.
     */
    /**
     * Текст запроса, в котором идентификаторы в кавычках записаны без них.
     *
     * В ClickHouse одинарные кавычки — строка, а обратные и двойные — имя.
     * Строки здесь заменяются, имена раскрываются: «`system`.users» становится
     * «system.users», и проверка схем и табличных функций видит его таким, каким
     * его увидит сам ClickHouse.
     */
    private function exposeQuotedIdentifiers(string $sql): string
    {
        $withoutStrings = (string) preg_replace("~'(?:[^'\\\\]|\\\\.)*'~s", '@', $sql);

        return (string) preg_replace(
            ['~`((?:[^`\\\\]|\\\\.)*)`~s', '~"((?:[^"\\\\]|\\\\.)*)"~s'],
            '$1',
            $withoutStrings,
        );
    }

    private function maskLiterals(string $sql): string
    {
        return (string) preg_replace(
            [
                "~'(?:[^'\\\\]|\\\\.)*'~s",
                '~"(?:[^"\\\\]|\\\\.)*"~s',
                '~`(?:[^`\\\\]|\\\\.)*`~s',
            ],
            ['@', '@', '@'],
            $sql,
        );
    }

    private function assertSingleStatement(string $masked): void
    {
        // Точка с запятой допустима только как завершающий символ:
        // всё остальное — попытка передать второй запрос.
        if (str_contains(rtrim($masked, "; \t\n\r"), ';')) {
            throw UnsafeQueryException::notReadOnly('допускается только один запрос');
        }
    }

    private function assertAllowedPrefix(string $masked): void
    {
        if (preg_match('~^\s*\(*\s*([A-Za-z]+)~', $masked, $matches) !== 1) {
            throw UnsafeQueryException::notReadOnly('не удалось определить тип запроса');
        }

        $prefix = strtoupper($matches[1]);

        if (! in_array($prefix, self::ALLOWED_PREFIXES, true)) {
            throw UnsafeQueryException::notReadOnly("инструкция {$prefix} запрещена");
        }
    }

    private function assertNoForbiddenKeywords(string $masked): void
    {
        foreach (self::FORBIDDEN_KEYWORDS as $keyword) {
            if (preg_match('~\b'.preg_quote($keyword, '~').'\b~i', $masked) === 1) {
                throw UnsafeQueryException::notReadOnly("ключевое слово {$keyword} запрещено");
            }
        }
    }

    private function assertNoForbiddenTableFunctions(string $masked): void
    {
        foreach (self::FORBIDDEN_TABLE_FUNCTIONS as $function) {
            // Функция распознаётся только по имени со скобкой, чтобы
            // колонка с именем input или file не блокировала запрос.
            if (preg_match('~\b'.preg_quote($function, '~').'\s*\(~i', $masked) === 1) {
                throw UnsafeQueryException::notReadOnly("табличная функция {$function}() запрещена");
            }
        }
    }

    private function assertNoForbiddenSchemas(string $masked): void
    {
        foreach (self::FORBIDDEN_SCHEMAS as $schema) {
            if (preg_match('~\b'.preg_quote($schema, '~').'\s*\.~i', $masked) === 1) {
                throw UnsafeQueryException::notReadOnly("доступ к схеме {$schema} запрещён");
            }
        }
    }
}

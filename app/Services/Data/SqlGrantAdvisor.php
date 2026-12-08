<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Models\OneCSetting;
use InvalidArgumentException;

/**
 * Готовый SQL для выдачи права чтения — подсказка администратору и единственный
 * источник операторов, которые выполняет MysqlReadGrantExecutor.
 *
 * Значения берутся только из проверенных идентификаторов (OneCMysqlProbe::IDENTIFIER_PATTERN)
 * и экранируются по правилам своей СУБД: бэктики и кавычки удваиваются. Никакого SQL от
 * пользователя здесь нет, и выдаётся только SELECT — без ALL, GRANT OPTION и «*.*».
 */
final class SqlGrantAdvisor
{
    /**
     * Подсказка для отказа в правах.
     *
     * Null, если имена не проходят проверку: подсказывать SQL из сомнительных значений нельзя.
     *
     * @return array{driver: string, database: string, username: string, account_host: string, sql: string}|null
     */
    public function advice(string $driver, string $database, string $username, ?string $accountHost, ?string $serverHost = null): ?array
    {
        if (! array_key_exists($driver, OneCSetting::SQL_DRIVERS) || ! $this->validIdentifiers($database, $username)) {
            return null;
        }

        $host = $this->accountHost($accountHost, $serverHost);

        return [
            'driver' => $driver,
            'database' => $database,
            'username' => $username,
            'account_host' => $host,
            'sql' => $this->sql($driver, $database, $username, $host),
        ];
    }

    /**
     * Адрес учётной записи: из отказа СУБД, иначе по адресу сервера — локальный сервер
     * видит клиента как «localhost», любой другой — как неизвестный адрес.
     */
    public function accountHost(?string $accountHost, ?string $serverHost = null): string
    {
        if ($accountHost !== null && preg_match(OneCMysqlProbe::ACCOUNT_HOST_PATTERN, $accountHost) === 1) {
            return $accountHost;
        }

        $server = strtolower((string) $serverHost);

        return in_array($server, ['localhost', '::1'], true) || str_starts_with($server, '127.') ? 'localhost' : '%';
    }

    /**
     * Два фиксированных оператора для MySQL/MariaDB: выдача SELECT и сброс кэша прав.
     *
     * @return array{0: string, 1: string}
     *
     * @throws InvalidArgumentException если имена не проходят проверку
     */
    public function mysqlStatements(string $database, string $username, string $accountHost): array
    {
        if (! $this->validIdentifiers($database, $username) || preg_match(OneCMysqlProbe::ACCOUNT_HOST_PATTERN, $accountHost) !== 1) {
            throw new InvalidArgumentException('Недопустимые символы в имени базы, пользователя или адреса учётной записи.');
        }

        return [
            sprintf('GRANT SELECT ON %s.* TO %s@%s', $this->backtick($database), $this->mysqlString($username), $this->mysqlString($accountHost)),
            'FLUSH PRIVILEGES',
        ];
    }

    /**
     * Шаблон создания пользователя, если его нет. Пароль — плейсхолдер: платформа пароль не придумывает.
     */
    public function createUserSql(string $username, string $accountHost): string
    {
        return sprintf("CREATE USER %s@%s IDENTIFIED BY '<ПАРОЛЬ>';", $this->mysqlString($username), $this->mysqlString($accountHost));
    }

    public function validIdentifiers(string $database, string $username): bool
    {
        return $database !== '' && strlen($database) <= OneCMysqlProbe::DATABASE_MAX_LENGTH
            && preg_match(OneCMysqlProbe::IDENTIFIER_PATTERN, $database) === 1
            && $username !== '' && strlen($username) <= OneCMysqlProbe::USERNAME_MAX_LENGTH
            && preg_match(OneCMysqlProbe::IDENTIFIER_PATTERN, $username) === 1;
    }

    private function sql(string $driver, string $database, string $username, string $accountHost): string
    {
        if ($driver === 'pgsql') {
            return sprintf(
                "GRANT CONNECT ON DATABASE %1\$s TO %2\$s;\nGRANT USAGE ON SCHEMA public TO %2\$s;\nGRANT SELECT ON ALL TABLES IN SCHEMA public TO %2\$s;",
                $this->doubleQuote($database),
                $this->doubleQuote($username),
            );
        }

        if ($driver === 'sqlsrv') {
            return sprintf(
                "USE %1\$s;\nCREATE USER %2\$s FOR LOGIN %2\$s;\nALTER ROLE db_datareader ADD MEMBER %2\$s;",
                $this->bracket($database),
                $this->bracket($username),
            );
        }

        [$grant, $flush] = $this->mysqlStatements($database, $username, $accountHost);

        return '-- Если пользователя ещё нет, сначала создайте его: '.$this->createUserSql($username, $accountHost)."\n{$grant};\n{$flush};";
    }

    private function backtick(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    private function mysqlString(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    private function doubleQuote(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    private function bracket(string $name): string
    {
        return '['.str_replace(']', ']]', $name).']';
    }
}

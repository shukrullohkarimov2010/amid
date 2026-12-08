<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\GrantsReadAccess;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Выдача права чтения в MySQL/MariaDB учётной записью администратора СУБД.
 *
 * Это не читающее подключение (в отличие от OneCMysqlProbe): сеанс не переводится в режим
 * «только чтение», потому что GRANT — запись. Допустимое здесь строго ограничено:
 *  - ровно два оператора из SqlGrantAdvisor::mysqlStatements — GRANT SELECT на ОДНУ базу
 *    ОДНОЙ учётной записи и FLUSH PRIVILEGES; ничего, что пришло бы от пользователя, кроме
 *    проверенных идентификаторов;
 *  - соединение закрывается сразу, пароль нигде не сохраняется и не попадает в исключения
 *    наружу: ошибка разбирается по коду, а её текст не уходит никуда.
 */
final class MysqlReadGrantExecutor implements GrantsReadAccess
{
    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const READ_TIMEOUT_SECONDS = 60;

    public function __construct(private readonly SqlGrantAdvisor $advisor) {}

    public function grantSelect(
        string $host,
        int $port,
        string $database,
        string $targetUser,
        string $accountHost,
        string $adminUser,
        #[\SensitiveParameter] string $adminPassword,
    ): array {
        try {
            [$grant, $flush] = $this->advisor->mysqlStatements($database, $targetUser, $accountHost);
        } catch (InvalidArgumentException) {
            return $this->result(false, 'failed');
        }

        if (preg_match(OneCMysqlProbe::HOST_PATTERN, $host) !== 1 || $port < 1 || $port > 65535) {
            return $this->result(false, 'failed');
        }

        $connection = null;

        try {
            // Без имени базы: у привилегированной записи доступ к ней может быть выдан иначе.
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];

            if (defined('PDO::MYSQL_ATTR_READ_TIMEOUT')) {
                $options[PDO::MYSQL_ATTR_READ_TIMEOUT] = self::READ_TIMEOUT_SECONDS;
            }

            $connection = new PDO(
                sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port),
                $adminUser,
                $adminPassword,
                $options,
            );

            $connection->exec($grant);
        } catch (PDOException $exception) {
            return $this->result(false, $this->classify($exception));
        } catch (Throwable) {
            return $this->result(false, 'failed');
        }

        // Право выдано. Сброс кэша прав нужен не всегда: у учётной записи может не быть права RELOAD,
        // а GRANT и без него вступает в силу, так что сбой здесь не отменяет выдачу.
        $flushed = true;

        try {
            $connection->exec($flush);
        } catch (Throwable) {
            $flushed = false;
        }

        $connection = null;

        return $this->result(true, 'ok', $flushed);
    }

    /**
     * Код отказа по номеру ошибки MySQL, а не по тексту.
     */
    private function classify(PDOException $exception): string
    {
        $info = is_array($exception->errorInfo) ? $exception->errorInfo : [];
        $code = isset($info[1]) && is_numeric($info[1]) ? (int) $info[1] : (is_int($exception->getCode()) ? $exception->getCode() : 0);

        return match (true) {
            $code === 1045 => 'login_failed',
            in_array($code, [1044, 1142, 1143, 1227], true) => 'no_grant_privilege',
            in_array($code, [1133, 1410], true) => 'user_missing',
            in_array($code, [2002, 2003, 2005, 2006, 2013], true) => 'unreachable',
            default => 'failed',
        };
    }

    /**
     * @return array{ok: bool, code: string, flushed: bool}
     */
    private function result(bool $ok, string $code, bool $flushed = false): array
    {
        return ['ok' => $ok, 'code' => $code, 'flushed' => $flushed];
    }
}

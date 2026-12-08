<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Кто умеет выдать учётной записи право ЧТЕНИЯ базы по просьбе администратора.
 *
 * Единственное место приложения, где допустима запись в чужую СУБД, и допустима строго:
 * ровно «GRANT SELECT на одну базу одной учётной записи» плюс сброс кэша прав. Отдельный
 * контракт нужен ради проверяемости — тесты подменяют исполнителя и не подключаются к СУБД.
 */
interface GrantsReadAccess
{
    /**
     * Выдать право SELECT на базу учётной записи 'target'@'account host'.
     *
     * Пароль привилегированной учётной записи используется только для этого вызова и нигде не
     * сохраняется. Коды результата: ok, login_failed, no_grant_privilege, user_missing,
     * unreachable, failed.
     *
     * @return array{ok: bool, code: string, flushed: bool}
     */
    public function grantSelect(
        string $host,
        int $port,
        string $database,
        string $targetUser,
        string $accountHost,
        string $adminUser,
        #[\SensitiveParameter] string $adminPassword,
    ): array;
}

<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\GrantsReadAccess;
use App\Models\User;
use App\Rules\SafeDatabaseHost;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * «Выдать права здесь»: администратор один раз вводит учётную запись администратора СУБД,
 * платформа выдаёт указанной учётной записи право SELECT на одну базу и проверяет подключение.
 *
 * Пароль администратора СУБД живёт в памяти на время вызова: не сохраняется ни в базе, ни в кэше,
 * ни в сессии, ни в журнале, ни в ответе. В журнал пишется только кто, куда, кому и чем кончилось.
 */
final class SqlGrantService
{
    public function __construct(
        private readonly GrantsReadAccess $executor,
        private readonly SqlGrantAdvisor $advisor,
    ) {}

    /**
     * Правила полей запроса на выдачу прав (общие для страницы «1С» и потока запросов).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            // Учётная запись администратора СУБД уходит в PDO как параметр, а не в строку подключения.
            'admin_username' => ['required', 'string', 'max:'.OneCMysqlProbe::USERNAME_MAX_LENGTH, 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'admin_password' => ['required', 'string', 'max:500'],
            'target_username' => ['required', 'string', 'max:'.OneCMysqlProbe::USERNAME_MAX_LENGTH, 'regex:'.OneCMysqlProbe::IDENTIFIER_PATTERN],
            'account_host' => ['required', 'string', 'regex:'.OneCMysqlProbe::ACCOUNT_HOST_PATTERN],
            'confirm' => ['required', 'accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'admin_username' => 'логин администратора СУБД',
            'admin_password' => 'пароль администратора СУБД',
            'target_username' => 'учётная запись для чтения',
            'account_host' => 'адрес учётной записи',
            'confirm' => 'подтверждение',
        ];
    }

    /**
     * @param  array{driver: string, host: string, port: int, database: string}  $target
     * @param  callable(): (array{ok: bool, message: string}|null)  $verify  обычная проверка подключения после выдачи
     * @return array{status: int, body: array<string, mixed>}
     */
    public function grant(
        User $admin,
        array $target,
        string $targetUser,
        string $accountHost,
        string $adminUser,
        #[\SensitiveParameter] string $adminPassword,
        callable $verify,
    ): array {
        $advice = $this->advisor->advice($target['driver'], $target['database'], $targetUser, $accountHost, $target['host']);

        if ($advice === null) {
            return $this->refuse(422, 'Имя базы, пользователя или адрес учётной записи содержат недопустимые символы.');
        }

        if ($target['driver'] !== 'mysql') {
            return $this->refuse(
                422,
                'Автоматическая выдача прав работает только для MySQL / MariaDB: выдайте права вручную по SQL-подсказке.',
                ['grant' => $advice],
            );
        }

        $hostCheck = Validator::make(['host' => $target['host']], ['host' => [new SafeDatabaseHost]]);

        if ($hostCheck->fails()) {
            return $this->refuse(422, (string) $hostCheck->errors()->first('host'));
        }

        $result = $this->executor->grantSelect(
            $target['host'],
            $target['port'],
            $target['database'],
            $targetUser,
            $advice['account_host'],
            $adminUser,
            $adminPassword,
        );

        Log::notice('Выдача права чтения в базе данных', [
            'user_id' => $admin->getKey(),
            'host' => $target['host'],
            'database' => $target['database'],
            'target_user' => $targetUser,
            'account_host' => $advice['account_host'],
            'result' => $result['code'],
        ]);

        if (! $result['ok']) {
            return $this->failure($result['code'], $targetUser, $advice['account_host']);
        }

        [$grant, $flush] = $this->advisor->mysqlStatements($target['database'], $targetUser, $advice['account_host']);

        return [
            'status' => 200,
            'body' => [
                'ok' => true,
                'message' => 'Право чтения (SELECT) выдано'.($result['flushed'] ? '.' : ', но сбросить кэш прав не удалось — права обычно действуют сразу.'),
                'executed_sql' => $grant.";\n".$flush.';',
                'probe' => $verify(),
            ],
        ];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function failure(string $code, string $targetUser, string $accountHost): array
    {
        if ($code === 'user_missing') {
            return [
                'status' => 200,
                'body' => [
                    'ok' => false,
                    'message' => 'Такой учётной записи на сервере нет. Создайте её (подставьте свой пароль) и выдайте право снова.',
                    'executed_sql' => null,
                    'probe' => null,
                    'needs_create_user' => true,
                    'create_user_sql' => $this->advisor->createUserSql($targetUser, $accountHost),
                ],
            ];
        }

        $message = match ($code) {
            'login_failed' => 'Не удалось войти учётной записью администратора СУБД: проверьте логин и пароль.',
            'no_grant_privilege' => 'У этой учётной записи нет права выдавать права другим. Войдите учётной записью администратора СУБД.',
            'unreachable' => 'Сервер базы данных недоступен: проверьте адрес и порт.',
            default => 'Не удалось выдать права. Выдайте их вручную по SQL-подсказке.',
        };

        return $this->refuse(200, $message);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{status: int, body: array<string, mixed>}
     */
    private function refuse(int $status, string $message, array $extra = []): array
    {
        return [
            'status' => $status,
            'body' => ['ok' => false, 'message' => $message, 'executed_sql' => null, 'probe' => null, ...$extra],
        ];
    }
}

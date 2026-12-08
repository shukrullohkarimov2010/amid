<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\ProbesTheSqlSource;
use App\Enums\DatabaseAccessStatus;
use App\Events\OneCSettingsUpdated;
use App\Models\DatabaseAccessRequest;
use App\Models\OneCSetting;
use App\Models\User;
use App\Rules\SafeDatabaseHost;
use App\Support\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Согласование запросов на подключение базы данных.
 *
 * Логин и пароль учётной записи попадают сюда только от администратора, живут
 * в памяти на время проверки и сохраняются единственным способом: в настройках
 * 1С в зашифрованном виде. В запрос, журнал, ответы и flash они не попадают.
 */
final class DatabaseAccessService
{
    public function __construct(
        private readonly ProbesTheSqlSource $probe,
        private readonly SqlGrantAdvisor $grantAdvisor,
    ) {}

    /**
     * Подать запрос от имени сотрудника.
     *
     * @param  array{db_driver: string, host: string, port: int|string, database: string, purpose?: string|null}  $data
     */
    public function submit(User $requester, array $data): DatabaseAccessRequest
    {
        $request = DatabaseAccessRequest::query()->create([
            'requester_id' => $requester->getKey(),
            'db_driver' => $data['db_driver'],
            'host' => $data['host'],
            'port' => (int) $data['port'],
            'database' => $data['database'],
            'purpose' => $data['purpose'] ?? null,
            'status' => DatabaseAccessStatus::Pending,
            'expires_at' => now()->addDays(DatabaseAccessRequest::LIFETIME_DAYS),
        ]);

        Log::info('Запрос на подключение базы данных создан', [
            'request_id' => $request->getKey(),
            'user_id' => $requester->getKey(),
            'driver' => $request->db_driver,
            'host' => $request->host,
            'database' => $request->database,
        ]);

        return $request;
    }

    /**
     * Проверить подключение с учётной записью, которую ввёл администратор.
     *
     * Сообщения не содержат внутренностей СУБД — ни путей, ни кодов, ни имён
     * учётных записей: человеку нужно понять, что поправить, а не прочитать
     * ответ сервера.
     *
     * @return array{ok: bool, message: string, warnings: list<string>, hasWritePrivileges: bool, tables: int|null, needs_grant: bool, grant?: array<string, string>}
     */
    public function check(DatabaseAccessRequest $request, string $username, string $password): array
    {
        // Адрес проверяется ещё раз: список разрешённых серверов мог измениться
        // с тех пор, как запрос был подан.
        $hostCheck = Validator::make(['host' => $request->host], ['host' => [new SafeDatabaseHost]]);

        if ($hostCheck->fails()) {
            return $this->failure((string) $hostCheck->errors()->first('host'));
        }

        $candidate = new OneCSetting([
            'sql_driver' => $request->db_driver,
            'mysql_host' => $request->host,
            'mysql_port' => $request->port,
            'mysql_database' => $request->database,
            'mysql_username' => $username,
            'mysql_password' => $password,
        ]);

        try {
            $result = $this->probe->probe($candidate);
        } catch (Throwable $exception) {
            Log::warning('Проверка запрошенной базы не удалась', [
                'request_id' => $request->getKey(),
                'exception' => $exception::class,
            ]);

            return $this->failure('Не удалось подключиться к базе. Проверьте адрес, порт, имя базы, логин и пароль.');
        }

        if (! $result['success']) {
            $denied = (bool) ($result['details']['access_denied'] ?? false);
            $failure = $this->failure($denied
                ? 'Доступ отклонён: проверьте логин и пароль или выдайте учётной записи право чтения.'
                : $this->safeFailureMessage($result['message']));

            // Отказ в правах (по коду ошибки СУБД): администратору предлагается готовый SQL и выдача прав здесь.
            $advice = $denied
                ? $this->grantAdvisor->advice($request->db_driver, $request->database, $username, $result['details']['account_host'] ?? null, $request->host)
                : null;

            return $advice === null ? $failure : [...$failure, 'needs_grant' => true, 'grant' => $advice];
        }

        $details = $result['details'] ?? [];
        $writePrivileges = array_values(array_map('strval', (array) ($details['account_write_privileges'] ?? [])));
        $tables = isset($details['tables_total']) ? (int) $details['tables_total'] : null;

        $warnings = [];

        if ($writePrivileges !== []) {
            $warnings[] = 'У учётной записи есть права на запись ('.implode(', ', array_slice($writePrivileges, 0, 6)).'). '
                .'Приложение только читает, но надёжнее подключаться учётной записью с правом SELECT.';
        }

        if ($request->db_driver !== 'mysql') {
            $warnings[] = 'Права учётной записи на запись для этой СУБД автоматически не проверяются: '
                .'убедитесь, что у неё есть только право чтения.';
        }

        return [
            'ok' => true,
            'message' => 'Соединение установлено.'.($tables === null ? '' : " Таблиц в базе: {$tables}."),
            'warnings' => $warnings,
            'hasWritePrivileges' => $writePrivileges !== [],
            'tables' => $tables,
            'needs_grant' => false,
        ];
    }

    /**
     * Итог обычной проверки подключения для показа человеку: без текста СУБД.
     *
     * @param  array{success: bool, message: string, details?: array<string, mixed>}  $probeResult
     * @return array{ok: bool, message: string}
     */
    public function summarizeProbe(array $probeResult): array
    {
        if (! $probeResult['success']) {
            $denied = (bool) ($probeResult['details']['access_denied'] ?? false);

            return [
                'ok' => false,
                'message' => $denied
                    ? 'Доступ отклонён: проверьте логин и пароль или выдайте учётной записи право чтения.'
                    : $this->safeFailureMessage($probeResult['message']),
            ];
        }

        $tables = isset($probeResult['details']['tables_total']) ? (int) $probeResult['details']['tables_total'] : null;

        return ['ok' => true, 'message' => 'Соединение установлено.'.($tables === null ? '' : " Таблиц в базе: {$tables}.")];
    }

    /**
     * Сохранить подключение, согласованное администратором.
     *
     * Проверки подключения и подтверждений выполнены вызывающим; здесь только
     * запись — и повторная проверка статуса под блокировкой, чтобы два
     * администратора не ответили на один запрос.
     */
    public function grant(DatabaseAccessRequest $request, User $admin, string $username, string $password, ?string $comment): OneCSetting
    {
        $setting = DB::transaction(function () use ($request, $admin, $username, $password, $comment): OneCSetting {
            $locked = $this->lockOpen($request);
            $active = OneCSetting::getActive();

            OneCSetting::where('is_active', true)->update(['is_active' => false]);

            $setting = OneCSetting::create([
                ...$this->carriedOver($active),
                'sql_driver' => $locked->db_driver,
                'mysql_host' => $locked->host,
                'mysql_port' => $locked->port,
                'mysql_database' => $locked->database,
                'mysql_username' => $username,
                'mysql_password' => $password,
                'updated_by' => $admin->getKey(),
                'is_active' => true,
            ]);

            $this->close($locked, DatabaseAccessStatus::Approved, $admin, $comment, $setting->getKey());

            return $setting;
        });

        Currency::forget();
        event(new OneCSettingsUpdated($setting, $admin->getKey()));

        Log::info('Запрос на подключение базы данных согласован', [
            'request_id' => $request->getKey(),
            'admin_id' => $admin->getKey(),
            'requester_id' => $request->requester_id,
            'driver' => $request->db_driver,
            'host' => $request->host,
            'database' => $request->database,
        ]);

        return $setting;
    }

    public function reject(DatabaseAccessRequest $request, User $admin, ?string $comment): void
    {
        DB::transaction(function () use ($request, $admin, $comment): void {
            $this->close($this->lockOpen($request), DatabaseAccessStatus::Rejected, $admin, $comment);
        });

        Log::info('Запрос на подключение базы данных отклонён', [
            'request_id' => $request->getKey(),
            'admin_id' => $admin->getKey(),
            'requester_id' => $request->requester_id,
        ]);
    }

    public function cancel(DatabaseAccessRequest $request): void
    {
        DB::transaction(function () use ($request): void {
            $locked = $this->lockOpen($request);
            $locked->forceFill(['status' => DatabaseAccessStatus::Cancelled])->save();
        });

        Log::info('Запрос на подключение базы данных отменён автором', [
            'request_id' => $request->getKey(),
            'user_id' => $request->requester_id,
        ]);
    }

    /**
     * Отозвать подключение: новая версия настроек без SQL-доступа.
     *
     * Отзывается только то подключение, что создано этим запросом и ещё
     * действует: если настройки 1С с тех пор менялись, отзывать нечего.
     */
    public function revoke(DatabaseAccessRequest $request, User $admin, ?string $comment): void
    {
        DB::transaction(function () use ($request, $admin, $comment): void {
            $locked = DatabaseAccessRequest::query()->lockForUpdate()->findOrFail($request->getKey());

            if ($locked->status !== DatabaseAccessStatus::Approved) {
                abort(409, 'Отозвать можно только действующее подключение.');
            }

            $active = OneCSetting::getActive();

            if ($active === null || $locked->one_c_setting_id === null || (int) $active->getKey() !== (int) $locked->one_c_setting_id) {
                abort(409, 'Это подключение уже заменено или изменено в настройках 1С — отзывать нечего.');
            }

            OneCSetting::where('is_active', true)->update(['is_active' => false]);

            $setting = OneCSetting::create([
                ...$this->carriedOver($active),
                'sql_driver' => 'mysql',
                'mysql_host' => null,
                'mysql_port' => 3306,
                'mysql_database' => null,
                'mysql_username' => null,
                'mysql_password' => null,
                'updated_by' => $admin->getKey(),
                'is_active' => true,
            ]);

            $locked->forceFill([
                'status' => DatabaseAccessStatus::Revoked,
                'decided_by' => $admin->getKey(),
                'decided_at' => now(),
                // Комментарий к согласованию не стирается, если при отзыве нового нет.
                'decision_comment' => $comment ?? $locked->decision_comment,
                'requester_seen_at' => null,
            ])->save();

            Currency::forget();
            event(new OneCSettingsUpdated($setting, $admin->getKey()));
        });

        Log::info('Подключение базы данных отозвано', [
            'request_id' => $request->getKey(),
            'admin_id' => $admin->getKey(),
            'requester_id' => $request->requester_id,
        ]);
    }

    /**
     * Запрос под блокировкой: ответить можно только на ждущий и не просроченный.
     */
    private function lockOpen(DatabaseAccessRequest $request): DatabaseAccessRequest
    {
        $locked = DatabaseAccessRequest::query()->lockForUpdate()->findOrFail($request->getKey());

        if ($locked->isOverdue() || $locked->status === DatabaseAccessStatus::Expired) {
            abort(409, 'Срок запроса истёк.');
        }

        if ($locked->status !== DatabaseAccessStatus::Pending) {
            abort(409, 'Запрос уже закрыт: '.mb_strtolower($locked->status->label()).'.');
        }

        return $locked;
    }

    private function close(DatabaseAccessRequest $request, DatabaseAccessStatus $status, User $admin, ?string $comment, ?int $settingId = null): void
    {
        $request->forceFill([
            'status' => $status,
            'decided_by' => $admin->getKey(),
            'decided_at' => now(),
            'decision_comment' => $comment,
            // Ответ новый — запросивший его ещё не видел.
            'requester_seen_at' => null,
            'one_c_setting_id' => $settingId,
        ])->save();
    }

    /**
     * Всё, что не относится к SQL-подключению, переходит в новую версию как есть.
     *
     * @return array<string, mixed>
     */
    private function carriedOver(?OneCSetting $active): array
    {
        return [
            'base_url' => $active?->base_url ?? 'http://localhost/1c/hs',
            'odata_url' => $active?->odata_url ?? 'http://localhost/1c/odata/standard.odata',
            'username' => $active?->username ?? 'exchange',
            'password' => $active?->password,
            'test_path' => $active?->test_path ?? '',
            'test_method' => $active?->test_method ?? 'GET',
            'verify_ssl' => $active?->verify_ssl ?? true,
            'ca_bundle_path' => $active?->ca_bundle_path,
            'departments_endpoint' => $active?->departments_endpoint ?? 'Catalog_Departments',
            'stock_endpoint' => $active?->stock_endpoint ?? 'Register_StockBalances',
            'sales_endpoint' => $active?->sales_endpoint ?? 'Document_Sales',
            'documents_endpoint' => $active?->documents_endpoint ?? 'Document_Invoices',
            'employees_endpoint' => $active?->employees_endpoint ?? 'Catalog_Employees',
            'currency' => $active?->currency ?? Currency::connected(),
        ];
    }

    /**
     * @return array{ok: bool, message: string, warnings: list<string>, hasWritePrivileges: bool, tables: int|null, needs_grant: bool, grant?: array<string, string>}
     */
    private function failure(string $message): array
    {
        return [
            'ok' => false,
            'message' => $message,
            'warnings' => [],
            'hasWritePrivileges' => false,
            'tables' => null,
            'needs_grant' => false,
        ];
    }

    /**
     * Короткая понятная причина вместо слов самой СУБД.
     */
    private function safeFailureMessage(string $probeMessage): string
    {
        $text = mb_strtolower($probeMessage);

        return match (true) {
            str_contains($text, 'access denied'), str_contains($text, 'authentication'), str_contains($text, 'password') => 'Доступ отклонён: проверьте логин и пароль.',
            str_contains($text, 'unknown database'), str_contains($text, 'does not exist'), str_contains($text, 'cannot open database') => 'Базы с таким именем на сервере нет.',
            str_contains($text, 'could not find driver') => 'На сервере приложения не установлен драйвер этой СУБД.',
            str_contains($text, 'refused'), str_contains($text, 'timed out'), str_contains($text, 'timeout'), str_contains($text, 'getaddrinfo'),
            str_contains($text, 'could not translate host'), str_contains($text, 'unknown mysql server host') => 'Сервер недоступен: проверьте адрес и порт.',
            str_contains($text, 'осмотреть базу не удалось') => 'Подключение установлено, но базу осмотреть не удалось: проверьте, что у учётной записи есть право чтения.',
            str_contains($text, 'не настроено') => 'Подключение не настроено: нет адреса сервера или имени базы.',
            default => 'Не удалось подключиться к базе. Проверьте адрес, порт, имя базы, логин и пароль.',
        };
    }
}

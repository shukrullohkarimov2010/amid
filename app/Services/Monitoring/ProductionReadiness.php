<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Проверка настроек, без которых приложение нельзя выпускать в работу.
 *
 * Каждая проверка — вопрос к конфигурации, а не к данным, и отвечает одним из трёх слов:
 * ok, warning или fail. Значения секретов сюда не попадают никогда: только факт «задан/не задан».
 *
 * Правила взяты из того, что реально ломалось при аудите: приложение под учётной записью
 * root с доступом ко всем схемам сервера, APP_DEBUG=true на «боевом» окружении, файловая
 * сессия и синхронная очередь при нескольких процессах.
 */
final class ProductionReadiness
{
    /**
     * @return list<array{id: string, status: string, message: string}>
     */
    public function checks(): array
    {
        $isProduction = app()->environment('production');

        return [
            $this->check(
                'app_env',
                $isProduction ? 'ok' : 'warning',
                $isProduction ? 'APP_ENV=production' : 'APP_ENV='.config('app.env').': для рабочего сервера нужен production',
            ),
            $this->check(
                'app_debug',
                config('app.debug') === true ? ($isProduction ? 'fail' : 'warning') : 'ok',
                config('app.debug') === true
                    ? 'APP_DEBUG=true: страницы ошибок раскрывают пути, настройки и фрагменты SQL'
                    : 'APP_DEBUG=false',
            ),
            $this->check(
                'app_key',
                config('app.key') ? 'ok' : 'fail',
                config('app.key') ? 'APP_KEY задан' : 'APP_KEY не задан: сессии и шифрование не работают',
            ),
            $this->check(
                'app_url_https',
                str_starts_with((string) config('app.url'), 'https://') ? 'ok' : ($isProduction ? 'fail' : 'warning'),
                str_starts_with((string) config('app.url'), 'https://') ? 'APP_URL использует https' : 'APP_URL без https',
            ),
            $this->check(
                'session_cookie_secure',
                config('session.secure') === true ? 'ok' : ($isProduction ? 'fail' : 'warning'),
                config('session.secure') === true ? 'SESSION_SECURE_COOKIE=true' : 'SESSION_SECURE_COOKIE=false: cookie сессии уйдёт и по http',
            ),
            $this->check(
                'session_driver',
                in_array(config('session.driver'), ['file', 'array', 'cookie'], true) ? 'warning' : 'ok',
                'SESSION_DRIVER='.config('session.driver').(in_array(config('session.driver'), ['file', 'array', 'cookie'], true) ? ': при нескольких процессах нужен database или redis' : ''),
            ),
            $this->check(
                'cache_store',
                in_array(config('cache.default'), ['file', 'array'], true) ? 'warning' : 'ok',
                'CACHE_STORE='.config('cache.default').(in_array(config('cache.default'), ['file', 'array'], true) ? ': замки и выключатели не общие для процессов — нужен database или redis' : ''),
            ),
            $this->check(
                'queue_connection',
                config('queue.default') === 'sync' ? 'warning' : 'ok',
                'QUEUE_CONNECTION='.config('queue.default').(config('queue.default') === 'sync' ? ': задания выполняются прямо в запросе пользователя' : ''),
            ),
            $this->databaseUserCheck(),
            $this->check(
                'llm_key',
                $this->llmKeyIsSet() ? 'ok' : 'fail',
                $this->llmKeyIsSet() ? 'ключ выбранной модели задан' : 'ключ выбранной облачной модели не задан',
            ),
            $this->check(
                'clickhouse_readonly_account',
                config('services.clickhouse.readonly_username') ? 'ok' : 'warning',
                config('services.clickhouse.readonly_username')
                    ? 'для запросов агента задана отдельная учётная запись ClickHouse'
                    : 'отдельная учётная запись ClickHouse только на чтение не задана: запрет записи держится кодом и readonly=2',
            ),
            $this->check(
                'storage_link',
                is_link(public_path('storage')) || is_dir(public_path('storage')) ? 'ok' : 'warning',
                is_link(public_path('storage')) || is_dir(public_path('storage')) ? 'public/storage создан' : 'public/storage не создан (php artisan storage:link)',
            ),
        ];
    }

    /**
     * @return array{ok: bool, failed: int, warnings: int, checks: list<array{id: string, status: string, message: string}>}
     */
    public function summary(): array
    {
        $checks = $this->checks();
        $failed = count(array_filter($checks, static fn (array $c): bool => $c['status'] === 'fail'));
        $warnings = count(array_filter($checks, static fn (array $c): bool => $c['status'] === 'warning'));

        return ['ok' => $failed === 0, 'failed' => $failed, 'warnings' => $warnings, 'checks' => $checks];
    }

    /**
     * Отвечает ли база приложения. Текст ошибки наружу не отдаётся: в нём бывают адрес сервера и имя пользователя.
     */
    public function databaseResponds(): bool
    {
        try {
            DB::connection()->select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function databaseUserCheck(): array
    {
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");

        if ($driver === 'sqlite') {
            return $this->check('database_user', 'ok', 'sqlite: отдельной учётной записи нет');
        }

        $user = strtolower((string) config("database.connections.{$connection}.username"));
        $privileged = in_array($user, ['root', 'postgres', 'sa', 'admin'], true);

        return $this->check(
            'database_user',
            $privileged ? 'fail' : 'ok',
            $privileged
                ? "приложение подключено к базе под привилегированной учётной записью «{$user}»: нужна отдельная с правами только на свою схему"
                : 'приложение подключено под отдельной учётной записью',
        );
    }

    private function llmKeyIsSet(): bool
    {
        return match (config('services.llm.driver')) {
            'openai' => (bool) config('services.openai.api_key'),
            'anthropic' => (bool) config('services.anthropic.api_key'),
            default => true,
        };
    }

    /**
     * @return array{id: string, status: string, message: string}
     */
    private function check(string $id, string $status, string $message): array
    {
        return ['id' => $id, 'status' => $status, 'message' => $message];
    }
}

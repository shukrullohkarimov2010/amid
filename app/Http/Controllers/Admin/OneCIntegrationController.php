<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Contracts\ProbesTheSqlSource;
use App\Events\OneCSettingsUpdated;
use App\Exceptions\ReadOnlyViolationException;
use App\Http\Controllers\Controller;
use App\Models\OneCSetting;
use App\Rules\SafeDatabaseHost;
use App\Rules\SecureUrl;
use App\Rules\ValidCaBundlePath;
use App\Services\Analytics\ConnectedSource;
use App\Services\Analytics\MartCoverage;
use App\Services\Analytics\MartRefreshStatus;
use App\Services\Analytics\MartSync;
use App\Services\Analytics\MartSyncLauncher;
use App\Services\Analytics\TableGroups;
use App\Services\Data\DatabaseAccessService;
use App\Services\Data\LiveSalesWindow;
use App\Services\Data\OneCMysqlProbe;
use App\Services\Data\OneCService;
use App\Services\Data\SqlGrantAdvisor;
use App\Services\Data\SqlGrantService;
use App\Support\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin controller for 1C integration management.
 *
 * Настройки 1С хранятся в БД (one_c_settings) и доступны с любого ПК.
 * Пароль шифруется с использованием встроенного шифрования Laravel.
 * Поддерживается версионирование: каждая запись — новая версия настроек.
 */
final class OneCIntegrationController extends Controller
{
    public function __construct(
        private readonly OneCService $oneC,
        private readonly ProbesTheSqlSource $mysql,
    ) {}

    /**
     * Загрузить данные подключённой базы в чат вручную.
     *
     * Нужно, когда подключение сохранено давно, а витрина осталась от другой
     * базы, и для обновления данных по расписанию, которого пока нет.
     */
    public function sync(MartSync $sync, MartSyncLauncher $launcher): JsonResponse
    {
        if (OneCSetting::getActive() === null) {
            return response()->json(['success' => false, 'message' => 'Подключение не сохранено — сначала заполните страницу «1С».'], 422);
        }

        if ($sync->isRunning()) {
            return response()->json(['success' => true, 'message' => 'Загрузка уже идёт.']);
        }

        // Отдельным процессом, а не через очередь: он не зависит от воркера, и
        // оборвавшаяся загрузка продолжается с последнего сверенного дня.
        $how = $launcher->start();

        return response()->json([
            'success' => true,
            'message' => $how === 'process'
                ? 'Загрузка запущена.'
                : 'Загрузка поставлена в очередь: для неё нужен запущенный обработчик очереди (php artisan queue:work).',
        ], 202);
    }

    /**
     * Ход и итог загрузки данных в витрину, и что в витрине сейчас лежит.
     */
    public function syncStatus(Request $request, ConnectedSource $connected, MartCoverage $coverage, MartRefreshStatus $refresh): JsonResponse
    {
        $described = $connected->describe($request->user());

        return response()->json([
            'sync' => $described['sync'],
            'mart' => $described['mart'],
            'mismatched' => $described['mismatched'],
            'can_sync' => $described['can_sync'],
            // Что в витрине и по какое число. Пока загрузка идёт или только что
            // закончилась, кэш пропускается: панель должна показать новое сразу.
            'coverage' => $coverage->describe($this->loadIsFresh($described['sync'])),
            // Как обновляется витрина: включено ли автообновление, последний запуск и не молчит ли планировщик.
            'refresh' => $refresh->describe(),
        ]);
    }

    /**
     * Продажи за последний час прямо из базы-источника, минуя витрину.
     *
     * Только чтение через тот же слой, что и выгрузка; без кэша — данные живые.
     * Состояния: ok, empty, no_time, unsupported, unavailable, not_configured.
     */
    public function liveHour(LiveSalesWindow $live): JsonResponse
    {
        return response()->json($live->read())->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Идёт ли загрузка или закончилась меньше двух минут назад.
     *
     * @param  array{state?: string, finished_at?: string}|null  $sync
     */
    private function loadIsFresh(?array $sync): bool
    {
        if ($sync === null) {
            return false;
        }

        if (($sync['state'] ?? null) === 'running') {
            return true;
        }

        $finished = $sync['finished_at'] ?? null;

        if (! is_string($finished) || $finished === '') {
            return false;
        }

        try {
            return Carbon::parse($finished)->gt(now()->subMinutes(2));
        } catch (\Throwable) {
            return false;
        }
    }

    private function autoSyncEnabled(): bool
    {
        return (bool) config('one-c-exchange.auto_sync', true);
    }

    /**
     * Проверить прямое подключение к базе 1С.
     *
     * Отдельно от проверки HTTP-сервиса: это две разные двери, и работающая
     * одна ничего не говорит о второй. Общая кнопка «проверить» скрывала бы
     * ровно то, ради чего проверку и нажимают.
     */
    public function testMysql(Request $request, SqlGrantAdvisor $advisor): JsonResponse
    {
        $settings = OneCSetting::getActive();

        if ($settings === null) {
            return response()->json([
                'success' => false,
                'message' => 'Настройки не сохранены — сначала сохраните форму.',
            ]);
        }

        $result = $this->mysql->probe($settings);

        Log::info('Проверка подключения к базе 1С', [
            'user_id' => $request->user()?->getAuthIdentifier(),
            'host' => $settings->mysql_host,
            'database' => $settings->mysql_database,
            'success' => $result['success'],
        ]);

        // Отказ в правах (по коду ошибки СУБД): администратору — готовый SQL и «Выдать права здесь».
        $advice = ! $result['success'] && ($result['details']['access_denied'] ?? false)
            ? $advisor->advice($settings->sqlDriver(), (string) $settings->mysql_database, (string) $settings->mysql_username, $result['details']['account_host'] ?? null, (string) $settings->mysql_host)
            : null;

        // Служебные подробности отказа наружу не идут.
        if (! $result['success']) {
            unset($result['details']);
        }

        return response()->json($advice === null
            ? [...$result, 'needs_grant' => false]
            : [...$result, 'needs_grant' => true, 'grant' => $advice]);
    }

    /**
     * Выдать учётной записи подключения право чтения — учётной записью администратора СУБД, введённой один раз.
     *
     * Только MySQL / MariaDB; пароль администратора СУБД нигде не сохраняется.
     */
    public function grant(Request $request, SqlGrantService $grants, DatabaseAccessService $access): JsonResponse
    {
        $validator = Validator::make($request->all(), SqlGrantService::rules(), [], SqlGrantService::attributes());

        if ($validator->fails()) {
            return response()->json(['ok' => false, 'message' => (string) $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $settings = OneCSetting::getActive();

        if ($settings === null || ! $settings->hasMysqlConnection()) {
            return response()->json(['ok' => false, 'message' => 'Подключение к базе не сохранено — сначала заполните и сохраните форму.'], 422);
        }

        $targetUser = (string) $request->input('target_username');

        $outcome = $grants->grant(
            $request->user(),
            [
                'driver' => $settings->sqlDriver(),
                'host' => (string) $settings->mysql_host,
                'port' => $settings->sqlPort(),
                'database' => (string) $settings->mysql_database,
            ],
            $targetUser,
            (string) $request->input('account_host'),
            (string) $request->input('admin_username'),
            (string) $request->input('admin_password'),
            // Обычная проверка — только если выдано той учётной записи, что сохранена в настройках: её пароль уже есть.
            fn (): ?array => $settings->mysql_username === $targetUser
                ? $access->summarizeProbe($this->mysql->probe($settings))
                : null,
        );

        return response()->json($outcome['body'], $outcome['status']);
    }

    /**
     * Show the 1C integration settings page.
     */
    public function index(MartCoverage $coverage, TableGroups $groups): View
    {
        $settings = OneCSetting::getActive();
        $history = OneCSetting::with('updatedBy')->latest()->take(10)->get();
        // Первая отрисовка панели витрины: только то, что уже в кэше, без обращения к ClickHouse.
        // Нет в кэше — панель покажет заглушку и сразу запросит статус.
        $martCoverage = $coverage->cached();

        // Группы данных: из кэша; если его нет, но витрина недавно отвечала, проверяются сейчас. Когда витрина молчит,
        // страница не ждёт десятки обращений, а показывает, что проверка ещё не выполнялась.
        $tableGroups = $groups->cached() ?? ($martCoverage !== null ? $groups->snapshot() : null);

        return view('admin.one-c.index', compact('settings', 'history', 'martCoverage', 'tableGroups'));
    }

    /**
     * Test the current 1C connection.
     */
    public function test(Request $request): JsonResponse
    {
        $settings = OneCSetting::getActive();
        if ($settings === null) {
            return response()->json([
                'success' => false,
                'message' => 'Не удалось подключиться к серверу 1С. Проверьте настройки.',
            ]);
        }

        $url = rtrim($settings->base_url, '/').$settings->test_path;
        try {
            $response = $this->oneC->read(
                $url,
                $settings->test_method,
                [],
                $request->user()?->getAuthIdentifier(),
            );

            if ($response->successful()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Соединение установлено',
                ]);
            }

            Log::warning('1C connection test returned an unsuccessful response', [
                'url' => $url,
                'error' => '1C returned an unsuccessful HTTP response',
                'status' => $response->status(),
                'user_id' => $request->user()?->getAuthIdentifier(),
                'timestamp' => now()->toIso8601String(),
            ]);
        } catch (ReadOnlyViolationException $exception) {
            Log::warning('1C READ-ONLY VIOLATION ATTEMPT', [
                'user_id' => $request->user()?->getAuthIdentifier(),
                'method' => $settings->test_method,
                'url' => $url,
                'ip' => $request->ip(),
                'timestamp' => now()->toIso8601String(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Операция запрещена: режим только для чтения.',
            ], 403);
        } catch (\Throwable $exception) {
            Log::error('1C connection test failed', [
                'url' => $url,
                'error' => $exception->getMessage(),
                'status' => null,
                'user_id' => $request->user()?->getAuthIdentifier(),
                'timestamp' => now()->toIso8601String(),
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Не удалось подключиться к серверу 1С. Проверьте настройки.',
        ]);
    }

    /**
     * Update 1C connection settings.
     *
     * Создаёт новую запись в БД (версионирование).
     * Предыдущая запись деактивируется.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'base_url' => ['required', 'string', 'max:500', new SecureUrl],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:500'],
            'test_path' => ['nullable', 'string', 'max:500', 'starts_with:/', 'not_regex:/\.\.|[#?]|^\s|\s$/'],
            'test_method' => ['required', 'in:GET,HEAD'],
            'verify_ssl' => ['required', 'boolean'],
            'ca_bundle_path' => ['nullable', 'string', 'max:500', 'required_if:verify_ssl,false', new ValidCaBundlePath],
            'odata_url' => ['nullable', 'string', 'max:500', new SecureUrl],
            'departments_endpoint' => ['nullable', 'string', 'max:255'],
            'stock_endpoint' => ['nullable', 'string', 'max:255'],
            'sales_endpoint' => ['nullable', 'string', 'max:255'],
            'documents_endpoint' => ['nullable', 'string', 'max:255'],
            'employees_endpoint' => ['nullable', 'string', 'max:255'],
            // Прямое подключение к базе 1С. Всё необязательно: у кого
            // опубликован HTTP-сервис, второй двери может и не быть.
            // Закрытый список: из него берётся знак валюты на экране.
            'currency' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', array_keys(Currency::SYMBOLS))],
            'mysql_host' => ['nullable', 'string', 'max:255', new SafeDatabaseHost],
            'mysql_port' => ['nullable', 'integer', 'between:1,65535'],
            'mysql_database' => ['nullable', 'string', 'max:'.OneCMysqlProbe::DATABASE_MAX_LENGTH, 'regex:'.OneCMysqlProbe::IDENTIFIER_PATTERN],
            'mysql_username' => ['nullable', 'string', 'max:'.OneCMysqlProbe::USERNAME_MAX_LENGTH, 'regex:'.OneCMysqlProbe::IDENTIFIER_PATTERN],
            // Форма драйвер не передаёт; если пришёл — только из закрытого списка.
            'sql_driver' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(OneCSetting::SQL_DRIVERS))],
            'mysql_password' => ['nullable', 'string', 'max:500'],
        ]);

        $previousFingerprint = OneCSetting::getActive()?->dataSourceFingerprint();

        $settings = DB::transaction(function () use ($validated, $request): OneCSetting {
            $activeSettings = OneCSetting::getActive();
            $password = $validated['password'] ?? '';

            if ($password === '' && $activeSettings !== null) {
                $password = $activeSettings->password ?? '';
            }

            // Пустой пароль базы означает «не менять», как и у HTTP-сервиса:
            // форма показывает его звёздочками, и пустое поле при сохранении
            // соседней настройки иначе стирало бы сохранённый пароль.
            $mysqlPassword = $validated['mysql_password'] ?? '';

            if ($mysqlPassword === '' && $activeSettings !== null) {
                $mysqlPassword = $activeSettings->mysql_password ?? '';
            }

            OneCSetting::where('is_active', true)->update(['is_active' => false]);

            return OneCSetting::create([
                'base_url' => rtrim($validated['base_url'], '/'),
                'username' => $validated['username'] ?? '',
                'password' => $password,
                'test_path' => $validated['test_path'] ?? '',
                'test_method' => $validated['test_method'],
                'verify_ssl' => (bool) $validated['verify_ssl'],
                'ca_bundle_path' => $validated['ca_bundle_path'] ?? null,
                'updated_by' => $request->user()?->getAuthIdentifier(),
                'odata_url' => rtrim($validated['odata_url'] ?? '', '/'),
                'departments_endpoint' => $validated['departments_endpoint'] ?? 'Catalog_Departments',
                'stock_endpoint' => $validated['stock_endpoint'] ?? 'Register_StockBalances',
                'sales_endpoint' => $validated['sales_endpoint'] ?? 'Document_Sales',
                'documents_endpoint' => $validated['documents_endpoint'] ?? 'Document_Invoices',
                'employees_endpoint' => $validated['employees_endpoint'] ?? 'Catalog_Employees',
                // Не выбрана — остаётся прежней: сохранение соседней настройки
                // не должно сбрасывать валюту базы.
                // Поле пришло пустым — выбрано «Без валюты» (null). Поля нет вовсе
                // (запрос не с этой формы) — остаётся прежняя валюта.
                'currency' => array_key_exists('currency', $validated)
                    ? $validated['currency']
                    : ($activeSettings?->currency ?? Currency::connected()),
                // Форма СУБД не выбирает: драйвер сохраняется из текущей версии,
                // иначе каждое сохранение страницы сбрасывало бы его на mysql.
                'sql_driver' => ($validated['sql_driver'] ?? null) ?: ($activeSettings?->sqlDriver() ?? 'mysql'),
                'mysql_host' => $validated['mysql_host'] ?? null,
                'mysql_port' => $validated['mysql_port'] ?? 3306,
                'mysql_database' => $validated['mysql_database'] ?? null,
                'mysql_username' => $validated['mysql_username'] ?? null,
                'mysql_password' => $mysqlPassword,
                'is_active' => true,
            ]);
        });

        // Валюта запоминается на запрос: после смены настройки она должна
        // читаться заново, а не из памяти прежней.
        Currency::forget();

        event(new OneCSettingsUpdated($settings, $request->user()?->getAuthIdentifier()));

        // Чат отвечает по витрине. Сменилась база — витрина наполняется из
        // неё сама, без ручного запуска команды.
        $syncing = $previousFingerprint !== $settings->dataSourceFingerprint() && $this->autoSyncEnabled();

        if ($syncing) {
            app(MartSyncLauncher::class)->start();
        }

        return redirect()
            ->route('one-c.index')
            ->with('success', 'Настройки 1С сохранены. Подключение можно проверить кнопкой "Проверить подключение".'
                .($syncing ? ' Данные подключённой базы загружаются в чат — ход загрузки виден в окне «Источник данных».' : ''));
    }
}

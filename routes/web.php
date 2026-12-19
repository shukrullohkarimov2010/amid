<?php

use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\CategorySearchController;
use App\Http\Controllers\Admin\OneCIntegrationController;
use App\Http\Controllers\Admin\RolePermissionController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Api\AgentChatController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Web\AlertsController;
use App\Http\Controllers\Web\AlertsRulesController;
use App\Http\Controllers\Web\CategoryProductsController;
use App\Http\Controllers\Web\ConversationController;
use App\Http\Controllers\Web\ConversationExportController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\DashboardsController;
use App\Http\Controllers\Web\DashboardsExportController;
use App\Http\Controllers\Web\DashboardsSharesController;
use App\Http\Controllers\Web\DashboardsVersionsController;
use App\Http\Controllers\Web\DashboardsWidgetsController;
use App\Http\Controllers\Web\DatabaseAccessRequestController;
use App\Http\Controllers\Web\LlmChoicesController;
use App\Http\Controllers\Web\ProductStoresController;
use App\Http\Controllers\Web\RoleWorkspaceController;
use App\Http\Controllers\Web\ScheduledReportsController;
use App\Http\Controllers\Web\SourceStatusController;
use App\Http\Controllers\Web\StoreDeadStockController;
use App\Http\Controllers\Web\StoreShortagesController;
use App\Http\Controllers\Web\TablePageController;
use App\Http\Controllers\Web\UploadedDatasetController;
use App\Http\Middleware\EnsureOneCReadOnly;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('welcome');

// Dashboard
Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/workspace/category-manager', [RoleWorkspaceController::class, 'categoryManager'])
        ->middleware('role.access:category-manager')
        ->name('workspace.category-manager');
    Route::get('/workspace/client', [RoleWorkspaceController::class, 'client'])
        ->middleware('role.access:client')
        ->name('workspace.client');
    Route::get('/workspace/marketer', [RoleWorkspaceController::class, 'marketer'])
        ->middleware('role.access:marketer')
        ->name('workspace.marketer');
    Route::get('/workspace/financial-analyst', [RoleWorkspaceController::class, 'financialAnalyst'])
        ->middleware('role.access:financial-analyst')
        ->name('workspace.financial-analyst');

    Route::middleware('can:manage-one-c')->group(function () {
        Route::get('/one-c', [OneCIntegrationController::class, 'index'])->name('one-c.index');
        Route::get('/one-c/edit', [OneCIntegrationController::class, 'index'])->name('one-c.edit');
        Route::put('/one-c', [OneCIntegrationController::class, 'update'])->name('one-c.update');
        Route::post('/one-c/test', [OneCIntegrationController::class, 'test'])
            ->middleware(['throttle:'.config('one-c.test_throttle', '10,1'), EnsureOneCReadOnly::class])
            ->name('one-c.test');
        // Проверка второй двери — прямого подключения к базе 1С.
        // Ограничение частоты то же: подбор пароля к чужой базе через
        // эту кнопку должен упираться в него так же, как и к сервису.
        Route::post('/one-c/mysql-test', [OneCIntegrationController::class, 'testMysql'])
            ->middleware(['throttle:'.config('one-c.test_throttle', '10,1'), EnsureOneCReadOnly::class])
            ->name('one-c.mysql-test');
        // «Выдать права здесь»: SELECT для учётной записи чтения от имени администратора СУБД,
        // чьи логин и пароль вводятся один раз и не сохраняются. Предел частоты тот же, что и у проверки.
        Route::post('/one-c/grant', [OneCIntegrationController::class, 'grant'])
            ->middleware('throttle:'.config('one-c.test_throttle', '10,1').',one-c-grant')
            ->name('one-c.grant');
        // Загрузка данных подключённой базы в витрину, из которой отвечает чат.
        Route::post('/one-c/sync', [OneCIntegrationController::class, 'sync'])
            ->middleware('throttle:6,1')
            ->name('one-c.sync');
        // Продажи за последний час прямо из базы-источника, минуя витрину. Читает чужую рабочую базу,
        // поэтому не чаще шести раз в минуту на администратора.
        Route::get('/one-c/live-hour', [OneCIntegrationController::class, 'liveHour'])
            ->middleware('throttle:6,1,one-c-live-hour')
            ->name('one-c.live-hour');
        // Ход и итог загрузки: показывается на странице «1С» и опрашивается, пока она идёт.
        Route::get('/one-c/sync-status', [OneCIntegrationController::class, 'syncStatus'])
            ->name('one-c.sync-status');
    });
});

// Запросы на подключение базы данных: сотрудник просит, администратор решает.
// Видят запрос только администратор и автор — проверяет DatabaseAccessRequestPolicy.
// Статические пути стоят выше {databaseAccessRequest}, чтобы «create» и «inbox»
// не разобрались как идентификатор.
Route::middleware(['auth', 'verified'])->prefix('db-access')->name('db-access.')->group(function (): void {
    // Подбор пароля к чужой базе через проверку упирается в тот же предел, что и страница «1С».
    // Префикс счётчика свой: без него все throttle одного пользователя делят один счётчик.
    $probeThrottle = 'throttle:'.config('one-c.test_throttle', '10,1').',db-access-probe';

    Route::get('/', [DatabaseAccessRequestController::class, 'index'])->name('index');
    Route::get('/create', [DatabaseAccessRequestController::class, 'create'])
        ->middleware('can:request-db-access')
        ->name('create');
    Route::post('/', [DatabaseAccessRequestController::class, 'store'])
        ->middleware(['can:request-db-access', 'throttle:'.config('one-c.db_access_store_throttle', '5,60').',db-access-store'])
        ->name('store');
    Route::get('/inbox', [DatabaseAccessRequestController::class, 'inbox'])
        ->middleware('can:manage-one-c')
        ->name('inbox');

    Route::get('/{databaseAccessRequest}', [DatabaseAccessRequestController::class, 'show'])
        ->whereNumber('databaseAccessRequest')
        ->name('show');
    Route::post('/{databaseAccessRequest}/cancel', [DatabaseAccessRequestController::class, 'cancel'])
        ->whereNumber('databaseAccessRequest')
        ->name('cancel');

    Route::middleware('can:manage-one-c')->group(function () use ($probeThrottle): void {
        Route::post('/{databaseAccessRequest}/test', [DatabaseAccessRequestController::class, 'test'])
            ->middleware($probeThrottle)
            ->whereNumber('databaseAccessRequest')
            ->name('test');
        Route::post('/{databaseAccessRequest}/grant', [DatabaseAccessRequestController::class, 'grant'])
            ->middleware('throttle:'.config('one-c.test_throttle', '10,1').',db-access-grant')
            ->whereNumber('databaseAccessRequest')
            ->name('grant');
        Route::post('/{databaseAccessRequest}/approve', [DatabaseAccessRequestController::class, 'approve'])
            ->middleware($probeThrottle)
            ->whereNumber('databaseAccessRequest')
            ->name('approve');
        Route::post('/{databaseAccessRequest}/reject', [DatabaseAccessRequestController::class, 'reject'])
            ->whereNumber('databaseAccessRequest')
            ->name('reject');
        Route::post('/{databaseAccessRequest}/revoke', [DatabaseAccessRequestController::class, 'revoke'])
            ->whereNumber('databaseAccessRequest')
            ->name('revoke');
    });
});

Route::middleware(['auth', 'verified', 'role.access:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', AdminDashboardController::class)->name('dashboard');
    Route::get('/users', [UserManagementController::class, 'index'])->name('users.index');
    Route::get('/users/create', [UserManagementController::class, 'create'])->name('users.create');
    Route::post('/users', [UserManagementController::class, 'store'])->name('users.store');
    Route::get('/users/{user}', [UserManagementController::class, 'show'])->name('users.show');
    Route::get('/users/{user}/edit', [UserManagementController::class, 'edit'])->name('users.edit');
    Route::put('/users/{user}', [UserManagementController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [UserManagementController::class, 'destroy'])->name('users.destroy');

    // Категории витрины для закрепления за пользователем.
    Route::get('/categories', CategorySearchController::class)->middleware('throttle:60,1')->name('categories.search');

    // Права ролей: администратор включает и выключает возможности ролям.
    Route::get('/roles', [RolePermissionController::class, 'index'])->name('roles.index');
    Route::put('/roles', [RolePermissionController::class, 'update'])->name('roles.update');
    Route::post('/roles/{role}/reset', [RolePermissionController::class, 'reset'])->name('roles.reset');
    Route::get('/roles/{permission}/categories', [RolePermissionController::class, 'categories'])->name('roles.categories');
    Route::put('/roles/{permission}/categories', [RolePermissionController::class, 'updateCategories'])->name('roles.categories.update');
});

// Analytics
Route::get('/analytics', [AnalyticsController::class, 'index'])
    ->middleware(['auth', 'verified', 'can:view-analytics'])
    ->name('analytics');

// Chat (Web — сессионная аутентификация)
Route::get('/chat', function () {
    // The chat UI ships its logic inline, so a cached copy of this document is
    // a cached copy of the application. Laravel's default "no-cache, private"
    // still allows the bfcache to restore the old page (and its old JS) when
    // the tab is navigated back to; no-store is what actually forbids that.
    return response()
        ->view('chat')
        ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
        ->header('Pragma', 'no-cache');
})->middleware(['auth', 'verified'])->name('chat');

// Предел частоты для чата: пусто — предела нет (значение по умолчанию).
//
// Собирается списком, а не строкой «throttle:», потому что пустая настройка
// в виде «throttle:» — это неверное правило, и Laravel отверг бы маршрут
// целиком: чат перестал бы отвечать вовсе вместо работы без ограничения.
$chatThrottle = ((string) config('chat.stream_throttle', '')) === ''
    ? []
    : ['throttle:'.config('chat.stream_throttle')];

Route::middleware(['auth', 'verified'])->prefix('chat')->name('chat.')->group(function () use ($chatThrottle) {
    // Предел частоты по умолчанию выключен: чат не ограничивается.
    //
    // Middleware добавляется, только если предел задан явно
    // (CHAT_STREAM_THROTTLE=20,1). Пустая настройка не превращается
    // в «throttle:» — такое правило Laravel отверг бы на разборе маршрута,
    // и чат перестал бы отвечать вовсе вместо того, чтобы работать без
    // ограничения.
    Route::post('/stream', [AgentChatController::class, 'stream'])
        ->middleware($chatThrottle)
        ->name('stream');

    // Передача диалога другому пользователю. Стоит выше маршрута
    // с одним параметром намеренно: {conversation}/share иначе
    // разобрался бы как показ диалога с именем «share».
    // Подсказка получателей ищет по именам и почте всех пользователей, а регистрация открыта: предел частоты
    // с собственным счётчиком не даёт перебором двухбуквенных запросов быстро собрать список адресов.
    Route::get('/recipients', [ConversationExportController::class, 'recipients'])
        ->middleware('throttle:20,1,chat-recipients')
        ->name('recipients');
    Route::post('/conversations/{conversation}/share', [ConversationExportController::class, 'store'])
        ->name('conversations.share');

    // Загруженные файлы как источник для чата. /activate и /deactivate
    // стоят раньше {dataset}, чтобы «deactivate» не разобрался как id.
    Route::get('/datasets', [UploadedDatasetController::class, 'index'])->name('datasets.index');
    Route::post('/datasets', [UploadedDatasetController::class, 'store'])->name('datasets.store');
    Route::post('/datasets/deactivate', [UploadedDatasetController::class, 'deactivate'])->name('datasets.deactivate');
    Route::post('/datasets/{dataset}/activate', [UploadedDatasetController::class, 'activate'])->name('datasets.activate');
    Route::delete('/datasets/{dataset}', [UploadedDatasetController::class, 'destroy'])->name('datasets.destroy');

    // Состояние наполнения витрины для плашки вверху чата: пока витрина заполняется, страница
    // опрашивает его и показывает оставшиеся минуты.
    Route::get('/source-status', SourceStatusController::class)->name('source-status');

    Route::post('/category-products', CategoryProductsController::class)->name('category-products');

    // Окно «по магазинам» для строки товара в таблице показателей: цифры считает витрина, без языковой модели.
    Route::post('/product-stores', ProductStoresController::class)->name('product-stores');

    // Окно «чего не хватает» для строки магазина в таблице нехватки: перечень считает витрина, без языковой модели.
    Route::post('/store-shortages', StoreShortagesController::class)->name('store-shortages');

    // Окно «что залежалось» для строки магазина или склада: перечень считает витрина, без языковой модели.
    Route::post('/store-dead-stock', StoreDeadStockController::class)->name('store-dead-stock');

    // Страница таблицы «Все показатели»: тот же запрос витрины со сдвигом, без языковой модели.
    Route::post('/table-page', TablePageController::class)->name('table-page');

    // Модели для переключателя в шапке чата (локальная / облачная) с названием каждой.
    Route::get('/models', LlmChoicesController::class)->name('models');

    Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations.index');
    Route::delete('/conversations', [ConversationController::class, 'destroyAll'])->name('conversations.clear');
    Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
    Route::patch('/conversations/{conversation}', [ConversationController::class, 'update'])->name('conversations.update');
    Route::delete('/conversations/{conversation}', [ConversationController::class, 'destroy'])->name('conversations.destroy');
    // Закрепить / открепить чат (не более 20 закреплённых на пользователя).
    Route::patch('/conversations/{conversation}/pin', [ConversationController::class, 'pin'])->name('conversations.pin');
    // Очистить диалог: сообщения удаляются, сам диалог и его название остаются.
    Route::delete('/conversations/{conversation}/messages', [ConversationController::class, 'clearMessages'])->name('conversations.clear-messages');
    // Ответвить в новом чате: копия переписки до выбранного ответа ассистента включительно.
    Route::post('/conversations/{conversation}/branch', [ConversationController::class, 'branch'])->name('conversations.branch');
});

// Переданные диалоги: снимок переписки вместе с графиками и виджетами.
// Читают их только участники передачи — проверяет ConversationExportPolicy.
Route::middleware(['auth', 'verified'])->prefix('shared')->name('shared.')->group(function (): void {
    Route::get('/', [ConversationExportController::class, 'index'])->name('index');
    Route::get('/{export}', [ConversationExportController::class, 'show'])->name('show');
    Route::delete('/{export}', [ConversationExportController::class, 'destroy'])->name('revoke');
});

// Постоянные дашборды: личные, с версиями, открываются другому человеку или роли.
// Чужой и недоступный дашборд отвечает 404 (DashboardPolicy). Числа виджетов считаются при открытии
// по правам смотрящего, а не владельца. Статические пути стоят выше {dashboard}.
Route::middleware(['auth', 'verified'])->prefix('dashboards')->name('dashboards.')->group(function (): void {
    Route::get('/', [DashboardsController::class, 'index'])->name('index');
    Route::post('/', [DashboardsController::class, 'store'])->name('store');
    // Список дашбордов, куда можно добавить виджет, и само добавление спецификации виджета из чата.
    Route::get('/options', [DashboardsController::class, 'options'])->name('options');
    Route::post('/widgets', [DashboardsWidgetsController::class, 'save'])->name('widgets.save');
    // Сборка дашборда по описанию: модель предлагает, код проверяет каждый виджет. Дорогая операция — предел по пользователю.
    Route::post('/design', [DashboardsController::class, 'design'])->middleware('throttle:10,1,dashboard-design')->name('design');

    Route::get('/{dashboard}', [DashboardsController::class, 'show'])->whereNumber('dashboard')->name('show');
    Route::patch('/{dashboard}', [DashboardsController::class, 'update'])->whereNumber('dashboard')->name('update');
    Route::delete('/{dashboard}', [DashboardsController::class, 'destroy'])->whereNumber('dashboard')->name('destroy');

    Route::get('/{dashboard}/versions', [DashboardsVersionsController::class, 'index'])->whereNumber('dashboard')->name('versions.index');
    Route::post('/{dashboard}/versions/{number}/restore', [DashboardsVersionsController::class, 'restore'])
        ->whereNumber(['dashboard', 'number'])
        ->name('versions.restore');

    // Каждый расчёт идёт в витрину: предел по пользователю, чтобы страница не превратилась в нагрузку.
    Route::get('/{dashboard}/widgets/{index}', [DashboardsWidgetsController::class, 'show'])
        ->middleware('throttle:240,1,dashboard-widget')
        ->whereNumber(['dashboard', 'index'])
        ->name('widgets.show');
    Route::post('/{dashboard}/widgets', [DashboardsWidgetsController::class, 'store'])->whereNumber('dashboard')->name('widgets.store');
    Route::delete('/{dashboard}/widgets/{index}', [DashboardsWidgetsController::class, 'destroy'])
        ->whereNumber(['dashboard', 'index'])
        ->name('widgets.destroy');
    Route::post('/{dashboard}/widgets/{index}/move', [DashboardsWidgetsController::class, 'move'])
        ->whereNumber(['dashboard', 'index'])
        ->name('widgets.move');

    // Выгрузка: числа считаются заново по правам смотрящего. Каждая выгрузка — расчёт в витрину, поэтому предел по пользователю.
    Route::get('/{dashboard}/export', [DashboardsExportController::class, 'dashboard'])
        ->middleware('throttle:6,1,dashboard-export')
        ->whereNumber('dashboard')
        ->name('export');
    Route::get('/{dashboard}/widgets/{index}/export', [DashboardsExportController::class, 'widget'])
        ->middleware('throttle:30,1,dashboard-export-widget')
        ->whereNumber(['dashboard', 'index'])
        ->name('widgets.export');

    Route::post('/{dashboard}/shares', [DashboardsSharesController::class, 'store'])->whereNumber('dashboard')->name('shares.store');
    Route::delete('/{dashboard}/shares/{share}', [DashboardsSharesController::class, 'destroy'])
        ->whereNumber(['dashboard', 'share'])
        ->name('shares.destroy');
});

// Оповещения и отчёты по расписанию: правило или отчёт считает запрос по правам владельца и пишет события.
// Видит и меняет их только владелец (AlertOwnershipPolicy), чужое — 404.
Route::middleware(['auth', 'verified'])->prefix('alerts')->name('alerts.')->group(function (): void {
    Route::get('/', [AlertsController::class, 'index'])->name('index');
    Route::post('/events/read-all', [AlertsController::class, 'readAll'])->name('events.read-all');
    // Выбранные события разом: повтор из свёрнутой строки или все события одного правила.
    Route::post('/events/read-many', [AlertsController::class, 'readMany'])->name('events.read-many');
    Route::post('/events/{event}/read', [AlertsController::class, 'read'])->whereNumber('event')->name('events.read');

    Route::get('/rules/create', [AlertsRulesController::class, 'create'])->name('rules.create');
    Route::post('/rules', [AlertsRulesController::class, 'store'])->name('rules.store');
    Route::post('/rules/{rule}/toggle', [AlertsRulesController::class, 'toggle'])->whereNumber('rule')->name('rules.toggle');
    // Включить или выключить письма по правилу: придёт ли оно на почту, с которой человек зарегистрирован.
    Route::post('/rules/{rule}/mail', [AlertsRulesController::class, 'toggleMail'])->whereNumber('rule')->name('rules.mail');
    // «Проверить сейчас» идёт в витрину и может отправить письмо: предел по пользователю.
    Route::post('/rules/{rule}/check', [AlertsRulesController::class, 'check'])
        ->middleware('throttle:20,1,alert-check')
        ->whereNumber('rule')
        ->name('rules.check');
    Route::delete('/rules/{rule}', [AlertsRulesController::class, 'destroy'])->whereNumber('rule')->name('rules.destroy');

    Route::get('/reports/create', [ScheduledReportsController::class, 'create'])->name('reports.create');
    Route::post('/reports', [ScheduledReportsController::class, 'store'])->name('reports.store');
    // «Прочитано» у уведомления об отчёте (запуск по расписанию, о котором сказано на колокольчике).
    Route::post('/reports/runs/{run}/read', [AlertsController::class, 'readReportRun'])->whereNumber('run')->name('reports.runs.read');
    Route::get('/reports/{report}', [ScheduledReportsController::class, 'show'])->whereNumber('report')->name('reports.show');
    Route::post('/reports/{report}/toggle', [ScheduledReportsController::class, 'toggle'])->whereNumber('report')->name('reports.toggle');
    Route::post('/reports/{report}/mail', [ScheduledReportsController::class, 'toggleMail'])->whereNumber('report')->name('reports.mail');
    Route::post('/reports/{report}/run', [ScheduledReportsController::class, 'run'])
        ->middleware('throttle:10,1,report-run')
        ->whereNumber('report')
        ->name('reports.run');
    Route::delete('/reports/{report}', [ScheduledReportsController::class, 'destroy'])->whereNumber('report')->name('reports.destroy');
});
// API для чата через web-сессии (не требует Sanctum)
// Profile
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';

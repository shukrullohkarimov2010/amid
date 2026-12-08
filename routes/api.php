<?php

use App\Http\Controllers\Api\AgentChatController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\ChatJobController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\IntegrationController;
use App\Http\Controllers\Api\MetricsController;
use App\Http\Controllers\Api\SystemController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AI Assistant API Routes
|--------------------------------------------------------------------------
|
| ТЗ v2.1 — Local AI Assistant
| All routes are versioned under /api/v1/
|
*/

Route::prefix('v1')->group(function () {
    // Health check (no auth required)
    Route::get('/health', [SystemController::class, 'health']);

    // Authenticated routes
    // Предел частоты для чата: пусто — предела нет (значение по умолчанию).
    // Собирается списком, а не строкой «throttle:»: пустая настройка в виде
    // «throttle:» — неверное правило, и Laravel отверг бы маршрут целиком.
    $chatThrottle = ((string) config('chat.stream_throttle', '')) === ''
        ? []
        : ['throttle:'.config('chat.stream_throttle')];

    Route::middleware('auth:sanctum')->group(function () use ($chatThrottle) {
        Route::get('/metrics', MetricsController::class)->middleware('can:manage_users');
        Route::get('/integrations', [IntegrationController::class, 'checkAll'])->middleware('can:manage_users');
        Route::get('/integrations/1c', [IntegrationController::class, 'checkOneC'])->middleware('can:manage_users');
        Route::get('/integrations/clickhouse', [IntegrationController::class, 'checkClickHouse'])->middleware('can:manage_users');
        // Chat (agent flow: tools + verification + leak prevention)
        //
        // Предел частоты по умолчанию выключен и задаётся одной настройкой
        // на все входы сразу. Ставить его на один вход и забыть про соседний
        // бессмысленно: незакрытый маршрут обходит предел, поставленный
        // рядом, — поэтому список здесь общий.
        Route::post('/chat/ask', [AgentChatController::class, 'ask'])
            ->middleware($chatThrottle);
        Route::post('/chat/stream', [AgentChatController::class, 'stream'])
            ->middleware($chatThrottle);

        // Chat scoped to a single department, answering strictly from 1C data
        Route::post('/chat/department/ask', [ChatController::class, 'ask'])
            ->middleware($chatThrottle);
        Route::post('/chat/department/stream', [ChatController::class, 'stream'])
            ->middleware($chatThrottle);

        // Queue-based chat (serialized processing)
        // Тот же предел, что и у остальных входов в чат: это ещё один путь к модели,
        // а незакрытый маршрут обходит предел, поставленный рядом.
        Route::post('/chat/jobs', [ChatJobController::class, 'store'])
            ->middleware($chatThrottle);
        Route::get('/chat/jobs/{chatJob}', [ChatJobController::class, 'show']);

        // Documents (Knowledge Base)
        Route::get('/documents', [DocumentController::class, 'index']);
        Route::post('/documents', [DocumentController::class, 'store']);
        Route::get('/documents/{id}', [DocumentController::class, 'show']);
        Route::delete('/documents/{id}', [DocumentController::class, 'destroy']);

        // System
        Route::get('/system/info', [SystemController::class, 'info']);
        Route::get('/system/modules', [SystemController::class, 'modules']);
        // Сводка по системе — для администраторов, как и соседние метрики.
        Route::get('/system/stats', [SystemController::class, 'stats'])->middleware('can:manage_users');
        Route::get('/system/readiness', [SystemController::class, 'readiness'])->middleware('can:manage_users');
    });
});

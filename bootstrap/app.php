<?php

use App\Http\Middleware\EnsureOneCReadOnly;
use App\Http\Middleware\EnsureRoleAccess;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // Названия категорий сравниваются с витриной точно: пробелы по краям в них не обрезаются.
        $middleware->trimStrings(except: ['categories', 'categories.*']);
        $middleware->prepend(EnsureOneCReadOnly::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->alias([
            'role.access' => EnsureRoleAccess::class,
        ]);
    })

    ->withExceptions(function (Exceptions $exceptions): void {
        // Пароль администратора СУБД («Выдать права здесь») не возвращается в форму при ошибке валидации.
        $exceptions->dontFlash(['admin_password']);

        // Отказ по пределу частоты на маршрутах чата — JSON с полем error: страница чата
        // при любом не-200 читает именно его, а стандартное «Too Many Attempts.» показала бы
        // как безликое «Не удалось обработать запрос».
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if (! $request->is('chat/stream', 'api/v1/chat/*')) {
                return null;
            }

            $headers = $e->getHeaders();
            $seconds = max(1, (int) ($headers['Retry-After'] ?? 60));

            return response()->json([
                'code' => 'chat_rate_limited',
                'error' => "Слишком много вопросов подряд. Подождите {$seconds} с и повторите.",
                'retry_after' => $seconds,
            ], 429, $headers);
        });
    })->create();

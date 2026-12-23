<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CacheEntry;
use App\Models\Document;
use App\Models\QueryLog;
use App\Models\User;
use App\Services\Authorization\AccessControlService;
use App\Services\Monitoring\ProductionReadiness;
use App\Support\DateLabel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SystemController extends Controller
{
    public function __construct(
        private readonly AccessControlService $accessControl,
        private readonly ProductionReadiness $readiness = new ProductionReadiness,
    ) {}

    /**
     * Health check endpoint.
     *
     * Открыт без входа, поэтому отдаёт только «жив/не жив»: версия, окружение и имя приложения
     * помогают подбирать уязвимость и ничего не дают мониторингу. Отвечает 503, если не отвечает база
     * приложения — балансировщик должен снять такой экземпляр с обслуживания, а не слать ему людей.
     */
    public function health(): JsonResponse
    {
        $databaseUp = $this->readiness->databaseResponds();

        return response()->json([
            'status' => $databaseUp ? 'ok' : 'degraded',
            'database' => $databaseUp ? 'up' : 'down',
            'timestamp' => now()->toIso8601String(),
        ], $databaseUp ? 200 : 503);
    }

    /**
     * Готовность к рабочему запуску: настройки, которые нельзя оставлять как в разработке.
     * Только для администраторов; значения секретов не выводятся.
     */
    public function readiness(): JsonResponse
    {
        return response()->json($this->readiness->summary());
    }

    /**
     * Get system info.
     */
    public function info(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'app_name' => config('app.name'),
            'version' => '2.1.0',
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'llm_model' => match (config('services.llm.driver')) {
                'anthropic' => config('services.anthropic.model'),
                'openai' => config('services.openai.model'),
                default => config('services.ollama.model', 'llama3.1:8b'),
            },
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
            ] : null,
        ]);
    }

    /**
     * Get available modules for the current user.
     */
    public function modules(Request $request): JsonResponse
    {
        $modules = $this->accessControl->getAvailableModules($request->user());

        return response()->json([
            'modules' => $modules,
            'total' => count($modules),
        ]);
    }

    /**
     * Get system statistics.
     */
    public function stats(): JsonResponse
    {
        return response()->json([
            'total_queries_today' => QueryLog::where('created_at', '>=', DateLabel::startOfToday())->count(),
            'avg_response_time_ms' => (int) QueryLog::where('created_at', '>=', DateLabel::startOfToday())->avg('execution_time_ms') ?? 0,
            'cache_size' => CacheEntry::count(),
            'documents_indexed' => Document::count(),
            'users_count' => User::count(),
        ]);
    }
}

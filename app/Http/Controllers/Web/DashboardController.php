<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\QueryLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class DashboardController extends Controller
{
    /**
     * Main dashboard view.
     */
    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user?->hasRole(WorkspaceRole::Admin->value)) {
            // Рабочее место есть у каждой роли, а не только у тех, что открыты в регистрации:
            // иначе выданная администратором роль (менеджер категорий, маркетолог, аналитик)
            // получала бы отказ на главной странице.
            foreach (WorkspaceRole::cases() as $role) {
                if ($role !== WorkspaceRole::Admin && $user?->hasRole($role->value)) {
                    return redirect()->route($role->routeName());
                }
            }

            abort(403, 'Ваша роль не настроена. Обратитесь к администратору.');
        }

        try {
            $today = QueryLog::query()->whereDate('created_at', today());

            $stats = [
                'total_queries_today' => (clone $today)->count(),
                'avg_response_time' => (int) round((float) ((clone $today)->avg('execution_time_ms') ?? 0)),
                'documents_indexed' => Document::count(),
                'users_active' => (clone $today)->whereNotNull('user_id')->distinct('user_id')->count('user_id'),
            ];

            $recentQueries = QueryLog::query()
                ->select(['query', 'source', 'execution_time_ms', 'created_at'])
                ->latest('created_at')
                ->limit(5)
                ->get();
        } catch (\Throwable $e) {
            $stats = [
                'total_queries_today' => 0,
                'avg_response_time' => 0,
                'documents_indexed' => 0,
                'users_active' => 0,
            ];
            $recentQueries = collect();
        }

        return view('dashboard', [
            'stats' => $stats,
            'recentQueries' => $recentQueries,
        ]);
    }
}

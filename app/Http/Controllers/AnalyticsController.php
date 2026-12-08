<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\QueryLog;
use Illuminate\View\View;

final class AnalyticsController extends Controller
{
    public function index(): View
    {
        $today = QueryLog::query()->whereDate('created_at', today());
        $total = (clone $today)->count();
        $cacheHits = (clone $today)->where('source', 'cache')->count();
        $queryDays = QueryLog::query()
            ->selectRaw('DATE(created_at) as date, COUNT(*) as total, AVG(execution_time_ms) as avg_time')
            ->where('created_at', '>=', now()->subDays(6)->startOfDay())
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        $dailyQueries = collect(range(6, 0))
            ->map(function (int $daysAgo) use ($queryDays): object {
                $date = now()->subDays($daysAgo)->toDateString();
                $entry = $queryDays->get($date);

                return (object) [
                    'date' => $date,
                    'total' => (int) ($entry->total ?? 0),
                    'avg_time' => (float) ($entry->avg_time ?? 0),
                ];
            });

        return view('analytics', [
            'metrics' => [
                'total_queries' => $total,
                'average_response_time' => (int) round((float) ((clone $today)->avg('execution_time_ms') ?? 0)),
                'cache_hit_rate' => $total === 0 ? 0 : (int) round($cacheHits / $total * 100),
                'indexed_documents' => Document::count(),
            ],
            'dailyQueries' => $dailyQueries,
            'recentQueries' => QueryLog::query()
                ->select(['query', 'source', 'execution_time_ms', 'created_at'])
                ->latest()
                ->limit(8)
                ->get(),
        ]);
    }
}

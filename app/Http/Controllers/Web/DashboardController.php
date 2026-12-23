<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Services\Analytics\UsageStats;
use App\Support\DateLabel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

final class DashboardController extends Controller
{
    public function __construct(private readonly UsageStats $usage) {}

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
            // Ответы обычного чата и API читаются как один поток (см. UsageStats).
            $answers = $this->usage->answersSince(now()->companyTime()->subDays(6)->startOfDay());
            $today = $answers->filter(fn (object $answer): bool => $answer->at->companyTime()->isToday());
            $timedToday = $today->whereNotNull('ms');

            $stats = [
                'total_queries_today' => $today->count(),
                'avg_response_time' => $timedToday->isEmpty() ? 0 : (int) round((float) $timedToday->avg('ms')),
                'documents_indexed' => Document::count(),
                'users_active' => $today->pluck('user_id')->filter()->unique()->count(),
            ];

            $recentQueries = $this->usage->recent(5);
            $week = $this->weekSeries($answers);
        } catch (\Throwable $e) {
            report($e);
            $stats = [
                'total_queries_today' => 0,
                'avg_response_time' => 0,
                'documents_indexed' => 0,
                'users_active' => 0,
            ];
            $recentQueries = collect();
            $week = $this->emptyWeek();
        }

        return view('dashboard', [
            'stats' => $stats,
            'recentQueries' => $recentQueries,
            'week' => $week,
        ]);
    }

    /**
     * Неделя по дням для показателей страницы: запросы, среднее время, доля кэша, число документов.
     *
     * Всё считается из потока ответов (чат и API) и таблицы документов; день без ответов — «нет данных» (null), а не ноль.
     * Время усредняется только по ответам, у которых оно известно.
     *
     * @param  Collection<int, object{at: Carbon, user_id: int|null, source: string, ms: int|null}>  $answers
     * @return array{queries: list<int>, time: list<int|null>, cache: list<int|null>, documents: list<int>, total: int, average_time: int|null, cache_rate: int|null}
     */
    private function weekSeries(Collection $answers): array
    {
        $start = DateLabel::startOfToday()->subDays(6);
        $byDay = $answers->groupBy(fn (object $answer): string => $answer->at->companyTime()->toDateString());

        $documentsBefore = Document::query()->where('created_at', '<', $start)->count();
        // День документа тоже по часам компании, поэтому группируется здесь, а не функцией DATE() базы.
        $documentsAdded = Document::query()
            ->where('created_at', '>=', $start)
            ->get(['created_at'])
            ->countBy(fn (Document $document): string => $document->created_at->companyTime()->toDateString());

        $queries = [];
        $time = [];
        $cache = [];
        $documents = [];
        $running = $documentsBefore;

        foreach (range(6, 0) as $daysAgo) {
            $date = now()->companyTime()->subDays($daysAgo)->toDateString();
            $day = $byDay->get($date, collect());
            $timed = $day->whereNotNull('ms');
            $total = $day->count();
            $queries[] = $total;
            $time[] = $timed->isEmpty() ? null : (int) round((float) $timed->avg('ms'));
            $cache[] = $total > 0 ? (int) round($day->where('source', 'cache')->count() / $total * 100) : null;
            $running += (int) ($documentsAdded[$date] ?? 0);
            $documents[] = $running;
        }

        $total = array_sum($queries);
        $timedAll = $answers->whereNotNull('ms');

        return [
            'queries' => $queries,
            'time' => $time,
            'cache' => $cache,
            'documents' => $documents,
            'total' => $total,
            'average_time' => $timedAll->isEmpty() ? null : (int) round((float) $timedAll->avg('ms')),
            'cache_rate' => $total > 0 ? (int) round($answers->where('source', 'cache')->count() / $total * 100) : null,
        ];
    }

    /**
     * @return array{queries: list<int>, time: list<int|null>, cache: list<int|null>, documents: list<int>, total: int, average_time: int|null, cache_rate: int|null}
     */
    private function emptyWeek(): array
    {
        return ['queries' => array_fill(0, 7, 0), 'time' => array_fill(0, 7, null), 'cache' => array_fill(0, 7, null), 'documents' => array_fill(0, 7, 0), 'total' => 0, 'average_time' => null, 'cache_rate' => null];
    }
}

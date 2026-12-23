<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\Analytics\UsageStats;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

final class AnalyticsController extends Controller
{
    /** Периоды, которые можно выбрать на странице, в днях. */
    private const PERIODS = [7, 14, 30];

    public function __construct(private readonly UsageStats $usage) {}

    public function index(Request $request): View
    {
        $days = in_array((int) $request->query('days'), self::PERIODS, true) ? (int) $request->query('days') : self::PERIODS[0];
        // Дни считаются по часам компании: вопрос, заданный в 02:00, относится к новому дню.
        $start = now()->companyTime()->subDays($days - 1)->startOfDay();

        // Ответы обычного чата и API читаются как один поток (см. UsageStats): раньше страница видела только API-журнал.
        $answers = $this->usage->answersSince($start);
        $byDay = $answers->groupBy(fn (object $answer): string => $answer->at->companyTime()->toDateString());

        $dailyQueries = collect(range($days - 1, 0))
            ->map(function (int $daysAgo) use ($byDay): object {
                $date = now()->companyTime()->subDays($daysAgo)->toDateString();
                /** @var Collection<int, object> $day */
                $day = $byDay->get($date, collect());
                $timed = $day->whereNotNull('ms');

                return (object) [
                    'date' => $date,
                    'total' => $day->count(),
                    // Время считается только по ответам, у которых оно известно: пропуск не превращается в ноль.
                    'avg_time' => $timed->isEmpty() ? 0.0 : (float) $timed->avg('ms'),
                    'cache_hits' => $day->where('source', 'cache')->count(),
                ];
            });

        $today = $byDay->get(now()->companyTime()->toDateString(), collect());
        $todayTimed = $today->whereNotNull('ms');

        return view('analytics', [
            'metrics' => [
                'total_queries' => $today->count(),
                'average_response_time' => $todayTimed->isEmpty() ? 0 : (int) round((float) $todayTimed->avg('ms')),
                'cache_hit_rate' => $today->isEmpty() ? 0 : (int) round($today->where('source', 'cache')->count() / $today->count() * 100),
                'indexed_documents' => Document::count(),
            ],
            'days' => $days,
            'periods' => self::PERIODS,
            'rangeStart' => $start,
            'dailyQueries' => $dailyQueries,
            // Источники ответов за весь выбранный период, а не по последним записям: доли должны сходиться с итогом.
            'sources' => $answers->countBy('source')->sortDesc()->map(fn ($count): int => (int) $count),
            'recentQueries' => $this->usage->recent(8),
        ]);
    }
}

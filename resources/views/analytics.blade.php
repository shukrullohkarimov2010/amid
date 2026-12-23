<x-app-layout>
    {{--
        Аналитика использования (admin, marketer, financial-analyst).
        Данные: $dailyQueries (по дням выбранного периода), $sources (ответы по источникам за период), $recentQueries (последние записи
        журнала с автором), $metrics['indexed_documents']. Период выбирается в ссылке (?days=7|14|30). Ничего не достраивается:
        день без запросов — «нет данных», а не ноль.
    --}}
    @php
        $rangeEnd = now()->companyTime();
        $monthName = fn ($date): string => $date->translatedFormat('F');
        $rangeText = function (\Illuminate\Support\Carbon $from, \Illuminate\Support\Carbon $to): string {
            return $from->isSameMonth($to)
                ? $from->format('j').'–'.$to->translatedFormat('j F Y')
                : $from->translatedFormat('j M').' – '.$to->translatedFormat('j M Y');
        };
        $currentRange = $rangeText($rangeStart, $rangeEnd);

        $periodDays = $dailyQueries->values();
        $totalPeriod = (int) $periodDays->sum('total');
        $hasPeriod = $totalPeriod > 0;
        $hasHistory = $hasPeriod || $recentQueries->isNotEmpty();
        $weighted = $periodDays->sum(fn ($day): float => (int) $day->total * (float) $day->avg_time);
        $avgSeconds = $hasPeriod ? number_format($weighted / $totalPeriod / 1000, 1, ',', ' ') : null;
        $cacheRate = $hasPeriod ? (int) round($periodDays->sum('cache_hits') / $totalPeriod * 100) : null;

        $dayLabels = $periodDays->map(fn ($day): string => \Illuminate\Support\Carbon::parse($day->date)->translatedFormat('j M'))->all();
        $dayTitles = $periodDays->map(fn ($day): string => \Illuminate\Support\Carbon::parse($day->date)->translatedFormat('l, j F'))->all();
        $countSeries = $periodDays->map(fn ($day): int => (int) $day->total)->all();
        $timeSeries = $periodDays->map(fn ($day): ?int => (int) $day->total > 0 ? (int) round((float) $day->avg_time) : null)->all();
        $cacheSeries = $periodDays->map(fn ($day): ?int => (int) $day->total > 0 ? (int) round($day->cache_hits / $day->total * 100) : null)->all();
        $peakDay = $hasPeriod ? $periodDays->sortByDesc('total')->first() : null;
        $lastQuery = $recentQueries->first();
        $emptyText = $hasHistory
            ? 'За выбранный период запросов не было. Последний был '.$lastQuery?->created_at?->companyTime()->format('d.m в H:i').'.'
            : 'График появится, когда в чате будут заданы первые вопросы.';

        $sourceItems = $sources->map(fn (int $count, string $source): array => [
            'label' => \App\Support\QuerySources::label($source),
            'value' => $count,
            'color' => \App\Support\QuerySources::color($source),
        ])->values()->all();
        $periodWord = $days === 7 ? 'за неделю' : 'за '.$days.' дней';
    @endphp

    <x-slot name="header">
        <div class="h-head">
            <h1 class="h-title">Аналитика</h1>

            <form method="get" action="{{ route('analytics') }}" x-data class="h-range" aria-label="Период аналитики">
                <x-page.icon name="calendar" class="h-5 w-5" />
                <label for="analytics-days" class="sr-only">Период</label>
                <select id="analytics-days" name="days" class="h-range-select" @change="$el.form.requestSubmit()">
                    @foreach ($periods as $period)
                        <option value="{{ $period }}" @selected($period === $days)>
                            {{ $period === $days ? $currentRange : $rangeText(now()->companyTime()->subDays($period - 1)->startOfDay(), $rangeEnd) }}
                        </option>
                    @endforeach
                </select>
                <x-page.icon name="chevron-down" class="h-range-chevron h-4 w-4" />
                <noscript><button type="submit" class="btn-secondary btn-sm">Показать</button></noscript>
            </form>
        </div>
    </x-slot>

    <div class="g-page space-y-6">
        <section class="grid gap-5 sm:grid-cols-2 xl:grid-cols-4" aria-label="Ключевые показатели">
            <x-page.kpi
                accent="green"
                icon="chart"
                :label="'Запросов '.$periodWord"
                :value="number_format($totalPeriod, 0, ',', ' ')"
                :spark="$hasPeriod ? $countSeries : null"
                spark-label="Запросы по дням"
                :muted="! $hasPeriod"
            />
            <x-page.kpi
                accent="blue"
                icon="clock"
                label="Время ответа"
                :value="$avgSeconds !== null ? $avgSeconds.' с' : '—'"
                :spark="$hasPeriod ? $timeSeries : null"
                spark-label="Среднее время ответа по дням"
                :muted="$avgSeconds === null"
            />
            <x-page.kpi
                accent="amber"
                icon="layers"
                label="Ответы из кэша"
                :value="$cacheRate !== null ? $cacheRate.'%' : '—'"
                :spark="$hasPeriod ? $cacheSeries : null"
                spark-label="Доля ответов из кэша по дням"
                :muted="$cacheRate === null"
            />
            <x-page.kpi
                accent="violet"
                icon="file"
                label="Документов"
                :value="number_format((int) $metrics['indexed_documents'], 0, ',', ' ')"
                :muted="(int) $metrics['indexed_documents'] === 0"
            />
        </section>

        @if ($hasHistory)
            <div class="grid gap-6 xl:grid-cols-5">
                <x-page.live-chart
                    class="xl:col-span-3"
                    title="Запросы по дням"
                    type="line"
                    :labels="$dayLabels"
                    :tooltip-titles="$dayTitles"
                    :datasets="[['label' => 'Запросов', 'data' => $countSeries, 'color' => 0]]"
                    unit="зап."
                    label="Линейный график: количество запросов по дням за выбранный период"
                    table-head="День"
                    height="h-64"
                    :summary="$hasPeriod ? 'Всего за период: '.number_format($totalPeriod, 0, ',', ' ').'. Больше всего — '.\Illuminate\Support\Carbon::parse($peakDay->date)->translatedFormat('j F').': '.number_format((int) $peakDay->total, 0, ',', ' ').'.' : null"
                    :empty="! $hasPeriod"
                    empty-title="За период запросов нет"
                    :empty-text="$emptyText"
                >
                    <a href="{{ route('chat') }}" class="btn-primary btn-sm">Задать вопрос</a>
                </x-page.live-chart>

                <x-page.section class="donut-card xl:col-span-2" title="Источники ответов">
                    @if ($sourceItems !== [])
                        <x-page.donut :items="$sourceItems" label="Источники ответов за выбранный период" />
                    @else
                        <x-page.empty icon="database" title="Источников пока нет" text="Появятся, когда ассистент ответит на первые вопросы." class="!py-9">
                            <a href="{{ route('chat') }}" class="btn-secondary btn-sm">Открыть чат</a>
                        </x-page.empty>
                    @endif
                </x-page.section>
            </div>

            <x-page.section title="Последние обращения">
                <x-page.query-table :queries="$recentQueries" />
            </x-page.section>
        @else
            <x-page.section title="Здесь появится картина работы помощника">
                <x-page.empty icon="chart" title="Пока нечего показывать" text="Нагрузка по дням, источники ответов и доля кэша заполнятся автоматически после первых вопросов в чате." class="!py-14">
                    <a href="{{ route('chat') }}" class="btn-primary btn-sm">Задать первый вопрос</a>
                </x-page.empty>
            </x-page.section>
        @endif
    </div>
</x-app-layout>

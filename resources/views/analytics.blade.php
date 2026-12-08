<x-app-layout>
    {{--
        Аналитика использования (admin, marketer, financial-analyst).
        Данные: $metrics (за сегодня), $dailyQueries (7 дней: date, total, avg_time), $recentQueries (последние записи журнала).
        Всё, что показано, посчитано из этих переменных на странице; новых запросов к базе нет, цифры не достраиваются.
    --}}
    @php
        $days = $dailyQueries->values();
        $dayCount = $days->count();
        $totalWeek = (int) $days->sum('total');
        $todayDay = $days->last();
        $yesterdayDay = $dayCount > 1 ? $days->get($dayCount - 2) : null;
        $todayTotal = (int) $metrics['total_queries'];
        $hasWeek = $totalWeek > 0;
        $hasHistory = $hasWeek || $todayTotal > 0 || $recentQueries->isNotEmpty();
        $lastQuery = $recentQueries->first();
        $lastAt = $lastQuery?->created_at?->format('d.m в H:i');

        $dayLabels = $days->map(fn ($day): string => \Illuminate\Support\Carbon::parse($day->date)->translatedFormat('D d.m'))->all();
        $dayTitles = $days->map(fn ($day): string => \Illuminate\Support\Carbon::parse($day->date)->translatedFormat('l, j F'))->all();
        $countSeries = $days->map(fn ($day): int => (int) $day->total)->all();
        // День без запросов — «нет данных», а не «0 мс».
        $timeSeries = $days->map(fn ($day): ?int => (int) $day->total > 0 ? (int) round((float) $day->avg_time) : null)->all();

        $weekAvgTime = $hasWeek
            ? (int) round($days->sum(fn ($day): float => (int) $day->total * (float) $day->avg_time) / $totalWeek)
            : null;

        $peakDay = $hasWeek ? $days->sortByDesc('total')->first() : null;
        $timeDays = $days->filter(fn ($day): bool => (int) $day->total > 0)->values();
        $fastDay = $timeDays->sortBy('avg_time')->first();
        $slowDay = $timeDays->sortByDesc('avg_time')->first();
        $shortDate = fn ($day): string => \Illuminate\Support\Carbon::parse($day->date)->translatedFormat('j F');

        // Сравнение «сегодня к вчера»: процент только при ненулевом «вчера».
        $queriesDelta = null;
        $queriesTone = 'neutral';
        if ($yesterdayDay && (int) $yesterdayDay->total > 0 && $todayTotal > 0) {
            $change = (int) round(($todayTotal - (int) $yesterdayDay->total) / (int) $yesterdayDay->total * 100);
            $queriesDelta = $change >= 200
                ? '×'.number_format($todayTotal / (int) $yesterdayDay->total, 1, ',', '').' к вчера'
                : ($change > 0 ? '+' : '').$change.'% к вчера';
            $queriesTone = $change > 0 ? 'up' : 'neutral';
        } elseif ($yesterdayDay && (int) $yesterdayDay->total === 0 && $todayTotal > 0) {
            $queriesDelta = 'Вчера запросов не было';
        }

        $timeDelta = null;
        $timeTone = 'neutral';
        if ($yesterdayDay && (int) $yesterdayDay->total > 0 && $todayTotal > 0 && (float) $yesterdayDay->avg_time > 0) {
            $change = (int) round(($metrics['average_response_time'] - (float) $yesterdayDay->avg_time) / (float) $yesterdayDay->avg_time * 100);
            $timeDelta = $change >= 200
                ? '×'.number_format($metrics['average_response_time'] / (float) $yesterdayDay->avg_time, 1, ',', '').' к вчера'
                : ($change > 0 ? '+' : '').$change.'% к вчера';
            $timeTone = $change < 0 ? 'up' : ($change > 0 ? 'down' : 'neutral');
        }

        $sourceMeta = [
            'llm' => ['Ответ модели', 0],
            'cache' => ['Из кэша', 1],
            'policy' => ['Правила доступа', 2],
            'clarification' => ['Уточнение', 3],
            'error' => ['Ошибка', 7],
        ];
        $sourceGroups = $recentQueries->groupBy('source')->map->count()->sortDesc();
        $sourceLabels = $sourceGroups->keys()->map(fn ($key): string => $sourceMeta[$key][0] ?? (string) $key)->all();
        $sourceColors = $sourceGroups->keys()->map(fn ($key): int => $sourceMeta[$key][1] ?? 8)->all();
        $sourceValues = $sourceGroups->values()->all();
        $topSource = $sourceGroups->isEmpty() ? null : $sourceLabels[0];

        $emptyWeekText = $hasHistory
            ? 'За последние 7 дней запросов не было. Последний был '.$lastAt.'.'
            : 'График появится, когда в чате будут заданы первые вопросы.';
    @endphp

    <x-slot name="header">
        <x-page.header
            eyebrow="Контроль работы"
            title="Аналитика"
            description="Как используется ассистент: нагрузка, скорость ответов и источники за последние 7 дней."
        >
            <x-page.source-status />
            <a href="{{ route('chat') }}" class="{{ $hasHistory ? 'btn-secondary' : 'btn-primary' }}">
                <x-page.icon name="chat" class="h-4 w-4" /> {{ $hasHistory ? 'Открыть чат' : 'Задать первый вопрос' }}
            </a>
        </x-page.header>
    </x-slot>

    <div class="g-page space-y-8">
        <section class="grid gap-5 sm:grid-cols-2 xl:grid-cols-4" aria-label="Ключевые показатели">
            <x-page.kpi
                label="Запросов за 7 дней"
                :value="number_format($totalWeek, 0, ',', ' ')"
                :delta="$queriesDelta"
                :tone="$queriesTone"
                :hint="$hasWeek ? 'Сегодня: '.number_format($todayTotal, 0, ',', ' ').($yesterdayDay ? ' · вчера: '.number_format((int) $yesterdayDay->total, 0, ',', ' ') : '') : 'За неделю запросов не было'"
                :spark="$hasWeek ? $countSeries : null"
                spark-label="Запросы по дням за неделю"
                icon="chat"
                :muted="! $hasWeek"
            />
            <x-page.kpi
                label="Среднее время ответа"
                :value="$weekAvgTime !== null ? number_format($weekAvgTime, 0, ',', ' ').' мс' : '—'"
                :delta="$timeDelta"
                :tone="$timeTone"
                :hint="$weekAvgTime !== null ? 'За 7 дней; сегодня: '.($todayTotal > 0 ? number_format((int) $metrics['average_response_time'], 0, ',', ' ').' мс' : 'нет запросов') : 'Появится после первого запроса'"
                :spark="$hasWeek ? $timeSeries : null"
                spark-label="Среднее время ответа по дням за неделю"
                icon="clock"
                :muted="$weekAvgTime === null"
            />
            <x-page.kpi
                label="Доля ответов из кэша"
                :value="$todayTotal > 0 ? $metrics['cache_hit_rate'].'%' : '—'"
                :hint="$todayTotal > 0 ? 'Среди '.number_format($todayTotal, 0, ',', ' ').' запросов сегодня' : 'Сегодня запросов не было'"
                icon="bolt"
                :muted="$todayTotal === 0"
            />
            <x-page.kpi
                label="Документов в базе"
                :value="number_format((int) $metrics['indexed_documents'], 0, ',', ' ')"
                :hint="$metrics['indexed_documents'] > 0 ? 'Доступно для поиска' : 'Документы пока не добавлены'"
                icon="file"
                :muted="(int) $metrics['indexed_documents'] === 0"
            />
        </section>

        @if ($hasHistory)
            <div class="grid gap-8 xl:grid-cols-5">
                <x-page.live-chart
                    class="xl:col-span-3"
                    eyebrow="Нагрузка"
                    title="Запросы по дням"
                    description="Сколько вопросов задали ассистенту в каждый из последних 7 дней."
                    type="line"
                    :labels="$dayLabels"
                    :tooltip-titles="$dayTitles"
                    :datasets="[['label' => 'Запросов', 'data' => $countSeries, 'color' => 0]]"
                    unit="зап."
                    label="Линейный график: количество запросов по дням за последние 7 дней"
                    table-head="День"
                    height="h-72"
                    :summary="$hasWeek ? 'Всего за 7 дней: '.number_format($totalWeek, 0, ',', ' ').'. Больше всего — '.$shortDate($peakDay).': '.number_format((int) $peakDay->total, 0, ',', ' ').'.' : null"
                    :empty="! $hasWeek"
                    empty-title="За 7 дней запросов нет"
                    :empty-text="$emptyWeekText"
                >
                    <a href="{{ route('chat') }}" class="btn-primary btn-sm">Задать вопрос</a>
                </x-page.live-chart>

                <x-page.live-chart
                    class="xl:col-span-2"
                    eyebrow="Источники"
                    title="Откуда берутся ответы"
                    :description="'По последним записям журнала ('.$recentQueries->count().'): из кэша, ответ модели и другие.'"
                    type="doughnut"
                    :labels="$sourceLabels"
                    :datasets="[['label' => 'Обращений', 'data' => $sourceValues, 'color' => $sourceColors]]"
                    unit="обращ."
                    label="Кольцевая диаграмма: источники ответов в последних обращениях"
                    table-head="Источник"
                    height="h-72"
                    :summary="$topSource ? 'Чаще всего ответ даёт источник «'.$topSource.'»: '.$sourceValues[0].' из '.$recentQueries->count().' последних обращений.' : null"
                    :empty="$recentQueries->isEmpty()"
                    empty-icon="database"
                    empty-title="Источников пока нет"
                    empty-text="Появятся, когда ассистент ответит на первые вопросы."
                >
                    <a href="{{ route('chat') }}" class="btn-secondary btn-sm">Открыть чат</a>
                </x-page.live-chart>
            </div>

            <div class="grid gap-8 xl:grid-cols-5">
                <x-page.live-chart
                    class="xl:col-span-3"
                    eyebrow="Скорость"
                    title="Среднее время ответа по дням"
                    description="Среднее время обработки запроса в миллисекундах. В дни без запросов линия прерывается."
                    type="line"
                    :labels="$dayLabels"
                    :tooltip-titles="$dayTitles"
                    :datasets="[['label' => 'Среднее время', 'data' => $timeSeries, 'color' => 1]]"
                    unit="мс"
                    label="Линейный график: среднее время ответа по дням за последние 7 дней"
                    table-head="День"
                    :summary="$fastDay ? 'Быстрее всего ответы были '.$shortDate($fastDay).' ('.number_format((int) round((float) $fastDay->avg_time), 0, ',', ' ').' мс), медленнее всего — '.$shortDate($slowDay).' ('.number_format((int) round((float) $slowDay->avg_time), 0, ',', ' ').' мс).' : null"
                    :empty="! $hasWeek"
                    empty-icon="clock"
                    empty-title="Времени ответа пока нет"
                    :empty-text="$emptyWeekText"
                />

                <x-page.section class="xl:col-span-2" eyebrow="Кэш" title="Попадания в кэш сегодня" description="Повторный вопрос отдаётся из кэша без обращения к модели.">
                    @if ($todayTotal > 0)
                        <div class="flex flex-col items-center gap-4 sm:flex-row sm:justify-center xl:flex-col 2xl:flex-row">
                            <x-page.ring :value="$metrics['cache_hit_rate']" label="Доля ответов из кэша сегодня" />
                            <p class="max-w-[14rem] text-center text-sm leading-6 text-graphite-600 sm:text-left xl:text-center 2xl:text-left">
                                Из кэша пришло {{ $metrics['cache_hit_rate'] }}% ответов среди {{ number_format($todayTotal, 0, ',', ' ') }} запросов за сегодня.
                            </p>
                        </div>
                    @else
                        <x-page.empty icon="bolt" title="Сегодня запросов не было" text="Доля кэша считается по запросам за текущий день и появится после первого вопроса." class="!py-9" />
                    @endif
                </x-page.section>
            </div>

            <x-page.section eyebrow="Журнал" title="Последние обращения" description="Что спрашивали недавно, чем ответили и за сколько.">
                <x-slot name="actions"><span class="badge-neutral">{{ $recentQueries->count() }} {{ $recentQueries->count() === 1 ? 'запись' : 'записей' }}</span></x-slot>

                <x-page.query-list :queries="$recentQueries" empty-title="Запросов ещё не было" empty-text="История появится после первого сообщения в чате." />
            </x-page.section>
        @else
            <x-page.section eyebrow="Графики" title="Здесь появится картина работы помощника">
                <x-page.empty icon="chart" title="Пока нечего показывать" text="Нагрузка по дням, скорость ответов, источники ответов и доля кэша заполнятся автоматически после первых вопросов в чате." class="!py-14">
                    <a href="{{ route('chat') }}" class="btn-primary btn-sm">Задать первый вопрос</a>
                </x-page.empty>
            </x-page.section>
        @endif
    </div>
</x-app-layout>

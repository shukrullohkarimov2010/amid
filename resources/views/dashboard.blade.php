<x-app-layout>
    {{--
        Рабочее место администратора (/dashboard). Остальные роли сюда не попадают:
        DashboardController отправляет их в собственное рабочее место.
        Данные — только $stats, $week и $recentQueries контроллера (журнал запросов и документы), без выдуманных чисел.
        Состояние источника данных страница сама читает у chat.source-status (только чтение).
    --}}
    @php
        $hasHistory = $recentQueries->isNotEmpty();
        $queriesToday = (int) $stats['total_queries_today'];
        $documents = (int) $stats['documents_indexed'];
        $hour = now()->hour;
        $greeting = $hour < 5 ? 'Доброй ночи' : ($hour < 12 ? 'Доброе утро' : ($hour < 18 ? 'Добрый день' : 'Добрый вечер'));
        $hasWeek = (int) $week['total'] > 0;
        $documentsGrow = max($week['documents']) > min($week['documents']);
        $seconds = $week['average_time'] === null ? null : number_format($week['average_time'] / 1000, 1, ',', ' ');
        $when = function ($moment): string {
            if ($moment === null) {
                return '';
            }
            $time = $moment->format('H:i');

            return $moment->isToday() ? 'Сегодня, '.$time : ($moment->isYesterday() ? 'Вчера, '.$time : $moment->translatedFormat('j M').', '.$time);
        };
        $dialogIcons = [['chart', 'green'], ['layers', 'violet'], ['cart', 'blue'], ['pie', 'amber']];

        $steps = [
            [
                'title' => 'Проверьте подключение данных',
                'text' => 'База 1С или SQL подключена, витрина заполнена.',
                'href' => route('one-c.index'),
                'cta' => 'Открыть настройки 1С',
            ],
            [
                'title' => 'Задайте первый вопрос',
                'text' => 'Например, о продажах за прошлый месяц или остатках по товару.',
                'href' => route('chat'),
                'cta' => 'Открыть чат',
                'done' => $hasHistory,
            ],
            [
                'title' => 'Добавьте документ или файл',
                'text' => 'Таблицу или документ можно загрузить в чате через «Источник данных».',
                'href' => route('chat'),
                'cta' => 'Перейти в чат',
                'done' => $documents > 0,
            ],
        ];
    @endphp

    <x-slot name="header">
        <div class="h-head">
            <h1 class="h-title">{{ $greeting }}, {{ auth()->user()->name }}!</h1>
            <p class="h-date"><x-page.icon name="calendar" class="h-5 w-5" /> {{ now()->translatedFormat('j F Y') }}</p>
        </div>
    </x-slot>

    <div class="g-page h-home space-y-6">
        <x-page.ask-hero variant="v2" :today="$queriesToday" />

        <section class="h-kpis grid gap-5 sm:grid-cols-2 xl:grid-cols-4" aria-label="Показатели за неделю">
            <x-page.kpi
                accent="green"
                icon="chart"
                label="Запросов за неделю"
                :value="number_format($week['total'], 0, ',', ' ')"
                :spark="$hasWeek ? $week['queries'] : null"
                spark-label="Запросы по дням за неделю"
                :muted="! $hasWeek"
            />
            <x-page.kpi
                accent="blue"
                icon="clock"
                label="Время ответа"
                :value="$seconds !== null ? $seconds.' с' : '—'"
                :spark="$hasWeek ? $week['time'] : null"
                spark-label="Среднее время ответа по дням за неделю"
                :muted="$seconds === null"
            />
            <x-page.kpi
                accent="amber"
                icon="layers"
                label="Ответы из кэша"
                :value="$week['cache_rate'] !== null ? $week['cache_rate'].'%' : '—'"
                :spark="$hasWeek ? $week['cache'] : null"
                spark-label="Доля ответов из кэша по дням за неделю"
                :muted="$week['cache_rate'] === null"
            />
            <x-page.kpi
                accent="violet"
                icon="file"
                label="Документов"
                :value="number_format($documents, 0, ',', ' ')"
                :spark="$documentsGrow ? $week['documents'] : null"
                spark-label="Число документов по дням за неделю"
                :muted="$documents === 0"
            />
        </section>

        <div class="grid gap-6 lg:grid-cols-5">
            <section class="h-card lg:col-span-3" aria-labelledby="dialogs-title">
                <div class="h-card-head">
                    <h2 id="dialogs-title" class="h-card-title">Последние диалоги</h2>
                    <a href="{{ route('chat') }}" class="h-card-link">Все чаты <x-page.icon name="chevron-right" class="h-4 w-4" /></a>
                </div>
                <div class="h-card-body">
                    @if ($hasHistory)
                        <ul class="dlg-list">
                            @foreach ($recentQueries->take(4) as $query)
                                @php([$dialogIcon, $dialogTone] = $dialogIcons[$loop->index % count($dialogIcons)])
                                <li class="dlg-row">
                                    <a href="{{ route('chat', ['prompt' => $query->query]) }}" class="dlg-link" title="Задать этот вопрос в чате ещё раз">
                                        <span class="dlg-icon dlg-icon--{{ $dialogTone }}"><x-page.icon :name="$dialogIcon" class="h-5 w-5" /></span>
                                        <span class="dlg-title">{{ $query->query }}</span>
                                        <time class="dlg-when" datetime="{{ $query->created_at?->toDateTimeString() }}">{{ $when($query->created_at) }}</time>
                                        <x-page.icon name="chevron-right" class="dlg-chevron h-4 w-4" />
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <x-page.empty icon="chat" title="Диалогов пока нет" text="Первый вопрос в чате появится здесь." class="!py-9">
                            <a href="{{ route('chat') }}" class="btn-primary btn-sm">Задать вопрос</a>
                        </x-page.empty>
                    @endif
                </div>
            </section>

            <section class="h-card lg:col-span-2" aria-labelledby="state-title">
                <div class="h-card-head">
                    <h2 id="state-title" class="h-card-title">Состояние данных</h2>
                </div>
                <div class="h-card-body">
                    <x-page.data-state-cards class="dstate" />
                </div>
            </section>
        </div>

        @if (! $hasHistory || $documents === 0)
            <x-page.section title="С чего начать">
                <x-page.onboarding :steps="$steps" class="-mx-2 -my-1" />
            </x-page.section>
        @endif

        <div class="grid gap-6 lg:grid-cols-2">
            <x-page.section title="Рабочие места ролей" description="Откройте интерфейс роли, чтобы увидеть систему её глазами.">
                <ul class="grid gap-2 sm:grid-cols-2">
                    @foreach ([
                        ['workspace.category-manager', 'Категорийный менеджер', 'tag'],
                        ['workspace.client', 'Заказчик', 'user'],
                        ['workspace.marketer', 'Маркетолог', 'megaphone'],
                        ['workspace.financial-analyst', 'Финансовый аналитик', 'currency'],
                    ] as [$route, $role, $icon])
                        <li>
                            <a href="{{ route($route) }}" class="group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-semibold text-graphite-800 transition-colors hover:bg-brand-50 hover:text-brand-800">
                                <x-page.icon :name="$icon" class="h-4 w-4 text-graphite-500 group-hover:text-brand-700" /> {{ $role }}
                            </a>
                        </li>
                    @endforeach
                </ul>
            </x-page.section>

            <x-page.section title="Защита данных">
                <ul class="space-y-3">
                    @foreach ([
                        ['Права доступа', 'Роль пользователя применяется на сервере.', 'lock'],
                        ['Проверка ответов', 'Числовые данные сверяются до показа.', 'check-circle'],
                        ['Журнал обращений', 'История запросов сохраняется.', 'book'],
                    ] as [$title, $text, $icon])
                        <li class="flex gap-3">
                            <x-page.icon :name="$icon" class="mt-0.5 h-4 w-4 flex-none text-graphite-500" />
                            <p class="text-sm leading-6 text-graphite-600"><span class="font-semibold text-graphite-800">{{ $title }}.</span> {{ $text }}</p>
                        </li>
                    @endforeach
                </ul>
            </x-page.section>
        </div>
    </div>
</x-app-layout>

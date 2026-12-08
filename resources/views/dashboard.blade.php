<x-app-layout>
    {{--
        Обзор администратора (/dashboard). Остальные роли сюда не попадают:
        DashboardController отправляет их в собственное рабочее место.
        Данные — только $stats и $recentQueries контроллера, без пересчёта и без выдуманных чисел.
        Состояние источника данных страница сама читает у chat.source-status (только чтение).
    --}}
    @php
        $hasHistory = $recentQueries->isNotEmpty();
        $queriesToday = (int) $stats['total_queries_today'];
        $documents = (int) $stats['documents_indexed'];
        $lastAt = $recentQueries->first()?->created_at?->format('d.m в H:i');
        $recentAvg = $hasHistory ? (int) round((float) $recentQueries->avg('execution_time_ms')) : null;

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

        $sourceMeta = [
            'llm' => ['Ответ модели', '#347f24'],
            'cache' => ['Из кэша', '#2a78d6'],
            'policy' => ['Правила доступа', '#c98500'],
            'clarification' => ['Уточнение', '#d55181'],
            'error' => ['Ошибка', '#e34948'],
        ];
        $recentCount = $recentQueries->count();
        $sourceShares = $recentQueries->groupBy('source')->map->count()->sortDesc();
        $sharesLabel = 'Источники ответов в последних обращениях: '.$sourceShares->map(fn (int $count, string $key): string => ($sourceMeta[$key][0] ?? $key).' — '.$count)->implode(', ');
    @endphp

    <x-slot name="header">
        <x-page.header
            eyebrow="Рабочее пространство"
            :title="'Здравствуйте, '.auth()->user()->name"
            description="Состояние помощника и данных на сегодня."
        >
            <x-page.source-status />
            <a href="{{ route('analytics') }}" class="btn-secondary">
                <x-page.icon name="chart" class="h-4 w-4" /> Аналитика
            </a>
            <a href="{{ route('chat') }}" class="btn-primary">
                <x-page.icon name="chat" class="h-4 w-4" /> Открыть чат
            </a>
        </x-page.header>
    </x-slot>

    <div class="g-page space-y-8">
        <x-page.ask-hero :today="$queriesToday" />

        <x-page.data-state-cards />

        <div class="grid gap-8 lg:grid-cols-2">
            <x-page.section eyebrow="Первые шаги" title="С чего начать">
                <x-page.onboarding :steps="$steps" class="-mx-2 -my-1" />
            </x-page.section>

            <x-page.section eyebrow="Аналитика" title="Как отвечает помощник">
                <x-slot name="actions">
                    <a href="{{ route('analytics') }}" class="link text-sm">Вся аналитика</a>
                </x-slot>

                @if ($hasHistory)
                    <p class="text-sm text-graphite-600">По последним обращениям: {{ $recentCount }}</p>
                    <dl class="mt-4 grid grid-cols-2 gap-4">
                        <div>
                            <dt class="text-xs font-semibold text-graphite-600">Среднее время ответа</dt>
                            <dd class="mt-1 text-2xl font-bold tabular-nums tracking-tight text-graphite-950">{{ number_format($recentAvg, 0, ',', ' ') }} <span class="text-sm font-semibold text-graphite-600">мс</span></dd>
                        </div>
                        <div>
                            <dt class="text-xs font-semibold text-graphite-600">Последний запрос</dt>
                            <dd class="mt-1 text-2xl font-bold tabular-nums tracking-tight text-graphite-950">{{ $lastAt }}</dd>
                        </div>
                    </dl>
                    <div class="mt-6 flex h-2 overflow-hidden rounded-full bg-graphite-100" role="img" aria-label="{{ $sharesLabel }}">
                        @foreach ($sourceShares as $key => $count)
                            <span class="h-full" style="width: {{ $count / $recentCount * 100 }}%; background: {{ $sourceMeta[$key][1] ?? '#8c968b' }}"></span>
                        @endforeach
                    </div>
                    <ul class="mt-3 flex flex-wrap gap-x-5 gap-y-1.5 text-xs text-graphite-700">
                        @foreach ($sourceShares as $key => $count)
                            <li class="flex items-center gap-1.5">
                                <span class="h-2 w-2 rounded-full" style="background: {{ $sourceMeta[$key][1] ?? '#8c968b' }}" aria-hidden="true"></span>
                                {{ $sourceMeta[$key][0] ?? $key }}: <span class="font-semibold tabular-nums">{{ $count }}</span>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <x-page.empty icon="chart" title="Графики появятся после первых вопросов" text="Нагрузка по дням, скорость и источники ответов." class="!py-10">
                        <a href="{{ route('analytics') }}" class="btn-secondary btn-sm">Открыть аналитику</a>
                    </x-page.empty>
                @endif
            </x-page.section>
        </div>

        @if ($hasHistory)
            <x-page.section eyebrow="История" title="Последние обращения">
                <x-page.query-list :queries="$recentQueries" />
            </x-page.section>
        @endif

        <div class="grid gap-8 lg:grid-cols-2">
            <x-page.section eyebrow="Администрирование" title="Рабочие места ролей" description="Откройте интерфейс роли, чтобы увидеть систему её глазами.">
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

            <x-page.section eyebrow="Контроль" title="Защита данных">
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

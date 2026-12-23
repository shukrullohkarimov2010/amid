<x-app-layout>
    {{--
        Рабочее место финансового аналитика. Данные: $userQueriesToday, $documentsCount, $recentQueries (последние 5 запросов пользователя).
        Показатели считаются только из этих переменных; без обращений вместо нулей — первые шаги.
    --}}
    @php
        $hasHistory = $recentQueries->isNotEmpty();
        $lastAt = $recentQueries->first()?->created_at?->companyTime()->format('d.m в H:i');
        $recentAvg = $hasHistory ? (int) round((float) $recentQueries->avg('execution_time_ms')) : null;
        $steps = [
            ['title' => 'Посмотрите общую картину', 'text' => 'В аналитике — нагрузка по дням, скорость ответов и источники: с этого удобно начинать проверку.', 'href' => route('analytics'), 'cta' => 'Открыть аналитику'],
            ['title' => 'Уточните показатель в чате', 'text' => 'Назовите период, товар или магазин — помощник проверит цифру по разрешённым вам источникам.', 'href' => route('chat'), 'cta' => 'Спросить помощника'],
            ['title' => 'Передайте диалог коллеге', 'text' => 'Диалог можно передать из чата; всё, чем поделились с вами или вы, собрано в разделе «Переданные».', 'href' => route('shared.index'), 'cta' => 'Открыть «Переданные»'],
        ];
    @endphp

    <x-slot name="header">
        <x-page.header
            eyebrow="Финансовый аналитик"
            title="Финансовая аналитика"
            description="Рабочее пространство для анализа показателей и точечных запросов."
        >
            <x-page.source-status />
            <a href="{{ route('analytics') }}" class="btn-secondary">
                <x-page.icon name="chart" class="h-4 w-4" /> Аналитика
            </a>
            <a href="{{ route('chat') }}" class="btn-primary">
                <x-page.icon name="plus" class="h-4 w-4" /> Новый запрос
            </a>
        </x-page.header>
    </x-slot>

    <div class="g-page space-y-8">
        <x-page.ask-hero :today="$userQueriesToday" today-label="Сегодня вы задали" />

        <x-page.data-state-cards />

        @if ($hasHistory)
            <section class="grid gap-5 sm:grid-cols-2" aria-label="Показатели">
                <x-page.kpi label="Скорость ответов" :value="number_format($recentAvg, 0, ',', ' ').' мс'" :hint="'Среднее по последним обращениям: '.$recentQueries->count()" icon="clock" />
                <x-page.kpi label="Документов в базе" :value="number_format($documentsCount, 0, ',', ' ')" :hint="$documentsCount > 0 ? 'Материалы для поиска' : 'Документы пока не добавлены'" icon="file" :muted="$documentsCount === 0" />
            </section>
        @endif

        <div class="grid gap-8 xl:grid-cols-3">
            @if ($hasHistory)
                <x-page.section class="xl:col-span-2" eyebrow="История" title="Мои последние запросы">
                    <x-slot name="actions">
                        <a href="{{ route('chat') }}" class="link text-sm">Открыть чат</a>
                    </x-slot>

                    <x-page.query-list :queries="$recentQueries" />
                </x-page.section>
            @else
                <x-page.section class="xl:col-span-2" eyebrow="Первые шаги" title="С чего начать" description="Как проверять цифры: три шага.">
                    <x-page.onboarding :steps="$steps" />
                </x-page.section>
            @endif

            <x-page.section class="self-start" eyebrow="Рабочий процесс" title="Проверяемые ответы">
                <p class="text-sm leading-6 text-graphite-700">
                    Используйте аналитику для общей динамики и чат для проверки конкретных показателей. Доступ к источникам контролируется на сервере.
                </p>
                <div class="mt-4 space-y-3">
                    <x-page.action-tile :href="route('analytics')" icon="chart" title="Открыть аналитику" text="Нагрузка и скорость ответов по дням." />
                    <x-page.action-tile :href="route('chat')" icon="chat" title="Спросить помощника" text="Проверить конкретный показатель." />
                </div>
            </x-page.section>
        </div>
    </div>
</x-app-layout>

<x-app-layout>
    {{--
        Рабочее место маркетолога. Данные: $userQueriesToday, $documentsCount, $recentQueries (последние 5 запросов пользователя).
        Показатели считаются только из этих переменных; без обращений вместо нулей — первые шаги.
    --}}
    @php
        $hasHistory = $recentQueries->isNotEmpty();
        $lastAt = $recentQueries->first()?->created_at?->companyTime()->format('d.m в H:i');
        $recentAvg = $hasHistory ? (int) round((float) $recentQueries->avg('execution_time_ms')) : null;
        $steps = [
            ['title' => 'Задайте первый вопрос по данным', 'text' => 'Спросите о показателе, периоде или товаре — помощник ответит по разрешённым вам данным.', 'href' => route('chat'), 'cta' => 'Открыть чат'],
            ['title' => 'Посмотрите динамику в аналитике', 'text' => 'Нагрузка по дням, скорость ответов и источники — общая картина работы помощника.', 'href' => route('analytics'), 'cta' => 'Открыть аналитику'],
            ['title' => 'Откройте переданные диалоги', 'text' => 'Результаты, которыми поделились коллеги, собраны в отдельном разделе.', 'href' => route('shared.index'), 'cta' => 'Открыть «Переданные»'],
        ];
    @endphp

    <x-slot name="header">
        <x-page.header
            eyebrow="Маркетолог"
            title="Маркетинговое пространство"
            description="Исследуйте динамику и находите ответы в данных."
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
                <x-page.section class="xl:col-span-2" eyebrow="Первые шаги" title="С чего начать" description="От вопроса к решению: три шага.">
                    <x-page.onboarding :steps="$steps" />
                </x-page.section>
            @endif

            <x-page.section class="self-start" eyebrow="Исследование" title="От вопроса к решению">
                <div class="space-y-3">
                    <x-page.action-tile :href="route('analytics')" icon="trend" title="Динамика запросов" text="Нагрузка по дням, скорость, источники." />
                    <x-page.action-tile :href="route('chat')" icon="chat" title="Уточнить показатель" text="Задать вопрос по данным в чате." />
                    <x-page.action-tile :href="route('shared.index')" icon="share" title="Переданные диалоги" text="Результаты коллег." />
                </div>
            </x-page.section>
        </div>
    </div>
</x-app-layout>

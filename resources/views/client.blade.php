<x-app-layout>
    {{--
        Рабочее место заказчика. Данные: $userQueriesToday, $documentsCount, $recentQueries (последние 5 запросов пользователя).
        Показатели считаются только из этих переменных; без обращений вместо нулей — первые шаги.
    --}}
    @php
        $hasHistory = $recentQueries->isNotEmpty();
        $lastAt = $recentQueries->first()?->created_at?->companyTime()->format('d.m в H:i');
        $recentAvg = $hasHistory ? (int) round((float) $recentQueries->avg('execution_time_ms')) : null;
        $steps = [
            ['title' => 'Сформулируйте задачу', 'text' => 'Укажите, что нужно найти: документ, статус, товар или период. Помощник использует только разрешённые вам источники.', 'href' => route('chat'), 'cta' => 'Создать запрос'],
            ['title' => 'Загрузите свой файл', 'text' => 'Если нужны ответы по вашей таблице или документу, подключите файл в чате через «Источник данных».', 'href' => route('chat'), 'cta' => 'Перейти в чат'],
            ['title' => 'Откройте переданные диалоги', 'text' => 'Диалоги, которыми с вами поделились коллеги, собраны в отдельном разделе.', 'href' => route('shared.index'), 'cta' => 'Открыть «Переданные»'],
        ];
    @endphp

    <x-slot name="header">
        <x-page.header
            eyebrow="Заказчик"
            title="Ваше рабочее пространство"
            description="Получайте ясные ответы по своим запросам и документам."
        >
            <x-page.source-status />
            <a href="{{ route('shared.index') }}" class="btn-secondary">
                <x-page.icon name="share" class="h-4 w-4" /> Переданные
            </a>
            <a href="{{ route('chat') }}" class="btn-primary">
                <x-page.icon name="plus" class="h-4 w-4" /> Создать запрос
            </a>
        </x-page.header>
    </x-slot>

    <div class="g-page space-y-8">
        <x-page.ask-hero :today="$userQueriesToday" today-label="Сегодня вы задали" />

        <x-page.data-state-cards />

        @if ($hasHistory)
            <section class="grid gap-5 sm:grid-cols-2" aria-label="Показатели">
                <x-page.kpi label="Скорость ответов" :value="number_format($recentAvg, 0, ',', ' ').' мс'" :hint="'Среднее по последним обращениям: '.$recentQueries->count()" icon="clock" />
                <x-page.kpi label="База знаний" :value="number_format($documentsCount, 0, ',', ' ')" :hint="$documentsCount > 0 ? 'Материалы для поиска' : 'Материалы пока не добавлены'" icon="book" :muted="$documentsCount === 0" />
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
                <x-page.section class="xl:col-span-2" eyebrow="Первые шаги" title="С чего начать" description="Три шага, чтобы получить первый ответ.">
                    <x-page.onboarding :steps="$steps" />
                </x-page.section>
            @endif

            <x-page.section class="self-start" eyebrow="Подсказка" title="Что можно найти">
                <ul class="space-y-3">
                    @foreach ([['Документ', 'file'], ['Статус', 'check-circle'], ['Товар', 'tag'], ['Период', 'clock']] as [$topic, $icon])
                        <li class="flex items-center gap-3 text-sm font-medium text-graphite-800">
                            <span class="stat-icon !h-8 !w-8"><x-page.icon :name="$icon" class="h-4 w-4" /></span>
                            {{ $topic }}
                        </li>
                    @endforeach
                </ul>
            </x-page.section>
        </div>
    </div>
</x-app-layout>

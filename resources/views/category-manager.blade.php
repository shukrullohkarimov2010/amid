<x-app-layout>
    {{--
        Рабочее место категорийного менеджера. Данные: $userQueriesToday, $documentsCount, $recentQueries (последние 5 запросов пользователя).
        Показатели считаются только из этих переменных; без обращений вместо нулей — первые шаги.
    --}}
    @php
        $hasHistory = $recentQueries->isNotEmpty();
        $lastAt = $recentQueries->first()?->created_at?->companyTime()->format('d.m в H:i');
        $recentAvg = $hasHistory ? (int) round((float) $recentQueries->avg('execution_time_ms')) : null;
        $steps = [
            ['title' => 'Задайте первый вопрос', 'text' => 'Назовите товар, артикул или категорию и уточните, что нужно: остаток, наличие или документ.', 'href' => route('chat'), 'cta' => 'Открыть чат'],
            ['title' => 'Загрузите таблицу или документ', 'text' => 'В чате через «Источник данных» можно подключить свой файл, и помощник будет отвечать по нему.', 'href' => route('chat'), 'cta' => 'Перейти в чат'],
            ['title' => 'Передайте результат коллеге', 'text' => 'Диалог можно передать из чата; всё, чем поделились с вами или вы, собрано в разделе «Переданные».', 'href' => route('shared.index'), 'cta' => 'Открыть «Переданные»'],
        ];
    @endphp

    <x-slot name="header">
        <x-page.header
            eyebrow="Категорийный менеджер"
            title="Операционное управление"
            description="Каталог, остатки и рабочие запросы в одном пространстве."
        >
            <x-page.source-status />
            <a href="{{ route('shared.index') }}" class="btn-secondary">
                <x-page.icon name="share" class="h-4 w-4" /> Переданные
            </a>
            <a href="{{ route('chat') }}" class="btn-primary">
                <x-page.icon name="chat" class="h-4 w-4" /> Спросить помощника
            </a>
        </x-page.header>
    </x-slot>

    <div class="g-page space-y-8">
        <x-page.ask-hero :today="$userQueriesToday" today-label="Сегодня вы задали" />

        <x-page.data-state-cards />

        @if ($hasHistory)
            <section class="grid gap-5 sm:grid-cols-2" aria-label="Показатели">
                <x-page.kpi label="Скорость ответов" :value="number_format($recentAvg, 0, ',', ' ').' мс'" :hint="'Среднее по последним обращениям: '.$recentQueries->count()" icon="clock" />
                <x-page.kpi label="Документов в базе" :value="number_format($documentsCount, 0, ',', ' ')" :hint="$documentsCount > 0 ? 'Доступно для поиска' : 'Документы пока не добавлены'" icon="file" :muted="$documentsCount === 0" />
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
                <x-page.section class="xl:col-span-2" eyebrow="Первые шаги" title="С чего начать" description="Три шага, чтобы начать работать с помощником.">
                    <x-page.onboarding :steps="$steps" />
                </x-page.section>
            @endif

            <x-page.section class="self-start" eyebrow="Рабочие сценарии" title="Что можно уточнить в чате">
                <div class="space-y-3">
                    @foreach ([
                        ['Остатки по артикулу', 'Сколько товара на складах.', 'database'],
                        ['Доступность товара', 'Есть ли позиция в наличии.', 'tag'],
                        ['Информация из базы знаний', 'Регламенты и документы.', 'book'],
                    ] as [$prompt, $text, $icon])
                        <x-page.action-tile :href="route('chat')" :icon="$icon" :title="$prompt" :text="$text" />
                    @endforeach
                </div>
            </x-page.section>
        </div>
    </div>
</x-app-layout>

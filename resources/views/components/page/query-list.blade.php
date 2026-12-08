@props(['queries', 'emptyTitle' => 'История пока пуста', 'emptyText' => 'Первый вопрос в чате появится здесь.', 'emptyAction' => true])

{{--
    Журнал запросов. Строки — из переданной коллекции QueryLog (query, source,
    execution_time_ms, created_at); ничего не досчитывается и не выдумывается.
    Технические источники ответа показываются понятным словом, неизвестный — как есть.
--}}
@php
    $sources = [
        'llm' => ['Ответ модели', 'badge-brand'],
        'cache' => ['Из кэша', 'badge-neutral'],
        'policy' => ['Правила доступа', 'badge-warning'],
        'clarification' => ['Уточнение', 'badge-info'],
        'error' => ['Ошибка', 'badge-danger'],
    ];
@endphp

@if ($queries->isEmpty())
    <x-page.empty icon="chat" :title="$emptyTitle" :text="$emptyText">
        @if ($emptyAction)
            <a href="{{ route('chat') }}" class="btn-primary">Задать вопрос</a>
        @endif
    </x-page.empty>
@else
    <ul class="-my-1 divide-y divide-line">
        @foreach ($queries as $query)
            @php([$sourceLabel, $sourceClass] = $sources[$query->source] ?? [$query->source, 'badge-neutral'])
            <li class="flex flex-col gap-2 py-3.5 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
                <p class="min-w-0 truncate text-sm font-medium text-graphite-900" title="{{ $query->query }}">{{ $query->query }}</p>
                <div class="flex flex-none flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-graphite-600">
                    <span class="{{ $sourceClass }}">{{ $sourceLabel }}</span>
                    <span class="tabular-nums">{{ $query->execution_time_ms }} мс</span>
                    <time class="tabular-nums" datetime="{{ $query->created_at?->toDateTimeString() }}">{{ $query->created_at?->format('d.m H:i') }}</time>
                </div>
            </li>
        @endforeach
    </ul>
@endif

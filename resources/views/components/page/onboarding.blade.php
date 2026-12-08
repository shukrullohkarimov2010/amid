@props(['steps'])

{{--
    «С чего начать»: нумерованные шаги. Текущий — первый невыполненный — выделен акцентом
    и несёт главное действие; выполненные отмечены галочкой; остальные нейтральны.
    Шаг: title, text, href, cta, done (необязательно).
--}}
@php
    $steps = collect($steps)->values();
    $currentIndex = $steps->search(fn (array $step): bool => ! ($step['done'] ?? false));
@endphp

<ol {{ $attributes->class(['space-y-3']) }}>
    @foreach ($steps as $index => $step)
        @php
            $done = (bool) ($step['done'] ?? false);
            $isCurrent = $index === $currentIndex;
        @endphp
        <li @class(['g-step', 'g-step-current' => $isCurrent, 'g-step-done' => $done]) @if ($isCurrent) aria-current="step" @endif>
            <span class="g-step-mark" aria-hidden="true">
                @if ($done)
                    <x-page.icon name="check" class="h-4 w-4" />
                @else
                    {{ $index + 1 }}
                @endif
            </span>
            <div class="min-w-0 flex-1">
                <p class="text-sm font-bold text-graphite-950">
                    {{ $step['title'] }}
                    @if ($done)
                        <span class="sr-only">— выполнено</span>
                    @elseif ($isCurrent)
                        <span class="sr-only">— текущий шаг</span>
                    @endif
                </p>
                <p class="mt-1 text-sm leading-6 text-graphite-600">{{ $step['text'] }}</p>
                @if (! empty($step['href']))
                    <a href="{{ $step['href'] }}" @class(['mt-3 btn-sm', 'btn-primary' => $isCurrent, 'btn-secondary' => ! $isCurrent])>
                        {{ $step['cta'] ?? 'Открыть' }}
                        <x-page.icon name="arrow-right" class="h-4 w-4" />
                    </a>
                @endif
            </div>
        </li>
    @endforeach
</ol>

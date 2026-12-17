@props(['label', 'value', 'hint' => null, 'icon' => null, 'delta' => null, 'tone' => 'neutral', 'spark' => null, 'sparkLabel' => 'Динамика по дням', 'muted' => false, 'accent' => null])

{{--
    Показатель с динамикой. delta — готовая строка («+25% к вчера»), tone — смысл изменения:
    up — хорошо, down — плохо, neutral — без оценки. Смысл передаётся ещё и стрелкой, не только цветом.
    muted — приглушённый вид для «пока нет данных».
--}}
@if ($accent)
    {{-- Оформление по макету: значок и подпись сверху, число слева, график справа. accent: green | blue | amber | violet. --}}
    <article {{ $attributes->class(['kpi2', 'kpi2--'.$accent => $accent !== 'green', 'kpi2--muted' => $muted]) }}>
        <div class="kpi2-top">
            @if ($icon)
                <span class="kpi2-icon"><x-page.icon :name="$icon" /></span>
            @endif
            <p class="kpi2-label">{{ $label }}</p>
        </div>
        <div class="kpi2-body">
            <div class="min-w-0">
                <p class="kpi2-value">{{ $value }}</p>
                @if ($hint)
                    <p class="kpi2-hint">{{ $hint }}</p>
                @endif
            </div>
            @if ($spark)
                <x-page.spark :values="$spark" :label="$sparkLabel" :accent="true" class="kpi2-spark" />
            @endif
        </div>
    </article>
@else
<article {{ $attributes->class(['stat-card', 'g-kpi-muted' => $muted]) }}>
    <div class="flex items-start justify-between gap-3">
        <p class="stat-label">{{ $label }}</p>
        @if ($icon)
            <span @class(['stat-icon', '!bg-graphite-100 !text-graphite-500' => $muted])><x-page.icon :name="$icon" /></span>
        @endif
    </div>
    <div class="mt-4 flex items-end justify-between gap-3">
        <p @class(['stat-value', '!text-graphite-400' => $muted])>{{ $value }}</p>
        @if ($spark)
            <x-page.spark :values="$spark" :label="$sparkLabel" class="h-9 w-24 flex-none" />
        @endif
    </div>
    @if ($delta)
        <p @class(['mt-3 inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold', 'bg-brand-100 text-brand-800' => $tone === 'up', 'bg-rose-50 text-rose-700' => $tone === 'down', 'bg-graphite-100 text-graphite-700' => $tone === 'neutral'])>
            @if ($tone === 'up')
                <span aria-hidden="true">▲</span>
            @elseif ($tone === 'down')
                <span aria-hidden="true">▼</span>
            @endif
            {{ $delta }}
        </p>
    @endif
    @if ($hint)
        <p class="mt-2 text-sm text-graphite-600">{{ $hint }}</p>
    @endif
</article>
@endif

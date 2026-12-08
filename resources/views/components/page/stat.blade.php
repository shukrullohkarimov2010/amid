@props(['label', 'value', 'hint' => null, 'icon' => null, 'compact' => false])

{{--
    Карточка показателя. Значение приходит готовой строкой: форматирование
    чисел остаётся за страницей, где известна единица измерения.
    compact — для текстовых значений («Каталог и склад»), которые не число.
--}}
<article {{ $attributes->class(['stat-card']) }}>
    <div class="flex items-start justify-between gap-3">
        <p class="stat-label">{{ $label }}</p>
        @if ($icon)
            <span class="stat-icon"><x-page.icon :name="$icon" /></span>
        @endif
    </div>
    <p @class(['mt-5', 'stat-value' => ! $compact, 'text-xl font-bold leading-snug tracking-[-0.01em] text-graphite-950' => $compact])>{{ $value }}</p>
    @if ($hint)
        <p class="mt-2 text-sm text-graphite-600">{{ $hint }}</p>
    @endif
</article>

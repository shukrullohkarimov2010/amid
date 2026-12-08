@props(['eyebrow' => null, 'title', 'description' => null])

{{-- Шапка страницы: надзаголовок, заголовок, пояснение и ряд действий справа (содержимое слота). --}}
<div {{ $attributes->class(['page-header']) }}>
    <div class="min-w-0">
        @if ($eyebrow)
            <p class="eyebrow">{{ $eyebrow }}</p>
        @endif
        <h1 class="page-title">{{ $title }}</h1>
        @if ($description)
            <p class="page-subtitle mt-2 max-w-2xl">{{ $description }}</p>
        @endif
    </div>

    @if (! $slot->isEmpty())
        <div class="flex flex-none flex-wrap items-center gap-2.5">{{ $slot }}</div>
    @endif
</div>

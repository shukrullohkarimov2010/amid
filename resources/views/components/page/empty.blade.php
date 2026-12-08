@props(['icon' => 'inbox', 'title', 'text' => null])

{{-- Пустое состояние: значок, что именно пусто, что делать дальше (действие — в слоте). --}}
<div {{ $attributes->class(['empty-state']) }}>
    <span class="empty-icon"><x-page.icon :name="$icon" class="h-6 w-6" /></span>
    <p class="empty-title">{{ $title }}</p>
    @if ($text)
        <p class="empty-text">{{ $text }}</p>
    @endif
    @if (! $slot->isEmpty())
        <div class="mt-5 flex flex-wrap justify-center gap-2.5">{{ $slot }}</div>
    @endif
</div>

@props(['href', 'title', 'text' => null, 'icon' => 'arrow-right'])

{{-- Плитка быстрого действия: ведёт на существующий маршрут, реагирует на наведение и фокус. --}}
<a href="{{ $href }}" {{ $attributes->class(['card-link group flex items-start gap-3.5']) }}>
    <span class="stat-icon transition-colors duration-150 group-hover:bg-brand-600 group-hover:text-white"><x-page.icon :name="$icon" /></span>
    <span class="min-w-0 flex-1">
        <span class="block text-sm font-bold text-graphite-950">{{ $title }}</span>
        @if ($text)
            <span class="mt-1 block text-sm leading-5 text-graphite-600">{{ $text }}</span>
        @endif
    </span>
    <x-page.icon name="arrow-right" class="mt-0.5 h-4 w-4 flex-none text-graphite-400 transition duration-150 group-hover:translate-x-0.5 group-hover:text-brand-700" />
</a>

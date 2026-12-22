@props([
    // 'light' — для тёмных плоскостей: знак становится прозрачным, название белым.
    'tone' => 'dark',
    'href' => null,
    'size' => 'md',
])

{{--
    Связка «знак + название».

    Вынесена в компонент, потому что встречается в нескольких местах —
    боковая панель, вход, публичная страница — и в каждом была собрана
    заново. Название имеет класс brand-lockup-word: свёрнутая боковая
    панель прячет его, оставляя один знак.
--}}

@php
    $box = $size === 'sm' ? 'h-9 w-9' : ($size === 'lg' ? 'h-11 w-11' : 'h-10 w-10');
    $glyph = $size === 'sm' ? 'h-5 w-5' : ($size === 'lg' ? 'h-6 w-6' : 'h-5 w-5');
    $text = $size === 'lg' ? 'text-base' : 'text-[0.9375rem]';
    $mark = $tone === 'light'
        ? 'bg-white/10 text-white ring-1 ring-inset ring-white/20'
        : 'bg-gradient-to-br from-brand-600 to-brand-800 text-white shadow-brand';
    $word = $tone === 'light' ? 'text-white' : 'text-graphite-950';
    $tag = $href ? 'a' : 'span';
@endphp

<{{ $tag }}
    @if ($href) href="{{ $href }}" @endif
    {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5']) }}
    aria-label="Амид AI"
>
    <span class="grid flex-none place-items-center rounded-control {{ $box }} {{ $mark }}">
        <x-application-logo class="{{ $glyph }}" />
    </span>
    <span class="brand-lockup-word truncate font-extrabold leading-none tracking-[-0.01em] {{ $text }} {{ $word }}">
        Амид<span class="{{ $tone === 'light' ? 'text-brand-300' : 'text-brand-600' }}">&nbsp;AI</span>
    </span>
</{{ $tag }}>

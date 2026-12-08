@props(['name', 'size' => 'md'])

{{-- Аватар-инициал: первая буква имени на мягкой зелёной подложке. --}}
<span {{ $attributes->class([
    'grid flex-none place-items-center rounded-full bg-brand-100 font-bold text-brand-800',
    'h-8 w-8 text-xs' => $size === 'sm',
    'h-10 w-10 text-sm' => $size === 'md',
    'h-14 w-14 text-xl' => $size === 'lg',
]) }} aria-hidden="true">{{ mb_strtoupper(mb_substr((string) $name, 0, 1)) }}</span>

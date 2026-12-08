@props(['active'])

@php
$classes = ($active ?? false) ? 'side-link side-link-active' : 'side-link';
@endphp

<a {{ $attributes->merge(['class' => $classes]) }}>
    {{ $slot }}
</a>

@props(['role' => null])

{{--
    Роль пользователя по-русски. Slug из Spatie (category-manager) в интерфейс
    не попадает: подпись берётся у перечисления WorkspaceRole, незнакомая роль — как есть.
--}}
@php
    $enum = $role ? \App\Enums\WorkspaceRole::tryFrom((string) $role) : null;
    $label = $enum?->label() ?? ($role ?: 'Без роли');
    $class = match ($enum) {
        \App\Enums\WorkspaceRole::Admin => 'badge-brand',
        null => 'badge-warning',
        default => 'badge-neutral',
    };
@endphp
<span {{ $attributes->class([$class]) }}>{{ $label }}</span>

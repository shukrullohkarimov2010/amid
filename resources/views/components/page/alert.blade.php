@props(['type' => 'success'])

@php
    $icon = ['success' => 'check-circle', 'error' => 'alert', 'warning' => 'alert', 'info' => 'info'][$type] ?? 'info';
@endphp

{{-- Сообщение над содержимым: успех, ошибка, предупреждение, сведения. Ошибки скринридер читает сразу. --}}
<div {{ $attributes->class(['alert-'.$type]) }} role="{{ $type === 'error' ? 'alert' : 'status' }}">
    <x-page.icon :name="$icon" class="mt-0.5 h-5 w-5 flex-none" />
    <div class="min-w-0 flex-1 font-medium">{{ $slot }}</div>
</div>

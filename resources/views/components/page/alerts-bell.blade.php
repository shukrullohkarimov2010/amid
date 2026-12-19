@props(['count' => 0])

@php
    $count = max(0, (int) $count);
@endphp

{{--
    Колокольчик оповещений в шапке: ссылка на страницу «Оповещения» с числом непрочитанных событий.
    Число приходит готовым ($alertsUnreadCount из компоновщика раскладки); ноль — без значка, а не «0».
--}}
<a
    href="{{ route('alerts.index', $count > 0 ? ['tab' => 'events'] : []) }}"
    data-alerts-bell
    class="btn-ghost btn-icon relative"
    aria-label="Оповещения{{ $count > 0 ? ': непрочитанных '.$count : '' }}"
    title="Оповещения"
>
    <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M14.86 17.08a23.85 23.85 0 0 0 5.45-1.31A8.97 8.97 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.97 8.97 0 0 1-2.31 6.02c1.73.64 3.56 1.09 5.45 1.31m5.72 0a24.26 24.26 0 0 1-5.72 0m5.72 0a3 3 0 1 1-5.72 0"/></svg>
    @if ($count > 0)
        <span class="side-badge !absolute -right-1 -top-1" data-alerts-bell-count aria-hidden="true">{{ $count > 99 ? '99+' : $count }}</span>
    @endif
</a>

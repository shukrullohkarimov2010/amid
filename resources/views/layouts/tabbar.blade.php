{{--
    Нижнее меню телефона и планшета (ниже 1024px): частые разделы под большим пальцем,
    «Ещё» открывает боковую панель со всем остальным. Подключается из navigation.blade.php
    и берёт оттуда значки, права и счётчики.
--}}
@php
    $tabs = [
        [$workspaceRoute, 'Главная', 'home', $workspaceRoute, 0],
        ['chat', 'Чат', 'bubble', 'chat', 0],
        ['dashboards.index', 'Дашборды', 'layout', 'dashboards.*', 0],
        $canUseAlerts ? ['alerts.index', 'Оповещения', 'bell', 'alerts.*', $alertsUnread] : ['shared.index', 'Переданные', 'inbox', 'shared.*', 0],
    ];
@endphp

<nav class="app-tabbar" aria-label="Быстрое меню">
    @foreach ($tabs as [$route, $label, $icon, $pattern, $count])
        @php $isActive = request()->routeIs($pattern); @endphp
        <a href="{{ route($route, $route === 'alerts.index' && $count > 0 ? ['tab' => 'events'] : []) }}" @class(['app-tab', 'is-active' => $isActive]) @if ($isActive) aria-current="page" @endif>
            <span class="app-tab-icon">
                <svg fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icons[$icon] }}"/></svg>
                @if ($count > 0)
                    <span class="app-tab-badge" aria-hidden="true">{{ $count > 99 ? '99+' : $count }}</span>
                @endif
            </span>
            <span class="app-tab-label">{{ $label }}</span>
            @if ($count > 0)
                <span class="sr-only">, новых: {{ $count }}</span>
            @endif
        </a>
    @endforeach

    <button type="button" class="app-tab" @click="openMobile()" :aria-expanded="mobileOpen" aria-controls="app-sidebar">
        <span class="app-tab-icon">
            <span class="app-tab-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
            @if ($dbAccessBadge > 0)
                <span class="app-tab-dot" aria-hidden="true"></span>
            @endif
        </span>
        <span class="app-tab-label">Ещё</span>
    </button>
</nav>

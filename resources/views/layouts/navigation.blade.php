@php
    $user = auth()->user();
    $workspaceRole = collect(\App\Enums\WorkspaceRole::cases())->first(fn (\App\Enums\WorkspaceRole $role): bool => $user->hasRole($role->value));
    $workspaceRoute = $workspaceRole?->routeName() ?? 'dashboard';
    $canViewAnalytics = $user->can('view-analytics');
    $isAdmin = $user->hasRole('admin');
    $canManageOneC = $user->can('manage-one-c');
    // Запросы на подключение базы: администратор разбирает входящие, сотрудники с правом отправляют свои.
    $canUseDbAccess = $isAdmin || $user->can('request-db-access');
    $dbAccessBadge = max(0, (int) ($dbAccessBadgeCount ?? 0));
    // Оповещения: пункт виден тем, кому открыта аналитика (там создаются правила), и любому, у кого уже есть непрочитанное событие.
    $alertsUnread = max(0, (int) ($alertsUnreadCount ?? 0));
    $canUseAlerts = $isAdmin || $user->can('module.analytics') || $alertsUnread > 0;

    /*
     * ДОБАВЛЕНИЕ ПУНКТА МЕНЮ.
     *
     * Пункт — массив [маршрут, подпись, значок, шаблон активности]. Условие
     * видимости по роли — это `? [...] : null` вокруг массива, как у
     * «Аналитики» ниже. Значок — ключ из $icons. Один перечень питает и
     * боковую панель, и быстрый переход в шапке (он читает data-nav-item).
     */
    $icons = [
        'home' => 'M2.25 12 11.2 3.05a1.13 1.13 0 0 1 1.6 0L21.75 12M4.5 9.75v10.13c0 .62.5 1.12 1.13 1.12H9.75v-4.88c0-.62.5-1.12 1.13-1.12h2.25c.62 0 1.12.5 1.12 1.12V21h4.13c.62 0 1.12-.5 1.12-1.13V9.75M8.25 21h8.25',
        'chat' => 'M8.63 9.75h.01v.01h-.01V9.75Zm3.37 0h.01v.01H12V9.75Zm3.38 0h.01v.01h-.01V9.75ZM21 12c0 4.14-4.03 7.5-9 7.5a10.4 10.4 0 0 1-3.57-.62L3 20.25l1.42-3.55C3.52 15.5 3 13.8 3 12c0-4.14 4.03-7.5 9-7.5s9 3.36 9 7.5Z',
        'inbox' => 'M2.25 13.5h3.86a2.25 2.25 0 0 1 2.01 1.24l.26.52a2.25 2.25 0 0 0 2.01 1.24h3.22a2.25 2.25 0 0 0 2.01-1.24l.26-.52a2.25 2.25 0 0 1 2.01-1.24h3.86M2.25 13.5V6.75A2.25 2.25 0 0 1 4.5 4.5h15a2.25 2.25 0 0 1 2.25 2.25v6.75m-19.5 0v4.5a2.25 2.25 0 0 0 2.25 2.25h15a2.25 2.25 0 0 0 2.25-2.25v-4.5',
        'chart' => 'M3 13.13A1.13 1.13 0 0 1 4.13 12h2.25c.62 0 1.12.5 1.12 1.13v6.75c0 .62-.5 1.12-1.13 1.12H4.13A1.13 1.13 0 0 1 3 19.88v-6.75ZM9.75 8.63c0-.62.5-1.13 1.13-1.13h2.25c.62 0 1.12.5 1.12 1.13v11.25c0 .62-.5 1.12-1.12 1.12h-2.25a1.13 1.13 0 0 1-1.13-1.12V8.63ZM16.5 4.13c0-.62.5-1.13 1.13-1.13h2.25c.62 0 1.12.5 1.12 1.13v15.75c0 .62-.5 1.12-1.13 1.12h-2.25a1.13 1.13 0 0 1-1.12-1.12V4.13Z',
        'database' => 'M3.75 6.38c0 1.86 3.7 3.37 8.25 3.37s8.25-1.51 8.25-3.37M3.75 6.38C3.75 4.51 7.45 3 12 3s8.25 1.51 8.25 3.38M3.75 6.38v11.25C3.75 19.49 7.45 21 12 21s8.25-1.51 8.25-3.38V6.38m-16.5 5.62c0 1.86 3.7 3.38 8.25 3.38s8.25-1.52 8.25-3.38',
        'shield' => 'M9 12.75 11.25 15 15 9.75m-3-7.04A11.96 11.96 0 0 1 3.6 6 12 12 0 0 0 3 9.75c0 5.59 3.82 10.29 9 11.62 5.18-1.33 9-6.03 9-11.62 0-1.31-.21-2.57-.6-3.75h-.15c-3.2 0-6.1-1.25-8.25-3.29Z',
        'plug' => 'M9 3v5m6-5v5M6 8h12v3a6 6 0 0 1-12 0V8Zm6 9v4',
        'key' => 'M15.75 5.25a3 3 0 0 1 3 3m3 0a6 6 0 0 1-7.03 5.91c-.56-.1-1.16.03-1.56.43l-2.66 2.66H8.25v2.25H6v2.25H2.25v-2.82c0-.6.24-1.17.66-1.59l6.5-6.5c.4-.4.52-1 .43-1.56A6 6 0 1 1 21.75 8.25Z',
        'grid' => 'M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z',
        'cog' => 'M9.59 3.94c.09-.54.56-.94 1.11-.94h2.6c.55 0 1.02.4 1.11.94l.2 1.2c.06.35.31.64.64.78.33.14.7.1 1-.11l1-.7a1.12 1.12 0 0 1 1.44.12l1.84 1.84c.39.39.44 1 .12 1.44l-.7 1c-.2.3-.25.67-.11 1 .14.33.43.58.78.64l1.2.2c.54.09.94.56.94 1.11v2.6c0 .55-.4 1.02-.94 1.11l-1.2.2c-.35.06-.64.31-.78.64-.14.33-.1.7.11 1l.7 1c.32.44.27 1.05-.12 1.44l-1.84 1.84a1.12 1.12 0 0 1-1.44.12l-1-.7c-.3-.2-.67-.25-1-.11-.33.14-.58.43-.64.78l-.2 1.2c-.09.54-.56.94-1.11.94h-2.6c-.55 0-1.02-.4-1.11-.94l-.2-1.2c-.06-.35-.31-.64-.64-.78-.33-.14-.7-.1-1 .11l-1 .7a1.12 1.12 0 0 1-1.44-.12l-1.84-1.84a1.12 1.12 0 0 1-.12-1.44l.7-1c.2-.3.25-.67.11-1-.14-.33-.43-.58-.78-.64l-1.2-.2A1.12 1.12 0 0 1 3 13.3v-2.6c0-.55.4-1.02.94-1.11l1.2-.2c.35-.06.64-.31.78-.64.14-.33.1-.7-.11-1l-.7-1a1.12 1.12 0 0 1 .12-1.44l1.84-1.84a1.12 1.12 0 0 1 1.44-.12l1 .7c.3.2.67.25 1 .11.33-.14.58-.43.64-.78l.2-1.2ZM15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z',
        'layout' => 'M3.75 4.5h16.5v15H3.75v-15ZM3.75 9.75h16.5M9.75 9.75v9.75',
        'bubble' => 'M21 12c0 4.14-4.03 7.5-9 7.5a10.4 10.4 0 0 1-3.57-.62L3 20.25l1.42-3.55C3.52 15.5 3 13.8 3 12c0-4.14 4.03-7.5 9-7.5s9 3.36 9 7.5Z',
        'bell' => 'M14.86 17.08a23.85 23.85 0 0 0 5.45-1.31A8.97 8.97 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.97 8.97 0 0 1-2.31 6.02c1.73.64 3.56 1.09 5.45 1.31m5.72 0a24.26 24.26 0 0 1-5.72 0m5.72 0a3 3 0 1 1-5.72 0',
        'users' => 'M15 19.13a9.37 9.37 0 0 0 4.12-.95 4.13 4.13 0 0 0-7.53-2.5M15 19.13v.01a12.3 12.3 0 0 1-6.38 1.77A12.3 12.3 0 0 1 2.25 19.13v-.01a6.38 6.38 0 0 1 11.96-3.07M15 19.13v-.01c0-1.18-.3-2.29-.8-3.07M12 6.38a3.38 3.38 0 1 1-6.75 0 3.38 3.38 0 0 1 6.75 0Zm8.25 2.25a2.63 2.63 0 1 1-5.25 0 2.63 2.63 0 0 1 5.25 0Z',
    ];

    // Группы пунктов. Пустая группа не выводится.
    $navGroups = [
        'Рабочее пространство' => array_values(array_filter([
            [$workspaceRoute, 'Рабочее место', 'home', $workspaceRoute],
            ['chat', 'Чат', 'chat', 'chat'],
            // Раздел общий для всех ролей: передать диалог может любой,
            // и получателю нужно место, где он его найдёт.
            ['shared.index', 'Переданные', 'inbox', 'shared.*'],
            // Постоянные дашборды открыты всем ролям: виджеты считаются по правам смотрящего, и закрытое покажет отказ.
            ['dashboards.index', 'Дашборды', 'layout', 'dashboards.*'],
            $canUseAlerts ? ['alerts.index', 'Оповещения', 'bell', 'alerts.*', $alertsUnread, 'новых событий'] : null,
            $canViewAnalytics ? ['analytics', 'Аналитика', 'chart', 'analytics'] : null,
        ])),
        'Данные' => array_values(array_filter([
            $canManageOneC ? ['one-c.index', 'Подключение к 1С', 'database', 'one-c.*'] : null,
            // Пятый элемент — число для значка у пункта, шестой — что оно значит (для скринридера).
            $canUseDbAccess ? ['db-access.index', $isAdmin ? 'Заявки' : 'Подключение базы', 'plug', 'db-access.*', $dbAccessBadge, $isAdmin ? 'ждут решения' : 'новых ответов'] : null,
        ])),
        'Управление' => array_values(array_filter([
            $isAdmin ? ['admin.dashboard', 'Обзор', 'grid', 'admin.dashboard'] : null,
            $isAdmin ? ['admin.users.index', 'Пользователи', 'users', 'admin.users.*'] : null,
            $isAdmin ? ['admin.roles.index', 'Роли и права', 'key', 'admin.roles.*'] : null,
        ])),
    ];
@endphp

{{-- Подложка за выезжающей панелью — только на узком экране. --}}
<div
    x-cloak
    x-show="mobileOpen"
    x-transition.opacity.duration.200ms
    @click="closeMobile()"
    class="app-sidebar-backdrop"
    aria-hidden="true"
></div>

<aside
    id="app-sidebar"
    class="app-sidebar"
    :data-open="mobileOpen ? 'true' : 'false'"
    aria-label="Основная навигация"
>
    <div class="app-sidebar-head">
        <x-brand-lockup :href="route($workspaceRoute)" size="sm" class="min-w-0" />

        <button
            type="button"
            @click="toggleCollapse()"
            class="side-collapse-btn btn-ghost btn-icon hidden h-9 lg:inline-flex"
            style="min-height: 2.25rem; width: 2.25rem"
            aria-label="Свернуть боковую панель"
            title="Свернуть боковую панель"
        >
            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m18.75 4.5-7.5 7.5 7.5 7.5m-6-15L5.25 12l7.5 7.5"/></svg>
        </button>

        <button
            type="button"
            @click="closeMobile()"
            class="btn-ghost btn-icon lg:hidden"
            aria-label="Закрыть меню"
        >
            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>

    <nav class="app-sidebar-scroll" aria-label="Разделы">
        <button
            type="button"
            @click="toggleCollapse()"
            class="side-expand-btn mb-3"
            aria-label="Развернуть боковую панель"
            title="Развернуть боковую панель"
        >
            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m5.25 4.5 7.5 7.5-7.5 7.5m6-15 7.5 7.5-7.5 7.5"/></svg>
        </button>

        @foreach ($navGroups as $groupTitle => $items)
            @continue(count($items) === 0)
            <div class="side-group">
                <p class="side-group-title">{{ $groupTitle }}</p>
                <ul>
                    @foreach ($items as $item)
                        @php
                            [$route, $label, $icon, $pattern] = $item;
                            $badgeCount = (int) ($item[4] ?? 0);
                            $isActive = request()->routeIs($pattern);
                        @endphp
                        <li>
                            <a
                                href="{{ route($route) }}"
                                data-nav-item="{{ $label }}"
                                data-tip="{{ $label }}{{ $badgeCount > 0 ? ' ('.$badgeCount.')' : '' }}"
                                @class(['side-link', 'side-link-active' => $isActive])
                                @if ($isActive) aria-current="page" @endif
                                @click="closeMobile()"
                            >
                                <svg class="side-link-icon" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icons[$icon] }}"/></svg>
                                <span class="side-label truncate">{{ $label }}</span>
                                @if ($badgeCount > 0)
                                    <span class="side-badge" aria-hidden="true">{{ $badgeCount > 99 ? '99+' : $badgeCount }}</span>
                                    <span class="sr-only">, {{ $item[5] ?? 'новых' }}: {{ $badgeCount }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </nav>

    <div class="app-sidebar-foot">
        <a
            href="{{ route('profile.edit') }}"
            data-nav-item="Настройки"
            data-tip="Настройки профиля"
            @class(['side-link', 'side-link-active' => request()->routeIs('profile.*')])
            @if (request()->routeIs('profile.*')) aria-current="page" @endif
            @click="closeMobile()"
        >
            <svg class="side-link-icon" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icons['cog'] }}"/></svg>
            <span class="side-label truncate">Настройки</span>
        </a>

        {{-- Только внутри приложения на телефоне: сменить адрес сервера. --}}
        <button type="button" class="side-link w-full lg:hidden" x-data="{ inApp: typeof window.AmidApp !== 'undefined' }" x-show="inApp" x-cloak @click="window.AmidApp.changeServer()">
            <svg class="side-link-icon" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icons['plug'] }}"/></svg>
            <span class="side-label truncate">Адрес сервера</span>
        </button>

        <form method="POST" action="{{ route('logout') }}" class="lg:hidden">
            @csrf
            <button type="submit" class="side-link w-full">
                <svg class="side-link-icon" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15M12 9l-3 3m0 0 3 3m-3-3h12.75"/></svg>
                <span class="side-label truncate">Выйти</span>
            </button>
        </form>
    </div>
</aside>

@include('layouts.tabbar')

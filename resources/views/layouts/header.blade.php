@php
    $user = auth()->user();
    $workspaceRole = collect(\App\Enums\WorkspaceRole::cases())->first(fn (\App\Enums\WorkspaceRole $role): bool => $user->hasRole($role->value));
@endphp

<header class="app-header">
    {{-- Меню — только на узком экране: с lg боковая панель всегда на месте. --}}
    <button
        type="button"
        @click="openMobile()"
        class="app-menu-button btn-ghost btn-icon -ml-1 lg:hidden"
        :aria-expanded="mobileOpen"
        aria-controls="app-sidebar"
        aria-label="Открыть меню"
    >
        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M4 7h16M4 12h16M4 17h16"/></svg>
    </button>

    <x-brand-lockup :href="route($workspaceRole?->routeName() ?? 'dashboard')" size="sm" class="app-header-brand" />

    {{-- Быстрый переход по разделам, доступным вашей роли. Это не поиск по данным:
         данные ищутся в чате. Пункты читаются из боковой панели. --}}
    <div
        x-data="navSearch"
        @keydown.window.prevent.ctrl.k="focus()"
        @click.outside="close()"
        class="header-search"
    >
        <svg class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-graphite-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-4.35-4.35M17 10.5a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0Z"/></svg>
        <input
            x-ref="input"
            x-model="query"
            type="search"
            role="combobox"
            aria-label="Быстрый переход по разделам"
            aria-autocomplete="list"
            :aria-expanded="open"
            aria-controls="nav-search-results"
            autocomplete="off"
            placeholder="Найти раздел…"
            class="header-search-input"
            @focus="open = true"
            @input="open = true; index = 0"
            @keydown.arrow-down.prevent="move(1)"
            @keydown.arrow-up.prevent="move(-1)"
            @keydown.enter.prevent="go()"
            @keydown.escape="close(); $refs.input.blur()"
        >
        <kbd class="kbd pointer-events-none absolute right-3 top-1/2 hidden -translate-y-1/2 sm:inline-flex" aria-hidden="true">Ctrl K</kbd>

        <div
            x-cloak
            x-show="open"
            x-transition:enter="transition ease-swift duration-150"
            x-transition:enter-start="opacity-0 -translate-y-1"
            id="nav-search-results"
            role="listbox"
            class="menu-panel absolute left-0 right-0 top-full z-50 mt-2"
        >
            <template x-for="(item, i) in results" :key="item.href">
                <a
                    :href="item.href"
                    role="option"
                    :aria-selected="i === index"
                    @mouseenter="index = i"
                    class="menu-item"
                    :class="i === index && 'bg-brand-100 text-brand-800'"
                    x-text="item.label"
                ></a>
            </template>
            <p x-show="results.length === 0" class="px-2.5 py-2 text-sm text-graphite-600">Такого раздела нет</p>
        </div>
    </div>

    <div class="ml-auto flex items-center gap-3">
        <x-page.alerts-bell :count="$alertsUnreadCount ?? 0" />

        <span class="hidden items-center gap-2 rounded-full bg-brand-100 px-2.5 py-1 text-xs font-semibold text-brand-800 xl:inline-flex">
            <span class="status-dot"></span> Защищено
        </span>

        {{-- Профиль и выход — в одном меню: две отдельные кнопки отнимают
             внимание у навигации. --}}
        <div x-data="{ menu: false }" @click.outside="menu = false" @keydown.escape.window="menu = false" class="relative">
            <button
                type="button"
                @click="menu = !menu"
                :aria-expanded="menu"
                aria-haspopup="menu"
                class="flex items-center gap-2.5 rounded-control py-1.5 pl-1.5 pr-2 text-sm font-semibold text-graphite-700 transition-colors duration-150 hover:bg-graphite-100"
            >
                <span class="grid h-8 w-8 flex-none place-items-center rounded-full bg-brand-100 text-sm font-bold text-brand-800">
                    {{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}
                </span>
                <span class="hidden min-w-0 text-left leading-tight sm:block">
                    <span class="block max-w-[10rem] truncate text-sm font-semibold text-graphite-900">{{ $user->name }}</span>
                    <span class="block max-w-[10rem] truncate text-xs font-medium text-graphite-600">{{ $workspaceRole?->label() ?? 'Пользователь' }}</span>
                </span>
                <svg class="h-4 w-4 flex-none text-graphite-500 transition-transform duration-150" :class="menu && 'rotate-180'" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.17l3.71-3.94a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" />
                </svg>
            </button>

            <div
                x-cloak
                x-show="menu"
                x-transition:enter="transition ease-swift duration-150"
                x-transition:enter-start="opacity-0 -translate-y-1"
                x-transition:leave="transition ease-swift duration-100"
                x-transition:leave-end="opacity-0"
                class="menu-panel absolute right-0 mt-2 w-60"
                role="menu"
            >
                <div class="px-2.5 py-2">
                    <p class="truncate text-sm font-semibold text-graphite-900">{{ $user->name }}</p>
                    <p class="truncate text-xs text-graphite-600">{{ $user->email }}</p>
                </div>
                <div class="divider my-1"></div>
                <a href="{{ route('profile.edit') }}" class="menu-item" role="menuitem">Профиль</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="menu-item menu-item-danger" role="menuitem">Выйти</button>
                </form>
            </div>
        </div>
    </div>
</header>

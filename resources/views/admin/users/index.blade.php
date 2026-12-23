<x-app-layout>
    {{-- Список пользователей (admin). Данные: $users — страница пагинатора с отделом и ролями. --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Управление"
            title="Все пользователи"
            description="Учётные записи системы: создавайте, редактируйте и удаляйте пользователей, назначайте роли и отделы."
        >
            <a href="{{ route('admin.dashboard') }}" class="btn-secondary">
                <x-page.icon name="grid" class="h-4 w-4" /> Обзор
            </a>
            <a href="{{ route('admin.users.create') }}" class="btn-primary">
                <x-page.icon name="plus" class="h-4 w-4" /> Новый пользователь
            </a>
        </x-page.header>
    </x-slot>

    <div class="space-y-5">
        @if (session('status'))
            <x-page.alert type="success">{{ session('status') }}</x-page.alert>
        @endif

        @if ($errors->any())
            <x-page.alert type="error">
                <ul class="space-y-0.5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-page.alert>
        @endif

        <section class="table-wrap">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-3.5">
                <p class="text-sm text-graphite-600">Всего пользователей: <span class="font-bold tabular-nums text-graphite-950">{{ $users->total() }}</span></p>
            </div>

            <div class="table-scroll">
                <table class="table max-sm:block">
                    <thead class="max-sm:hidden">
                        <tr>
                            <th class="hidden lg:table-cell">№</th>
                            <th class="hidden xl:table-cell">Уникальный номер</th>
                            <th>Пользователь</th>
                            <th>Роль</th>
                            <th class="hidden md:table-cell">Отдел</th>
                            <th class="hidden lg:table-cell">Дата регистрации</th>
                            <th class="relative text-right"><span class="sr-only">Действия</span></th>
                        </tr>
                    </thead>
                    <tbody class="max-sm:block">
                        @forelse ($users as $user)
                            <tr class="max-sm:grid max-sm:grid-cols-[minmax(0,1fr)_auto] max-sm:items-center max-sm:gap-x-2 max-sm:gap-y-2 max-sm:border-b max-sm:border-line max-sm:px-4 max-sm:py-3">
                                <td class="hidden tabular-nums text-graphite-600 lg:table-cell">#{{ $user->id }}</td>
                                <td class="hidden xl:table-cell">
                                    <span class="inline-flex rounded-md bg-graphite-100 px-2 py-0.5 font-mono text-xs font-semibold text-graphite-700">{{ $user->unique_id ?? '—' }}</span>
                                </td>
                                <td class="max-sm:!border-0 max-sm:!p-0">
                                    <div class="flex min-w-0 items-center gap-3">
                                        <x-page.avatar :name="$user->name" />
                                        <div class="min-w-0">
                                            <p class="truncate font-semibold text-graphite-950">
                                                {{ $user->name }}
                                                @if ($user->is(auth()->user()))
                                                    <span class="badge-brand ml-1 align-middle">Это вы</span>
                                                @endif
                                            </p>
                                            <p class="truncate text-xs text-graphite-600">{{ $user->email }}</p>
                                            <p class="mt-0.5 truncate text-xs text-graphite-600 md:hidden">{{ $user->department?->name ?? 'Без отдела' }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="max-sm:col-start-1 max-sm:row-start-2 max-sm:!border-0 max-sm:!p-0"><x-page.role-badge :role="$user->getRoleNames()->first()" /></td>
                                <td class="hidden text-graphite-700 md:table-cell">{{ $user->department?->name ?? '—' }}</td>
                                <td class="hidden whitespace-nowrap tabular-nums text-graphite-600 lg:table-cell">{{ $user->created_at?->companyTime()->format('d.m.Y H:i') ?? '—' }}</td>
                                <td class="max-sm:col-start-2 max-sm:row-start-1 max-sm:!border-0 max-sm:!p-0">
                                    <div class="flex items-center justify-end gap-0.5">
                                        <a href="{{ route('admin.users.show', $user) }}" class="grid h-9 w-9 place-items-center rounded-control text-graphite-600 transition-colors hover:bg-brand-50 hover:text-brand-700" title="Просмотр" aria-label="Просмотр: {{ $user->name }}">
                                            <x-page.icon name="eye" />
                                        </a>
                                        <a href="{{ route('admin.users.edit', $user) }}" class="grid h-9 w-9 place-items-center rounded-control text-graphite-600 transition-colors hover:bg-brand-50 hover:text-brand-700" title="Изменить" aria-label="Изменить: {{ $user->name }}">
                                            <x-page.icon name="pencil" />
                                        </a>
                                        <form id="delete-user-{{ $user->id }}" method="POST" action="{{ route('admin.users.destroy', $user) }}" class="inline">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="grid h-9 w-9 place-items-center rounded-control text-graphite-600 transition-colors hover:bg-rose-50 hover:text-rose-700" title="Удалить" aria-label="Удалить: {{ $user->name }}"
                                                x-on:click.prevent="$dispatch('delete-user-target', { name: @js($user->name), formId: 'delete-user-{{ $user->id }}' }); $dispatch('open-modal', 'delete-user')">
                                                <x-page.icon name="trash" />
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="!p-0">
                                    <x-page.empty class="rounded-none border-0" icon="users" title="Пользователей пока нет" text="Создайте первую учётную запись.">
                                        <a href="{{ route('admin.users.create') }}" class="btn-primary">Новый пользователь</a>
                                    </x-page.empty>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($users->hasPages())
                <div class="border-t border-line px-5 py-4">
                    <x-page.pagination :paginator="$users" />
                </div>
            @endif
        </section>
    </div>

    <x-page.delete-user-modal />
</x-app-layout>

<x-app-layout>
    {{--
        Роли и права (admin). Данные: $roles (модели ролей), $groups (каталог прав по группам), $granted (роль => права),
        $users (роль => число пользователей), $withoutCategories (роль => сколько без закреплённых категорий).
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Управление"
            title="Роли и права"
            description="Что может каждая роль: включайте и выключайте возможности. Изменения действуют сразу для всех пользователей роли."
        >
            <a href="{{ route('admin.users.index') }}" class="btn-secondary">
                <x-page.icon name="users" class="h-4 w-4" /> Пользователи
            </a>
        </x-page.header>
    </x-slot>

    @php
        $adminName = \App\Enums\WorkspaceRole::Admin->value;
    @endphp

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

        @if ($staleCategories !== [])
            <x-page.alert type="warning">
                Выбраны категории, которых в витрине больше нет: {{ implode(', ', array_slice($staleCategories, 0, 10)) }}{{ count($staleCategories) > 10 ? ' и ещё '.(count($staleCategories) - 10) : '' }}.
                Откройте выбор категорий права или карточку пользователя и замените их.
            </x-page.alert>
        @endif

        @foreach ($withoutCategories as $roleName => $count)
            @if ($count > 0)
                <x-page.alert type="warning">
                    У роли «{{ \App\Enums\WorkspaceRole::from($roleName)->label() }}» данные ограничены закреплёнными категориями.
                    Пользователей этой роли без закреплённых категорий: {{ $count }}. Они не увидят никаких данных, пока вы не закрепите категории в их карточке.
                </x-page.alert>
            @endif
        @endforeach

        <form method="POST" action="{{ route('admin.roles.update') }}" class="card">
            @csrf
            @method('PUT')

            <div class="table-scroll">
                <table class="table perm-matrix">
                    <thead>
                        <tr>
                            <th class="perm-feature">Возможность</th>
                            @foreach ($roles as $role)
                                <th class="perm-role">
                                    <x-page.role-badge :role="$role->name" />
                                    <span class="perm-role-count">пользователей: {{ $users[$role->name] ?? 0 }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($groups as $groupName => $permissions)
                            <tr>
                                <th colspan="{{ $roles->count() + 1 }}" class="perm-group">{{ $groupName }}</th>
                            </tr>
                            @foreach ($permissions as $permission => [$label, $description])
                                <tr>
                                    <td>
                                        @if (in_array($permission, $scopable, true))
                                            @php
                                                $limited = array_sum($categoryCounts[$permission] ?? []) > 0;
                                            @endphp
                                            <a href="{{ route('admin.roles.categories', $permission) }}" class="perm-label perm-link" title="Выбрать, на какие категории действует право">{{ $label }}</a>
                                            <p class="perm-description">{{ $description }}</p>
                                            <a href="{{ route('admin.roles.categories', $permission) }}" class="perm-categories {{ $limited ? 'is-limited' : '' }}">
                                                {{ $limited ? 'Ограничено категориями: '.count($categoryCounts[$permission]).' '.(count($categoryCounts[$permission]) === 1 ? 'роль' : 'ролей') : 'Все категории' }} · настроить
                                            </a>
                                        @else
                                            <p class="perm-label">{{ $label }}</p>
                                            <p class="perm-description">{{ $description }}</p>
                                        @endif
                                    </td>
                                    @foreach ($roles as $role)
                                        @php
                                            $isAdminRole = $role->name === $adminName;
                                            $checked = $isAdminRole || in_array($permission, old('permissions.'.$role->name, $granted[$role->name] ?? []), true);
                                        @endphp
                                        <td class="perm-cell">
                                            @if ($isAdminRole)
                                                <input type="checkbox" checked disabled class="perm-check" title="У администратора всегда включено" aria-label="{{ $label }}: у администратора всегда включено">
                                            @else
                                                <input
                                                    type="checkbox"
                                                    name="permissions[{{ $role->name }}][]"
                                                    value="{{ $permission }}"
                                                    @checked($checked)
                                                    class="perm-check"
                                                    aria-label="{{ $label }}: {{ \App\Enums\WorkspaceRole::from($role->name)->label() }}"
                                                >
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="card-footer !justify-between">
                <p class="field-hint !mt-0">Администратор всегда имеет все права: их нельзя отключить, чтобы не потерять доступ к этой странице.</p>
                <button type="submit" class="btn-primary">
                    <x-page.icon name="check" class="h-4 w-4" /> Сохранить права
                </button>
            </div>
        </form>

        <section class="card p-5 sm:p-6">
            <h2 class="card-title">Вернуть права по умолчанию</h2>
            <p class="field-hint !mt-1">Сбрасывает одну роль к исходному набору. Несохранённые изменения в таблице выше при этом теряются.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                @foreach ($roles as $role)
                    @if ($role->name !== $adminName)
                        <form method="POST" action="{{ route('admin.roles.reset', $role->name) }}" onsubmit="return confirm('Вернуть роли «{{ \App\Enums\WorkspaceRole::from($role->name)->label() }}» права по умолчанию?');">
                            @csrf
                            <button type="submit" class="btn-secondary">{{ \App\Enums\WorkspaceRole::from($role->name)->label() }}</button>
                        </form>
                    @endif
                @endforeach
            </div>
        </section>
    </div>
</x-app-layout>

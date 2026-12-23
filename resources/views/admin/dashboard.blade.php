<x-app-layout>
    {{--
        Администрирование (admin). Данные: $stats (users, departments, requests_today, requests_total),
        $users (последние 8), $departments (с users_count), $requests (последние 10 записей журнала чата).
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Центр управления"
            title="Администрирование системы"
            description="Пользователи, отделы, обращения к данным 1С и состояние рабочего пространства."
        >
            <a href="{{ route('chat') }}" class="btn-secondary">
                <x-page.icon name="chat" class="h-4 w-4" /> Открыть чат
            </a>
            <a href="{{ route('admin.users.index') }}" class="btn-primary">
                <x-page.icon name="users" class="h-4 w-4" /> Управлять доступом
            </a>
        </x-page.header>
    </x-slot>

    <div class="space-y-6">
        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Показатели системы">
            <x-page.stat label="Пользователи" :value="number_format($stats['users'], 0, ',', ' ')" hint="Все учётные записи" icon="users" />
            <x-page.stat label="Отделы" :value="number_format($stats['departments'], 0, ',', ' ')" hint="Синхронизированы из 1С" icon="building" />
            <x-page.stat label="Запросы сегодня" :value="number_format($stats['requests_today'], 0, ',', ' ')" hint="Аудит чата за день" icon="chat" />
            <x-page.stat label="Всего обращений" :value="number_format($stats['requests_total'], 0, ',', ' ')" hint="Полный журнал системы" icon="database" />
        </section>

        <div class="grid gap-6 xl:grid-cols-5">
            <x-page.section class="xl:col-span-3" eyebrow="Доступ" title="Пользователи и роли" flush>
                <x-slot name="actions">
                    <a href="{{ route('admin.users.create') }}" class="btn-soft btn-sm"><x-page.icon name="plus" class="h-3.5 w-3.5" /> Новый</a>
                    <a href="{{ route('admin.users.index') }}" class="link text-sm">Все пользователи</a>
                </x-slot>

                @if ($users->isEmpty())
                    <div class="px-5 pb-5 sm:px-6 sm:pb-6">
                        <x-page.empty icon="users" title="Пользователей пока нет" text="Создайте первую учётную запись.">
                            <a href="{{ route('admin.users.create') }}" class="btn-primary">Новый пользователь</a>
                        </x-page.empty>
                    </div>
                @else
                    <ul class="divide-y divide-line border-t border-line">
                        @foreach ($users as $user)
                            <li>
                                <a href="{{ route('admin.users.show', $user) }}" class="flex items-center gap-3 px-5 py-3 transition-colors duration-150 hover:bg-brand-50/70 sm:px-6">
                                    <x-page.avatar :name="$user->name" />
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-semibold text-graphite-950">{{ $user->name }}</p>
                                        <p class="truncate text-xs text-graphite-600">{{ $user->email }}</p>
                                    </div>
                                    <div class="hidden flex-none flex-col items-end gap-1 sm:flex">
                                        <x-page.role-badge :role="$user->getRoleNames()->first()" />
                                        <span class="text-xs text-graphite-600">{{ $user->department?->name ?? 'Все отделы' }}</span>
                                    </div>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-page.section>

            <x-page.section class="xl:col-span-2" eyebrow="Отделы" title="Охват данных 1С" flush>
                @if ($departments->isEmpty())
                    <div class="px-5 pb-5 sm:px-6 sm:pb-6">
                        <x-page.empty icon="building" title="Отделов пока нет" text="Сначала выполните синхронизацию отделов из 1С." />
                    </div>
                @else
                    <ul class="divide-y divide-line border-t border-line">
                        @foreach ($departments as $department)
                            <li class="flex items-center justify-between gap-3 px-5 py-3 sm:px-6">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-graphite-900">{{ $department->name }}</p>
                                    <p class="mt-0.5 truncate font-mono text-xs text-graphite-600">{{ $department->external_1c_id }}</p>
                                </div>
                                <span class="badge-brand flex-none tabular-nums" title="Пользователей в отделе">{{ $department->users_count }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-page.section>
        </div>

        <x-page.section eyebrow="Аудит" title="Последние обращения к данным" flush>
            <x-slot name="actions">
                <span class="badge-success"><span class="status-dot !ring-0"></span> Записывается автоматически</span>
            </x-slot>

            @if ($requests->isEmpty())
                <div class="px-5 pb-5 sm:px-6 sm:pb-6">
                    <x-page.empty icon="book" title="Журнал обращений пока пуст" text="Первые запросы появятся здесь после работы с чатом." />
                </div>
            @else
                <div class="table-scroll border-t border-line">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Вопрос</th>
                                <th class="hidden md:table-cell">Пользователь</th>
                                <th class="hidden lg:table-cell">Отдел</th>
                                <th>Сущность</th>
                                <th class="text-right">Время</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($requests as $entry)
                                <tr>
                                    <td class="max-w-[22rem]">
                                        <p class="truncate font-medium text-graphite-950" title="{{ $entry->question }}">{{ $entry->question }}</p>
                                        <p class="truncate text-xs text-graphite-600 md:hidden">{{ $entry->user?->email }}</p>
                                    </td>
                                    <td class="hidden text-graphite-700 md:table-cell">{{ $entry->user?->email }}</td>
                                    <td class="hidden text-graphite-700 lg:table-cell">{{ $entry->department?->name }}</td>
                                    <td><span class="badge-brand">{{ $entry->entity }}</span></td>
                                    <td class="whitespace-nowrap text-right tabular-nums text-graphite-600">
                                        <time datetime="{{ $entry->created_at->toDateTimeString() }}">{{ $entry->created_at->companyTime()->format('d.m.Y H:i') }}</time>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-page.section>
    </div>
</x-app-layout>

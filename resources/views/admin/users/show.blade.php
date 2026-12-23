<x-app-layout>
    {{-- Профиль пользователя (admin). Данные: $user с отделом и ролями. --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Профиль"
            :title="$user->name"
            description="Детальная информация о пользователе и его роли в системе."
        >
            <a href="{{ route('admin.users.index') }}" class="btn-secondary">
                <x-page.icon name="arrow-left" class="h-4 w-4" /> Все пользователи
            </a>
            <a href="{{ route('admin.users.edit', $user) }}" class="btn-primary">
                <x-page.icon name="pencil" class="h-4 w-4" /> Редактировать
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

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <section class="card lg:col-span-2">
                <div class="flex flex-wrap items-center gap-4 border-b border-line px-5 py-5 sm:px-6">
                    <x-page.avatar :name="$user->name" size="lg" />
                    <div class="min-w-0 flex-1 basis-40">
                        <h2 class="truncate text-lg font-bold text-graphite-950">{{ $user->name }}</h2>
                        <p class="truncate text-sm text-graphite-600">{{ $user->email }}</p>
                    </div>
                    <x-page.role-badge class="ml-auto" :role="$user->getRoleNames()->first()" />
                </div>

                <h2 class="sr-only">Информация об учётной записи</h2>
                <dl class="divide-y divide-line">
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Номер в системе</dt>
                        <dd class="text-sm text-graphite-900 sm:col-span-2">#{{ $user->id }}</dd>
                    </div>
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Уникальный ID</dt>
                        <dd class="text-sm text-graphite-900 sm:col-span-2">
                            <span class="inline-flex rounded-md bg-graphite-100 px-2 py-0.5 font-mono text-xs font-semibold text-graphite-700">{{ $user->unique_id ?? '—' }}</span>
                        </dd>
                    </div>
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Имя</dt>
                        <dd class="text-sm text-graphite-900 sm:col-span-2">{{ $user->name }}</dd>
                    </div>
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Почта</dt>
                        <dd class="min-w-0 break-words text-sm text-graphite-900 sm:col-span-2">
                            <a href="mailto:{{ $user->email }}" class="link">{{ $user->email }}</a>
                        </dd>
                    </div>
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Роль</dt>
                        <dd class="text-sm sm:col-span-2"><x-page.role-badge :role="$user->getRoleNames()->first()" /></dd>
                    </div>
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Отдел</dt>
                        <dd class="text-sm text-graphite-900 sm:col-span-2">{{ $user->department?->name ?? 'Не привязан' }}</dd>
                    </div>
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Данные</dt>
                        <dd class="text-sm text-graphite-900 sm:col-span-2">
                            @php($scoped = \App\Services\Authorization\CategoryScope::forUser($user))
                            @if (! \App\Services\SqlChat\ViewAccess::hasAnyData($user))
                                Разделы с данными (продажи, остатки, номенклатура) для роли выключены
                            @elseif ($scoped === null)
                                Все категории
                            @elseif ($scoped === [])
                                <span class="font-semibold text-red-700">Категории не закреплены — данных пользователь не видит</span>
                            @else
                                {{ implode(', ', $scoped) }}
                            @endif
                            @if (($missingCategories ?? []) !== [])
                                <p class="mt-1 font-semibold text-red-700">Нет в витрине: {{ implode(', ', $missingCategories) }}</p>
                            @endif
                        </dd>
                    </div>
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Дата регистрации</dt>
                        <dd class="text-sm text-graphite-900 sm:col-span-2">{{ $user->created_at?->companyTime()->format('d.m.Y в H:i') ?? '—' }}</dd>
                    </div>
                    <div class="grid gap-1 px-5 py-3.5 sm:grid-cols-3 sm:gap-4 sm:px-6">
                        <dt class="text-sm font-semibold text-graphite-600">Почта подтверждена</dt>
                        <dd class="text-sm sm:col-span-2">
                            @if ($user->email_verified_at)
                                <span class="badge-success">
                                    <x-page.icon name="check-circle" class="h-3.5 w-3.5" />
                                    Подтверждён {{ $user->email_verified_at->companyTime()->format('d.m.Y в H:i') }}
                                </span>
                            @else
                                <span class="badge-warning">Не подтверждён</span>
                            @endif
                        </dd>
                    </div>
                </dl>
            </section>

            <aside class="space-y-6">
                <section class="card p-5 sm:p-6">
                    <h2 class="card-title">Действия</h2>
                    <div class="mt-4 space-y-2.5">
                        <a href="{{ route('admin.users.edit', $user) }}" class="btn-secondary w-full !justify-start">
                            <x-page.icon name="pencil" class="h-4 w-4" /> Редактировать пользователя
                        </a>
                        <form id="delete-user-{{ $user->id }}" method="POST" action="{{ route('admin.users.destroy', $user) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-secondary w-full !justify-start !text-rose-700 hover:!bg-rose-50"
                                x-on:click.prevent="$dispatch('delete-user-target', { name: @js($user->name), formId: 'delete-user-{{ $user->id }}' }); $dispatch('open-modal', 'delete-user')">
                                <x-page.icon name="trash" class="h-4 w-4" /> Удалить пользователя
                            </button>
                        </form>
                    </div>
                </section>

                @if ($user->telegram_id)
                    <section class="card p-5 sm:p-6">
                        <h2 class="card-title">Telegram</h2>
                        <p class="mt-2 text-sm text-graphite-600">ID: {{ $user->telegram_id }}</p>
                    </section>
                @endif
            </aside>
        </div>
    </div>

    <x-page.delete-user-modal />
</x-app-layout>

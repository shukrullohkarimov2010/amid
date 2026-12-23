<x-app-layout>
    {{-- Правка пользователя (admin). Данные: $user, $roles (WorkspaceRole), $departments. --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Управление"
            :title="'Редактировать: '.$user->name"
            description="Измените данные учётной записи, роль или отдел."
        >
            <a href="{{ route('admin.users.index') }}" class="btn-secondary">Все пользователи</a>
            <a href="{{ route('admin.users.show', $user) }}" class="btn-secondary">
                <x-page.icon name="arrow-left" class="h-4 w-4" /> Назад к профилю
            </a>
        </x-page.header>
    </x-slot>

    <div class="space-y-5">
        @if ($errors->any())
            <x-page.alert type="error">
                <ul class="space-y-0.5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-page.alert>
        @endif

        <div class="grid gap-6 lg:grid-cols-3">
            <div class="lg:col-span-2">
                <x-page.user-form :missing-categories="$missingCategories" :user="$user" :roles="$roles" :departments="$departments" />
            </div>
            <div>
                <x-page.role-guide />
            </div>
        </div>
    </div>
</x-app-layout>

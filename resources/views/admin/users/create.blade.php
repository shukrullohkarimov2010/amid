<x-app-layout>
    {{-- Создание пользователя (admin). Данные: $roles (WorkspaceRole), $departments. --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Управление"
            title="Новый пользователь"
            description="Создайте учётную запись с нужной ролью и доступом к отделам."
        >
            <a href="{{ route('admin.users.index') }}" class="btn-secondary">
                <x-page.icon name="arrow-left" class="h-4 w-4" /> Назад к списку
            </a>
        </x-page.header>
    </x-slot>

    <div class="space-y-5">
        @if ($errors->any())
            <x-page.alert type="error">Не удалось создать пользователя. Проверьте выделенные поля.</x-page.alert>
        @endif

        <div class="grid gap-6 lg:grid-cols-3">
            <div class="lg:col-span-2">
                <x-page.user-form :roles="$roles" :departments="$departments" />
            </div>
            <div>
                <x-page.role-guide />
            </div>
        </div>
    </div>
</x-app-layout>

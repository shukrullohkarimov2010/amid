<x-app-layout>
    <x-slot name="header">
        <div class="page-header">
            <div>
                <p class="eyebrow">Учётная запись</p>
                <h1 class="page-title">Профиль</h1>
                <p class="page-subtitle mt-2">Личные данные, пароль и управление аккаунтом.</p>
            </div>
        </div>
    </x-slot>

    <div class="mx-auto max-w-4xl space-y-6">
        <section class="card animate-fade-up p-5 sm:p-8">
            @include('profile.partials.update-profile-information-form')
        </section>

        <section class="card animate-fade-up p-5 sm:p-8">
            @include('profile.partials.update-password-form')
        </section>

        <section class="card animate-fade-up border-rose-200/70 p-5 sm:p-8">
            @include('profile.partials.delete-user-form')
        </section>
    </div>
</x-app-layout>

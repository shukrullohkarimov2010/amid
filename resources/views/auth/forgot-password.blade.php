<x-guest-layout>
    <div class="mb-8">
        <p class="eyebrow">Восстановление доступа</p>
        <h1 class="page-title">Забыли пароль?</h1>
        <p class="mt-3 text-sm leading-6 text-graphite-600">Укажите рабочую почту — мы отправим ссылку, по которой можно задать новый пароль.</p>
    </div>

    <x-auth-session-status class="mb-5" :status="session('status')" />

    <form method="POST" action="{{ route('password.email') }}" class="space-y-5">
        @csrf

        <div>
            <x-input-label for="email" value="Рабочая почта" />
            <x-text-input id="email" class="block w-full" type="email" name="email" :value="old('email')" required autofocus placeholder="name@company.com" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <x-primary-button class="w-full">Отправить ссылку для сброса</x-primary-button>
    </form>

    <p class="mt-8 text-center text-sm text-graphite-600">Вспомнили пароль? <a class="link" href="{{ route('login') }}">Войти</a></p>
</x-guest-layout>

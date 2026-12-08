<x-guest-layout>
    <div class="mb-8">
        <p class="eyebrow">Защищённая область</p>
        <h1 class="page-title">Подтвердите пароль</h1>
        <p class="mt-3 text-sm leading-6 text-graphite-600">Это защищённая часть приложения. Чтобы продолжить, введите пароль ещё раз.</p>
    </div>

    <form method="POST" action="{{ route('password.confirm') }}" class="space-y-5">
        @csrf

        <div>
            <x-input-label for="password" value="Пароль" />
            <x-text-input id="password" class="block w-full" type="password" name="password" required autocomplete="current-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <x-primary-button class="w-full">Подтвердить</x-primary-button>
    </form>
</x-guest-layout>

<x-guest-layout>
    <div class="mb-8">
        <p class="eyebrow">С возвращением</p>
        <h1 class="page-title">Войдите в аккаунт</h1>
        <p class="mt-3 text-sm leading-6 text-graphite-600">Продолжите работу с вашим защищённым пространством.</p>
    </div>

    <x-auth-session-status class="mb-5 rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-800" :status="session('status')" />

    <form method="POST" action="{{ route('login') }}" class="space-y-5">
        @csrf
        <div>
            <label class="field-label" for="email">Рабочая почта</label>
            <input id="email" class="field-control" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username" placeholder="name@company.com">
            <x-input-error :messages="$errors->get('email')" class="mt-2 text-sm text-rose-700" />
        </div>
        <div>
            <div class="flex items-center justify-between"><label class="field-label" for="password">Пароль</label>@if (Route::has('password.request'))<a class="mb-2 text-sm font-semibold text-brand-700 hover:text-brand-800" href="{{ route('password.request') }}">Забыли пароль?</a>@endif</div>
            <input id="password" class="field-control" type="password" name="password" required autocomplete="current-password" placeholder="Введите пароль">
            <x-input-error :messages="$errors->get('password')" class="mt-2 text-sm text-rose-700" />
        </div>
        <label class="flex items-center gap-2 text-sm text-graphite-600"><input id="remember_me" type="checkbox" class="rounded border-graphite-300 text-brand-700 focus:ring-brand-500" name="remember"> Запомнить меня</label>
        <button class="button-primary w-full" type="submit">Войти в пространство <span aria-hidden="true">→</span></button>
    </form>
    <p class="mt-8 text-center text-sm text-graphite-600">Нет аккаунта? <a class="font-semibold text-brand-700 hover:text-brand-800" href="{{ route('register') }}">Создать аккаунт</a></p>
</x-guest-layout>

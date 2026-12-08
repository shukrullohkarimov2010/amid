<x-guest-layout>
    <div class="mb-8">
        <p class="eyebrow">Почти готово</p>
        <h1 class="page-title">Подтвердите почту</h1>
        <p class="mt-3 text-sm leading-6 text-graphite-600">Спасибо за регистрацию! Перейдите по ссылке из письма, которое мы только что отправили. Если письма нет — отправим ещё одно.</p>
    </div>

    @if (session('status') == 'verification-link-sent')
        <div class="alert-success mb-5" role="status">
            Новая ссылка для подтверждения отправлена на адрес, указанный при регистрации.
        </div>
    @endif

    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <x-primary-button>Отправить письмо повторно</x-primary-button>
        </form>

        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="btn-ghost">Выйти</button>
        </form>
    </div>
</x-guest-layout>

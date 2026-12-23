<section class="grid gap-6 lg:grid-cols-[minmax(0,16rem)_minmax(0,1fr)] lg:gap-10">
    <header>
        <h2 class="card-title">Данные профиля</h2>
        <p class="mt-1.5 text-sm leading-6 text-graphite-600">
            Имя и адрес электронной почты, под которыми вы работаете в системе.
        </p>
    </header>

    <div>
        <form id="send-verification" method="post" action="{{ route('verification.send') }}">
            @csrf
        </form>

        <form method="post" action="{{ route('profile.update') }}" class="space-y-5">
            @csrf
            @method('patch')

            <div>
                <x-input-label for="name" value="Имя" />
                <x-text-input id="name" name="name" type="text" class="block w-full" :value="old('name', $user->name)" required autofocus autocomplete="name" />
                <x-input-error class="mt-2" :messages="$errors->get('name')" />
            </div>

            <div>
                <x-input-label for="email" value="Почта" />
                <x-text-input id="email" name="email" type="email" class="block w-full" :value="old('email', $user->email)" required autocomplete="username" />
                <x-input-error class="mt-2" :messages="$errors->get('email')" />

                @if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail())
                    <div class="alert-warning mt-3">
                        <div>
                            <p>Адрес почты не подтверждён.</p>
                            <button form="send-verification" class="link mt-1 rounded-md focus:outline-none">
                                Отправить письмо для подтверждения повторно
                            </button>
                        </div>
                    </div>

                    @if (session('status') === 'verification-link-sent')
                        <p class="field-success mt-2">Новая ссылка для подтверждения отправлена на ваш адрес.</p>
                    @endif
                @endif
            </div>

            <div class="flex items-center gap-4 pt-1">
                <x-primary-button>Сохранить</x-primary-button>

                @if (session('status') === 'profile-updated')
                    <p
                        x-data="{ show: true }"
                        x-show="show"
                        x-transition
                        x-init="setTimeout(() => show = false, 3000)"
                        class="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700"
                        role="status"
                    >
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5"/></svg>
                        Сохранено
                    </p>
                @endif
            </div>
        </form>
    </div>
</section>

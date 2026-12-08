<section class="grid gap-6 lg:grid-cols-[minmax(0,16rem)_minmax(0,1fr)] lg:gap-10">
    <header>
        <h2 class="card-title text-rose-800">Удаление аккаунта</h2>
        <p class="mt-1.5 text-sm leading-6 text-graphite-600">
            После удаления все данные учётной записи будут стёрты без возможности восстановления.
        </p>
    </header>

    <div>
        <p class="mb-4 text-sm leading-6 text-graphite-600">
            Прежде чем удалять аккаунт, сохраните всё, что хотите оставить: переписки и выгрузки.
        </p>

        <x-danger-button
            x-data=""
            x-on:click.prevent="$dispatch('open-modal', 'confirm-user-deletion')"
        >Удалить аккаунт</x-danger-button>
    </div>

    <x-modal name="confirm-user-deletion" :show="$errors->userDeletion->isNotEmpty()" focusable>
        <form method="post" action="{{ route('profile.destroy') }}" class="p-6 sm:p-7">
            @csrf
            @method('delete')

            <span class="grid h-11 w-11 place-items-center rounded-full bg-rose-50 text-rose-700" aria-hidden="true">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/></svg>
            </span>

            <h2 class="mt-4 text-lg font-bold text-graphite-950">Удалить аккаунт?</h2>

            <p class="mt-1.5 text-sm leading-6 text-graphite-600">
                Все данные учётной записи будут удалены навсегда. Введите пароль, чтобы подтвердить удаление.
            </p>

            <div class="mt-5">
                <x-input-label for="password" value="Пароль" class="sr-only" />

                <x-text-input
                    id="password"
                    name="password"
                    type="password"
                    class="block w-full sm:w-3/4"
                    placeholder="Пароль"
                />

                <x-input-error :messages="$errors->userDeletion->get('password')" class="mt-2" />
            </div>

            <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <x-secondary-button x-on:click="$dispatch('close')">
                    Отмена
                </x-secondary-button>

                <x-danger-button>
                    Удалить аккаунт
                </x-danger-button>
            </div>
        </form>
    </x-modal>
</section>

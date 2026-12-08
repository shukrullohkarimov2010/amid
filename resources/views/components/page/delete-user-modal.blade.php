{{--
    Подтверждение удаления пользователя вместо системного confirm().

    Окно одно на страницу. Строка пользователя запоминается событием
    delete-user-target (имя и id формы), а отправляет по-прежнему её собственная
    форма DELETE: маршрут, @csrf и @method остаются там же, где и были.
    Открывать окно: $dispatch('delete-user-target', {name, formId}); $dispatch('open-modal', 'delete-user').
--}}
<x-modal name="delete-user" max-width="md" focusable>
    <div class="p-6" x-data="{ name: '', formId: null }" x-on:delete-user-target.window="name = $event.detail.name; formId = $event.detail.formId">
        <div class="flex items-start gap-4">
            <span class="grid h-11 w-11 flex-none place-items-center rounded-full bg-rose-50 text-rose-700">
                <x-page.icon name="trash" class="h-5 w-5" />
            </span>
            <div class="min-w-0">
                <h2 class="card-title">Удалить пользователя?</h2>
                <p class="mt-2 text-sm leading-6 text-graphite-600">
                    Учётная запись <strong class="break-words font-semibold text-graphite-900" x-text="name"></strong>
                    будет удалена. Это действие нельзя отменить.
                </p>
            </div>
        </div>
        <div class="mt-6 flex flex-col-reverse gap-2.5 sm:flex-row sm:justify-end">
            <button type="button" class="btn-secondary" x-on:click="$dispatch('close-modal', 'delete-user')">Отмена</button>
            <button type="button" class="btn-danger" x-on:click="document.getElementById(formId)?.submit()">Удалить</button>
        </div>
    </div>
</x-modal>

{{--
    Область уведомлений. Подключена один раз в layouts.app.

    Вызов из любого скрипта страницы:
        window.toast('Сохранено');                    // успех
        window.toast('Не удалось отправить', 'error'); // success | error | warning | info
    Из PHP: ->with('toast', 'Текст')->with('toast_type', 'success').
--}}
<div class="toast-region" role="region" aria-label="Уведомления" x-data>
    <template x-for="item in $store.toasts.items" :key="item.id">
        <div class="toast" :data-type="item.type" :role="item.type === 'error' ? 'alert' : 'status'">
            <span class="toast-icon" aria-hidden="true">
                <svg x-show="item.type === 'success'" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5"/></svg>
                <svg x-show="item.type === 'error'" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/></svg>
                <svg x-show="item.type === 'warning'" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/></svg>
                <svg x-show="item.type === 'info'" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.04-.02a.75.75 0 0 1 1.07.85l-.7 2.84a.75.75 0 0 0 1.07.85l.04-.02M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.01"/></svg>
            </span>
            <p class="min-w-0 flex-1 break-words pt-1 text-sm font-medium leading-5 text-graphite-900" x-text="item.message"></p>
            <button type="button" class="btn-ghost btn-icon -my-1 flex-none" style="min-height:2rem;width:2rem" @click="$store.toasts.remove(item.id)" aria-label="Закрыть уведомление">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="m6 6 12 12M18 6 6 18"/></svg>
            </button>
        </div>
    </template>
</div>

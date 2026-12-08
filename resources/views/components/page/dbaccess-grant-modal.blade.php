{{--
    Окно «Выдать права на чтение». Работает только внутри dbaccess-grant-help (общая область Alpine dbaGrantHelp).
    Логин и пароль администратора СУБД используются один раз и нигде не сохраняются;
    действие подтверждается явным чекбоксом. Открывается событием open-modal с именем dba-grant.
--}}
<x-modal name="dba-grant" max-width="lg" focusable>
    <form class="p-6" x-on:submit.prevent="submitGrant()" autocomplete="off">
        <div class="flex items-start gap-4">
            <span class="grid h-11 w-11 flex-none place-items-center rounded-full bg-brand-100 text-brand-800">
                <x-page.icon name="key" class="h-5 w-5" />
            </span>
            <div class="min-w-0 flex-1">
                <h2 class="card-title">Выдать права на чтение</h2>
                <p class="mt-2 text-sm leading-6 text-graphite-600">Платформа выполнит от вашего имени ровно это. Это только чтение: записывать данные учётная запись не сможет.</p>
            </div>
        </div>

        <pre class="dba-code mt-4" aria-label="Команда, которая будет выполнена" x-text="statement"></pre>

        <div class="mt-5 grid gap-4 sm:grid-cols-2">
            <div>
                <label for="dba-grant-admin-username" class="label">Логин администратора СУБД</label>
                <input id="dba-grant-admin-username" type="text" class="input" x-model="adminUsername" autocomplete="off" autocapitalize="off" spellcheck="false" required>
            </div>
            <div>
                <label for="dba-grant-admin-password" class="label">Пароль администратора СУБД</label>
                <input id="dba-grant-admin-password" type="password" class="input" autocomplete="new-password" required>
            </div>
            <p class="field-hint !mt-0 sm:col-span-2">Логин и пароль используются один раз и нигде не сохраняются.</p>
            <div class="sm:col-span-2">
                <label for="dba-grant-account-host" class="label">Хост учётной записи <span class="font-normal text-graphite-600">(необязательно)</span></label>
                <input id="dba-grant-account-host" type="text" class="input dba-mono" x-model="accountHost" :placeholder="grant ? grant.account_host : ''" autocomplete="off" autocapitalize="off" spellcheck="false">
                <p class="field-hint">Часть имени учётной записи после «@». Оставьте пустым, чтобы использовать значение из команды выше.</p>
            </div>
        </div>

        <div class="dba-confirm mt-5">
            <label class="flex items-start gap-3 text-sm font-semibold text-graphite-900" for="dba-grant-confirm">
                <input id="dba-grant-confirm" type="checkbox" class="mt-0.5 h-4 w-4 flex-none rounded border-graphite-300 text-brand-600 focus:ring-brand-500" x-model="confirmed" required>
                <span>Я понимаю, что будет выполнено именно это</span>
            </label>
        </div>

        <div aria-live="polite" class="mt-4">
            <p class="dba-result dba-result-fail" x-show="error !== ''" x-text="error" role="alert"></p>
        </div>

        <div class="mt-6 flex flex-col-reverse gap-2.5 sm:flex-row sm:justify-end">
            <button type="button" class="btn-secondary" x-on:click="wipePassword(); $dispatch('close-modal', 'dba-grant')" :disabled="busy">Назад</button>
            <button type="submit" class="btn-primary" :disabled="busy" :class="{ 'btn-loading': busy }">
                <span x-text="busy ? 'Выдаём права…' : 'Выдать права'">Выдать права</span>
            </button>
        </div>
    </form>
</x-modal>

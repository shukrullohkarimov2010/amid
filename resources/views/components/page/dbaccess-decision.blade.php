@props(['request', 'currentConnection' => null, 'drivers' => [], 'connectionWarnings' => []])

{{--
    Панель решения администратора по ожидающему запросу.
    Разрешить: логин и пароль учётной записи ТОЛЬКО НА ЧТЕНИЕ, проверка без перезагрузки, подтверждения.
    Отклонить открывает окно dba-reject (его выводит dbaccess-reject-modal на странице).
    Имена полей: username, password, confirm_replace, accept_write_risk, comment.
--}}
@php
    $fromApprove = old('_dba_form') === 'approve';
    $control = fn (string $field): string => ($fromApprove && $errors->has($field)) ? 'input input-invalid' : 'input';
    $riskFromServer = $fromApprove && ($errors->has('accept_write_risk') || (bool) old('accept_write_risk'));
@endphp

<section
    class="card dba-decision"
    aria-labelledby="dba-decision-title"
    x-data="dbaDecision({ testUrl: @js(route('db-access.test', $request)), writeRisk: @js($riskFromServer), hasCurrent: @js($currentConnection !== null) })"
    x-on:dba-grant-done.window="check({ afterGrant: true })"
>
    <div class="flex items-start gap-3.5 px-5 pt-5 sm:px-6 sm:pt-6">
        <span class="stat-icon"><x-page.icon name="key" /></span>
        <div class="min-w-0">
            <p class="eyebrow">Решение администратора</p>
            <h2 id="dba-decision-title" class="card-title mt-1">Разрешить подключение</h2>
            <p class="mt-1 text-sm leading-6 text-graphite-600">Введите логин и пароль учётной записи <strong class="font-semibold text-graphite-800">только на чтение</strong>. Автору запроса пароль не показывается.</p>
        </div>
    </div>

    <form id="dba-approve-form" method="POST" action="{{ route('db-access.approve', $request) }}" @submit="submit()" class="px-5 pb-5 pt-5 sm:px-6 sm:pb-6">
        @csrf
        <input type="hidden" name="_dba_form" value="approve">

        <div class="grid gap-5 sm:grid-cols-2">
            <div>
                <label for="dba-username" class="label">Логин (только чтение)</label>
                <input id="dba-username" name="username" type="text" x-ref="username" @input="resetResult()" value="{{ $fromApprove ? old('username') : '' }}" class="{{ $control('username') }}" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="amid_reader" required @if ($fromApprove && $errors->has('username')) aria-invalid="true" @endif>
                @if ($fromApprove) @error('username') <p class="field-error">{{ $message }}</p> @enderror @endif
            </div>
            <div>
                <label for="dba-password" class="label">Пароль</label>
                <input id="dba-password" name="password" type="password" x-ref="password" @input="resetResult()" class="{{ $control('password') }}" autocomplete="new-password" required @if ($fromApprove && $errors->has('password')) aria-invalid="true" @endif>
                @if ($fromApprove) @error('password') <p class="field-error">{{ $message }}</p> @enderror @endif
            </div>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <button type="button" class="btn-secondary" @click="check()" :disabled="testing || busy" :class="{ 'btn-loading': testing }">
                <x-page.icon name="bolt" class="h-4 w-4" x-show="!testing" />
                <span x-text="testing ? 'Проверяем…' : 'Проверить'">Проверить</span>
            </button>
            <p class="text-xs text-graphite-600">Проверка ничего не меняет в базе и не сохраняет подключение.</p>
        </div>

        {{-- Результат проверки: зелёный или красный блок, объявляется скринридером. --}}
        <div aria-live="polite" aria-atomic="true" class="mt-4">
            <template x-if="result">
                <div class="dba-result" :class="result.ok ? 'dba-result-ok' : 'dba-result-fail'">
                    <div class="flex items-start gap-2.5">
                        <svg x-show="result.ok" class="mt-0.5 h-5 w-5 flex-none" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 12.5 11 14.5 15.5 10m5.5 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/></svg>
                        <svg x-show="!result.ok" class="mt-0.5 h-5 w-5 flex-none" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 8v5m0 3.5h.01M10.3 4.2 2.7 17.5A2 2 0 0 0 4.4 20.5h15.2a2 2 0 0 0 1.7-3L13.7 4.2a2 2 0 0 0-3.4 0Z"/></svg>
                        <div class="min-w-0 flex-1">
                            <p class="font-semibold" x-text="result.message"></p>
                            <div class="mt-2 flex flex-wrap gap-1.5" x-show="tableNames.length > 0">
                                <template x-for="name in tableNames" :key="name"><code class="dba-chip" x-text="name"></code></template>
                                <span class="self-center text-xs" x-show="hiddenTables > 0" x-text="'и ещё ' + hiddenTables"></span>
                            </div>
                        </div>
                    </div>
                    <ul class="dba-warnings" x-show="result.warnings.length > 0">
                        <template x-for="warning in result.warnings" :key="warning"><li x-text="warning"></li></template>
                    </ul>
                </div>
            </template>
        </div>

        <x-page.dbaccess-grant-help read-password-field="dba-password" :grant-url="\Illuminate\Support\Facades\Route::has('db-access.grant') ? route('db-access.grant', $request) : null" />

        <div class="mt-5 space-y-3">
            @if ($currentConnection)
                <div class="dba-confirm">
                    <label class="flex items-start gap-3 text-sm font-semibold text-graphite-900" for="dba-confirm-replace">
                        <input id="dba-confirm-replace" name="confirm_replace" type="checkbox" value="1" class="mt-0.5 h-4 w-4 flex-none rounded border-graphite-300 text-brand-600 focus:ring-brand-500" required @checked($fromApprove && old('confirm_replace'))>
                        <span>
                            Подтверждаю замену текущего подключения
                            <span class="dba-mono font-medium text-graphite-700">({{ $currentConnection['host'] ?? '—' }} / {{ $currentConnection['database'] ?? '—' }})</span>
                            <span class="mt-0.5 block text-xs font-normal text-graphite-600">Платформа будет подключаться к новой базе, текущее подключение перестанет использоваться.</span>
                        </span>
                    </label>
                    @if ($fromApprove) @error('confirm_replace') <p class="field-error">{{ $message }}</p> @enderror @endif
                </div>
            @endif

            <div class="dba-confirm dba-confirm-warn" x-show="writeRisk" x-cloak>
                @if ($riskFromServer && count($connectionWarnings) > 0)
                    <ul class="dba-warnings !mt-0 mb-3">
                        @foreach ($connectionWarnings as $warning)
                            <li>{{ $warning }}</li>
                        @endforeach
                    </ul>
                @endif
                <label class="flex items-start gap-3 text-sm font-semibold text-amber-900" for="dba-accept-risk">
                    <input id="dba-accept-risk" name="accept_write_risk" type="checkbox" value="1" x-model="riskAccepted" :required="writeRisk" class="mt-0.5 h-4 w-4 flex-none rounded border-amber-400 text-brand-600 focus:ring-brand-500">
                    <span>
                        У учётной записи есть права на запись — принимаю риск
                        <span class="mt-0.5 block text-xs font-normal text-amber-900/80">Платформа сама читает данные только в режиме чтения, но надёжнее выдать учётке лишь право SELECT.</span>
                    </span>
                </label>
                @if ($fromApprove) @error('accept_write_risk') <p class="field-error">{{ $message }}</p> @enderror @endif
            </div>

            <div>
                <label for="dba-comment" class="label">Комментарий автору <span class="font-normal text-graphite-600">(необязательно)</span></label>
                <textarea id="dba-comment" name="comment" rows="2" maxlength="1000" class="{{ $control('comment') }}" placeholder="Например: подключено только на чтение, загрузка данных — на странице «1С»">{{ $fromApprove ? old('comment') : '' }}</textarea>
                @if ($fromApprove) @error('comment') <p class="field-error">{{ $message }}</p> @enderror @endif
            </div>
        </div>

        <div class="mt-6 flex flex-col-reverse gap-2.5 sm:flex-row sm:items-center sm:justify-between">
            <button type="button" class="btn-secondary dba-btn-reject" x-on:click="$dispatch('open-modal', 'dba-reject')" :disabled="busy">
                <x-page.icon name="alert" class="h-4 w-4" /> Отклонить…
            </button>
            <button type="submit" class="btn-primary btn-lg" :disabled="busy || testing" :class="{ 'btn-loading': busy }">
                <x-page.icon name="check" class="h-4 w-4" x-show="!busy" />
                <span x-text="busy ? 'Отправляем…' : 'Разрешить и подключить'">Разрешить и подключить</span>
            </button>
        </div>
    </form>

    <div class="border-t border-line px-5 py-4 sm:px-6">
        <x-page.dbaccess-sql-hint :request="$request" />
    </div>
</section>

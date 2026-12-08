<x-app-layout>
    {{--
        Новый запрос на подключение базы. Данные: $drivers — массив «значение => подпись» (mysql, pgsql, sqlsrv).
        Пароля в форме нет: логин и пароль учётной записи только на чтение вводит администратор при согласовании.
        Имена полей: db_driver, host, port, database, purpose.
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Подключение базы"
            title="Новый запрос"
            description="Расскажите, к какой базе нужен доступ и зачем. Администратор проверит запрос и подключит базу."
        >
            <a href="{{ route('db-access.index') }}" class="btn-secondary">
                <x-page.icon name="arrow-left" class="h-4 w-4" /> Мои запросы
            </a>
        </x-page.header>
    </x-slot>

    @php
        $control = fn (string $field): string => $errors->has($field) ? 'input input-invalid' : 'input';
        $chosenDriver = (string) old('db_driver', '');
    @endphp

    <div class="g-page dba-page space-y-5">
        <x-page.dbaccess-flash :list-errors="false" />

        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
            <form
                method="POST"
                action="{{ route('db-access.store') }}"
                class="card lg:col-span-2"
                x-data="dbaCreateForm({ driver: @js($chosenDriver), port: @js((string) old('port', '')) })"
                @submit="submit()"
            >
                @csrf

                <div class="space-y-6 p-5 sm:p-7">
                    <div class="flex items-start gap-3.5">
                        <span class="stat-icon"><x-page.icon name="database" /></span>
                        <div class="min-w-0">
                            <h2 class="card-title">Какая база нужна</h2>
                            <p class="mt-1 text-sm leading-6 text-graphite-600">Адрес сервера и название базы можно уточнить у тех, кто её ведёт.</p>
                        </div>
                    </div>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label for="db_driver" class="label">Тип СУБД</label>
                            <select id="db_driver" name="db_driver" x-model="driver" @change="syncPort()" class="{{ $control('db_driver') }}" required @error('db_driver') aria-invalid="true" @enderror>
                                <option value="">Выберите тип СУБД</option>
                                @foreach ($drivers as $value => $label)
                                    <option value="{{ $value }}" @selected($chosenDriver === (string) $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('db_driver') <p class="field-error">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label for="host" class="label">Сервер (host)</label>
                            <input id="host" name="host" type="text" value="{{ old('host') }}" class="{{ $control('host') }}" placeholder="db.company.ru или 10.0.0.15" autocomplete="off" autocapitalize="off" spellcheck="false" required @error('host') aria-invalid="true" @enderror>
                            @error('host') <p class="field-error">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label for="port" class="label">Порт</label>
                            <input id="port" name="port" type="number" inputmode="numeric" min="1" max="65535" x-model="port" class="{{ $control('port') }}" placeholder="3306" required @error('port') aria-invalid="true" @enderror>
                            <p class="field-hint">Подставляется по типу СУБД, его можно изменить.</p>
                            @error('port') <p class="field-error">{{ $message }}</p> @enderror
                        </div>

                        <div class="sm:col-span-2">
                            <label for="database" class="label">Имя базы</label>
                            <input id="database" name="database" type="text" value="{{ old('database') }}" class="{{ $control('database') }}" placeholder="one_c_exchange" autocomplete="off" autocapitalize="off" spellcheck="false" required @error('database') aria-invalid="true" @enderror>
                            @error('database') <p class="field-error">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div>
                        <label for="purpose" class="label">Цель подключения</label>
                        <textarea id="purpose" name="purpose" rows="4" class="{{ $control('purpose') }}" placeholder="Например: нужны остатки и продажи для еженедельного отчёта по категории" required @error('purpose') aria-invalid="true" @enderror>{{ old('purpose') }}</textarea>
                        <p class="field-hint">Одно-два предложения: какие данные нужны и для какой работы. Это поможет быстрее принять решение.</p>
                        @error('purpose') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div class="dba-note">
                        <x-page.icon name="lock" class="mt-0.5 h-[18px] w-[18px] flex-none text-brand-700" />
                        <p class="text-sm leading-6 text-graphite-700"><strong class="font-semibold text-graphite-900">Пароль здесь не нужен.</strong> Логин и пароль учётной записи только на чтение введёт администратор при согласовании.</p>
                    </div>
                </div>

                <div class="card-footer !justify-between gap-3">
                    <a href="{{ route('db-access.index') }}" class="btn-ghost">Отмена</a>
                    <button type="submit" class="btn-primary" :disabled="busy" :class="{ 'btn-loading': busy }">
                        <x-page.icon name="check" class="h-4 w-4" x-show="!busy" />
                        <span x-text="busy ? 'Отправляем…' : 'Отправить запрос'">Отправить запрос</span>
                    </button>
                </div>
            </form>

            <aside class="card p-5 sm:p-6" aria-labelledby="dba-how-title">
                <h2 id="dba-how-title" class="card-title">Как это работает</h2>
                <ol class="dba-steps mt-4">
                    <li>
                        <span class="dba-step-num">1</span>
                        <div>
                            <p class="font-semibold text-graphite-900">Вы отправляете запрос</p>
                            <p class="mt-0.5 text-sm leading-6 text-graphite-600">Тип СУБД, адрес, имя базы и цель, без пароля.</p>
                        </div>
                    </li>
                    <li>
                        <span class="dba-step-num">2</span>
                        <div>
                            <p class="font-semibold text-graphite-900">Администратор принимает решение</p>
                            <p class="mt-0.5 text-sm leading-6 text-graphite-600">Он проверит доступ учётной записью только на чтение и подключит базу или откажет с комментарием.</p>
                        </div>
                    </li>
                    <li>
                        <span class="dba-step-num">3</span>
                        <div>
                            <p class="font-semibold text-graphite-900">Ответ придёт в платформу</p>
                            <p class="mt-0.5 text-sm leading-6 text-graphite-600">У пункта меню появится значок, а решение будет в разделе «Мои запросы».</p>
                        </div>
                    </li>
                </ol>
            </aside>
        </div>
    </div>
</x-app-layout>

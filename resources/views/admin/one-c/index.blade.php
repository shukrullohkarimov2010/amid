<x-app-layout>
    {{--
        Подключение к 1С (только admin, Gate manage-one-c).
        Данные: $settings (активная запись или null), $history (версии настроек).
        Не менять: id полей и кнопок (one-c-form, test-connection, connection-result, test-mysql,
        mysql-result, mysql-tables, поля формы) — на них опираются скрипты внизу и тесты.
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Интеграции"
            title="Подключение к 1С"
            description="Подключайте любую опубликованную базу 1С по HTTP или HTTPS с этого компьютера. Настройки сохраняются в системе и доступны после входа с другого ПК."
        >
            <span @class(['badge', 'badge-success' => $settings, 'badge-warning' => ! $settings, '!px-3 !py-1.5'])>
                <span @class(['h-1.5 w-1.5 rounded-full', 'bg-brand-600' => $settings, 'bg-amber-500' => ! $settings])></span>
                {{ $settings ? 'Сохранённое подключение активно' : 'Используются настройки .env' }}
            </span>
        </x-page.header>
    </x-slot>

    <div class="space-y-6">
        @if (session('success'))
            <x-page.alert type="success">{{ session('success') }}</x-page.alert>
        @endif

        @if ($errors->any())
            <x-page.alert type="error">Не удалось сохранить настройки. Проверьте выделенные поля.</x-page.alert>
        @endif

        <form id="one-c-form" method="POST" action="{{ route('one-c.update') }}" class="space-y-6">
            @csrf
            @method('PUT')

            {{-- HTTP-сервис --}}
            <section class="card">
                <div class="flex items-start gap-3.5 p-5 pb-0 sm:p-6 sm:pb-0">
                    <span class="stat-icon text-sm font-extrabold">1С</span>
                    <div class="min-w-0">
                        <h2 class="card-title">HTTP-сервис</h2>
                        <p class="mt-1 text-sm leading-6 text-graphite-600">Укажите полный адрес опубликованного сервиса: например, <code class="break-all rounded bg-graphite-100 px-1.5 py-0.5 text-xs text-graphite-800">https://1c.company.ru/hs/exchange</code>. Адрес OData необязателен.</p>
                    </div>
                </div>

                <div class="grid gap-5 p-5 sm:grid-cols-2 sm:p-6">
                    <div class="sm:col-span-2">
                        <label for="base_url" class="label">Адрес HTTP-сервиса 1С</label>
                        <input id="base_url" name="base_url" type="url" inputmode="url" value="{{ old('base_url', $settings?->base_url ?? config('services.one_c.base_url')) }}" @class(['input', 'input-invalid' => $errors->has('base_url')]) placeholder="https://1c.company.ru/hs/exchange" required>
                        @error('base_url') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="username" class="label">Пользователь 1С</label>
                        <input id="username" name="username" type="text" value="{{ old('username', $settings?->username ?? config('services.one_c.username')) }}" @class(['input', 'input-invalid' => $errors->has('username')]) autocomplete="username" placeholder="exchange">
                        <p class="field-hint">Оставьте пустым, если HTTP-сервис не требует имени пользователя и пароля.</p>
                        @error('username') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="password" class="label">Пароль</label>
                        <input id="password" name="password" type="password" @class(['input', 'input-invalid' => $errors->has('password')]) autocomplete="current-password" placeholder="{{ $settings?->password ? 'Сохранён — введите только для замены' : 'Необязательно' }}">
                        <p class="field-hint">Пароль хранится в зашифрованном виде. Пустое поле не изменит сохранённый пароль.</p>
                        @error('password') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>
            </section>

            {{-- Валюта --}}
            <section class="card">
                <div class="flex items-start gap-3.5 p-5 pb-0 sm:p-6 sm:pb-0">
                    <span class="stat-icon"><x-page.icon name="currency" /></span>
                    <div>
                        <h2 class="card-title">Валюта базы</h2>
                        <p class="mt-1 text-sm leading-6 text-graphite-600">В этой валюте чат показывает деньги на графиках и в таблицах. Она зависит от базы, к которой вы подключились: у одной учёт в рублях, у другой в сомони или долларах.</p>
                    </div>
                </div>
                <div class="p-5 sm:p-6">
                    <div class="max-w-sm">
                        <label for="currency" class="label">Валюта</label>
                        @php($chosenCurrency = old('currency', $settings ? $settings->currency : \App\Support\Currency::connected()))
                        <select id="currency" name="currency" @class(['input', 'input-invalid' => $errors->has('currency')])>
                            <option value="" @selected($chosenCurrency === null || $chosenCurrency === '')>Без валюты — числа без единицы</option>
                            @foreach (\App\Support\Currency::NAMES as $code => $name)
                                <option value="{{ $code }}" @selected($chosenCurrency === $code)>{{ $name }} ({{ \App\Support\Currency::symbol($code) }})</option>
                            @endforeach
                        </select>
                        <p class="field-hint">Если валюты нет, чат показывает деньги просто числами. Для загруженного файла валюта берётся из шапки его столбцов («Цена, сомони») и эту настройку не использует.</p>
                        @error('currency') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>
            </section>

            {{-- Проверка соединения --}}
            <section class="card">
                <div class="flex items-start gap-3.5 p-5 pb-0 sm:p-6 sm:pb-0">
                    <span class="stat-icon"><x-page.icon name="bolt" /></span>
                    <div>
                        <h2 class="card-title">Проверка соединения</h2>
                        <p class="mt-1 text-sm leading-6 text-graphite-600">Проверка отправляет один запрос к указанному пути и ничего не меняет в 1С.</p>
                        <p class="mt-2 inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700"><x-page.icon name="shield" class="h-4 w-4" />Режим: только чтение. Запись в 1С отключена</p>
                    </div>
                </div>

                <div class="grid gap-5 p-5 sm:grid-cols-[1fr_10rem] sm:p-6">
                    <div>
                        <label for="test_path" class="label">Путь для проверки</label>
                        <input id="test_path" name="test_path" type="text" value="{{ old('test_path', $settings?->test_path ?? config('services.one_c.test_path')) }}" @class(['input', 'input-invalid' => $errors->has('test_path')]) placeholder="/ping или /api/status">
                        <p class="field-hint">Должен начинаться с /. Оставьте пустым, чтобы проверить сам адрес.</p>
                        @error('test_path') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="test_method" class="label">HTTP-метод</label>
                        <select id="test_method" name="test_method" @class(['input', 'input-invalid' => $errors->has('test_method')]) required>
                            @foreach (['GET', 'HEAD'] as $method)
                                <option value="{{ $method }}" @selected(old('test_method', $settings?->test_method ?? config('services.one_c.test_method')) === $method)>{{ $method }}</option>
                            @endforeach
                        </select>
                        @error('test_method') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="card-footer !justify-start">
                    <button type="button" id="test-connection" class="btn-secondary">
                        <x-page.icon name="bolt" class="h-4 w-4" />
                        <span>Проверить соединение</span>
                    </button>
                    <span id="connection-result" class="hidden text-sm font-medium" role="status"></span>
                </div>
            </section>

            {{-- Дополнительно: безопасность --}}
            <details class="card group" {{ old('ca_bundle_path') || old('verify_ssl', $settings?->verify_ssl ?? true) == 0 ? 'open' : '' }}>
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 text-sm font-semibold text-graphite-900 marker:hidden sm:px-6 [&::-webkit-details-marker]:hidden">
                    <span class="flex items-center gap-3">
                        <span class="stat-icon !h-9 !w-9"><x-page.icon name="lock" /></span>
                        <span>
                            <span class="block">Дополнительные настройки безопасности</span>
                            <span class="block text-xs font-normal text-graphite-600">Проверка SSL-сертификата и собственный CA-файл</span>
                        </span>
                    </span>
                    <svg class="h-4 w-4 flex-none text-graphite-500 transition-transform duration-150 group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.17l3.71-3.94a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </summary>
                <div class="grid gap-5 border-t border-line p-5 sm:grid-cols-2 sm:p-6">
                    <div class="sm:col-span-2">
                        <input type="hidden" name="verify_ssl" value="0">
                        <label class="inline-flex items-center gap-3 text-sm font-semibold text-graphite-900" for="verify_ssl">
                            <input id="verify_ssl" name="verify_ssl" type="checkbox" value="1" class="h-4 w-4 rounded border-graphite-300 text-brand-600 focus:ring-brand-500" @checked(old('verify_ssl', $settings?->verify_ssl ?? true) == 1)>
                            Проверять SSL-сертификат
                        </label>
                        <p class="field-hint">Проверка не отключается: при снятии укажите собственный CA-файл.</p>
                        @error('verify_ssl') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label for="ca_bundle_path" class="label">Путь к CA-сертификату</label>
                        <input id="ca_bundle_path" name="ca_bundle_path" type="text" value="{{ old('ca_bundle_path', $settings?->ca_bundle_path) }}" @class(['input', 'input-invalid' => $errors->has('ca_bundle_path')]) placeholder="/etc/ssl/certs/1c-ca.pem">
                        <p class="field-hint">Укажите, если сервер 1С использует самоподписанный сертификат</p>
                        @error('ca_bundle_path') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>
            </details>

            {{-- Дополнительно: OData --}}
            <details class="card group">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 text-sm font-semibold text-graphite-900 marker:hidden sm:px-6 [&::-webkit-details-marker]:hidden">
                    <span class="flex items-center gap-3">
                        <span class="stat-icon !h-9 !w-9"><x-page.icon name="database" /></span>
                        <span>
                            <span class="block">Дополнительные настройки OData и сущностей</span>
                            <span class="block text-xs font-normal text-graphite-600">Нужны только для чтения каталогов и регистров через OData</span>
                        </span>
                    </span>
                    <svg class="h-4 w-4 flex-none text-graphite-500 transition-transform duration-150 group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.17l3.71-3.94a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </summary>
                <div class="border-t border-line p-5 sm:p-6">
                    <p class="text-sm text-graphite-600">Заполняйте их, только если нужны чтение каталогов и регистров через OData.</p>

                    <div class="mt-5 grid gap-5 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label for="odata_url" class="label">Адрес OData</label>
                            <input id="odata_url" name="odata_url" type="url" inputmode="url" value="{{ old('odata_url', $settings?->odata_url ?? config('services.one_c.odata_url')) }}" @class(['input', 'input-invalid' => $errors->has('odata_url')]) placeholder="https://1c.company.ru/odata/standard.odata">
                            @error('odata_url') <p class="field-error">{{ $message }}</p> @enderror
                        </div>
                        @foreach ([
                            'departments_endpoint' => ['Подразделения', 'Catalog_Departments'],
                            'stock_endpoint' => ['Остатки товаров', 'Register_StockBalances'],
                            'sales_endpoint' => ['Продажи', 'Document_Sales'],
                            'documents_endpoint' => ['Документы', 'Document_Invoices'],
                            'employees_endpoint' => ['Сотрудники', 'Catalog_Employees'],
                        ] as $field => [$label, $placeholder])
                            <div>
                                <label for="{{ $field }}" class="label">{{ $label }}</label>
                                <input id="{{ $field }}" name="{{ $field }}" type="text" value="{{ old($field, $settings?->{$field} ?? config('services.one_c.'.($field === 'departments_endpoint' ? $field : 'entity_endpoints.'.str_replace('_endpoint', '', $field)))) }}" class="input" placeholder="{{ $placeholder }}">
                            </div>
                        @endforeach
                    </div>
                </div>
            </details>

            {{--
                Вторая дверь в 1С: её собственная база.

                HTTP-сервис публикуют не везде, и часть данных лежит только
                в таблицах. Настройки отдельные и проверка отдельная:
                работающий сервис ничего не говорит о доступности базы,
                и общая кнопка «проверить» скрывала бы ровно то, ради чего
                проверку нажимают.
            --}}
            <section class="card">
                <div class="flex items-start gap-3.5 p-5 pb-0 sm:p-6 sm:pb-0">
                    <span class="stat-icon text-xs font-extrabold">SQL</span>
                    <div class="min-w-0">
                        <h2 class="card-title">Обменная база (MySQL)</h2>
                        <p class="mt-1 text-sm leading-6 text-graphite-600">
                            Отдельная база, которую наполняет 1С. Это <strong class="font-semibold text-graphite-800">не</strong> база самой 1С:
                            1С:Предприятие работает с MS SQL, PostgreSQL, Oracle или файловым вариантом,
                            но не с MySQL. Заполнять необязательно.
                        </p>
                        <p class="mt-2 text-sm font-semibold text-brand-700">
                            Только чтение: сеанс переводится в режим «только чтение» средствами СУБД, а каждый запрос
                            проходит тот же сторож, что и запросы к витрине.
                        </p>
                        <p class="mt-1 text-xs leading-5 text-graphite-600">
                            Заведите в этой базе отдельную учётную запись с правом только на SELECT — приложение
                            на это не полагается, но защита должна стоять и на стороне СУБД.
                        </p>
                    </div>
                </div>

                <div class="grid gap-5 p-5 sm:grid-cols-2 sm:p-6">
                    <div>
                        <label for="mysql_host" class="label">Сервер</label>
                        <input id="mysql_host" name="mysql_host" type="text" value="{{ old('mysql_host', $settings?->mysql_host) }}" @class(['input', 'input-invalid' => $errors->has('mysql_host')]) placeholder="127.0.0.1">
                        @error('mysql_host') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="mysql_port" class="label">Порт</label>
                        <input id="mysql_port" name="mysql_port" type="number" min="1" max="65535" value="{{ old('mysql_port', $settings?->mysql_port ?? 3306) }}" @class(['input', 'input-invalid' => $errors->has('mysql_port')]) placeholder="3306">
                        @error('mysql_port') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="mysql_database" class="label">База данных</label>
                        <input id="mysql_database" name="mysql_database" type="text" value="{{ old('mysql_database', $settings?->mysql_database) }}" @class(['input', 'input-invalid' => $errors->has('mysql_database')]) placeholder="one_c">
                        @error('mysql_database') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="mysql_username" class="label">Пользователь</label>
                        <input id="mysql_username" name="mysql_username" type="text" value="{{ old('mysql_username', $settings?->mysql_username) }}" @class(['input', 'input-invalid' => $errors->has('mysql_username')]) autocomplete="off" placeholder="one_c_reader">
                        @error('mysql_username') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div class="sm:col-span-2">
                        <label for="mysql_password" class="label">Пароль базы</label>
                        <input id="mysql_password" name="mysql_password" type="password" @class(['input', 'input-invalid' => $errors->has('mysql_password')]) autocomplete="off" placeholder="{{ $settings?->mysql_password ? 'Сохранён — введите только для замены' : 'Необязательно' }}">
                        <p class="field-hint">Хранится в зашифрованном виде. Пустое поле не изменит сохранённый пароль.</p>
                        @error('mysql_password') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="card-footer !justify-start">
                    <button type="button" id="test-mysql" class="btn-secondary">
                        <x-page.icon name="database" class="h-4 w-4" />
                        <span>Проверить базу</span>
                    </button>
                    <span id="mysql-result" class="hidden text-sm font-medium" role="status"></span>
                </div>

                <div id="mysql-tables" class="mx-5 mb-5 hidden rounded-control border border-line bg-brand-50/60 px-4 py-3 text-sm text-graphite-700 sm:mx-6 sm:mb-6"></div>

                <x-page.dbaccess-grant-help class="dba-grant-inset" :grant-url="\Illuminate\Support\Facades\Route::has('one-c.grant') ? route('one-c.grant') : null" />
            </section>

            {{-- Панель сохранения: всегда под рукой, пока форма длинная. --}}
            <div class="app-savebar sticky bottom-3 z-10 flex flex-wrap items-center justify-between gap-3 rounded-surface border border-line bg-white/95 px-5 py-3.5 shadow-e3 backdrop-blur sm:px-6">
                <p class="text-sm text-graphite-600">
                    Последнее изменение:
                    @if ($settings?->updatedBy)
                        <span class="font-medium text-graphite-800">{{ $settings->updatedBy->name }}, {{ $settings->updated_at?->companyTime()->format('d.m.Y H:i') }}</span>
                    @elseif ($settings?->updated_at)
                        <span class="font-medium text-graphite-800">неизвестный пользователь, {{ $settings->updated_at->companyTime()->format('d.m.Y H:i') }}</span>
                    @else
                        <span class="font-medium text-graphite-800">ещё не сохранялось</span>
                    @endif
                </p>
                <button type="submit" class="btn-primary">
                    <x-page.icon name="check" class="h-4 w-4" />
                    Сохранить подключение
                </button>
            </div>
        </form>

        @include('admin.one-c._mart')

        @include('admin.one-c._groups')

        @if ($history->isNotEmpty())
            <x-page.section eyebrow="История" title="Последние подключения" flush>
                <div class="table-scroll border-t border-line">
                    <table class="table">
                        {{--
                            Обменная база стоит в той же строке, что и HTTP-сервис,
                            потому что сохраняются они вместе: каждая запись —
                            это версия ВСЕХ настроек, а не одного подключения.
                            Без этой колонки история умалчивала о половине того,
                            что в ней записано.
                        --}}
                        <thead>
                            <tr>
                                <th>Адрес</th>
                                <th class="hidden lg:table-cell">Проверка</th>
                                <th>Обменная база</th>
                                <th class="hidden md:table-cell">Пользователь</th>
                                <th>Статус</th>
                                <th>Сохранено</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($history as $entry)
                                <tr @class(['text-graphite-600' => ! $entry->is_active])>
                                    <td class="font-mono text-xs {{ $entry->is_active ? 'font-semibold text-graphite-950' : '' }}">{{ $entry->base_url }}</td>
                                    <td class="hidden text-xs lg:table-cell">{{ $entry->test_method }} {{ $entry->test_path !== '' ? '/'.$entry->test_path : '/' }}</td>
                                    <td class="font-mono text-xs">
                                        @if ($entry->hasMysqlConnection())
                                            {{ $entry->mysql_host }}:{{ $entry->mysql_port }}/{{ $entry->mysql_database }}
                                            @if ($entry->mysql_username)
                                                <span class="block font-sans text-[0.6875rem] text-graphite-600">{{ $entry->mysql_username }}</span>
                                            @endif
                                        @else
                                            <span class="font-sans text-graphite-600">не задана</span>
                                        @endif
                                    </td>
                                    <td class="hidden md:table-cell">{{ $entry->username ?: 'Без авторизации' }}</td>
                                    <td><span class="{{ $entry->is_active ? 'badge-success' : 'badge-neutral' }}">{{ $entry->is_active ? 'Активно' : 'Архив' }}</span></td>
                                    <td class="whitespace-nowrap text-xs tabular-nums">{{ $entry->created_at->companyTime()->format('d.m.Y H:i') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-page.section>
        @endif

        <section class="alert-info !items-start !p-5">
            <x-page.icon name="info" class="mt-0.5 h-5 w-5 flex-none" />
            <div>
                <h2 class="font-bold">Что нужно настроить в 1С</h2>
                <p class="mt-1.5 text-sm leading-6">Опубликуйте HTTP-сервис в базе 1С, разрешите сетевой доступ с этого компьютера и создайте отдельного пользователя с минимально необходимыми правами. Для рабочей базы используйте HTTPS.</p>
            </div>
        </section>
    </div>

    <script>
        (() => {
            const form = document.getElementById('one-c-form');
            const button = document.getElementById('test-connection');
            const result = document.getElementById('connection-result');
            const label = button.querySelector('span');

            button.addEventListener('click', async () => {
                button.disabled = true;
                label.textContent = 'Проверяем…';
                result.className = 'hidden';

                try {
                    const response = await fetch('{{ route('one-c.test') }}', {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({}),
                    });
                    const responseData = await response.json();

                    if (!response.ok) {
                        const message = Object.values(responseData.errors ?? {}).flat()[0] ?? 'Проверьте заполнение полей.';
                        throw new Error(message);
                    }

                    result.className = `text-sm font-medium ${responseData.success ? 'text-brand-700' : 'text-rose-700'}`;
                    result.textContent = `${responseData.success ? '✓' : '✕'} ${responseData.message}`;
                } catch (error) {
                    result.className = 'text-sm font-medium text-rose-700';
                    result.textContent = `✕ ${window.readableText(error.message, 'Не удалось проверить соединение.')}`;
                } finally {
                    button.disabled = false;
                    label.textContent = 'Проверить соединение';
                }
            });

            /*
             * Проверка второй двери — базы 1С.
             *
             * Отдельная кнопка и отдельный ответ: сервис и база отказывают
             * по разным причинам, и общий итог «не работает» не сказал бы,
             * какую из двух настраивать.
             */
            const mysqlButton = document.getElementById('test-mysql');
            const mysqlResult = document.getElementById('mysql-result');
            const mysqlTables = document.getElementById('mysql-tables');
            const mysqlLabel = mysqlButton.querySelector('span');
            // После выдачи прав проверка запускается сама; блок с результатом выдачи при этом не сбрасывается.
            let afterGrant = false;

            const escapeHtml = (value) => String(value)
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;');

            mysqlButton.addEventListener('click', async () => {
                mysqlButton.disabled = true;
                mysqlLabel.textContent = 'Проверяем…';
                mysqlResult.className = 'hidden';
                mysqlTables.className = 'hidden';
                if (!afterGrant) { window.dbaGrantHelp?.clear(); }
                afterGrant = false;

                try {
                    const response = await fetch('{{ route('one-c.mysql-test') }}', {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({}),
                    });

                    const data = await response.json();
                    window.dbaGrantHelp?.offer(data);

                    mysqlResult.className = `text-sm font-medium ${data.success ? 'text-brand-700' : 'text-rose-700'}`;
                    mysqlResult.textContent = `${data.success ? '✓' : '✕'} ${data.message}`;

                    const tables = data.details?.tables ?? [];

                    if (tables.length) {
                        mysqlTables.className = 'mx-5 mb-5 rounded-control border border-line bg-brand-50/60 px-4 py-3 text-sm text-graphite-700 sm:mx-6 sm:mb-6';
                        mysqlTables.innerHTML = '<div class="font-semibold text-graphite-900">Таблицы в базе</div>'
                            + '<div class="mt-2 flex flex-wrap gap-2">'
                            + tables.map((name) => `<code class="rounded-md border border-line bg-white px-2 py-0.5 text-xs">${escapeHtml(name)}</code>`).join('')
                            + '</div>';
                    }
                } catch (error) {
                    mysqlResult.className = 'text-sm font-medium text-rose-700';
                    mysqlResult.textContent = `✕ ${window.readableText(error.message, 'Не удалось проверить подключение к базе.')}`;
                } finally {
                    mysqlButton.disabled = false;
                    mysqlLabel.textContent = 'Проверить базу';
                }
            });

            window.addEventListener('dba-grant-done', () => { afterGrant = true; mysqlButton.click(); });
        })();
    </script>
</x-app-layout>

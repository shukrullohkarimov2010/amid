<x-app-layout>
    {{--
        Новый отчёт по расписанию. Данные: $measureCatalog, $dimensions (по таблицам), $periods, $timezone.
        Отчёт — таблица по выбранным показателям; строится по вашим правам и приходит в приложение и/или на почту.
    --}}
    <x-slot name="header">
        <x-page.header eyebrow="Оповещения" title="Новый отчёт" description="Например: «Выручка по категориям за вчера» — каждое утро в 08:00.">
            <a href="{{ route('alerts.index') }}" class="btn-secondary btn-sm"><x-page.icon name="arrow-left" class="h-4 w-4" /> К оповещениям</a>
        </x-page.header>
    </x-slot>

    <div class="g-page">
        @if ($measureCatalog === [])
            <x-page.alert type="info">Ваша роль не открывает аналитику продаж, поэтому составить отчёт нельзя.</x-page.alert>
        @else
            <form method="POST" action="{{ route('alerts.reports.store') }}" class="card space-y-6 p-5 sm:p-6" x-data="{ frequency: @js(old('frequency', 'daily')) }">
                @csrf

                <div>
                    <label for="report-name" class="label">Название отчёта</label>
                    <input id="report-name" name="name" type="text" required maxlength="160" value="{{ old('name') }}" class="input" placeholder="Например, Утренняя выручка по категориям">
                    <x-input-error :messages="$errors->get('name')" />
                </div>

                <fieldset class="space-y-4">
                    <legend class="mb-2 text-sm font-bold text-graphite-950">Что в отчёте</legend>
                    <div>
                        <p class="label">Показатели (из одной таблицы, до четырёх)</p>
                        <div class="grid gap-x-6 gap-y-1 text-sm text-graphite-800 sm:grid-cols-2 xl:grid-cols-3">
                            @foreach ($measureCatalog as $table => $group)
                                <p class="mt-2 text-xs font-bold uppercase tracking-wide text-graphite-500 sm:col-span-2 xl:col-span-3">{{ $group['label'] }}</p>
                                @foreach ($group['measures'] as $key => $label)
                                    <label class="flex items-center gap-2"><input type="checkbox" name="measures[]" value="{{ $table }}:{{ $key }}" @checked(in_array($table.':'.$key, (array) old('measures', []), true)) class="rounded border-graphite-300"> {{ $label }}</label>
                                @endforeach
                            @endforeach
                        </div>
                        <x-input-error :messages="$errors->get('measures')" />
                    </div>

                    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        <div>
                            <label for="report-dimension" class="label">Разрез</label>
                            <select id="report-dimension" name="dimension" class="input">
                                <option value="">Одно число (без разреза)</option>
                                @foreach (($dimensions['sales'] ?? []) as $key => $label)
                                    <option value="{{ $key }}" @selected(old('dimension') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="report-period" class="label">Период</label>
                            <select id="report-period" name="period" class="input">
                                @foreach ($periods as $key => $label)
                                    <option value="{{ $key }}" @selected(old('period', 'yesterday') === $key)>{{ \Illuminate\Support\Str::ucfirst($label) }}</option>
                                @endforeach
                            </select>
                            <p class="field-hint">Скользящий: «вчера» — всегда вчерашний день. У остатков периода нет.</p>
                        </div>
                        <div>
                            <label for="report-limit" class="label">Строк в таблице</label>
                            <input id="report-limit" name="limit" type="number" min="1" max="200" value="{{ old('limit', 20) }}" class="input">
                        </div>
                        <div>
                            <label for="report-store" class="label">Только магазин (необязательно)</label>
                            <input id="report-store" name="store" type="text" maxlength="255" value="{{ old('store') }}" class="input">
                        <x-input-error :messages="$errors->get('store')" />
                        </div>
                        <div>
                            <label for="report-category" class="label">Только категория (необязательно)</label>
                            <input id="report-category" name="category" type="text" maxlength="255" value="{{ old('category') }}" class="input">
                        <x-input-error :messages="$errors->get('category')" />
                        </div>
                    </div>
                </fieldset>

                <fieldset class="grid gap-4 md:grid-cols-3">
                    <legend class="mb-2 text-sm font-bold text-graphite-950">Когда присылать (время — {{ $timezone }})</legend>
                    <div>
                        <label for="report-frequency" class="label">Частота</label>
                        <select id="report-frequency" name="frequency" x-model="frequency" class="input">
                            <option value="daily">Ежедневно</option>
                            <option value="weekly">Еженедельно</option>
                            <option value="monthly">Ежемесячно</option>
                        </select>
                        <x-input-error :messages="$errors->get('frequency')" />
                    </div>
                    <div x-show="frequency === 'weekly'" x-cloak>
                        <label for="report-weekday" class="label">День недели</label>
                        <select id="report-weekday" name="weekday" class="input">
                            @foreach ([1 => 'Понедельник', 2 => 'Вторник', 3 => 'Среда', 4 => 'Четверг', 5 => 'Пятница', 6 => 'Суббота', 7 => 'Воскресенье'] as $number => $day)
                                <option value="{{ $number }}" @selected((int) old('weekday', 1) === $number)>{{ $day }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('weekday')" />
                    </div>
                    <div x-show="frequency === 'monthly'" x-cloak>
                        <label for="report-month-day" class="label">День месяца</label>
                        <input id="report-month-day" name="month_day" type="number" min="1" max="28" value="{{ old('month_day', 1) }}" class="input">
                        <p class="field-hint">От 1 до 28, чтобы отчёт приходил в каждом месяце.</p>
                        <x-input-error :messages="$errors->get('month_day')" />
                    </div>
                    <div>
                        <label for="report-time" class="label">Время</label>
                        <input id="report-time" name="run_time" type="time" required value="{{ old('run_time', '08:00') }}" class="input">
                        <x-input-error :messages="$errors->get('run_time')" />
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="mb-2 text-sm font-bold text-graphite-950">Куда присылать</legend>
                    <div class="flex flex-wrap gap-5 text-sm text-graphite-800">
                        <label class="flex items-center gap-2"><input type="checkbox" name="channels[]" value="in_app" @checked(in_array('in_app', (array) old('channels', ['in_app', 'mail']), true)) class="rounded border-graphite-300"> В приложении</label>
                        <label class="flex items-center gap-2"><input type="checkbox" name="channels[]" value="mail" @checked(in_array('mail', (array) old('channels', ['in_app', 'mail']), true)) class="rounded border-graphite-300"> На почту (таблица в письме)</label>
                    </div>
                    @php $mailTo = trim((string) auth()->user()?->email); @endphp
                    <p class="mt-2 text-xs leading-5 text-graphite-600">
                        @if ($mailTo !== '')
                            Письмо придёт на почту, с которой вы зарегистрированы: <strong>{{ $mailTo }}</strong>.
                        @else
                            В вашей учётной записи не указана почта — письмо отправить некуда.
                        @endif
                    </p>
                    @unless (\App\Services\Alerts\MailDelivery::works())
                        <p class="mt-1 text-xs leading-5 text-amber-800">Почтовый сервер приложения пока не настроен: письма сохраняются в журнале, а не доставляются. Попросите администратора указать почтовый сервер.</p>
                    @endunless
                    <x-input-error :messages="$errors->get('channels')" />
                </fieldset>

                <div class="border-t border-line pt-5">
                    <button type="submit" class="btn-primary">Создать отчёт</button>
                </div>
            </form>
        @endif
    </div>
</x-app-layout>

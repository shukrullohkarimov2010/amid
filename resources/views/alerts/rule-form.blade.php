<x-app-layout>
    {{--
        Новое правило оповещения. Данные: $measureCatalog (показатели, открытые роли), $periods, $operators, $timezone.
        Правило сравнивает ОДНО число (без разреза) с порогом по расписанию и проверяется по вашим правам.
        Магазин и категория — необязательный отбор; их названия сверяются с данными при каждой проверке.
    --}}
    <x-slot name="header">
        <x-page.header eyebrow="Оповещения" title="Новое правило" description="Например: «Выручка за вчера меньше 1 000 000» — проверка каждое утро, сообщение в приложении и на почту.">
            <a href="{{ route('alerts.index') }}" class="btn-secondary btn-sm"><x-page.icon name="arrow-left" class="h-4 w-4" /> К оповещениям</a>
        </x-page.header>
    </x-slot>

    <div class="g-page">
        @if ($measureCatalog === [])
            <x-page.alert type="info">Ваша роль не открывает аналитику продаж, поэтому составить правило нельзя.</x-page.alert>
        @else
            <form method="POST" action="{{ route('alerts.rules.store') }}" class="card space-y-6 p-5 sm:p-6" x-data="{ kind: @js(old('schedule_kind', 'daily')) }">
                @csrf

                <div>
                    <label for="rule-name" class="label">Название правила</label>
                    <input id="rule-name" name="name" type="text" required maxlength="160" value="{{ old('name') }}" class="input" placeholder="Например, Выручка за вчера ниже плана">
                    <x-input-error :messages="$errors->get('name')" />
                </div>

                <fieldset class="grid gap-4 md:grid-cols-2">
                    <legend class="mb-2 text-sm font-bold text-graphite-950">Что проверяем</legend>
                    <div>
                        <label for="rule-measure" class="label">Показатель</label>
                        <select id="rule-measure" name="measure" required class="input">
                            @foreach ($measureCatalog as $table => $group)
                                <optgroup label="{{ $group['label'] }}">
                                    @foreach ($group['measures'] as $key => $label)
                                        <option value="{{ $table }}:{{ $key }}" @selected(old('measure') === $table.':'.$key)>{{ $label }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('measure')" />
                    </div>
                    <div>
                        <label for="rule-period" class="label">Период</label>
                        <select id="rule-period" name="period" class="input">
                            @foreach ($periods as $key => $label)
                                <option value="{{ $key }}" @selected(old('period', 'yesterday') === $key)>{{ \Illuminate\Support\Str::ucfirst($label) }}</option>
                            @endforeach
                        </select>
                        <p class="field-hint">Скользящий: «вчера» — это всегда вчерашний день. У остатков периода нет — это срез на момент проверки.</p>
                    </div>
                    <div>
                        <label for="rule-store" class="label">Только магазин (необязательно)</label>
                        <input id="rule-store" name="store" type="text" maxlength="255" value="{{ old('store') }}" class="input" placeholder="Название магазина, как в данных">
                        <x-input-error :messages="$errors->get('store')" />
                    </div>
                    <div>
                        <label for="rule-category" class="label">Только категория (необязательно)</label>
                        <input id="rule-category" name="category" type="text" maxlength="255" value="{{ old('category') }}" class="input" placeholder="Название категории, как в данных">
                        <x-input-error :messages="$errors->get('category')" />
                    </div>
                </fieldset>

                <fieldset class="grid gap-4 md:grid-cols-2">
                    <legend class="mb-2 text-sm font-bold text-graphite-950">Когда сообщать</legend>
                    <div>
                        <label for="rule-operator" class="label">Сообщить, если значение</label>
                        <select id="rule-operator" name="operator" required class="input">
                            @foreach ($operators as $symbol => $word)
                                <option value="{{ $symbol }}" @selected(old('operator', '<') === $symbol)>{{ $word }} ({{ $symbol }})</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('operator')" />
                    </div>
                    <div>
                        <label for="rule-threshold" class="label">Порог</label>
                        <input id="rule-threshold" name="threshold" type="number" step="any" required value="{{ old('threshold') }}" class="input">
                        <x-input-error :messages="$errors->get('threshold')" />
                    </div>
                </fieldset>

                <fieldset class="grid gap-4 md:grid-cols-3">
                    <legend class="mb-2 text-sm font-bold text-graphite-950">Как часто проверять (время — {{ $timezone }})</legend>
                    <div>
                        <label for="rule-schedule" class="label">Расписание</label>
                        <select id="rule-schedule" name="schedule_kind" x-model="kind" class="input">
                            <option value="hourly">Каждый час</option>
                            <option value="daily">Раз в день</option>
                            <option value="weekdays">По будням</option>
                        </select>
                        <x-input-error :messages="$errors->get('schedule_kind')" />
                    </div>
                    <div x-show="kind !== 'hourly'" x-cloak>
                        <label for="rule-time" class="label">Время</label>
                        <input id="rule-time" name="schedule_time" type="time" value="{{ old('schedule_time', '09:00') }}" class="input">
                        <x-input-error :messages="$errors->get('schedule_time')" />
                    </div>
                    <div>
                        <label for="rule-cooldown" class="label">Не повторять чаще, чем раз в</label>
                        <select id="rule-cooldown" name="cooldown_minutes" class="input">
                            @foreach ([60 => 'час', 360 => '6 часов', 1440 => 'сутки', 10080 => 'неделю'] as $minutes => $word)
                                <option value="{{ $minutes }}" @selected((int) old('cooldown_minutes', 1440) === $minutes)>{{ $word }}</option>
                            @endforeach
                        </select>
                        <p class="field-hint">Пока значение за порогом, повторное событие придёт не раньше этого срока; вернулось в норму и снова вышло — придёт сразу.</p>
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="mb-2 text-sm font-bold text-graphite-950">Куда сообщать</legend>
                    <div class="flex flex-wrap gap-5 text-sm text-graphite-800">
                        <label class="flex items-center gap-2"><input type="checkbox" name="channels[]" value="in_app" @checked(in_array('in_app', (array) old('channels', ['in_app', 'mail']), true)) class="rounded border-graphite-300"> В приложении (колокольчик)</label>
                        <label class="flex items-center gap-2"><input type="checkbox" name="channels[]" value="mail" @checked(in_array('mail', (array) old('channels', ['in_app', 'mail']), true)) class="rounded border-graphite-300"> На почту</label>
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

                <div class="flex flex-wrap items-center gap-3 border-t border-line pt-5">
                    <button type="submit" class="btn-primary">Создать и проверить сейчас</button>
                    <p class="text-xs text-graphite-600">Сразу после создания правило проверится один раз, чтобы было видно, находит ли оно данные.</p>
                </div>
            </form>
        @endif
    </div>
</x-app-layout>

<x-app-layout>
    {{--
        Дашборды: свои и открытые мне.
        Данные: $mine — свои (с текущей версией и числом открытий), $shared — открытые мне (с владельцем и уровнем access_level).
        В дашборде хранятся запросы к витрине, а не числа: цифры считаются при каждом открытии по правам смотрящего.
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Дашборды"
            title="Дашборды"
            description="Наборы виджетов, которые пересчитываются при каждом открытии. Числа считаются по вашим правам: если часть данных вам не открыта, виджет так и скажет."
        />
    </x-slot>

    <div class="g-page space-y-6">
        @if ($errors->any())
            <x-page.alert type="error">{{ $errors->first() }}</x-page.alert>
        @endif

        <x-page.section title="Новый дашборд" description="Назовите дашборд, а виджеты добавьте на его странице или сохраните из чата.">
            <form method="POST" action="{{ route('dashboards.store') }}" class="grid gap-4 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)_auto] sm:items-end">
                @csrf
                <div>
                    <label for="dashboard-title" class="label">Название</label>
                    <input id="dashboard-title" name="title" type="text" required maxlength="160" value="{{ old('title') }}" class="input" placeholder="Например, Утренняя сводка">
                </div>
                <div>
                    <label for="dashboard-description" class="label">Описание (необязательно)</label>
                    <input id="dashboard-description" name="description" type="text" maxlength="2000" value="{{ old('description') }}" class="input" placeholder="Для кого и зачем">
                </div>
                <button type="submit" class="btn-primary"><x-page.icon name="plus" class="h-4 w-4" /> Создать</button>
            </form>
        </x-page.section>

        <x-page.section title="Собрать по описанию" description="Опишите, что нужно увидеть. Состав предлагает модель, но каждый виджет проверяется по данным и по вашим правам; что не прошло проверку, в дашборд не попадёт — причина будет названа.">
            <form method="POST" action="{{ route('dashboards.design') }}" class="space-y-3" x-data="{ busy: false }" @submit="busy = true">
                @csrf
                <div>
                    <label for="dashboard-design" class="label">Что показать</label>
                    <textarea id="dashboard-design" name="description" rows="3" required maxlength="800" class="input" placeholder="Например: продажи магазина 5 за месяц, топ категорий и динамика по дням">{{ old('description') }}</textarea>
                    @error('description')
                        <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="submit" class="btn-primary" :disabled="busy"><x-page.icon name="plus" class="h-4 w-4" /> <span x-text="busy ? 'Собираю и проверяю виджеты…' : 'Собрать дашборд'">Собрать дашборд</span></button>
                    <span class="text-xs text-graphite-600">Быстрый старт:</span>
                    @foreach ([
                        'Продажи сети за месяц: выручка, маржа, чеки, магазины и категории',
                        'Остатки по магазинам и категориям',
                        'Продажи за прошлую неделю по магазинам и динамика по дням',
                    ] as $preset)
                        <button type="submit" name="description" value="{{ $preset }}" formnovalidate class="btn-secondary btn-sm" :disabled="busy">{{ \Illuminate\Support\Str::before($preset, ':') }}</button>
                    @endforeach
                </div>
            </form>
        </x-page.section>

        <x-page.section title="Мои дашборды" flush>
            @if ($mine->isEmpty())
                <x-page.empty icon="layers" title="Своих дашбордов пока нет" text="Создайте первый выше или нажмите «Сохранить в дашборд» под виджетом в чате." class="!border-0 !bg-transparent" />
            @else
                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Название</th>
                                <th>Виджетов</th>
                                <th>Версия</th>
                                <th class="hidden md:table-cell">Открыт</th>
                                <th class="hidden md:table-cell">Изменён</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($mine as $dashboard)
                                <tr>
                                    <td>
                                        <a href="{{ route('dashboards.show', $dashboard) }}" class="font-semibold text-graphite-950 hover:text-brand-700">{{ $dashboard->title }}</a>
                                        @if ($dashboard->description)
                                            <p class="mt-0.5 max-w-md truncate text-xs text-graphite-600">{{ $dashboard->description }}</p>
                                        @endif
                                    </td>
                                    <td class="tabular-nums">{{ count((array) ($dashboard->currentVersion?->widgets ?? [])) }}</td>
                                    <td class="tabular-nums">№ {{ $dashboard->currentVersion?->number ?? '—' }}</td>
                                    <td class="hidden md:table-cell">{{ $dashboard->shares_count > 0 ? 'кому: '.$dashboard->shares_count : 'только мне' }}</td>
                                    <td class="hidden whitespace-nowrap tabular-nums text-graphite-600 md:table-cell">{{ $dashboard->updated_at?->format('d.m.Y H:i') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-page.section>

        <x-page.section title="Доступные мне" description="Дашборды других сотрудников, открытые вам лично или вашей ролью." flush>
            @if ($shared->isEmpty())
                <x-page.empty icon="share" title="Вам пока ничего не открыли" text="Когда коллега откроет вам свой дашборд, он появится здесь." class="!border-0 !bg-transparent" />
            @else
                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Название</th>
                                <th>Владелец</th>
                                <th>Доступ</th>
                                <th class="hidden md:table-cell">Изменён</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($shared as $dashboard)
                                <tr>
                                    <td><a href="{{ route('dashboards.show', $dashboard) }}" class="font-semibold text-graphite-950 hover:text-brand-700">{{ $dashboard->title }}</a></td>
                                    <td>{{ $dashboard->owner?->name ?? '—' }}</td>
                                    <td><span class="badge-neutral">{{ $dashboard->access_level === 'edit' ? 'Просмотр и правка' : 'Только просмотр' }}</span></td>
                                    <td class="hidden whitespace-nowrap tabular-nums text-graphite-600 md:table-cell">{{ $dashboard->updated_at?->format('d.m.Y H:i') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-page.section>
    </div>
</x-app-layout>

<x-app-layout>
    {{--
        Дашборд: числа одной строкой, графики сеткой, фильтры страницы, режимы «Просмотр» и «Редактирование».
        Данные: $dashboard, $version (открытая версия), $isCurrent, $level (owner|edit|view), $canEdit (можно менять состав:
        есть право и открыта текущая версия), $editing (режим «Редактирование» включён), $isOwner, $widgets (спецификации версии),
        $shares (кому открыто, только владельцу), $measureCatalog, $dimensions, $periods, $chartTypes (форма нового виджета),
        $roles (для открытия роли), $pageFilters / $filterQuery / $filterTyped / $filterError (фильтры страницы из адреса),
        $storeNames / $categoryNames (подсказки полей: только то, что открыто смотрящему).

        Виджеты рисуются так: страница получает СПЕЦИФИКАЦИИ, а каждую карточку запрашивает отдельно у сервера
        (route dashboards.widgets.show), и сервер считает её заново по правам того, кто смотрит. Медленный виджет
        не задерживает остальные, а числа владельца до смотрящего не доходят. Фильтры страницы идут в тот же запрос
        параметрами адреса, ничего не сохраняют и не создают версию.
    --}}
    @php
        $versionNumber = $version?->number;
        $widgetCount = count($widgets);
        $accessText = ['owner' => 'Ваш дашборд', 'edit' => 'Открыт вам на правку', 'view' => 'Открыт вам на просмотр'][$level] ?? '';
        $pageQuery = array_merge($filterQuery, array_filter(['version' => $isCurrent ? null : $versionNumber]));
        $viewQuery = $pageQuery + ($editing ? ['mode' => 'edit'] : []);
        $widgetQuery = array_merge($filterQuery, ['version' => $versionNumber]);
        $isKpiWidget = static fn (array $widget): bool => ($widget['chart_type'] ?? '') !== 'table'
            && (($widget['chart_type'] ?? '') === 'kpi' || empty($widget['arguments']['dimensions'] ?? []));
        $baseSpan = static function (array $widget): int {
            $first = $widget['arguments']['dimensions'][0] ?? '';
            $type = $widget['chart_type'] ?? '';

            return in_array($first, ['day', 'week', 'month'], true) ? 8 : (in_array($type, ['pie', 'doughnut'], true) ? 4 : 6);
        };
        $kpis = [];
        $charts = [];

        foreach ($widgets as $position => $item) {
            if ($isKpiWidget($item)) {
                $kpis[$position] = $item;
            } else {
                $charts[$position] = $item;
            }
        }

        // Раскладка по 12 колонкам: карточки идут рядами, остаток ряда достаётся последней карточке, пустых мест справа нет.
        $spans = [];
        $row = [];
        $sum = 0;

        foreach ($charts as $position => $item) {
            $want = $baseSpan($item);

            if ($sum + $want > 12 && $row !== []) {
                $spans[array_key_last($row)] = $row[array_key_last($row)] + 12 - $sum;
                $row = [];
                $sum = 0;
            }

            $row[$position] = $want;
            $spans[$position] = $want;
            $sum += $want;

            if ($sum >= 12) {
                $row = [];
                $sum = 0;
            }
        }

        if ($row !== []) {
            $spans[array_key_last($row)] += 12 - $sum;
        }

        $activeFilters = $pageFilters['period'] !== null || $pageFilters['store'] !== null || $pageFilters['category'] !== null;
    @endphp

    <x-slot name="header">
        <x-page.header eyebrow="Дашборд · {{ $accessText }}" :title="$dashboard->title" :description="$dashboard->description" />
    </x-slot>

    <div class="g-page space-y-5" data-dv-page>
        @if ($errors->any())
            <x-page.alert type="error">{{ $errors->first() }}</x-page.alert>
        @endif

        @if (session('design_notes') !== null)
            <x-page.alert type="info">
                {{ session('design_source') === 'model' ? 'Состав предложила модель, каждый виджет проверен по данным и вашим правам.' : 'Взят стандартный набор виджетов, каждый проверен по данным и вашим правам.' }}
                @if (count(session('design_notes')) > 0)
                    <ul class="mt-2 list-disc pl-5 text-sm">
                        @foreach (session('design_notes') as $note)
                            <li>{{ $note }}</li>
                        @endforeach
                    </ul>
                @endif
            </x-page.alert>
        @endif

        @unless ($isCurrent)
            <x-page.alert type="info">
                Вы смотрите старую версию № {{ $versionNumber }}. Менять её нельзя: можно вернуться к
                <a href="{{ route('dashboards.show', array_merge(['dashboard' => $dashboard], $filterQuery)) }}" class="underline">текущей</a>
                или на <a href="{{ route('dashboards.versions.index', $dashboard) }}" class="underline">странице истории</a> восстановить эту версию как новую.
            </x-page.alert>
        @endunless

        {{-- Шапка: версия, состояние данных и действия. Кнопки правки спрятаны в режиме «Редактирование». --}}
        <div class="dv-toolbar">
            <div class="dv-chips">
                <a href="{{ route('dashboards.index') }}" class="dv-back" title="Все дашборды"><x-page.icon name="arrow-left" class="h-4 w-4" /> Все дашборды</a>

                <form method="GET" action="{{ route('dashboards.show', $dashboard) }}" x-data class="dv-version">
                    @foreach ($filterQuery as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <label for="dashboard-version" class="sr-only">Версия</label>
                    <select id="dashboard-version" name="version" class="dv-select" @change="$el.form.requestSubmit()" title="Версия дашборда">
                        @foreach ($dashboard->versions()->get(['id', 'number', 'created_at']) as $item)
                            <option value="{{ $item->number }}" @selected($item->number === $versionNumber)>
                                Версия № {{ $item->number }} · {{ $item->created_at?->companyTime()->format('d.m.Y H:i') }}{{ $loop->first ? ' (текущая)' : '' }}
                            </option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="btn-secondary btn-sm">Открыть</button></noscript>
                </form>

                @unless ($isOwner)
                    <span class="dv-chip">Владелец: {{ $dashboard->owner?->name ?? '—' }}</span>
                @endunless
                <span class="dv-chip dv-chip-ok" data-dv-status hidden></span>
                <span class="dv-chip dv-chip-warn" data-dv-fresh hidden></span>
            </div>

            <div class="dv-actions">
                @if ($canEdit)
                    <span class="dv-seg" role="group" aria-label="Режим страницы">
                        <a href="{{ route('dashboards.show', array_merge(['dashboard' => $dashboard], $pageQuery)) }}" class="{{ $editing ? '' : 'is-on' }}" @if (! $editing) aria-current="true" @endif>Просмотр</a>
                        <a href="{{ route('dashboards.show', array_merge(['dashboard' => $dashboard], $pageQuery, ['mode' => 'edit'])) }}" class="{{ $editing ? 'is-on' : '' }}" @if ($editing) aria-current="true" @endif>Редактирование</a>
                    </span>
                @endif

                <a href="{{ route('dashboards.show', array_merge(['dashboard' => $dashboard], $viewQuery)) }}" class="dv-btn" title="Пересчитать все виджеты"><x-page.icon name="refresh" class="h-4 w-4" /> Обновить</a>

                @if ($widgetCount > 0)
                    <a href="{{ route('dashboards.export', array_merge(['dashboard' => $dashboard], $widgetQuery)) }}" class="dv-btn" title="Книга Excel: лист на виджет. Числа посчитаны по вашим правам и с фильтрами страницы."><x-page.icon name="download" class="h-4 w-4" /> Скачать в Excel</a>
                @endif

                @if ($isOwner)
                    {{-- ?share=1 — ссылка «Поделиться» из списка дашбордов: окно доступа открывается сразу. --}}
                    <details class="dv-pop" @if (request()->boolean('share')) open @endif>
                        <summary class="dv-btn"><x-page.icon name="share" class="h-4 w-4" /> Поделиться</summary>
                        <div class="dv-pop-body dv-pop-wide">
                            <p class="text-xs leading-5 text-graphite-600">
                                Человеку или роли открывается сам дашборд, а не данные: цифры у каждого считаются по его правам,
                                и часть виджетов у него может показать отказ.
                            </p>

                            <form method="POST" action="{{ route('dashboards.shares.store', $dashboard) }}" class="space-y-2">
                                @csrf
                                <input type="hidden" name="type" value="user">
                                <label for="share-email" class="label">Человеку (по точной почте)</label>
                                <input id="share-email" name="email" type="email" required class="input" placeholder="name@company.ru">
                                <label class="flex items-center gap-2 text-sm text-graphite-700"><input type="checkbox" name="can_edit" value="1" class="rounded border-graphite-300"> Разрешить менять состав виджетов</label>
                                <button type="submit" class="btn-primary btn-sm">Открыть человеку</button>
                            </form>

                            <form method="POST" action="{{ route('dashboards.shares.store', $dashboard) }}" class="space-y-2 border-t border-line pt-4">
                                @csrf
                                <input type="hidden" name="type" value="role">
                                <label for="share-role" class="label">Роли целиком</label>
                                <select id="share-role" name="role_name" required class="input">
                                    @foreach ($roles as $role)
                                        <option value="{{ $role }}">{{ \App\Enums\WorkspaceRole::titlesFor($role) }}</option>
                                    @endforeach
                                </select>
                                <label class="flex items-center gap-2 text-sm text-graphite-700"><input type="checkbox" name="can_edit" value="1" class="rounded border-graphite-300"> Разрешить менять состав виджетов</label>
                                <button type="submit" class="btn-primary btn-sm">Открыть роли</button>
                            </form>

                            @if ($shares->isNotEmpty())
                                <div class="border-t border-line pt-4">
                                    <p class="label">Уже открыто</p>
                                    <ul class="space-y-2 text-sm">
                                        @foreach ($shares as $share)
                                            <li class="flex items-center justify-between gap-2">
                                                <span class="min-w-0 truncate">
                                                    {{ $share->user_id ? ($share->user?->name ?? 'Пользователь') : 'Роль «'.\App\Enums\WorkspaceRole::titlesFor($share->role_name).'»' }}
                                                    <span class="text-xs text-graphite-600">· {{ $share->can_edit ? 'правка' : 'просмотр' }}</span>
                                                </span>
                                                <form method="POST" action="{{ route('dashboards.shares.destroy', [$dashboard, $share]) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn-ghost btn-sm text-rose-700">Закрыть</button>
                                                </form>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                    </details>
                @endif

                <details class="dv-pop">
                    <summary class="dv-btn dv-btn-icon" aria-label="Ещё" title="Ещё">⋯</summary>
                    <div class="dv-pop-body">
                        <a href="{{ route('dashboards.versions.index', $dashboard) }}" class="dv-menu-item"><x-page.icon name="clock" class="h-4 w-4" /> История версий</a>
                        @if ($isOwner)
                            <form method="POST" action="{{ route('dashboards.update', $dashboard) }}" class="space-y-2 border-t border-line pt-3">
                                @csrf
                                @method('PATCH')
                                <label for="rename-title" class="label">Название</label>
                                <input id="rename-title" name="title" type="text" required maxlength="160" value="{{ $dashboard->title }}" class="input">
                                <label for="rename-description" class="label">Описание</label>
                                <input id="rename-description" name="description" type="text" maxlength="2000" value="{{ $dashboard->description }}" class="input">
                                <button type="submit" class="btn-primary btn-sm"><x-page.icon name="pencil" class="h-4 w-4" /> Переименовать</button>
                            </form>
                            <form method="POST" action="{{ route('dashboards.destroy', $dashboard) }}" onsubmit="return confirm('Удалить дашборд вместе со всей историей версий? Это нельзя отменить.')" class="border-t border-line pt-3">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="dv-menu-item !text-rose-700"><x-page.icon name="trash" class="h-4 w-4" /> Удалить дашборд</button>
                            </form>
                        @endif
                    </div>
                </details>

                <a href="{{ route('chat') }}" class="dv-btn dv-btn-primary" title="Открыть чат: те же данные можно спросить словами"><x-page.icon name="plus" class="h-4 w-4" /> Спросить чат</a>
            </div>
        </div>

        {{-- Фильтры страницы: действуют на все виджеты, где не мешают замыслу автора; ничего не сохраняют. --}}
        <form method="GET" action="{{ route('dashboards.show', $dashboard) }}" class="dv-filters" id="dv-filters"
              x-data="{ period: @js($filterTyped['period'] === '' ? '' : $filterTyped['period']) }">
            @if (! $isCurrent)
                <input type="hidden" name="version" value="{{ $versionNumber }}">
            @endif
            @if ($editing)
                <input type="hidden" name="mode" value="edit">
            @endif

            <div class="dv-field">
                <label for="f-period">Период</label>
                <select id="f-period" name="period" class="dv-select" x-model="period" @change="if (period !== 'custom') $el.form.requestSubmit()">
                    <option value="">Как в виджетах</option>
                    @foreach ($periods as $key => $label)
                        <option value="{{ $key }}">{{ \Illuminate\Support\Str::ucfirst($label) }}</option>
                    @endforeach
                    <option value="custom">Свой период…</option>
                </select>
            </div>
            <div class="dv-field" x-show="period === 'custom'" x-cloak>
                <label for="f-from">С</label>
                <input id="f-from" type="date" name="from" value="{{ $filterTyped['from'] }}" class="dv-input" :disabled="period !== 'custom'">
            </div>
            <div class="dv-field" x-show="period === 'custom'" x-cloak>
                <label for="f-to">По</label>
                <input id="f-to" type="date" name="to" value="{{ $filterTyped['to'] }}" class="dv-input" :disabled="period !== 'custom'">
            </div>
            <div class="dv-field">
                <label for="f-store">Магазин</label>
                <input id="f-store" type="text" name="store" value="{{ $filterTyped['store'] }}" list="dv-stores" maxlength="160" placeholder="Все магазины" class="dv-input" autocomplete="off">
                <datalist id="dv-stores">
                    @foreach ($storeNames as $name)
                        <option value="{{ $name }}"></option>
                    @endforeach
                </datalist>
            </div>
            <div class="dv-field">
                <label for="f-category">Категория</label>
                <input id="f-category" type="text" name="category" value="{{ $filterTyped['category'] }}" list="dv-categories" maxlength="160" placeholder="Все категории" class="dv-input" autocomplete="off">
                <datalist id="dv-categories">
                    @foreach ($categoryNames as $name)
                        <option value="{{ $name }}"></option>
                    @endforeach
                </datalist>
            </div>
            <div class="dv-field dv-field-actions">
                <button type="submit" class="btn-primary btn-sm">Применить</button>
                @if ($activeFilters || $filterTyped['period'] !== '' || $filterTyped['store'] !== '' || $filterTyped['category'] !== '')
                    <a href="{{ route('dashboards.show', array_merge(['dashboard' => $dashboard], array_filter(['version' => $isCurrent ? null : $versionNumber, 'mode' => $editing ? 'edit' : null]))) }}" class="btn-ghost btn-sm">Сбросить</a>
                @endif
            </div>
            <p class="dv-filter-hint">
                Фильтры действуют на виджеты, где они не мешают замыслу автора: виджет с зафиксированными датами, названным магазином или категорией остаётся на своих.
                Права доступа фильтры не расширяют.
            </p>
        </form>

        @if ($filterError !== null)
            <x-page.alert type="error">Фильтр страницы не применён: {{ $filterError }}</x-page.alert>
        @endif

        @if ($widgetCount === 0)
            <x-page.empty icon="layers" title="В дашборде пока нет виджетов" :text="$canEdit ? 'Включите режим «Редактирование» и добавьте виджет либо сохраните его из чата кнопкой «В дашборд».' : 'Владелец пока не добавил виджеты.'" />
        @else
            @if ($kpis !== [])
                <section class="dv-kpis" aria-label="Основные показатели">
                    @foreach ($kpis as $index => $widget)
                        <article class="dv-kpi" data-dashboard-widget data-kind="kpi" data-url="{{ route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => $index] + $widgetQuery) }}">
                            <header class="dv-kpi-head">
                                <span class="dv-kpi-title">{{ $widget['title'] ?? 'Виджет '.($index + 1) }}</span>
                                <details class="dv-pop dv-pop-right">
                                    <summary class="dv-more" aria-label="Действия с виджетом «{{ $widget['title'] ?? '' }}»">⋯</summary>
                                    <div class="dv-pop-body">
                                        <a class="dv-menu-item" href="{{ route('dashboards.widgets.export', ['dashboard' => $dashboard, 'index' => $index, 'format' => 'csv'] + $widgetQuery) }}">Скачать CSV</a>
                                        <a class="dv-menu-item" href="{{ route('dashboards.widgets.export', ['dashboard' => $dashboard, 'index' => $index, 'format' => 'xlsx'] + $widgetQuery) }}">Скачать Excel</a>
                                        @if ($editing)
                                            <form method="POST" action="{{ route('dashboards.widgets.move', [$dashboard, $index]) }}">@csrf<input type="hidden" name="direction" value="up"><button type="submit" class="dv-menu-item" @disabled($index === 0)>Поднять выше</button></form>
                                            <form method="POST" action="{{ route('dashboards.widgets.move', [$dashboard, $index]) }}">@csrf<input type="hidden" name="direction" value="down"><button type="submit" class="dv-menu-item" @disabled($index === $widgetCount - 1)>Опустить ниже</button></form>
                                            <form method="POST" action="{{ route('dashboards.widgets.destroy', [$dashboard, $index]) }}" onsubmit="return confirm('Убрать виджет из дашборда? Будет создана новая версия, старая останется в истории.')">@csrf @method('DELETE')<button type="submit" class="dv-menu-item !text-rose-700">Убрать из дашборда</button></form>
                                        @endif
                                    </div>
                                </details>
                            </header>
                            <div class="dv-kpi-body" data-widget-body aria-live="polite"><span class="dv-muted">Считаю по вашим правам…</span></div>
                        </article>
                    @endforeach
                </section>
            @endif

            @if ($charts !== [])
                <section class="dv-grid" id="dashboard-grid" aria-label="Графики и таблицы">
                    @foreach ($charts as $index => $widget)
                        <article class="dv-card dv-span-{{ $spans[$index] ?? 6 }}" data-dashboard-widget data-kind="chart" data-chart-type="{{ $widget['chart_type'] ?? 'auto' }}" data-url="{{ route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => $index] + $widgetQuery) }}">
                            <header class="dv-card-head">
                                <div class="min-w-0">
                                    <h2 class="dv-card-title">{{ $widget['title'] ?? 'Виджет '.($index + 1) }}</h2>
                                    <p class="dv-card-sub" data-widget-sub>{{ \App\Services\Dashboards\WidgetSpec::periodLabel((array) ($widget['arguments'] ?? [])) }}</p>
                                </div>
                                <div class="dv-card-tools">
                                    <span class="dv-mini" data-widget-toggle hidden role="group" aria-label="Вид виджета">
                                        <button type="button" data-view="chart" class="is-on">График</button>
                                        <button type="button" data-view="table">Таблица</button>
                                    </span>
                                    <details class="dv-pop dv-pop-right">
                                        <summary class="dv-more" aria-label="Действия с виджетом «{{ $widget['title'] ?? '' }}»">⋯</summary>
                                        <div class="dv-pop-body">
                                            <a class="dv-menu-item" href="{{ route('dashboards.widgets.export', ['dashboard' => $dashboard, 'index' => $index, 'format' => 'csv'] + $widgetQuery) }}">Скачать CSV</a>
                                            <a class="dv-menu-item" href="{{ route('dashboards.widgets.export', ['dashboard' => $dashboard, 'index' => $index, 'format' => 'xlsx'] + $widgetQuery) }}">Скачать Excel</a>
                                            @if ($editing)
                                                <form method="POST" action="{{ route('dashboards.widgets.move', [$dashboard, $index]) }}">@csrf<input type="hidden" name="direction" value="up"><button type="submit" class="dv-menu-item" @disabled($index === 0)>Поднять выше</button></form>
                                                <form method="POST" action="{{ route('dashboards.widgets.move', [$dashboard, $index]) }}">@csrf<input type="hidden" name="direction" value="down"><button type="submit" class="dv-menu-item" @disabled($index === $widgetCount - 1)>Опустить ниже</button></form>
                                                <form method="POST" action="{{ route('dashboards.widgets.destroy', [$dashboard, $index]) }}" onsubmit="return confirm('Убрать виджет из дашборда? Будет создана новая версия, старая останется в истории.')">@csrf @method('DELETE')<button type="submit" class="dv-menu-item !text-rose-700">Убрать из дашборда</button></form>
                                            @endif
                                        </div>
                                    </details>
                                </div>
                            </header>
                            <div class="dv-card-body" data-widget-body aria-live="polite"><span class="dv-muted">Считаю по вашим правам…</span></div>
                            <footer class="dv-card-foot" data-widget-foot hidden></footer>
                        </article>
                    @endforeach
                </section>
            @endif

            <details class="dv-notes" data-page-notes open hidden>
                <summary><span>Что нужно знать об этих данных</span><span class="dv-muted">один раз на весь дашборд, а не под каждым виджетом</span></summary>
                <ul data-page-notes-list></ul>
            </details>
        @endif

        @if ($editing)
            @if ($measureCatalog === [])
                <x-page.alert type="info">Ваша роль не открывает аналитику продаж, поэтому составить виджет вы не можете. Виджеты может добавить владелец дашборда или пользователь с нужной ролью.</x-page.alert>
            @else
                <button type="button" class="dv-add" onclick="document.getElementById('dv-add-dialog').showModal()"><x-page.icon name="plus" class="h-4 w-4" /> Добавить виджет</button>

                <dialog id="dv-add-dialog" class="dv-dialog" aria-labelledby="dv-add-title">
                    <form method="POST" action="{{ route('dashboards.widgets.store', $dashboard) }}" class="grid gap-4 md:grid-cols-2">
                        @csrf
                        <div class="md:col-span-2 flex items-start justify-between gap-3">
                            <div>
                                <h2 id="dv-add-title" class="text-lg font-semibold">Добавить виджет</h2>
                                <p class="text-sm text-graphite-600">Запрос сохраняется в дашборде, а не картинка: при каждом открытии он считается заново. Будет создана новая версия.</p>
                            </div>
                            <button type="button" class="dv-more" aria-label="Закрыть" onclick="document.getElementById('dv-add-dialog').close()">✕</button>
                        </div>

                        <div class="md:col-span-2">
                            <label for="widget-title" class="label">Заголовок (необязательно)</label>
                            <input id="widget-title" name="title" type="text" maxlength="160" class="input" placeholder="Например, Выручка по категориям">
                        </div>

                        <div>
                            <label for="widget-measure" class="label">Показатель</label>
                            <select id="widget-measure" name="measures[]" required class="input">
                                @foreach ($measureCatalog as $table => $group)
                                    <optgroup label="{{ $group['label'] }}">
                                        @foreach ($group['measures'] as $key => $label)
                                            <option value="{{ $table }}:{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label for="widget-dimension" class="label">Разрез</label>
                            <select id="widget-dimension" name="dimension" class="input">
                                <option value="">Одно число (без разреза)</option>
                                @foreach (($dimensions['sales'] ?? []) as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <p class="field-hint">Для остатков доступны категория, магазин и товар.</p>
                        </div>

                        <div>
                            <label for="widget-period" class="label">Период</label>
                            <select id="widget-period" name="period" class="input">
                                @foreach ($periods as $key => $label)
                                    <option value="{{ $key }}" @selected($key === 'last_30_days')>{{ \Illuminate\Support\Str::ucfirst($label) }}</option>
                                @endforeach
                            </select>
                            <p class="field-hint">Период скользящий: окно пересчитывается при каждом открытии. У остатков периода нет.</p>
                        </div>

                        <div>
                            <label for="widget-limit" class="label">Строк в рейтинге</label>
                            <input id="widget-limit" name="limit" type="number" min="1" max="200" value="10" class="input">
                        </div>

                        <div>
                            <label for="widget-store" class="label">Магазин (необязательно)</label>
                            <input id="widget-store" name="store" type="text" maxlength="255" class="input" placeholder="Название магазина" list="dv-stores">
                        </div>
                        <div>
                            <label for="widget-category" class="label">Категория (необязательно)</label>
                            <input id="widget-category" name="category" type="text" maxlength="255" class="input" placeholder="Название категории" list="dv-categories">
                        </div>

                        <div>
                            <label for="widget-chart" class="label">Вид</label>
                            <select id="widget-chart" name="chart_type" class="input">
                                @foreach ($chartTypes as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="flex items-end justify-end gap-2">
                            <button type="button" class="btn-secondary" onclick="document.getElementById('dv-add-dialog').close()">Отмена</button>
                            <button type="submit" class="btn-primary"><x-page.icon name="plus" class="h-4 w-4" /> Добавить виджет</button>
                        </div>
                    </form>
                </dialog>
            @endif
        @endif
    </div>

    <script>
        /*
         * Карточки считаются на сервере по правам смотрящего; здесь они только рисуются.
         * Числа — компактными плитками, остальное — карточками с переключателем «График / Таблица».
         * Диаграммы строит тот же код, что и в чате (window.createWidget): ждём загрузки модулей.
         * Тексты вставляются через textContent, разметка из ответа сервера не исполняется.
         * Оговорки, общие для нескольких виджетов (сдвиг периода, отставание витрины), показываются один раз на страницу.
         */
        const FILTERS = @js(['store' => $pageFilters['store'], 'category' => $pageFilters['category']]);

        const make = (tag, className, text) => {
            const node = document.createElement(tag);
            if (className) node.className = className;
            if (text !== undefined && text !== null) node.textContent = text;
            return node;
        };

        const buildTable = (table) => {
            const wrap = make('div', 'table-scroll');
            const el = make('table', 'table');
            const head = make('tr');
            table.columns.forEach((column) => head.append(make('th', column.numeric ? 'text-right' : '', column.label)));
            const thead = make('thead');
            thead.append(head);
            el.append(thead);

            const body = make('tbody');
            table.rows.forEach((row) => {
                const tr = make('tr');
                row.forEach((cell, index) => {
                    tr.append(make('td', table.columns[index] && table.columns[index].numeric ? 'text-right tabular-nums' : '', cell));
                });
                body.append(tr);
            });
            el.append(body);

            if (table.footer) {
                const foot = make('tfoot');
                const tr = make('tr', 'font-semibold');
                table.footer.forEach((cell, index) => {
                    tr.append(make('td', table.columns[index] && table.columns[index].numeric ? 'text-right tabular-nums' : '', cell));
                });
                foot.append(tr);
                el.append(foot);
            }

            wrap.append(el);

            if (table.truncated) {
                wrap.append(make('p', 'mt-2 text-xs text-graphite-600', 'Показаны первые ' + table.rows.length + ' строк из ' + table.total_rows + '.'));
            }

            return wrap;
        };

        const subtitleOf = (card) => {
            const parts = [card.period || ''];
            const applied = (card.page_filters && card.page_filters.applied) || [];
            if (applied.includes('магазин') && FILTERS.store) parts.push(FILTERS.store);
            if (applied.includes('категория') && FILTERS.category) parts.push(FILTERS.category);
            const skipped = (card.page_filters && card.page_filters.skipped) || [];
            return { text: parts.filter(Boolean).join(' · '), skipped };
        };

        const renderKpi = (article, card) => {
            const body = article.querySelector('[data-widget-body]');
            body.replaceChildren();
            article.dataset.state = card.status || '';

            if (card.status !== 'ok' || !card.table || !card.table.rows.length) {
                body.append(make('span', 'dv-kpi-note', card.status === 'ok' ? 'За период данных нет' : (card.message || card.status_label || '')));
                body.append(make('span', 'dv-kpi-cap', subtitleOf(card).text));
                return;
            }

            const row = card.table.rows[0];
            body.append(make('span', 'dv-kpi-value', row[0]));
            const sub = subtitleOf(card);
            const caption = make('span', 'dv-kpi-cap', sub.text);
            body.append(caption);

            // Несколько показателей в одной плитке: первый крупно, остальные строкой ниже.
            for (let i = 1; i < row.length; i++) {
                body.append(make('span', 'dv-kpi-extra', card.table.columns[i].label + ': ' + row[i]));
            }

            if (sub.skipped.length) body.append(make('span', 'dv-kpi-extra', 'Фильтр страницы не применён — ' + sub.skipped.join('; ')));
        };

        const renderChart = (article, card) => {
            const body = article.querySelector('[data-widget-body]');
            const toggle = article.querySelector('[data-widget-toggle]');
            const foot = article.querySelector('[data-widget-foot]');
            const sub = article.querySelector('[data-widget-sub]');
            body.replaceChildren();
            article.dataset.state = card.status || '';

            const parts = subtitleOf(card);
            sub.textContent = parts.text;
            if (parts.skipped.length) sub.append(make('span', 'dv-skip', ' · фильтр страницы не применён: ' + parts.skipped.join('; ')));

            if (card.status !== 'ok') {
                body.append(make('p', 'dv-state', card.message || card.status_label || ''));
                return;
            }

            const chartPane = make('div', 'dv-pane');
            const tablePane = make('div', 'dv-pane');
            let hasChart = false;

            if (card.widgets && card.widgets.length && typeof window.createWidget === 'function' && card.chart_type !== 'table') {
                const node = window.createWidget(card.widgets[0]);
                if (node) {
                    chartPane.append(node);
                    hasChart = true;
                }
            }

            if (card.table) tablePane.append(buildTable(card.table));

            if (hasChart && card.table) {
                tablePane.hidden = true;
                body.append(chartPane, tablePane);
                toggle.hidden = false;
                toggle.querySelectorAll('button').forEach((button) => button.addEventListener('click', () => {
                    const showChart = button.dataset.view === 'chart';
                    chartPane.hidden = !showChart;
                    tablePane.hidden = showChart;
                    toggle.querySelectorAll('button').forEach((other) => other.classList.toggle('is-on', other === button));
                    window.dispatchEvent(new Event('resize'));
                }));
            } else {
                body.append(hasChart ? chartPane : tablePane);
            }

            // Подвал: «Как получено» по клику и значок оговорки, если она касается именно этого виджета.
            foot.replaceChildren();
            const how = make('button', 'dv-how', 'ⓘ Как получено');
            how.type = 'button';
            const method = make('p', 'dv-method', card.method || '');
            method.hidden = true;
            how.addEventListener('click', () => { method.hidden = !method.hidden; });
            foot.append(how);
            foot.append(make('span', 'dv-foot-rows', card.table ? (card.table.total_rows + ' строк') : ''));
            foot.append(method);
            article.dataset.method = card.method ? '1' : '';
            foot.hidden = false;
        };

        const renderCard = (article, card) => {
            if (article.dataset.kind === 'kpi') renderKpi(article, card);
            else renderChart(article, card);
        };

        // ---------- оговорки: общие — один раз на страницу, особые — в подвале карточки ----------
        const collectNotes = (cards) => {
            const counts = new Map();
            cards.forEach(({ card }) => {
                new Set(card.notes || []).forEach((note) => counts.set(note, (counts.get(note) || 0) + 1));
            });

            const shared = [];
            counts.forEach((count, note) => { if (count > 1 || cards.length === 1) shared.push(note); });

            const block = document.querySelector('[data-page-notes]');
            const list = document.querySelector('[data-page-notes-list]');
            if (block && list) {
                list.replaceChildren();
                shared.forEach((note) => list.append(make('li', '', note)));
                block.hidden = shared.length === 0;
            }

            cards.forEach(({ article, card }) => {
                const own = (card.notes || []).filter((note) => !shared.includes(note));
                const foot = article.querySelector('[data-widget-foot]');
                if (!own.length || !foot) return;

                const flag = make('button', 'dv-warn', '⚠ ' + (own.length === 1 ? 'Есть оговорка' : own.length + ' оговорки'));
                flag.type = 'button';
                const text = make('div', 'dv-own-notes');
                text.hidden = true;
                own.forEach((note) => text.append(make('p', '', note)));
                flag.addEventListener('click', () => { text.hidden = !text.hidden; });
                foot.prepend(flag);
                foot.append(text);
            });
        };

        const showStatus = (cards) => {
            const status = document.querySelector('[data-dv-status]');
            const fresh = document.querySelector('[data-dv-fresh]');
            const bad = cards.filter(({ card }) => card.status !== 'ok' && card.status !== 'empty').length;

            if (status) {
                status.textContent = bad === 0 ? 'Все виджеты посчитаны по вашим правам' : bad + ' из ' + cards.length + ' без данных — причина в карточке';
                status.className = 'dv-chip ' + (bad === 0 ? 'dv-chip-ok' : 'dv-chip-warn');
                status.hidden = cards.length === 0;
            }

            const stale = cards.find(({ card }) => card.stale && card.data_last_date);
            if (fresh && stale) {
                const date = String(stale.card.data_last_date);
                const iso = /^(\d{4})-(\d{2})-(\d{2})/.exec(date);
                const shown = iso ? iso[3] + '.' + iso[2] + '.' + iso[1] : date;
                const lag = iso ? Math.max(0, Math.round((Date.now() - Date.parse(iso[0])) / 86400000)) : null;
                fresh.textContent = 'Данные загружены по ' + shown + (lag !== null ? ' · отстают на ' + lag + ' дн.' : '');
                fresh.hidden = false;
            }
        };

        const loadWidgets = () => {
            const articles = [...document.querySelectorAll('[data-dashboard-widget]')];
            const done = [];

            Promise.all(articles.map((article) => fetch(article.dataset.url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then(async (response) => {
                    if (!response.ok) {
                        let message = '';
                        try { message = (await response.json()).message || ''; } catch (e) { message = ''; }
                        throw new Error(message || 'status ' + response.status);
                    }
                    return response.json();
                })
                .then((card) => { renderCard(article, card); done.push({ article, card }); })
                .catch((error) => {
                    // Нет ответа сервера — это «проверить не удалось», а не пустой виджет и не ноль.
                    const card = { status: 'unverified', status_label: 'Проверить не удалось', message: window.readableText(error.message, 'Не удалось получить расчёт виджета. Это не значит, что данных нет, — обновите страницу.'), notes: [] };
                    renderCard(article, card);
                    done.push({ article, card });
                }))).then(() => {
                collectNotes(done);
                showStatus(done);
            });
        };

        // Меню «⋯» и «Поделиться» закрываются щелчком мимо и клавишей Esc.
        document.addEventListener('click', (event) => {
            // event.target === menu — нажатие по затемнению на телефоне.
            document.querySelectorAll('details.dv-pop[open]').forEach((menu) => { if (!menu.contains(event.target) || event.target === menu) menu.removeAttribute('open'); });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') document.querySelectorAll('details.dv-pop[open]').forEach((menu) => menu.removeAttribute('open'));
        });

        // Отложенные модули (диаграммы) отработали к DOMContentLoaded.
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', loadWidgets);
        } else {
            loadWidgets();
        }
    </script>
</x-app-layout>

<x-app-layout>
    {{--
        Дашборд: виджеты, выбор версии, переименование, доступ, история, удаление.
        Данные: $dashboard, $version (открытая версия), $isCurrent, $level (owner|edit|view), $canEdit (можно менять состав:
        есть право и открыта текущая версия), $isOwner, $widgets (спецификации виджетов версии), $shares (кому открыто, только владельцу),
        $measureCatalog и $dimensions и $periods и $chartTypes (для формы нового виджета), $roles (для открытия роли).

        Виджеты рисуются так: страница получает СПЕЦИФИКАЦИИ, а каждую карточку запрашивает отдельно у сервера
        (route dashboards.widgets.show), и сервер считает её заново по правам того, кто смотрит. Медленный виджет
        не задерживает остальные, а числа владельца до смотрящего не доходят.
    --}}
    @php
        $versionNumber = $version?->number;
        $widgetCount = count($widgets);
        $accessText = ['owner' => 'Ваш дашборд', 'edit' => 'Открыт вам на правку', 'view' => 'Открыт вам на просмотр'][$level] ?? '';
    @endphp

    <x-slot name="header">
        <x-page.header eyebrow="Дашборд · {{ $accessText }}" :title="$dashboard->title" :description="$dashboard->description">
            <a href="{{ route('dashboards.index') }}" class="btn-secondary btn-sm"><x-page.icon name="arrow-left" class="h-4 w-4" /> Все дашборды</a>
            <a href="{{ route('dashboards.versions.index', $dashboard) }}" class="btn-secondary btn-sm"><x-page.icon name="clock" class="h-4 w-4" /> История</a>
        </x-page.header>
    </x-slot>

    <div class="g-page space-y-6">
        @if ($errors->any())
            <x-page.alert type="error">{{ $errors->first() }}</x-page.alert>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-3 text-sm text-graphite-600">
                @unless ($isOwner)
                    <span>Владелец: <strong class="text-graphite-900">{{ $dashboard->owner?->name ?? '—' }}</strong></span>
                @endunless

                <form method="GET" action="{{ route('dashboards.show', $dashboard) }}" x-data class="flex items-center gap-2">
                    <label for="dashboard-version" class="font-semibold text-graphite-700">Версия</label>
                    <select id="dashboard-version" name="version" class="input !w-auto !py-1.5" @change="$el.form.requestSubmit()">
                        @foreach ($dashboard->versions()->get(['id', 'number', 'created_at']) as $item)
                            <option value="{{ $item->number }}" @selected($item->number === $versionNumber)>
                                № {{ $item->number }} · {{ $item->created_at?->format('d.m.Y H:i') }}{{ $loop->first ? ' (текущая)' : '' }}
                            </option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="btn-secondary btn-sm">Открыть</button></noscript>
                </form>
            </div>

            @if ($isOwner)
                <div class="flex flex-wrap items-center gap-2">
                    <details class="relative">
                        <summary class="btn-secondary btn-sm cursor-pointer list-none"><x-page.icon name="pencil" class="h-4 w-4" /> Переименовать</summary>
                        <form method="POST" action="{{ route('dashboards.update', $dashboard) }}" class="card absolute right-0 z-20 mt-2 w-80 space-y-3 p-4">
                            @csrf
                            @method('PATCH')
                            <div>
                                <label for="rename-title" class="label">Название</label>
                                <input id="rename-title" name="title" type="text" required maxlength="160" value="{{ $dashboard->title }}" class="input">
                            </div>
                            <div>
                                <label for="rename-description" class="label">Описание</label>
                                <input id="rename-description" name="description" type="text" maxlength="2000" value="{{ $dashboard->description }}" class="input">
                            </div>
                            <button type="submit" class="btn-primary btn-sm">Сохранить</button>
                        </form>
                    </details>

                    <details class="relative">
                        <summary class="btn-secondary btn-sm cursor-pointer list-none"><x-page.icon name="share" class="h-4 w-4" /> Поделиться</summary>
                        <div class="card absolute right-0 z-20 mt-2 w-[22rem] max-w-[90vw] space-y-4 p-4">
                            <p class="text-xs leading-5 text-graphite-600">
                                Человеку или роли открывается сам дашборд, а не данные: цифры у каждого считаются по его правам,
                                и часть виджетов у него может показать отказ.
                            </p>

                            <form method="POST" action="{{ route('dashboards.shares.store', $dashboard) }}" class="space-y-2">
                                @csrf
                                <input type="hidden" name="type" value="user">
                                <label for="share-email" class="label">Человеку (по точной почте)</label>
                                <input id="share-email" name="email" type="email" required class="input" placeholder="name@company.ru">
                                <label class="flex items-center gap-2 text-sm text-graphite-700"><input type="checkbox" name="can_edit" value="1" class="rounded border-graphite-300"> Разрешить менять виджеты</label>
                                <button type="submit" class="btn-primary btn-sm">Открыть человеку</button>
                            </form>

                            <form method="POST" action="{{ route('dashboards.shares.store', $dashboard) }}" class="space-y-2 border-t border-line pt-4">
                                @csrf
                                <input type="hidden" name="type" value="role">
                                <label for="share-role" class="label">Роли целиком</label>
                                <select id="share-role" name="role_name" required class="input">
                                    @foreach ($roles as $role)
                                        <option value="{{ $role }}">{{ $role }}</option>
                                    @endforeach
                                </select>
                                <label class="flex items-center gap-2 text-sm text-graphite-700"><input type="checkbox" name="can_edit" value="1" class="rounded border-graphite-300"> Разрешить менять виджеты</label>
                                <button type="submit" class="btn-primary btn-sm">Открыть роли</button>
                            </form>

                            @if ($shares->isNotEmpty())
                                <div class="border-t border-line pt-4">
                                    <p class="label">Уже открыто</p>
                                    <ul class="space-y-2 text-sm">
                                        @foreach ($shares as $share)
                                            <li class="flex items-center justify-between gap-2">
                                                <span class="min-w-0 truncate">
                                                    {{ $share->user_id ? ($share->user?->name ?? 'Пользователь') : 'Роль «'.$share->role_name.'»' }}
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

                    <form method="POST" action="{{ route('dashboards.destroy', $dashboard) }}" onsubmit="return confirm('Удалить дашборд вместе со всей историей версий? Это нельзя отменить.');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn-secondary btn-sm !text-rose-700 hover:!bg-rose-50"><x-page.icon name="trash" class="h-4 w-4" /> Удалить</button>
                    </form>
                </div>
            @endif
        </div>

        @unless ($isCurrent)
            <x-page.alert type="info">
                Вы смотрите старую версию № {{ $versionNumber }}. Менять её нельзя: можно вернуться к
                <a href="{{ route('dashboards.show', $dashboard) }}" class="underline">текущей</a>
                или на <a href="{{ route('dashboards.versions.index', $dashboard) }}" class="underline">странице истории</a> восстановить эту версию как новую.
            </x-page.alert>
        @endunless

        @if ($widgetCount === 0)
            <x-page.empty icon="layers" title="В дашборде пока нет виджетов" :text="$canEdit ? 'Добавьте виджет ниже или сохраните его из чата кнопкой «Сохранить в дашборд».' : 'Владелец ещё не добавил виджеты.'" />
        @else
            <div class="grid gap-5 lg:grid-cols-2" id="dashboard-grid">
                @foreach ($widgets as $index => $widget)
                    <article
                        class="card flex flex-col"
                        data-dashboard-widget
                        data-url="{{ route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => $index, 'version' => $versionNumber]) }}"
                    >
                        <div class="card-header">
                            <div class="min-w-0">
                                <h2 class="card-title truncate">{{ $widget['title'] ?? 'Виджет '.($index + 1) }}</h2>
                                <p class="mt-0.5 text-xs text-graphite-600">{{ \App\Services\Dashboards\WidgetSpec::periodLabel((array) ($widget['arguments'] ?? [])) }}</p>
                            </div>
                            @if ($canEdit)
                                <div class="flex items-center gap-1">
                                    <form method="POST" action="{{ route('dashboards.widgets.move', [$dashboard, $index]) }}">
                                        @csrf
                                        <input type="hidden" name="direction" value="up">
                                        <button type="submit" class="btn-ghost btn-icon btn-sm" title="Выше" aria-label="Поднять виджет «{{ $widget['title'] ?? '' }}» выше" @disabled($index === 0)>↑</button>
                                    </form>
                                    <form method="POST" action="{{ route('dashboards.widgets.move', [$dashboard, $index]) }}">
                                        @csrf
                                        <input type="hidden" name="direction" value="down">
                                        <button type="submit" class="btn-ghost btn-icon btn-sm" title="Ниже" aria-label="Опустить виджет «{{ $widget['title'] ?? '' }}» ниже" @disabled($index === $widgetCount - 1)>↓</button>
                                    </form>
                                    <form method="POST" action="{{ route('dashboards.widgets.destroy', [$dashboard, $index]) }}" onsubmit="return confirm('Убрать виджет из дашборда? Будет создана новая версия, старая останется в истории.');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-ghost btn-icon btn-sm text-rose-700" title="Убрать" aria-label="Убрать виджет «{{ $widget['title'] ?? '' }}»"><x-page.icon name="trash" class="h-4 w-4" /></button>
                                    </form>
                                </div>
                            @endif
                        </div>
                        <div class="card-body flex-1" data-widget-body aria-live="polite">
                            <p class="text-sm text-graphite-600">Считаю по вашим правам…</p>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif

        @if ($canEdit)
            <x-page.section title="Добавить виджет" description="Запрос сохраняется в дашборде, а не картинка: при каждом открытии он считается заново. Будет создана новая версия.">
                @if ($measureCatalog === [])
                    <x-page.alert type="info">Ваша роль не открывает аналитику продаж, поэтому составить виджет вы не можете. Виджеты может добавить владелец или тот, у кого есть доступ к аналитике.</x-page.alert>
                @else
                    <form method="POST" action="{{ route('dashboards.widgets.store', $dashboard) }}" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        @csrf
                        <div class="md:col-span-2 xl:col-span-3">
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
                            <label for="widget-store" class="label">Магазин (необязательно)</label>
                            <input id="widget-store" name="store" type="text" maxlength="255" class="input" placeholder="Название магазина">
                        </div>
                        <div>
                            <label for="widget-category" class="label">Категория (необязательно)</label>
                            <input id="widget-category" name="category" type="text" maxlength="255" class="input" placeholder="Название категории">
                        </div>
                        <div>
                            <label for="widget-limit" class="label">Строк в рейтинге</label>
                            <input id="widget-limit" name="limit" type="number" min="1" max="200" value="10" class="input">
                        </div>

                        <div>
                            <label for="widget-chart" class="label">Вид</label>
                            <select id="widget-chart" name="chart_type" class="input">
                                @foreach ($chartTypes as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="flex items-end">
                            <button type="submit" class="btn-primary"><x-page.icon name="plus" class="h-4 w-4" /> Добавить виджет</button>
                        </div>
                    </form>
                @endif
            </x-page.section>
        @endif
    </div>

    <script>
        /*
         * Карточки считаются на сервере по правам смотрящего; здесь они только рисуются.
         * Диаграммы строит тот же код, что и в чате (window.createWidgetPanel): ждём загрузки модулей.
         * Тексты вставляются через textContent, разметки из ответа сервера не исполняется.
         */
        const STATUS_TONE = { ok: 'badge-success', empty: 'badge-neutral', forbidden: 'badge-warning', invalid: 'badge-warning', unverified: 'badge-danger' };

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
            table.columns.forEach((column) => {
                const th = make('th', column.numeric ? 'text-right' : '', column.label);
                head.append(th);
            });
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

        const renderCard = (body, card) => {
            body.replaceChildren();

            const head = make('div', 'mb-3 flex flex-wrap items-center gap-2');
            head.append(make('span', STATUS_TONE[card.status] || 'badge-neutral', card.status_label || ''));

            if (card.scope_limited) head.append(make('span', 'badge-info', 'В пределах вашего доступа'));
            if (card.stale) head.append(make('span', 'badge-warning', 'Данные могут быть неполными'));
            if (card.fixed_period) head.append(make('span', 'badge-neutral', 'Период зафиксирован'));

            body.append(head);

            if (card.status !== 'ok') {
                body.append(make('p', 'text-sm leading-6 text-graphite-700', card.message || ''));
            } else {
                let drawn = false;

                if (card.widgets && card.widgets.length && typeof window.createWidgetPanel === 'function' && card.chart_type !== 'table') {
                    const panel = window.createWidgetPanel(card.widgets);
                    if (panel) {
                        body.append(panel);
                        drawn = true;
                    }
                }

                if (card.table) {
                    if (drawn) {
                        const more = make('details', 'mt-3');
                        more.append(make('summary', 'cursor-pointer text-sm font-semibold text-graphite-700', 'Показать таблицу'));
                        more.append(buildTable(card.table));
                        body.append(more);
                    } else {
                        body.append(buildTable(card.table));
                    }
                }
            }

            (card.notes || []).forEach((note) => body.append(make('p', 'mt-3 text-xs leading-5 text-amber-800', note)));

            if (card.method) body.append(make('p', 'mt-3 text-xs leading-5 text-graphite-600', card.method));
        };

        const loadWidgets = () => {
            document.querySelectorAll('[data-dashboard-widget]').forEach((article) => {
                const body = article.querySelector('[data-widget-body]');

                fetch(article.dataset.url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                    .then((response) => {
                        if (! response.ok) throw new Error('status ' + response.status);
                        return response.json();
                    })
                    .then((card) => renderCard(body, card))
                    .catch(() => {
                        // Нет ответа сервера — это «проверить не удалось», а не пустой виджет и не ноль.
                        renderCard(body, { status: 'unverified', status_label: 'Проверить не удалось', message: 'Не удалось получить расчёт виджета. Это не значит, что данных нет: обновите страницу позже.', notes: [] });
                    });
            });
        };

        // Отложенные модули (диаграммы) отработали к DOMContentLoaded.
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', loadWidgets);
        } else {
            loadWidgets();
        }
    </script>
</x-app-layout>

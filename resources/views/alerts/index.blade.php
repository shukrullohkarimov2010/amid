@use('App\Services\Alerts\AlertPresenter')
@use('App\Services\Alerts\MailDelivery')
@use('App\Services\Alerts\ScheduleSlots')
@use('App\Support\DateLabel')
<x-app-layout>
    {{--
        Оповещения и отчёты: три вкладки — правила, события, отчёты по расписанию. Всё — только владельца.
        Данные: $unread, $history (прочитанные), $recent (последние события по правилам), $unreadByRule, $rules, $reports (с запусками),
        $canQuery (открыта ли роли аналитика), $tab (вкладка при открытии), $tabForced (вкладку назначил сервер).
        Состояние правила — сработало, не проверено, в норме, выключено или ещё не проверялось. «Не проверено» — это не «в норме»:
        значения нет, и вывод не делается. Фильтры, поиск и раскрытие строк работают в браузере, остальное — обычные формы.
    --}}
    @php
        $counts = $rules->groupBy(fn ($rule) => AlertPresenter::stateKey($rule))->map->count();
        $unreadGroups = AlertPresenter::groupEvents($unread);
        $readGroups = AlertPresenter::groupEvents($history);
        // Готовые отчёты — в одной ленте с событиями правил, от новых к старым.
        $feed = fn ($groups, $runs) => $groups->map(fn ($group) => ['at' => $group['latest']->triggered_at, 'group' => $group])
            ->concat($runs->map(fn ($run) => ['at' => $run->ran_at, 'run' => $run]))
            ->sortByDesc(fn ($item) => $item['at']->getTimestamp())
            ->values();
        $unreadFeed = $feed($unreadGroups, $reportNotices);
        $readFeed = $feed($readGroups, $readNotices);
        $unreadTotal = $unread->count() + $reportNotices->count();
        $readTotal = $history->count() + $readNotices->count();
        $chips = [
            ['all', 'Все', $rules->count(), null],
            ['triggered', 'Сработало', (int) $counts->get('triggered', 0), 'rd'],
            ['unverified', 'Не проверено', (int) $counts->get('unverified', 0), 'am'],
            ['ok', 'В норме', (int) $counts->get('ok', 0), 'gr'],
            ['off', 'Выключено', (int) $counts->get('off', 0), 'mu'],
        ];

        if ($counts->get('new', 0) > 0) {
            $chips[] = ['new', 'Не проверялось', (int) $counts->get('new'), 'bl'];
        }

        $stateWords = ['triggered' => 'Сработало', 'unverified' => 'Не проверено', 'ok' => 'В норме', 'off' => 'Выключено', 'new' => 'Не проверялось'];
    @endphp

    <x-slot name="header">
        <x-page.header title="Оповещения и отчёты">
            @if ($canQuery)
                <a href="{{ route('alerts.rules.create') }}" class="dx-btn dx-btn-primary" data-dx-new="rule"><x-page.icon name="plus" class="h-4 w-4" /> Новое правило</a>
            @endif
        </x-page.header>
    </x-slot>

    <div class="g-page dx-page"
         x-data="{
            tab: @js($tab), filter: 'all', q: '', evFilter: 'unread',
            rules: @js($rules->map(fn ($rule) => ['state' => AlertPresenter::stateKey($rule), 'name' => mb_strtolower((string) $rule->name)])->values()),
            ruleShows(index) {
                const rule = this.rules[index];
                return (this.filter === 'all' || this.filter === rule.state) && (this.q.trim() === '' || rule.name.includes(this.q.trim().toLowerCase()));
            },
            get rulesVisible() { return this.rules.filter((rule, index) => this.ruleShows(index)).length; },
         }"
         x-init="
            const saved = window.location.hash.slice(1);
            if (! @js($tabForced) && @js(\App\Http\Controllers\Web\AlertsController::TABS).includes(saved)) { tab = saved; }
            $watch('tab', (value) => window.history.replaceState(null, '', '#' + value));
         ">
        @if (! MailDelivery::works() && ($rules->contains(fn ($rule) => $rule->sendsMail()) || $reports->contains(fn ($report) => $report->sendsMail())))
            <x-page.alert type="warning">Почтовый сервер приложения не настроен: письма по этим правилам и отчётам пишутся в журнал и до ящика не доходят. Уведомления в приложении работают. Чтобы письма пришли на вашу почту, администратору нужно указать почтовый сервер в настройках приложения.</x-page.alert>
        @endif

        @unless ($canQuery)
            <x-page.alert type="info">Ваша роль не открывает аналитику продаж, поэтому правила и отчёты создать нельзя. Если они нужны, обратитесь к администратору.</x-page.alert>
        @endunless

        <div class="dx-toolbar">
            <div class="dx-tabs" role="tablist" aria-label="Разделы страницы">
                <button type="button" role="tab" class="dx-tab" :class="{ 'is-on': tab === 'rules' }" :aria-selected="tab === 'rules'" @click="tab = 'rules'" data-dx-tab="rules">Правила</button>
                <button type="button" role="tab" class="dx-tab" :class="{ 'is-on': tab === 'events' }" :aria-selected="tab === 'events'" @click="tab = 'events'" data-dx-tab="events">
                    События
                    @if ($unreadTotal > 0)
                        <span class="dx-badge" data-dx-unread>{{ $unreadTotal }}</span>
                    @endif
                </button>
                <button type="button" role="tab" class="dx-tab" :class="{ 'is-on': tab === 'reports' }" :aria-selected="tab === 'reports'" @click="tab = 'reports'" data-dx-tab="reports">Отчёты</button>
            </div>
        </div>

        {{-- ====================================================== Правила --}}
        <section x-show="tab === 'rules'" @unless ($tab === 'rules') x-cloak @endunless data-dx-panel="rules" aria-label="Правила">
            @if ($rules->isEmpty())
                <x-page.empty icon="alert" title="Правил пока нет" text="Например: «выручка за вчера меньше порога» — проверка каждое утро." />
                @if ($canQuery)
                    <p class="mt-4 text-center"><a href="{{ route('alerts.rules.create') }}" class="dx-btn dx-btn-primary"><x-page.icon name="plus" class="h-4 w-4" /> Создать правило</a></p>
                @endif
            @else
                <div class="dx-filterbar">
                    <div class="dx-chips" role="group" aria-label="Фильтр по состоянию">
                        @foreach ($chips as [$key, $label, $number, $dot])
                            <button type="button" class="dx-filter" :class="{ 'is-on': filter === '{{ $key }}' }" :aria-pressed="filter === '{{ $key }}'" @click="filter = '{{ $key }}'" data-dx-filter="{{ $key }}">
                                @if ($dot)<span class="dx-dot dx-dot-{{ $dot }}"></span>@endif
                                {{ $label }} <span class="dx-filter-n">{{ $number }}</span>
                            </button>
                        @endforeach
                    </div>
                    <label class="dx-search">
                        <x-page.icon name="search" class="h-4 w-4" />
                        <span class="sr-only">Найти правило</span>
                        <input type="search" x-model="q" placeholder="Найти правило" autocomplete="off" data-dx-search>
                    </label>
                </div>

                <div class="dx-table-wrap">
                    <table class="dx-table" data-dx-rules>
                        <thead>
                            <tr>
                                <th scope="col">Правило</th>
                                <th scope="col">Состояние</th>
                                <th scope="col" class="dx-col-value">Значение</th>
                                <th scope="col" class="dx-col-threshold">Порог</th>
                                <th scope="col" class="dx-col-schedule">Проверка</th>
                                <th scope="col">Вкл.</th>
                                <th scope="col"><span class="sr-only">Действия</span></th>
                            </tr>
                        </thead>
                        @foreach ($rules as $rule)
                            @php
                                $key = AlertPresenter::stateKey($rule);
                                $unreadIds = ($unreadByRule[$rule->getKey()] ?? collect())->pluck('id')->all();
                                $lastEvents = $recent[$rule->getKey()] ?? collect();
                                $distance = AlertPresenter::distanceFromThreshold($rule);
                            @endphp
                            <tbody x-data="{ open: false }" data-dx-rule="{{ $rule->getKey() }}" data-state="{{ $key }}" x-show="ruleShows({{ $loop->index }})">
                                <tr class="dx-rule-row {{ $rule->is_active ? '' : 'is-off' }}">
                                    <td class="dx-col-name">
                                        <div class="dx-rule-cell">
                                            <button type="button" class="dx-expand" :class="{ 'is-open': open }" @click="open = ! open" :aria-expanded="open" aria-label="Подробности правила «{{ $rule->name }}»" data-dx-expand>
                                                <x-page.icon name="chevron-right" class="h-4 w-4" />
                                            </button>
                                            <div>
                                                <p class="dx-rule-name">{{ $rule->name }}</p>
                                                <p class="dx-rule-sub">{{ AlertPresenter::ruleScope($rule) }}</p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="dx-col-state"><span class="dx-state dx-state-{{ $key }}" @if ($key === 'unverified' && $rule->last_error) title="{{ $rule->last_error }}" @endif>@if ($key === 'triggered')<span class="dx-dot dx-dot-rd"></span>@elseif ($key === 'unverified')<x-page.icon name="alert" class="h-3.5 w-3.5" />@elseif ($key === 'ok')<x-page.icon name="check" class="h-3.5 w-3.5" />@endif {{ $stateWords[$key] }}</span></td>
                                    <td class="dx-col-value whitespace-nowrap tabular-nums"><span @class(['dx-value-bad' => $key === 'triggered'])>{{ AlertPresenter::lastValue($rule) }}</span></td>
                                    <td class="dx-col-threshold whitespace-nowrap tabular-nums">{{ AlertPresenter::thresholdLabel($rule) }}</td>
                                    <td class="dx-col-schedule whitespace-nowrap">{{ AlertPresenter::scheduleShort($rule) }}</td>
                                    <td class="dx-col-toggle">
                                        <form method="POST" action="{{ route('alerts.rules.toggle', $rule) }}">
                                            @csrf
                                            <button type="submit" role="switch" aria-checked="{{ $rule->is_active ? 'true' : 'false' }}" aria-label="{{ $rule->is_active ? 'Выключить' : 'Включить' }} правило «{{ $rule->name }}»" class="dx-switch {{ $rule->is_active ? 'is-on' : '' }}" data-dx-toggle><span></span></button>
                                        </form>
                                    </td>
                                    <td class="dx-col-menu text-right">
                                        <div class="dx-menu" x-data="{ menu: false }" @click.outside="menu = false" @keydown.escape.window="menu = false">
                                            <button type="button" class="dx-more" @click="menu = ! menu" :aria-expanded="menu" aria-haspopup="menu" aria-label="Действия с правилом «{{ $rule->name }}»" data-dx-menu>
                                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/></svg>
                                            </button>
                                            <div class="dx-menu-list" x-show="menu" x-cloak role="menu">
                                                <form method="POST" action="{{ route('alerts.rules.check', $rule) }}">
                                                    @csrf
                                                    <button type="submit" class="dx-menu-item" role="menuitem"><x-page.icon name="refresh" class="h-4 w-4" /> Проверить сейчас</button>
                                                </form>
                                                <form method="POST" action="{{ route('alerts.rules.mail', $rule) }}">
                                                    @csrf
                                                    <button type="submit" class="dx-menu-item" role="menuitem" data-dx-mail><x-page.icon name="mail" class="h-4 w-4" /> {{ $rule->sendsMail() ? 'Не присылать на почту' : 'Присылать на почту' }}</button>
                                                </form>
                                                <form method="POST" action="{{ route('alerts.rules.destroy', $rule) }}" onsubmit="return confirm('Удалить правило «{{ addslashes($rule->name) }}» вместе с его событиями?');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="dx-menu-item dx-menu-danger" role="menuitem"><x-page.icon name="trash" class="h-4 w-4" /> Удалить</button>
                                                </form>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                                <tr class="dx-detail" x-show="open" x-cloak data-dx-detail>
                                    <td colspan="7">
                                        <div class="dx-detail-row">
                                            <div class="dx-detail-main">
                                                @switch($key)
                                                    @case('triggered')
                                                        <x-page.icon name="alert" class="h-4 w-4 text-rose-700" />
                                                        <strong>{{ $distance ?? 'Условие выполнено' }}</strong>
                                                        <span class="dx-detail-note">{{ AlertPresenter::ruleCondition($rule) }}</span>
                                                        @break
                                                    @case('unverified')
                                                        <x-page.icon name="alert" class="h-4 w-4 text-amber-700" />
                                                        <span>{{ $rule->last_error ?: 'Проверить не удалось: источник данных не ответил.' }}</span>
                                                        @break
                                                    @case('ok')
                                                        <x-page.icon name="check-circle" class="h-4 w-4 text-brand-700" />
                                                        <strong>Условие не выполнено{{ $distance ? ': '.mb_strtolower(mb_substr($distance, 0, 1)).mb_substr($distance, 1) : '' }}</strong>
                                                        @break
                                                    @case('off')
                                                        <x-page.icon name="clock" class="h-4 w-4 text-graphite-500" />
                                                        <span>Правило выключено: по расписанию оно не проверяется. Включите его переключателем в строке.</span>
                                                        @break
                                                    @default
                                                        <x-page.icon name="clock" class="h-4 w-4 text-graphite-500" />
                                                        <span>Правило ещё не проверялось. Нажмите «Проверить снова», не дожидаясь расписания.</span>
                                                @endswitch
                                            </div>
                                            @if ($rule->last_checked_at)
                                                <span class="dx-detail-time">{{ DateLabel::moment($rule->last_checked_at) }}</span>
                                            @endif
                                            <div class="dx-detail-actions">
                                                @if ($unreadIds !== [])
                                                    <form method="POST" action="{{ route('alerts.events.read-many') }}">
                                                        @csrf
                                                        <input type="hidden" name="return_tab" value="rules">
                                                        @foreach ($unreadIds as $id)
                                                            <input type="hidden" name="ids[]" value="{{ $id }}">
                                                        @endforeach
                                                        <button type="submit" class="dx-btn dx-btn-sm" data-dx-read><x-page.icon name="check" class="h-4 w-4" /> Прочитано</button>
                                                    </form>
                                                @endif
                                                <form method="POST" action="{{ route('alerts.rules.check', $rule) }}">
                                                    @csrf
                                                    <button type="submit" class="dx-btn dx-btn-sm" data-dx-check><x-page.icon name="refresh" class="h-4 w-4" /> Проверить снова</button>
                                                </form>
                                            </div>
                                        </div>
                                        <p class="dx-detail-sub">Проверяется: {{ AlertPresenter::ruleCondition($rule) }}. Уведомление: {{ AlertPresenter::channels((array) $rule->channels) }}.</p>
                                        @if ($lastEvents->isNotEmpty())
                                            <ul class="dx-detail-events">
                                                @foreach ($lastEvents as $event)
                                                    <li><span class="dx-dot dx-dot-{{ $event->state === 'triggered' ? 'rd' : 'am' }}"></span> {{ $event->state === 'triggered' ? 'Сработало' : 'Не проверено' }} · {{ DateLabel::moment($event->triggered_at) }}@if ($event->value !== null) · {{ \App\Services\Dashboards\ResultTable::formatValue($rule->measure, (float) $event->value) }}@endif</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </td>
                                </tr>
                            </tbody>
                        @endforeach
                    </table>
                    <div class="dx-empty" x-show="rulesVisible === 0" x-cloak data-dx-nothing>
                        <p class="dx-empty-title">Ничего не найдено</p>
                        <p class="dx-empty-text">Правил с таким состоянием или названием нет.</p>
                        <button type="button" class="dx-btn" @click="filter = 'all'; q = ''">Сбросить</button>
                    </div>
                </div>
                <p class="dx-hint">Правило проверяет показатель по расписанию и сообщает, когда он выходит за порог. Считается по вашим правам, время — {{ ScheduleSlots::timezoneTitle() }}.</p>
            @endif
        </section>

        {{-- ====================================================== События --}}
        <section x-show="tab === 'events'" @unless ($tab === 'events') x-cloak @endunless data-dx-panel="events" aria-label="События">
            <div class="dx-filterbar">
                <div class="dx-chips" role="group" aria-label="Какие события показать">
                    <button type="button" class="dx-filter" :class="{ 'is-on': evFilter === 'unread' }" :aria-pressed="evFilter === 'unread'" @click="evFilter = 'unread'" data-dx-events="unread">Новые <span class="dx-filter-n">{{ $unreadTotal }}</span></button>
                    <button type="button" class="dx-filter" :class="{ 'is-on': evFilter === 'read' }" :aria-pressed="evFilter === 'read'" @click="evFilter = 'read'" data-dx-events="read">Прочитанные <span class="dx-filter-n">{{ $readTotal }}</span></button>
                </div>
                @if ($unreadTotal > 0)
                    <form method="POST" action="{{ route('alerts.events.read-all') }}" x-show="evFilter === 'unread'">
                        @csrf
                        <button type="submit" class="dx-btn" data-dx-read-all><x-page.icon name="check" class="h-4 w-4" /> Отметить все прочитанными</button>
                    </form>
                @endif
            </div>

            <div x-show="evFilter === 'unread'" data-dx-list="unread">
                @if ($unreadFeed->isEmpty())
                    <x-page.empty icon="check-circle" title="Новых событий нет" text="Когда правило сработает, его не удастся проверить или по расписанию придёт отчёт, это появится здесь и на колокольчике в шапке." />
                @else
                    <div class="dx-events">
                        @foreach ($unreadFeed as $item)
                            @if (isset($item['run']))
                                @include('alerts.partials.report-notice', ['run' => $item['run'], 'withRead' => true])
                            @else
                                @include('alerts.partials.event', ['group' => $item['group'], 'withRead' => true])
                            @endif
                        @endforeach
                    </div>
                @endif
            </div>

            <div x-show="evFilter === 'read'" x-cloak data-dx-list="read">
                @if ($readFeed->isEmpty())
                    <x-page.empty icon="file" title="Прочитанных событий пока нет" text="Сюда попадают события и отчёты, которые вы отметили прочитанными. Хранятся последние 20 каждого вида." />
                @else
                    <div class="dx-events">
                        @foreach ($readFeed as $item)
                            @if (isset($item['run']))
                                @include('alerts.partials.report-notice', ['run' => $item['run'], 'withRead' => false])
                            @else
                                @include('alerts.partials.event', ['group' => $item['group'], 'withRead' => false])
                            @endif
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        {{-- ====================================================== Отчёты --}}
        <section x-show="tab === 'reports'" @unless ($tab === 'reports') x-cloak @endunless data-dx-panel="reports" aria-label="Отчёты по расписанию">
            <div class="dx-filterbar">
                <p class="dx-hint !m-0">Отчёт присылает таблицу по расписанию: в приложении и на почту. Числа считаются по вашим правам.</p>
                @if ($canQuery)
                    <a href="{{ route('alerts.reports.create') }}" class="dx-btn dx-btn-primary" data-dx-new="report"><x-page.icon name="plus" class="h-4 w-4" /> Новый отчёт</a>
                @endif
            </div>

            @if ($reports->isEmpty())
                <x-page.empty icon="file" title="Отчётов пока нет" text="Например: «выручка по категориям за вчера» — каждое утро на почту." />
            @else
                <div class="dx-table-wrap">
                    <table class="dx-table" data-dx-reports>
                        <thead>
                            <tr>
                                <th scope="col">Отчёт</th>
                                <th scope="col" class="dx-col-when">Расписание</th>
                                <th scope="col">Последний запуск</th>
                                <th scope="col" class="dx-col-delivery">Доставка</th>
                                <th scope="col">Вкл.</th>
                                <th scope="col"><span class="sr-only">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($reports as $report)
                                @php $last = $report->runs->first(); @endphp
                                <tr class="dx-rule-row {{ $report->is_active ? '' : 'is-off' }}" data-dx-report="{{ $report->getKey() }}">
                                    <td class="dx-col-name">
                                        <a href="{{ route('alerts.reports.show', $report) }}" class="dx-rule-name dx-link">{{ $report->name }}</a>
                                        <p class="dx-rule-sub dx-col-when-sub">{{ AlertPresenter::reportScheduleShort($report) }}</p>
                                    </td>
                                    <td class="dx-col-when whitespace-nowrap">{{ AlertPresenter::reportScheduleShort($report) }}</td>
                                    <td class="dx-col-state">
                                        @if ($last)
                                            <span class="dx-state dx-state-{{ ['ok' => 'ok', 'empty' => 'off', 'forbidden' => 'unverified', 'unverified' => 'triggered'][$last->status] ?? 'off' }}">{{ $last->statusLabel() }}</span>
                                            <p class="dx-rule-sub tabular-nums">{{ DateLabel::moment($last->ran_at) }}</p>
                                        @else
                                            <span class="text-graphite-500">Ещё не запускался</span>
                                        @endif
                                    </td>
                                    <td class="dx-col-delivery">{{ AlertPresenter::channels((array) $report->channels) }}</td>
                                    <td class="dx-col-toggle">
                                        <form method="POST" action="{{ route('alerts.reports.toggle', $report) }}">
                                            @csrf
                                            <button type="submit" role="switch" aria-checked="{{ $report->is_active ? 'true' : 'false' }}" aria-label="{{ $report->is_active ? 'Выключить' : 'Включить' }} отчёт «{{ $report->name }}»" class="dx-switch {{ $report->is_active ? 'is-on' : '' }}" data-dx-toggle><span></span></button>
                                        </form>
                                    </td>
                                    <td class="dx-col-menu text-right">
                                        <div class="dx-menu" x-data="{ menu: false }" @click.outside="menu = false" @keydown.escape.window="menu = false">
                                            <button type="button" class="dx-more" @click="menu = ! menu" :aria-expanded="menu" aria-haspopup="menu" aria-label="Действия с отчётом «{{ $report->name }}»" data-dx-menu>
                                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/></svg>
                                            </button>
                                            <div class="dx-menu-list" x-show="menu" x-cloak role="menu">
                                                <a href="{{ route('alerts.reports.show', $report) }}" class="dx-menu-item" role="menuitem"><x-page.icon name="eye" class="h-4 w-4" /> Открыть</a>
                                                <form method="POST" action="{{ route('alerts.reports.run', $report) }}">
                                                    @csrf
                                                    <button type="submit" class="dx-menu-item" role="menuitem"><x-page.icon name="refresh" class="h-4 w-4" /> Выполнить сейчас</button>
                                                </form>
                                                <form method="POST" action="{{ route('alerts.reports.mail', $report) }}">
                                                    @csrf
                                                    <button type="submit" class="dx-menu-item" role="menuitem" data-dx-mail><x-page.icon name="mail" class="h-4 w-4" /> {{ $report->sendsMail() ? 'Не присылать на почту' : 'Присылать на почту' }}</button>
                                                </form>
                                                <form method="POST" action="{{ route('alerts.reports.destroy', $report) }}" onsubmit="return confirm('Удалить отчёт «{{ addslashes($report->name) }}» вместе с историей запусков?');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="dx-menu-item dx-menu-danger" role="menuitem"><x-page.icon name="trash" class="h-4 w-4" /> Удалить</button>
                                                </form>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
</x-app-layout>

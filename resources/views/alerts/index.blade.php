<x-app-layout>
    {{--
        Оповещения: непрочитанные события, правила и отчёты по расписанию. Всё — только владельца.
        Данные: $unread, $history (прочитанные), $rules, $reports (с запусками), $canQuery (открыта ли роли аналитика).
        Состояние правила — ок, сработало или не проверено. «Не проверено» — это не «ок»: значения нет, и вывод не делается.
    --}}
    <x-slot name="header">
        <x-page.header eyebrow="Оповещения" title="Оповещения и отчёты" description="Правила проверяют показатель по расписанию и сообщают, когда он выходит за порог. Отчёты присылают таблицу по расписанию. Всё считается по вашим правам.">
            @if ($canQuery)
                <a href="{{ route('alerts.rules.create') }}" class="btn-primary btn-sm"><x-page.icon name="plus" class="h-4 w-4" /> Новое правило</a>
                <a href="{{ route('alerts.reports.create') }}" class="btn-secondary btn-sm"><x-page.icon name="plus" class="h-4 w-4" /> Новый отчёт</a>
            @endif
        </x-page.header>
    </x-slot>

    <div class="g-page space-y-6">
        @unless ($canQuery)
            <x-page.alert type="info">Ваша роль не открывает аналитику продаж, поэтому правила и отчёты создать нельзя. Если они нужны, обратитесь к администратору.</x-page.alert>
        @endunless

        <x-page.section title="Новые события" description="Что сработало или не удалось проверить с тех пор, как вы заходили.">
            <x-slot name="actions">
                @if ($unread->isNotEmpty())
                    <form method="POST" action="{{ route('alerts.events.read-all') }}">
                        @csrf
                        <button type="submit" class="btn-secondary btn-sm"><x-page.icon name="check" class="h-4 w-4" /> Отметить все прочитанными</button>
                    </form>
                @endif
            </x-slot>

            @if ($unread->isEmpty())
                <x-page.empty icon="check-circle" title="Новых событий нет" text="Когда правило сработает или его не удастся проверить, событие появится здесь и на колокольчике в шапке." class="!py-8" />
            @else
                <ul class="space-y-3">
                    @foreach ($unread as $event)
                        @include('alerts.partials.event', ['event' => $event, 'withRead' => true])
                    @endforeach
                </ul>
            @endif
        </x-page.section>

        <x-page.section title="Правила" flush>
            @if ($rules->isEmpty())
                <x-page.empty icon="alert" title="Правил пока нет" text="Например: «выручка за вчера меньше порога» — проверка каждое утро." class="!border-0 !bg-transparent" />
            @else
                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Правило</th>
                                <th>Проверка</th>
                                <th>Состояние</th>
                                <th class="hidden lg:table-cell">Значение</th>
                                <th class="hidden lg:table-cell">Проверено</th>
                                <th class="relative text-right"><span class="sr-only">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rules as $rule)
                                <tr @class(['opacity-60' => ! $rule->is_active])>
                                    <td>
                                        <p class="font-semibold text-graphite-950">{{ $rule->name }}</p>
                                        <p class="mt-0.5 max-w-sm text-xs text-graphite-600">{{ \App\Services\Alerts\AlertPresenter::ruleCondition($rule) }}</p>
                                    </td>
                                    <td class="text-graphite-600">
                                        {{ \App\Services\Alerts\AlertPresenter::ruleSchedule($rule) }}
                                        <p class="text-xs">{{ \App\Services\Alerts\AlertPresenter::channels((array) $rule->channels) }}</p>
                                    </td>
                                    <td>
                                        @if (! $rule->is_active)
                                            <span class="badge-neutral">Выключено</span>
                                        @elseif ($rule->last_state === 'triggered')
                                            <span class="badge-danger">Сработало</span>
                                        @elseif ($rule->last_state === 'ok')
                                            <span class="badge-success">Ок</span>
                                        @elseif ($rule->last_state === 'unverified')
                                            <span class="badge-warning" title="{{ $rule->last_error }}">Не проверено</span>
                                        @else
                                            <span class="badge-neutral">Ещё не проверялось</span>
                                        @endif
                                        @if ($rule->last_state === 'unverified' && $rule->last_error)
                                            <p class="mt-1 max-w-xs text-xs text-graphite-600">{{ $rule->last_error }}</p>
                                        @endif
                                    </td>
                                    <td class="hidden tabular-nums lg:table-cell">{{ \App\Services\Alerts\AlertPresenter::lastValue($rule) }}</td>
                                    <td class="hidden whitespace-nowrap tabular-nums text-graphite-600 lg:table-cell">{{ $rule->last_checked_at?->timezone(\App\Services\Alerts\ScheduleSlots::timezone())->format('d.m.Y H:i') ?? '—' }}</td>
                                    <td>
                                        <div class="flex flex-wrap items-center justify-end gap-2">
                                            <form method="POST" action="{{ route('alerts.rules.check', $rule) }}">
                                                @csrf
                                                <button type="submit" class="btn-secondary btn-sm"><x-page.icon name="refresh" class="h-4 w-4" /> Проверить сейчас</button>
                                            </form>
                                            <form method="POST" action="{{ route('alerts.rules.toggle', $rule) }}">
                                                @csrf
                                                <button type="submit" class="btn-ghost btn-sm">{{ $rule->is_active ? 'Выключить' : 'Включить' }}</button>
                                            </form>
                                            <form method="POST" action="{{ route('alerts.rules.destroy', $rule) }}" onsubmit="return confirm('Удалить правило вместе с его событиями?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-ghost btn-icon btn-sm text-rose-700" aria-label="Удалить правило «{{ $rule->name }}»"><x-page.icon name="trash" class="h-4 w-4" /></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-page.section>

        <x-page.section title="Отчёты по расписанию" flush>
            @if ($reports->isEmpty())
                <x-page.empty icon="file" title="Отчётов пока нет" text="Например: «выручка по категориям за вчера» — каждое утро на почту." class="!border-0 !bg-transparent" />
            @else
                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Отчёт</th>
                                <th>Расписание</th>
                                <th>Последний запуск</th>
                                <th class="relative text-right"><span class="sr-only">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($reports as $report)
                                @php $last = $report->runs->first(); @endphp
                                <tr @class(['opacity-60' => ! $report->is_active])>
                                    <td>
                                        <a href="{{ route('alerts.reports.show', $report) }}" class="font-semibold text-graphite-950 hover:text-brand-700">{{ $report->name }}</a>
                                        @unless ($report->is_active)
                                            <span class="badge-neutral ml-1">Выключен</span>
                                        @endunless
                                    </td>
                                    <td class="text-graphite-600">
                                        {{ \App\Services\Alerts\AlertPresenter::reportSchedule($report) }}
                                        <p class="text-xs">{{ \App\Services\Alerts\AlertPresenter::channels((array) $report->channels) }}</p>
                                    </td>
                                    <td>
                                        @if ($last)
                                            <span @class(['badge-success' => $last->status === 'ok', 'badge-neutral' => $last->status === 'empty', 'badge-warning' => $last->status === 'forbidden', 'badge-danger' => $last->status === 'unverified'])>{{ $last->statusLabel() }}</span>
                                            <p class="mt-1 text-xs tabular-nums text-graphite-600">{{ $last->ran_at->timezone(\App\Services\Alerts\ScheduleSlots::timezone())->format('d.m.Y H:i') }}</p>
                                        @else
                                            <span class="text-graphite-500">Ещё не запускался</span>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="flex flex-wrap items-center justify-end gap-2">
                                            <form method="POST" action="{{ route('alerts.reports.run', $report) }}">
                                                @csrf
                                                <button type="submit" class="btn-secondary btn-sm"><x-page.icon name="refresh" class="h-4 w-4" /> Выполнить сейчас</button>
                                            </form>
                                            <form method="POST" action="{{ route('alerts.reports.toggle', $report) }}">
                                                @csrf
                                                <button type="submit" class="btn-ghost btn-sm">{{ $report->is_active ? 'Выключить' : 'Включить' }}</button>
                                            </form>
                                            <form method="POST" action="{{ route('alerts.reports.destroy', $report) }}" onsubmit="return confirm('Удалить отчёт вместе с историей запусков?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-ghost btn-icon btn-sm text-rose-700" aria-label="Удалить отчёт «{{ $report->name }}»"><x-page.icon name="trash" class="h-4 w-4" /></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-page.section>

        @if ($history->isNotEmpty())
            <x-page.section title="Прочитанные события" description="Последние {{ $history->count() }}.">
                <ul class="space-y-3">
                    @foreach ($history as $event)
                        @include('alerts.partials.event', ['event' => $event, 'withRead' => false])
                    @endforeach
                </ul>
            </x-page.section>
        @endif
    </div>
</x-app-layout>

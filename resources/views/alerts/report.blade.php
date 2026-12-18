<x-app-layout>
    {{--
        Отчёт по расписанию и его запуски. Данные: $report, $runs (последние), $selected (открытый запуск).
        Таблица запуска — то, что вернул инструмент по правам владельца; пустой результат так и называется, нулей вместо него нет.
    --}}
    @php
        $result = (array) ($selected?->result ?? []);
        $tz = \App\Services\Alerts\ScheduleSlots::timezone();
    @endphp

    <x-slot name="header">
        <x-page.header eyebrow="Отчёт по расписанию" :title="$report->name" :description="'Присылается '.\App\Services\Alerts\AlertPresenter::reportSchedule($report).' · '.\App\Services\Alerts\AlertPresenter::channels((array) $report->channels).' · время — '.$tz">
            <a href="{{ route('alerts.index') }}" class="btn-secondary btn-sm"><x-page.icon name="arrow-left" class="h-4 w-4" /> К оповещениям</a>
            <form method="POST" action="{{ route('alerts.reports.run', $report) }}">
                @csrf
                <button type="submit" class="btn-primary btn-sm"><x-page.icon name="refresh" class="h-4 w-4" /> Выполнить сейчас</button>
            </form>
        </x-page.header>
    </x-slot>

    <div class="g-page grid gap-6 xl:grid-cols-[minmax(0,1fr)_20rem]">
        <x-page.section :title="$selected ? 'Результат от '.$selected->ran_at->timezone($tz)->format('d.m.Y H:i') : 'Результат'" flush>
            @if ($selected === null)
                <x-page.empty icon="file" title="Отчёт ещё не запускался" text="Он выполнится по расписанию, а увидеть результат сразу можно кнопкой «Выполнить сейчас»." class="!border-0 !bg-transparent" />
            @elseif (in_array($selected->status, ['unverified', 'forbidden'], true))
                <div class="p-5 sm:p-6">
                    <x-page.alert :type="$selected->status === 'forbidden' ? 'warning' : 'error'">
                        <strong>{{ $selected->statusLabel() }}.</strong> {{ $selected->error }}
                    </x-page.alert>
                </div>
            @elseif ($selected->status === 'empty')
                <div class="p-5 sm:p-6">
                    <x-page.alert type="info">{{ $result['message'] ?? 'За период строк нет.' }}</x-page.alert>
                </div>
            @else
                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                @foreach ($result['columns'] ?? [] as $column)
                                    <th @class(['text-right' => $column['numeric'] ?? false])>{{ $column['label'] }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($result['rows'] ?? [] as $row)
                                <tr>
                                    @foreach ($row as $index => $cell)
                                        <td @class(['text-right tabular-nums' => $result['columns'][$index]['numeric'] ?? false])>{{ $cell }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                        @if (! empty($result['footer']))
                            <tfoot>
                                <tr class="font-semibold">
                                    @foreach ($result['footer'] as $index => $cell)
                                        <td @class(['text-right tabular-nums' => $result['columns'][$index]['numeric'] ?? false])>{{ $cell }}</td>
                                    @endforeach
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
                @if (($result['truncated'] ?? false) === true)
                    <p class="px-5 py-3 text-xs text-graphite-600 sm:px-6">Показаны первые {{ count($result['rows'] ?? []) }} строк из {{ $result['total_rows'] ?? '?' }}.</p>
                @endif
            @endif

            @if ($selected && ($result['notes'] ?? []) !== [])
                <div class="space-y-1 px-5 pb-4 text-xs leading-5 text-amber-800 sm:px-6">
                    @foreach ($result['notes'] as $note)
                        <p>{{ $note }}</p>
                    @endforeach
                </div>
            @endif
            @if ($selected && ! empty($result['method']))
                <p class="px-5 pb-5 text-xs leading-5 text-graphite-600 sm:px-6">{{ $result['method'] }}</p>
            @endif
        </x-page.section>

        <x-page.section title="Запуски" description="Последние {{ $runs->count() }}.">
            @if ($runs->isEmpty())
                <p class="text-sm text-graphite-600">Запусков ещё не было.</p>
            @else
                <ul class="space-y-2 text-sm">
                    @foreach ($runs as $run)
                        <li>
                            <a href="{{ route('alerts.reports.show', ['report' => $report, 'run' => $run->id]) }}" @class(['flex items-center justify-between gap-2 rounded-control px-2.5 py-2 hover:bg-graphite-50', 'bg-brand-50' => $selected && $selected->is($run)])>
                                <span class="tabular-nums">{{ $run->ran_at->timezone($tz)->format('d.m.Y H:i') }}</span>
                                <span @class(['badge-success' => $run->status === 'ok', 'badge-neutral' => $run->status === 'empty', 'badge-warning' => $run->status === 'forbidden', 'badge-danger' => $run->status === 'unverified'])>{{ $run->statusLabel() }}</span>
                            </a>
                            @if ($run->mail_sent_at)
                                <p class="px-2.5 text-xs text-graphite-600">письмо отправлено</p>
                            @elseif ($run->mail_error)
                                <p class="px-2.5 text-xs text-rose-700">письмо не отправлено: {{ $run->mail_error }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-page.section>
    </div>
</x-app-layout>

{{--
    Уведомление об отчёте по расписанию: он построен (или не построен), результат открывается по ссылке.
    Данные: $run (запуск с отчётом), $withRead — показывать ли кнопку «Прочитано».
    Сбой оформлен как «не проверено», а не как готовый отчёт: ни цифр, ни выводов в нём нет.
--}}
@use('App\Services\Alerts\AlertPresenter')
@use('App\Support\DateLabel')
@php
    $report = $run->report;
    $failed = in_array($run->status, ['unverified', 'forbidden'], true);
    $result = (array) ($run->result ?? []);
@endphp
<article @class(['dx-event', 'dx-event-report' => ! $failed, 'dx-event-unverified' => $failed, 'is-read' => ! $withRead]) data-dx-notice data-run="{{ $run->getKey() }}">
    <div class="dx-event-main">
        <div class="dx-event-title">
            <span class="dx-event-name">{{ $report?->name }}</span>
            @if ($failed)
                <span class="badge-warning">{{ $run->statusLabel() }}</span>
            @elseif ($run->status === 'empty')
                <span class="badge-neutral">Строк за период нет</span>
            @else
                <span class="badge-success">Отчёт готов</span>
            @endif
            @if (! empty($result['stale']))
                <span class="badge-warning" title="Витрина отстаёт или данные периода неполные">Данные могут быть неполными</span>
            @endif
        </div>
        <p class="dx-event-text">
            @if ($failed)
                Отчёт построить не удалось: {{ $run->error ?: 'источник данных не ответил.' }} Это не значит, что данных нет.
            @elseif ($run->status === 'empty')
                {{ $result['message'] ?? 'За период строк нет.' }}
            @else
                Строк в отчёте: {{ (int) $run->rows_count }}@if (! empty($result['period'])) · период: {{ $result['period'] }}@endif.
            @endif
        </p>
        <p class="dx-event-meta">
            <span class="tabular-nums">{{ DateLabel::moment($run->ran_at) }}</span>
            @if ($run->mail_sent_at)
                · письмо отправлено
            @elseif ($run->mail_error)
                · письмо не отправлено ({{ $run->mail_error }})
            @endif
        </p>
    </div>
    <div class="dx-notice-actions">
        <a href="{{ route('alerts.reports.show', ['report' => $run->report_id, 'run' => $run->getKey()]) }}" class="dx-btn dx-btn-sm" data-dx-notice-open>
            <x-page.icon name="eye" class="h-4 w-4" /> Открыть отчёт
        </a>
        @if ($withRead)
            <form method="POST" action="{{ route('alerts.reports.runs.read', $run) }}">
                @csrf
                <button type="submit" class="dx-btn dx-btn-sm" data-dx-read><x-page.icon name="check" class="h-4 w-4" /> Прочитано</button>
            </form>
        @endif
    </div>
</article>

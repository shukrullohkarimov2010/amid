{{--
    Одно событие правила. Данные: $event (с правилом), $withRead — показывать ли кнопку «Прочитано».
    «Не проверено» оформлено иначе, чем «сработало»: у него нет значения, и оно не сообщает о выполнении условия.
--}}
<li @class(['rounded-control border px-4 py-3', 'border-rose-200 bg-rose-50/60' => $event->state === 'triggered', 'border-amber-200 bg-amber-50/60' => $event->state !== 'triggered'])>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-semibold text-graphite-950">{{ $event->rule?->name }}</span>
                @if ($event->state === 'triggered')
                    <span class="badge-danger">Сработало</span>
                @else
                    <span class="badge-warning">Не проверено</span>
                @endif
                @if ($event->data_stale)
                    <span class="badge-warning" title="Витрина отстаёт или данные периода неполные">Данные могут быть неполными</span>
                @endif
            </div>
            <p class="mt-1.5 text-sm leading-6 text-graphite-800">{{ $event->message }}</p>
            <p class="mt-1.5 text-xs text-graphite-600">
                <span class="tabular-nums">{{ $event->triggered_at->timezone(\App\Services\Alerts\ScheduleSlots::timezone())->format('d.m.Y H:i') }}</span>
                @if ($event->mail_sent_at)
                    · письмо отправлено
                @elseif ($event->mail_error)
                    · письмо не отправлено ({{ $event->mail_error }}); событие сохранено здесь
                @endif
            </p>
        </div>
        @if ($withRead)
            <form method="POST" action="{{ route('alerts.events.read', $event) }}">
                @csrf
                <button type="submit" class="btn-secondary btn-sm"><x-page.icon name="check" class="h-4 w-4" /> Прочитано</button>
            </form>
        @endif
    </div>
</li>

{{--
    Одно событие правила — или несколько одинаковых, сведённых в строку «× 3».
    Данные: $group (latest — самое новое событие, events — все события группы, count), $withRead — показывать ли кнопку «Прочитано».
    «Не проверено» оформлено иначе, чем «сработало»: у него нет значения, и оно не сообщает о выполнении условия.
--}}
@use('App\Support\DateLabel')
@php
    $latest = $group['latest'];
    $count = $group['count'];
    $triggered = $latest->state === 'triggered';
@endphp
<article @class(['dx-event', 'dx-event-triggered' => $triggered, 'dx-event-unverified' => ! $triggered, 'is-read' => ! $withRead]) x-data="{ all: false }" data-dx-event data-count="{{ $count }}">
    <div class="dx-event-main">
        <div class="dx-event-title">
            <span class="dx-event-name">{{ $latest->rule?->name }}</span>
            @if ($triggered)
                <span class="badge-danger">Сработало</span>
            @else
                <span class="badge-warning">Не проверено</span>
            @endif
            @if ($count > 1)
                <span class="dx-times" title="Одно и то же событие повторилось {{ $count }} раза">× {{ $count }}</span>
            @endif
            @if ($latest->data_stale)
                <span class="badge-warning" title="Витрина отстаёт или данные периода неполные">Данные могут быть неполными</span>
            @endif
        </div>
        <p class="dx-event-text">{{ $latest->message }}</p>
        <p class="dx-event-meta">
            <span class="tabular-nums">{{ DateLabel::moment($latest->triggered_at) }}</span>
            @if ($latest->mail_sent_at)
                · письмо отправлено
            @elseif ($latest->mail_error)
                · письмо не отправлено ({{ $latest->mail_error }}); событие сохранено здесь
            @endif
            @if ($count > 1)
                · <button type="button" class="dx-link" @click="all = ! all" :aria-expanded="all" data-dx-repeats><span x-text="all ? 'Скрыть повторы' : 'Показать все {{ $count }}'">Показать все {{ $count }}</span></button>
            @endif
        </p>
        @if ($count > 1)
            <ul class="dx-event-times" x-show="all" x-cloak>
                @foreach ($group['events'] as $event)
                    <li class="tabular-nums">{{ DateLabel::moment($event->triggered_at) }}@if ($event->mail_sent_at) · письмо отправлено @endif</li>
                @endforeach
            </ul>
        @endif
    </div>
    @if ($withRead)
        <form method="POST" action="{{ $count === 1 ? route('alerts.events.read', $latest) : route('alerts.events.read-many') }}" class="dx-event-actions">
            @csrf
            @if ($count > 1)
                @foreach ($group['events'] as $event)
                    <input type="hidden" name="ids[]" value="{{ $event->getKey() }}">
                @endforeach
            @endif
            <button type="submit" class="dx-btn dx-btn-sm" data-dx-read><x-page.icon name="check" class="h-4 w-4" /> Прочитано{{ $count > 1 ? ' ('.$count.')' : '' }}</button>
        </form>
    @endif
</article>

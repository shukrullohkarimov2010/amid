{{--
    Карточки «Состояние данных» вместо рядов нулей: до какого числа есть данные, откуда они,
    а для администратора — как обновляются. Данные читаются из существующих маршрутов
    chat.source-status (все роли) и one-c.sync-status (только администратор), только чтение.
    Загрузка — скелетон; сбой — одна тихая нейтральная заглушка.
    Заполняет resources/js/page-widgets.js (data-card, data-card-value, data-card-hint).
--}}
@php($isAdmin = auth()->user()?->can('manage-one-c') === true)

<section
    {{ $attributes->class(['g-data']) }}
    data-data-state
    data-source-url="{{ route('chat.source-status') }}"
    @if ($isAdmin) data-sync-url="{{ route('one-c.sync-status') }}" @endif
    aria-label="Состояние данных"
>
    <div @class(['g-data-grid', 'is-admin' => $isAdmin]) data-data-cards aria-live="polite" aria-busy="true">
        <article class="g-data-card is-loading" data-card="source" data-tone="neutral">
            <p class="g-data-label"><x-page.icon name="database" class="h-4 w-4" /> {{ $isAdmin ? 'Источник' : 'Состояние' }}</p>
            <span class="g-skeleton g-skeleton-line w-40" aria-hidden="true"></span>
            <span class="g-skeleton g-skeleton-line-sm w-28" aria-hidden="true"></span>
            <p class="g-data-value" data-card-value></p>
            <p class="g-data-hint" data-card-hint></p>
        </article>

        <article class="g-data-card is-loading" data-card="freshness" data-tone="neutral">
            <p class="g-data-label"><span class="g-data-dot" aria-hidden="true"></span> Данные до</p>
            <span class="g-skeleton g-skeleton-line w-32" aria-hidden="true"></span>
            <span class="g-skeleton g-skeleton-line-sm w-24" aria-hidden="true"></span>
            <p class="g-data-value" data-card-value></p>
            <p class="g-data-hint" data-card-hint></p>
            <div class="dstate-bar" aria-hidden="true"><span></span></div>
        </article>

        @if ($isAdmin)
            <article class="g-data-card is-loading" data-card="refresh" data-tone="neutral">
                <p class="g-data-label"><x-page.icon name="refresh" class="h-4 w-4" /> Автообновление</p>
                <span class="g-skeleton g-skeleton-line w-36" aria-hidden="true"></span>
                <span class="g-skeleton g-skeleton-line-sm w-28" aria-hidden="true"></span>
                <p class="g-data-value" data-card-value></p>
                <p class="g-data-hint" data-card-hint></p>
                <span class="g-data-badge" data-card-badge hidden>Не выполняется</span>
            </article>
        @endif
    </div>

    <p class="g-data-error" data-data-error hidden>
        <x-page.icon name="info" class="h-4 w-4 flex-none" /> Состояние данных недоступно
    </p>
</section>

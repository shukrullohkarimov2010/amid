@props(['today' => 0, 'todayLabel' => 'Сегодня:'])

{{--
    Главная карточка страницы: «Спросите ассистента». Поле — обычная форма GET на chat с ?prompt=…
    (работает и без скриптов; чат подставит текст в поле ввода и не отправит его сам).
    Чипы-примеры подбираются по роли и показываются только когда источник данных доступен:
    это решает resources/js/page-widgets.js по ответу chat.source-status. Без данных — спокойная подсказка.
    today — настоящее число запросов; при нуле строка не выводится.
--}}
@php
    $user = auth()->user();
    $chips = match (true) {
        $user?->hasRole('client') => ['Какие продажи были за прошлую неделю?', 'Какие остатки по товару?', 'Найди информацию о возврате товара'],
        $user?->hasRole('marketer') => ['Выручка за прошлую неделю', 'Какой товар больше продаётся за 2 недели', 'Сравни октябрь и сентябрь', 'Динамика продаж за последний месяц'],
        $user?->hasRole('category-manager') => ['Остатки по магазинам', 'Какой товар больше продаётся за 2 недели', 'Выручка за прошлую неделю', 'Сравни октябрь и сентябрь'],
        default => ['Выручка за прошлую неделю', 'Какой товар больше продаётся за 2 недели', 'Остатки по магазинам', 'Сравни октябрь и сентябрь'],
    };

    $count = (int) $today;
    $word = ($count % 10 === 1 && $count % 100 !== 11) ? 'запрос' : (in_array($count % 10, [2, 3, 4], true) && ! in_array($count % 100, [12, 13, 14], true) ? 'запроса' : 'запросов');
@endphp

<section {{ $attributes->class(['g-ask']) }} data-ask data-url="{{ route('chat.source-status') }}" aria-labelledby="ask-title">
    <div class="max-w-4xl">
        <h2 id="ask-title" class="g-ask-title">Спросите ассистента</h2>
        <p class="g-ask-lead">Задайте вопрос своими словами: ответ придёт по данным компании.</p>

        <form action="{{ route('chat') }}" method="get" class="g-ask-form">
            <label for="ask-input" class="sr-only">Ваш вопрос ассистенту</label>
            <input
                id="ask-input"
                name="prompt"
                type="text"
                maxlength="500"
                autocomplete="off"
                class="g-ask-input"
                placeholder="Например: выручка за прошлую неделю"
            >
            <button type="submit" class="g-ask-send" aria-label="Открыть чат с этим вопросом" title="Спросить">
                <x-page.icon name="arrow-right" class="h-5 w-5" />
            </button>
        </form>

        <div class="g-ask-extra" aria-live="polite">
            <div class="g-ask-skeleton" data-ask-skeleton aria-hidden="true">
                <span class="g-skeleton g-skeleton-chip w-40"></span>
                <span class="g-skeleton g-skeleton-chip w-56"></span>
                <span class="g-skeleton g-skeleton-chip w-36"></span>
            </div>

            <ul class="g-ask-chips" data-ask-chips aria-label="Примеры вопросов" hidden>
                @foreach ($chips as $chip)
                    <li><a href="{{ route('chat', ['prompt' => $chip]) }}" class="g-chip">{{ $chip }}</a></li>
                @endforeach
            </ul>

            <p class="g-ask-hint" data-hint="unavailable" hidden>
                <x-page.icon name="info" class="h-4 w-4 flex-none" />
                <span>
                    Сначала подключите и загрузите данные.
                    @can('manage-one-c')
                        <a href="{{ route('one-c.index') }}" class="link">Открыть настройки 1С</a>
                    @else
                        Обратитесь к администратору.
                    @endcan
                </span>
            </p>
            <p class="g-ask-hint" data-hint="error" hidden>
                <x-page.icon name="info" class="h-4 w-4 flex-none" />
                <span>Состояние данных проверить не удалось, но вопрос задать всё равно можно.</span>
            </p>
        </div>

        @if ($count > 0)
            <p class="g-ask-today">{{ $todayLabel }} {{ number_format($count, 0, ',', "\u{00A0}") }} {{ $word }}</p>
        @endif
    </div>
</section>

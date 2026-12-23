@props(['today' => 0, 'todayLabel' => 'Сегодня:', 'variant' => null])

{{--
    Главная карточка страницы: «Спросите ассистента». Поле — обычная форма GET на chat с ?prompt=…
    (работает и без скриптов; чат подставит текст в поле ввода и не отправит его сам).
    Чипы-примеры подбираются по роли и показываются только когда источник данных доступен:
    это решает resources/js/page-widgets.js по ответу chat.source-status. Без данных — спокойная подсказка.
    today — настоящее число запросов; при нуле строка не выводится.
--}}
@php
    $user = auth()->user();
    $store = ['label' => 'Остатки по магазинам', 'prompt' => 'Остатки по магазинам', 'icon' => 'store'];
    $trend = ['label' => 'Динамика продаж', 'prompt' => 'Динамика продаж за последний месяц', 'icon' => 'trend'];
    $compare = ['label' => 'Сравнить месяцы', 'prompt' => 'Сравни октябрь и сентябрь', 'icon' => 'scale'];
    $revenue = ['label' => 'Выручка за неделю', 'prompt' => 'Выручка за прошлую неделю', 'icon' => 'chart'];
    $chips = match (true) {
        $user?->hasRole('client') => [
            ['label' => 'Продажи за неделю', 'prompt' => 'Какие продажи были за прошлую неделю?', 'icon' => 'chart'],
            ['label' => 'Остатки по товару', 'prompt' => 'Какие остатки по товару?', 'icon' => 'store'],
            ['label' => 'Возврат товара', 'prompt' => 'Найди информацию о возврате товара', 'icon' => 'file'],
        ],
        $user?->hasRole('marketer') => [$revenue, ['label' => 'Топ товаров', 'prompt' => 'Какой товар больше продаётся за 2 недели', 'icon' => 'cart'], $compare, $trend],
        $user?->hasRole('category-manager') => [$store, ['label' => 'Топ товаров', 'prompt' => 'Какой товар больше продаётся за 2 недели', 'icon' => 'cart'], $revenue, $compare],
        default => [$store, $trend, $compare],
    };

    $count = (int) $today;
    $word = ($count % 10 === 1 && $count % 100 !== 11) ? 'запрос' : (in_array($count % 10, [2, 3, 4], true) && ! in_array($count % 100, [12, 13, 14], true) ? 'запроса' : 'запросов');
@endphp

<section {{ $attributes->class(['g-ask', 'g-ask--v2' => $variant === 'v2']) }} data-ask data-url="{{ route('chat.source-status') }}" aria-labelledby="ask-title">
    {{-- Волны в правом верхнем углу карточки на телефоне. --}}
    <svg class="g-ask-waves" viewBox="0 0 680 130" preserveAspectRatio="none" fill="none" stroke="currentColor" aria-hidden="true">
        <path d="M0 18C60 -2 140 14 220 52S340 96 420 68S520 12 590 24S650 66 680 80" vector-effect="non-scaling-stroke"/>
        <path d="M60 8C150 2 220 34 290 68S410 112 490 90S600 36 680 58" vector-effect="non-scaling-stroke"/>
        <path d="M230 64C310 100 370 134 440 122S560 64 680 46" vector-effect="non-scaling-stroke"/>
    </svg>

    <div class="{{ $variant === 'v2' ? '' : 'max-w-4xl' }}">
        @if ($variant === 'v2')
            <h2 id="ask-title" class="h-ask-title"><x-page.icon name="waveform" class="h-9 w-9" /> Спросите ассистента</h2>
        @else
            <h2 id="ask-title" class="g-ask-title">Спросите ассистента</h2>
            <p class="g-ask-lead">Задайте вопрос своими словами: ответ придёт по данным компании.</p>
        @endif

        <form action="{{ route('chat') }}" method="get" class="g-ask-form">
            <label for="ask-input" class="sr-only">Ваш вопрос ассистенту</label>
            <input
                id="ask-input"
                name="prompt"
                type="text"
                maxlength="500"
                autocomplete="off"
                class="g-ask-input"
                placeholder="Какая выручка за неделю?"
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
                    <li>
                        <a href="{{ route('chat', ['prompt' => $chip['prompt']]) }}" class="g-chip">
                            @if ($variant === 'v2')
                                <x-page.icon :name="$chip['icon']" class="h-5 w-5" />
                            @endif
                            {{ $chip['label'] }}
                        </a>
                    </li>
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
            <p class="g-ask-today"><x-page.icon name="clock" class="g-ask-clock h-3.5 w-3.5" /> {{ $todayLabel }} {{ number_format($count, 0, ',', "\u{00A0}") }} {{ $word }}</p>
        @endif
    </div>
</section>

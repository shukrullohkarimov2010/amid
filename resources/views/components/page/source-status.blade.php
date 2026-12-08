{{--
    Состояние источника данных — компактная «пилюля» со значком и коротким словом; подробности
    раскрываются по нажатию. Только чтение: страница один раз спрашивает тот же маршрут, что и плашка
    в чате (chat.source-status), и показывает его ответ как есть. Недоступность — спокойный янтарный тон,
    не тревога: на работу с чатом и документами она не влияет.
--}}
<details
    {{ $attributes->class(['g-status']) }}
    data-source-status
    data-url="{{ route('chat.source-status') }}"
    data-state="loading"
>
    <summary class="g-status-pill">
        <span class="g-status-dot" aria-hidden="true"></span>
        <span data-status-label>Проверяем данные…</span>
        <x-page.icon name="info" class="h-4 w-4 flex-none opacity-60" />
        <span class="sr-only">Подробнее о состоянии данных</span>
    </summary>
    <div class="g-status-panel" role="status" aria-live="polite">
        <p class="g-status-title" data-status-title>Проверяем доступность данных</p>
        <p class="g-status-detail" data-status-detail>Запрашиваем состояние источника.</p>
    </div>
</details>

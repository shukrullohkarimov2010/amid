<x-app-layout>
    {{--
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <p class="eyebrow">AI-помощник</p>
                <h1 class="mt-2 text-3xl font-bold tracking-tight text-graphite-950 sm:text-4xl">
                    Чат с данными
                </h1>
                <p class="mt-2 text-graphite-600">Уточняйте показатели, остатки, документы и рабочие процессы.</p>
            </div>
            <button id="clear-chat" type="button" class="button-secondary">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                Очистить
            </button>
        </div>
    </x-slot> --}}

    <div class="chat-layout chat-fullscreen">
    <aside id="chat-sidebar" class="chat-sidebar overflow-hidden border border-graphite-200/80 bg-graphite-50/95 lg:sticky lg:top-0" aria-label="Навигация и история чатов">
        <div class="flex items-center justify-between gap-2 border-b border-graphite-200/80 px-4 py-4" style="min-height:72px">
            <h2 class="text-sm font-bold tracking-tight text-graphite-950">Чаты</h2>
            <div class="flex items-center gap-1">
                {{-- Редкое действие убрано из списка: «Очистить всю историю» живёт в меню шапки, подтверждение — в скрипте. --}}
                <button type="button" id="history-header-menu" class="chat-history-header-btn" aria-label="Действия с историей" aria-haspopup="menu" aria-expanded="false" aria-controls="history-header-menu-list" title="Действия с историей">
                    <svg class="h-5 w-5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/></svg>
                </button>
                <div id="history-header-menu-list" data-menu role="menu" aria-label="Действия с историей" class="chat-history-menu hidden fixed z-50 w-56 rounded-2xl border border-graphite-200 bg-white p-1.5 shadow-lg ring-1 ring-graphite-900/5">
                    <button id="clear-chat" type="button" role="menuitem" class="chat-history-menu-item block w-full rounded-lg px-3 py-2 text-left text-sm font-semibold text-rose-700 hover:bg-rose-50" title="Удалить все чаты (потребуется подтверждение)"><svg class="chat-history-menu-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><path d="M10 11v6"/><path d="M14 11v6"/></svg><span>Очистить всю историю</span></button>
                </div>
                {{-- Кнопка была декоративной: разметка без обработчика, нажатие
                     ничего не делало. Свёрнутое состояние держится на классе
                     у .chat-layout и запоминается между заходами. --}}
                <button type="button" id="collapse-sidebar" class="chat-history-header-btn gap-2 px-2" aria-label="Свернуть панель чатов" aria-controls="chat-sidebar" aria-expanded="true" title="Свернуть панель чатов">
                    {{-- На узком экране история раскрывается во всю ширину, и безымянный значок не читается как «закрыть». --}}
                    <span class="text-sm font-semibold lg:hidden">Закрыть</span>
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5" width="16" height="14" rx="2"/><path d="M9 5v14"/></svg>
                </button>
            </div>
        </div>
        <div class="space-y-2 px-3 pb-2 pt-3">
            <button type="button" id="new-chat" class="chat-history-new" aria-label="Новый чат">
                <svg fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m16.86 4.49 1.69-1.69a1.88 1.88 0 1 1 2.65 2.65L10.58 16.07a4.5 4.5 0 0 1-1.9 1.13L6 18l.8-2.69a4.5 4.5 0 0 1 1.13-1.89l8.93-8.93Zm0 0L19.5 7.13M18 14v4.75A2.25 2.25 0 0 1 15.75 21H5.25A2.25 2.25 0 0 1 3 18.75V8.25A2.25 2.25 0 0 1 5.25 6H10"/></svg>
                Новый чат
            </button>
            <div class="chat-history-search">
                <svg class="chat-history-search-icon" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input id="history-search" type="search" class="chat-history-search-input" placeholder="Поиск чатов" aria-label="Поиск в истории чатов" autocomplete="off">
            </div>
        </div>
        <div id="history-list" class="chat-history-list max-h-[calc(100vh-260px)] overflow-y-auto px-2 pb-4">
            <p class="chat-history-empty">Загрузка истории...</p>
        </div>
    </aside>
    <div class="chat-history-backdrop" id="history-backdrop" aria-hidden="true"></div>

    {{--
        Панель показателей. Существует только на широком экране: ниже 1280px
        колонка сжалась бы до нечитаемой, поэтому там виджеты возвращаются
        внутрь сообщения — оба пути живые, выбор делает JS по медиазапросу.
    --}}
    <aside class="chat-dashboard" id="dashboard-panel" aria-label="Показатели по последнему ответу">
        {{-- Состояние витрины. Место — верх панели; ниже 1280px панели нет, и скрипт
             переносит плашку на её прежнее место над перепиской (#source-banner-slot). --}}
        <div id="source-banner" class="chat-source-banner hidden" role="status" aria-live="polite" data-state="ready">
            <span class="chat-source-banner-icon" aria-hidden="true"></span>
            <div class="chat-source-banner-text">
                <strong id="source-banner-title"></strong>
                <span id="source-banner-detail"></span>
            </div>
        </div>
        <div class="chat-dashboard-body" id="dashboard-body">
            <div class="chat-dashboard-empty" id="dashboard-empty">
                <span class="chat-dashboard-empty-icon">📊</span>
                <p>Задайте вопрос о данных — здесь появятся показатели, графики и таблицы.</p>
            </div>
        </div>
    </aside>

    <div class="chat-container overflow-hidden bg-white">
        {{-- Граница между показателями и чатом: тянется мышью или пальцем,
             стрелками — с клавиатуры, двойной щелчок возвращает ширину
             по умолчанию. Видна только там, где колонка показателей есть. --}}
        <div id="chat-resizer" class="chat-resizer" role="separator" aria-orientation="vertical"
             aria-label="Ширина чата" tabindex="0"
             title="Потяните, чтобы изменить ширину чата. Двойной щелчок — по умолчанию"></div>
        {{-- Header --}}
        <div class="chat-header flex items-center justify-between border-b border-graphite-100 px-5 py-4 sm:px-7">
            <div class="flex items-center gap-3">
                {{-- Вторая половина переключателя. Кнопка в самой панели
                     вместе с панелью и скрывается, поэтому вернуть её нечем —
                     эта живёт в шапке чата и видна всегда. --}}
                <button type="button" id="expand-sidebar" class="chat-sidebar-restore" aria-label="Показать панель чатов" aria-controls="chat-sidebar" aria-expanded="false" title="Показать панель чатов">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><rect x="4" y="5" width="16" height="14" rx="2"/><path d="M9 5v14"/></svg>
                </button>
                <span class="chat-ai-avatar grid h-10 w-10 place-items-center rounded-xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-lg shadow-brand-500/25">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                </span>
                <div>
                    <p class="text-sm font-bold text-graphite-950">Амид AI</p>
                    <p class="mt-0.5 flex items-center gap-1.5 text-xs text-graphite-600">
                        <span id="connection-dot" class="connection-dot"></span>
                        <span id="connection-status">Проверяем соединение</span>
                    </p>
                </div>
            </div>
            <button type="button" id="new-chat-compact" class="chat-new-compact" aria-label="Новый чат">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                Новый чат
            </button>
            <div class="chat-header-actions">
                {{--
                    Источник данных. Виден всегда, а не только внутри ответа:
                    пользователь должен знать, откуда чат берёт числа, ДО того,
                    как задаст вопрос, а не разбирать это по сноске в конце
                    каждого ответа.

                    max-width + truncate ограничивают рост бейджа: длинное имя
                    файла раньше растягивало ряд и выталкивало «Передать»/
                    «Очистить» за правый край шапки. Полное имя остаётся
                    доступным через title (см. renderDatasets в скрипте ниже).
                --}}
                {{-- Открывает то же окно «Источник данных», в котором уже есть
                     своя кнопка «+ Загрузить» — отдельная кнопка загрузки
                     рядом с бейджем была лишней и только теснила шапку. --}}
                <button id="source-badge" type="button"
                        class="chat-source-badge flex min-w-0 items-center gap-1.5 rounded-lg border border-graphite-200 bg-graphite-50 px-3 py-2 text-xs font-semibold text-graphite-700 transition hover:border-brand-300 hover:bg-white"
                        title="Источник данных чата">
                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7c0-1.657 3.582-3 8-3s8 1.343 8 3-3.582 3-8 3-8-1.343-8-3zm0 0v10c0 1.657 3.582 3 8 3s8-1.343 8-3V7M4 12c0 1.657 3.582 3 8 3s8-1.343 8-3"/></svg>
                    <span id="source-badge-text" class="truncate">1С / витрина</span>
                </button>

                {{-- Модель, которая отвечает: локальная или облачная, с названием. Облачная отправляет результаты запросов
                     к витрине на серверы провайдера — вид указан в самом пункте. Список приходит с сервера (/chat/models):
                     облачного пункта нет, пока для него не задан ключ. --}}
                <label class="flex min-w-0 items-center gap-1.5 rounded-lg border border-graphite-200 bg-graphite-50 px-2 py-1.5 text-xs font-semibold text-graphite-700" title="Языковая модель, которая отвечает на вопросы">
                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 19v2m6-2v2M3 9h2m-2 6h2m14-6h2m-2 6h2M7 7h10v10H7z"/></svg>
                    <span class="sr-only">Модель</span>
                    <select id="llm-select" class="max-w-[11rem] truncate border-0 bg-transparent py-0.5 pl-0 pr-5 text-xs font-semibold focus:ring-0" aria-label="Модель, которая отвечает" disabled>
                        <option>Модель…</option>
                    </select>
                </label>

                <input type="file" id="dataset-file-input" class="hidden" accept=".csv,.xls,.xlsx,.xlsm,.doc,.docx">

            </div>
        </div>

        {{-- Место плашки состояния витрины на узком экране; на широком она стоит в панели «Показатели». --}}
        <div id="source-banner-slot"></div>
        {{-- Плашка «Ветка от …»: заполняется скриптом только у открытой ветки (renderBranchBanner), в остальных чатах скрыта. --}}
        <div id="branch-banner" class="chat-branch-banner" role="note" hidden></div>
        {{-- Messages --}}
        <div id="chat-messages" class="chat-messages" aria-live="polite">
            <div id="welcome-message" class="chat-message ai message-enter-active chat-welcome">
                <span class="chat-avatar ai">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                </span>
                <div class="chat-bubble ai">
                    <h2 class="chat-welcome-title">Чем помочь?</h2>
                    <p class="chat-welcome-text">Спросите о продажах, остатках или товарах. Отвечаю по данным компании.</p>
                    <ul class="chat-welcome-list">
                        @if (\App\Services\SqlChat\ViewAccess::allows(auth()->user(), ['sales']))
                        <li><button data-prompt="Какие продажи были за прошлую неделю?" type="button" class="chat-suggestion"><svg fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 18 6-6 4.3 4.3a11.95 11.95 0 0 1 5.82-5.52l2.74-1.22m0 0-5.94-2.28m5.94 2.28-2.28 5.94"/></svg>Продажи за неделю</button></li>
                        @endif
                        @if (\App\Services\SqlChat\ViewAccess::allows(auth()->user(), \App\Services\SqlChat\ViewAccess::WAREHOUSE_VIEWS))
                        <li><button data-prompt="Какие остатки по товару?" type="button" class="chat-suggestion"><svg fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9"/></svg>Остатки товаров</button></li>
                        @endif
                        <li><button data-prompt="Найди информацию о возврате товара" type="button" class="chat-suggestion"><svg fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 15 3 9m0 0 6-6M3 9h12a6 6 0 0 1 0 12h-3"/></svg>Возврат товара</button></li>
                    </ul>
                </div>
            </div>
        </div>

        {{--
            «Что спросить дальше» живёт в самой ленте — под последним ответом,
            а не отдельной полосой над полем ввода (см. showSuggestions в скрипте
            ниже): подсказки относятся к ответу, и рядом с ним их и ищут.
        --}}

        {{-- Input area --}}
        <div class="chat-input-area">
            {{-- Одна скруглённая строка, кнопка-кружок внутри справа, как в привычных чатах.
                 Подсказку клавиш не печатаем: Enter отправляет, Shift+Enter — новая строка. --}}
            <form id="chat-form" class="chat-composer">
                <label for="query-input" class="sr-only">Ваш вопрос</label>
                <textarea
                    id="query-input"
                    name="query"
                    rows="1"
                    maxlength="4000"
                    class="chat-input"
                    placeholder="Спросите о данных компании…"
                    required
                ></textarea>
                <span id="character-count" class="char-count" aria-hidden="true">0</span>
                {{-- Голосовой ввод: кнопка скрыта, пока скрипт не убедится, что браузер умеет распознавать речь. --}}
                <button id="mic-button" type="button" class="chat-mic-btn" hidden aria-pressed="false" aria-label="Голосовой ввод" title="Голосовой ввод">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 15a3 3 0 003-3V6a3 3 0 10-6 0v6a3 3 0 003 3z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M18 11.5a6 6 0 01-12 0M12 17.5V21"/></svg>
                </button>
                <button id="send-button" type="submit" class="chat-send-btn" data-empty="true" aria-label="Отправить сообщение" title="Отправить (Enter)">
                    <svg class="h-[18px] w-[18px]" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.4" d="M12 19V5m-6 6l6-6 6 6"/></svg>
                </button>
            </form>
            <p id="chat-error" class="chat-error hidden" role="alert"></p>
        </div>
    </div>

    </div>

    {{--
        Выбор получателя. Передаётся снимок диалога: получатель прочитает
        переписку вместе с графиками, но дописать в неё не сможет.
    --}}
    <div id="share-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-graphite-950/40 px-4" role="dialog" aria-modal="true" aria-labelledby="share-modal-title">
        <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
            <h2 id="share-modal-title" class="text-lg font-bold text-graphite-950">Передать диалог</h2>
            <p class="mt-1 text-sm text-graphite-600">
                Получатель увидит снимок переписки с графиками. Дописывать в него нельзя,
                числа не пересчитываются.
            </p>

            <label for="share-search" class="mt-4 block text-sm font-medium text-graphite-700">Кому передать</label>
            <input id="share-search" type="search" autocomplete="off" placeholder="Имя или почта"
                   class="mt-1 w-full rounded-lg border border-graphite-200 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none">

            <div id="share-results" class="mt-3 max-h-56 overflow-y-auto rounded-lg border border-graphite-100"></div>

            <p id="share-error" class="mt-3 hidden text-sm text-red-600" role="alert"></p>

            {{--
                Подтверждение передачи. Говорит две разные вещи отдельно:
                диалог ОТПРАВЛЕН и получатель его ЕЩЁ НЕ ОТКРЫВАЛ. Слить
                их в одно «отправлено» значило бы оставить отправителя
                гадать, дошло ли.
            --}}
            <div id="share-done" class="mt-3 hidden rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" role="status"></div>

            <div class="mt-5 flex justify-end gap-2">
                <button type="button" id="share-cancel" class="button-secondary">Отмена</button>
            </div>
        </div>
    </div>

    {{--
        Переключение источника. Активен ровно один: либо подключённая
        1С/витрина, либо один из загруженных файлов — никогда оба разом.
        Загрузка ставит файл в очередь на разбор (см. IngestUploadedDatasetJob),
        поэтому список умеет опрашивать статус «в обработке».
    --}}
    <div id="datasets-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-graphite-950/40 px-4" role="dialog" aria-modal="true" aria-labelledby="datasets-modal-title">
        <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
            <h2 id="datasets-modal-title" class="text-lg font-bold text-graphite-950">Источник данных</h2>
            <p class="mt-1 text-sm text-graphite-600">
                Чат отвечает по одному источнику за раз. Выберите подключённую базу
                или один из загруженных файлов.
            </p>

            <button type="button" id="dataset-select-connected"
                    class="mt-4 flex w-full items-center justify-between rounded-xl border border-graphite-200 px-4 py-3 text-left text-sm font-semibold text-graphite-900 transition hover:border-brand-300 hover:bg-graphite-50">
                <span class="min-w-0">
                    <span class="block">Подключённая база (1С / SQL / витрина)</span>
                    <span id="dataset-connected-detail" class="mt-0.5 block truncate text-xs font-normal text-graphite-500">Проверяем подключение…</span>
                </span>
                <span id="dataset-connected-check" class="hidden text-brand-600">✓</span>
            </button>
            <p id="dataset-mart-note" class="mt-2 hidden text-xs"></p>
            <div id="dataset-sync-row" class="mt-2 hidden items-center gap-3">
                <button type="button" id="dataset-sync-button" class="button-secondary text-xs">Загрузить данные из подключённой базы</button>
                <span id="dataset-sync-status" class="text-xs text-graphite-600"></span>
            </div>

            <div class="mt-4 border-t border-graphite-100 pt-4">
                <div class="flex items-center justify-between">
                    <p class="text-xs font-bold uppercase tracking-wider text-graphite-500">Загруженные файлы</p>
                    <button type="button" id="datasets-upload-trigger" class="text-xs font-semibold text-brand-600 hover:text-brand-700">
                        + Загрузить
                    </button>
                </div>
                <div id="datasets-list" class="mt-2 max-h-72 space-y-2 overflow-y-auto">
                    <p class="py-3 text-sm text-graphite-500">Файлов пока нет.</p>
                </div>
            </div>

            <p id="datasets-error" class="mt-3 hidden text-sm text-red-600" role="alert"></p>

            <div class="mt-5 flex justify-end">
                <button type="button" id="datasets-close" class="button-secondary">Закрыть</button>
            </div>
        </div>
    </div>

    <style>
        @media (min-width: 1280px) {
            .chat-layout { grid-template-columns: 276px minmax(0, 1fr) var(--chat-width, minmax(420px, 520px)); }
            /*
             * Свёрнута только история: показатели и чат остаются. Колонок две — панель с историей
             * убрана из сетки, и с колонкой нулевой ширины показатели оказывались в ней, а чат уезжал
             * в колонку показателей.
             */
            .chat-layout.sidebar-collapsed { grid-template-columns: minmax(0, 1fr) var(--chat-width, minmax(420px, 520px)); }
            .chat-container { position: relative; }
            .chat-resizer {
                position: absolute; top: 0; bottom: 0; left: 0; z-index: 20; width: 10px;
                cursor: col-resize; touch-action: none; background: transparent;
            }
            .chat-resizer::after {
                content: ""; position: absolute; top: 50%; left: 3px; width: 4px; height: 44px;
                transform: translateY(-50%); border-radius: 999px; background: #cfd6cd;
                opacity: 0; transition: opacity .15s ease, background .15s ease;
            }
            .chat-resizer:hover::after, .chat-resizer:focus-visible::after, .chat-layout.is-resizing .chat-resizer::after {
                opacity: 1; background: #347f24;
            }
            .chat-resizer:focus-visible { outline: none; }
            .chat-layout.is-resizing { cursor: col-resize; user-select: none; }
            .chat-layout.is-resizing iframe, .chat-layout.is-resizing canvas { pointer-events: none; }
        }
        @media (max-width: 1279px) {
            .chat-resizer { display: none; }
        }
    </style>

    <script>
        (() => {
            // The server is the single source of truth for history: the browser
            // keeps no durable copy, so a thread reads the same on every device
            // and nothing can drift out of sync.
            // Lets a stale tab be identified instantly: compare this against the
            // view's mtime instead of guessing whether a reload actually landed.
            window.__CHAT_BUILD__ = '{{ filemtime(resource_path('views/chat.blade.php')) }}';
            console.info('[chat] build', window.__CHAT_BUILD__);

            const conversationsEndpoint = '/chat/conversations';
            const conversationEndpoint = (id) => `/chat/conversations/${encodeURIComponent(id)}`;
            const csrfToken = () => document.querySelector('meta[name="csrf-token"]').content;
            // Закрывает историю на узком экране; настоящая версия задана там, где живёт состояние панели.
            let closeSidebarOnNarrowScreen = () => {};
            // Голосовой ввод подключается, когда загрузятся модули страницы (см. mountVoiceInput ниже).
            let voiceInput = null;

            const elements = {
                messages: document.getElementById('chat-messages'), form: document.getElementById('chat-form'),
                input: document.getElementById('query-input'), send: document.getElementById('send-button'),
                clear: document.getElementById('clear-chat'), count: document.getElementById('character-count'),
                error: document.getElementById('chat-error'), status: document.getElementById('connection-status'), dot: document.getElementById('connection-dot'),
                welcome: document.getElementById('welcome-message'),
                branchBanner: document.getElementById('branch-banner'),
                historyList: document.getElementById('history-list'),
                newChat: document.getElementById('new-chat'),
                historySearch: document.getElementById('history-search'),
                historyHeaderMenu: document.getElementById('history-header-menu'),
                layout: document.querySelector('.chat-layout'),
                collapseSidebar: document.getElementById('collapse-sidebar'),
                expandSidebar: document.getElementById('expand-sidebar'),
            };
            let isSending = false;
            let conversations = [];
            let historyFilter = '';
            // Свёрнутые разделы истории (id разделов) помнит браузер: это настройка вида, а не данные.
            const HISTORY_COLLAPSED_KEY = 'amid-ai:history-collapsed';
            const collapsedHistorySections = new Set();
            try {
                const storedSections = JSON.parse(localStorage.getItem(HISTORY_COLLAPSED_KEY) || '[]');
                if (Array.isArray(storedSections)) {
                    storedSections.filter((value) => typeof value === 'string').forEach((value) => collapsedHistorySections.add(value));
                }
            } catch (_) {}
            let activeChatId = null;
            // Сведения о ветке открытого чата ({from_id, from_title, copied}) или null, если чат обычный.
            let currentBranchInfo = null;
            // Номер «экрана»: растёт, когда человек открывает другую беседу или начинает новую.
            // Ответ, который шёл всё это время, больше не имеет права рисоваться на чужом экране —
            // сервер всё равно сохранил его в своей беседе, и он будет там при следующем открытии.
            let viewEpoch = 0;
            let streamController = null;
            let stopRequested = false;
            const SEND_ICON = document.getElementById('send-button').innerHTML;
            const STOP_ICON = '<svg class="h-[18px] w-[18px]" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>';

            const formatTime = () => new Intl.DateTimeFormat('ru-RU', { hour: '2-digit', minute: '2-digit' }).format(new Date());
            const scrollToBottom = () => requestAnimationFrame(() => {
                elements.messages.scrollTo({ top: elements.messages.scrollHeight, behavior: 'smooth' });
            });
            const setError = (message = '') => {
                elements.error.textContent = message;
                elements.error.classList.toggle('hidden', !message);
                if (message) elements.error.classList.remove('hidden');
            };
            const setStatus = (online) => {
                elements.status.textContent = online ? 'Система доступна' : 'Нет соединения';
                elements.dot.className = `connection-dot ${online ? 'online' : 'offline'}`;
            };

            // Unified fetch helper with timeout and error handling.
            //
            // An expired session answers with 302 -> /login, and fetch follows it,
            // so the caller would otherwise see a perfectly fine "200 OK" holding
            // an HTML login page and fail later on .json(). Detect it here and say
            // what actually happened.
            // Выбранная модель: хранится в браузере и уходит с каждым вопросом. null — модель по умолчанию.
            const LLM_KEY = 'amid.llm';
            let selectedLlm = null;
            try { selectedLlm = localStorage.getItem(LLM_KEY) || null; } catch (_) {}

            // Подписи источников ответа: внутренний код («stock_value», «policy») на экран не выводится.
            const SOURCE_LABELS = @json(\App\Support\QuerySources::labels());

            // «claude-sonnet-5-6» → «Claude Sonnet 5.6»; незнакомое имя остаётся как есть.
            function modelName(model) {
                const found = /^claude-([a-z]+)-(\d+)(?:-(\d{1,2}))?(?:-\d{8})?$/.exec(model || '');
                return found
                    ? `Claude ${found[1][0].toUpperCase()}${found[1].slice(1)} ${found[2]}${found[3] ? '.' + found[3] : ''}`
                    : model;
            }

            async function loadLlmChoices() {
                const select = document.getElementById('llm-select');
                if (!select) return;
                try {
                    const response = await fetch('/chat/models', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                    if (!response.ok) throw new Error('models');
                    const data = await response.json();
                    const choices = Array.isArray(data.choices) ? data.choices : [];
                    if (!choices.length) throw new Error('empty');
                    if (!choices.some((choice) => choice.id === selectedLlm)) selectedLlm = null;
                    const current = selectedLlm || data.default;
                    select.innerHTML = '';
                    choices.forEach((choice) => {
                        const option = document.createElement('option');
                        option.value = choice.id;
                        option.textContent = `${choice.label} · ${modelName(choice.model)}` + (choice.web ? ' · интернет' : '');
                        option.title = choice.hint || (choice.kind === 'cloud'
                            ? 'Облачная модель: результаты запросов к данным уходят на серверы провайдера'
                            : 'Локальная модель: данные остаются на сервере');
                        option.selected = choice.id === current;
                        select.append(option);
                    });
                    select.disabled = choices.length < 2;
                    select.title = select.options[select.selectedIndex]?.title || '';
                } catch (_) {
                    select.innerHTML = '<option>Модель по умолчанию</option>';
                    select.disabled = true;
                    selectedLlm = null;
                }
            }

            document.getElementById('llm-select')?.addEventListener('change', (event) => {
                selectedLlm = event.target.value || null;
                try { localStorage.setItem(LLM_KEY, selectedLlm || ''); } catch (_) {}
                event.target.title = event.target.options[event.target.selectedIndex]?.title || '';
            });

            async function apiFetch(url, options = {}, timeoutMs = 10000) {
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), timeoutMs);
                try {
                    const response = await fetch(url, {
                        credentials: 'same-origin',
                        redirect: 'follow',
                        ...options,
                        signal: controller.signal,
                    });

                    if (response.redirected && new URL(response.url).pathname.startsWith('/login')) {
                        throw new Error('Сессия истекла. Войдите заново, чтобы продолжить.');
                    }

                    // The body is read HERE, while the abort timer is still armed.
                    // fetch() resolves as soon as the headers land, so returning the
                    // response and letting the caller await .json() would leave the
                    // body read completely unguarded: a response whose body never
                    // terminates (no Content-Length, connection held open) hangs that
                    // await forever, and no timeout or finally can rescue the caller.
                    const text = await response.text();
                    let data = null;
                    try {
                        data = text === '' ? null : JSON.parse(text);
                    } catch (_) {
                        // Not JSON — an HTML error page, most likely. Callers decide.
                    }

                    return { ok: response.ok, status: response.status, data };
                } catch (error) {
                    if (error.name === 'AbortError') {
                        throw new Error('Сервер не ответил вовремя. Попробуйте ещё раз.');
                    }
                    throw error;
                } finally {
                    clearTimeout(timeout);
                }
            }
            const INPUT_MAX_HEIGHT = 200;
            const INPUT_LIMIT = 4000;
            const autoResize = () => {
                elements.input.style.height = 'auto';
                elements.input.style.height = `${Math.min(elements.input.scrollHeight, INPUT_MAX_HEIGHT)}px`;
                // Полоса прокрутки нужна, только когда текст перерос поле: иначе она
                // рисуется поверх короткого вопроса со стрелками и пугает пустым ползунком.
                elements.input.style.overflowY = elements.input.scrollHeight > INPUT_MAX_HEIGHT ? 'auto' : 'hidden';

                // Счётчик молчит, пока писать далеко от предела: «0» в пустом поле — шум.
                const length = elements.input.value.length;
                elements.count.textContent = `${length} / ${INPUT_LIMIT}`;
                // Число символов показывается, только когда до предела близко.
                elements.count.dataset.state = length >= INPUT_LIMIT * 0.9 ? 'near' : 'idle';
                elements.send.dataset.empty = !isSending && elements.input.value.trim() === '' ? 'true' : 'false';
            };

            /*
             * Подсказки «что спросить дальше».
             *
             * Приходят готовым списком в событии done: их составил сервер
             * и проверил планировщиком. Клиент ничего не придумывает —
             * он только рисует кнопки и отправляет нажатую формулировку
             * дословно. Иначе правка текста на клиенте могла бы увести
             * вопрос с проверенного маршрута.
             */
            // Блок подсказок — часть ленты: стоит сразу под последним ответом и
            // вместе с ним прокручивается. Он один: следующий ответ или новый
            // вопрос снимает прежний.
            let followups = null;
            // Подсказки, показанные под последними двумя ответами этого чата: сервер не предлагает их снова подряд.
            let shownSuggestions = [];

            const clearSuggestions = () => {
                followups?.remove();
                followups = null;
            };

            const showSuggestions = (items) => {
                clearSuggestions();

                const list = Array.isArray(items) ? items.filter((item) => typeof item === 'string' && item.trim() !== '') : [];

                if (! list.length) return;

                shownSuggestions = [...shownSuggestions, ...list].slice(-6);

                const box = document.createElement('div');
                box.className = 'chat-followups';
                box.setAttribute('role', 'group');
                box.setAttribute('aria-label', 'Что спросить дальше');

                const label = document.createElement('span');
                label.className = 'chat-followups-label';
                label.innerHTML = '<svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09zM18.259 8.715L18 9.75l-.259-1.035a3.375 3.375 0 00-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 002.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 002.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 00-2.456 2.456z"/></svg><span>Что спросить дальше</span>';
                box.append(label);

                const row = document.createElement('div');
                row.className = 'chat-followups-list';

                list.forEach((question) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'chat-followup';

                    const text = document.createElement('span');
                    text.textContent = question;
                    button.append(text);

                    button.addEventListener('click', () => {
                        // Нажатие отправляет сразу — так решено при постановке
                        // задачи. Поле ввода заполняется тем же текстом, чтобы
                        // пользователь видел, какой вопрос ушёл.
                        elements.input.value = question;
                        autoResize();
                        clearSuggestions();
                        elements.form.requestSubmit();
                    });
                    row.append(button);
                });

                box.append(row);
                elements.messages.append(box);
                followups = box;
                scrollToBottom();
            };
            // Разметка сообщений вынесена в resources/js/chat-markdown.js:
            // её рисует и эта страница, и страница переданного диалога.
            // Копия здесь разошлась бы с той при первой же правке.
            const renderMarkdown = (value) => window.renderChatMarkdown(value);
            const escapeHtml = (value) => window.escapeChatHtml(value);
            /**
             * Собрать виджеты по метаданным ответа.
             *
             * Панель виджетов, если сервер её прислал; иначе одиночный график —
             * старый путь остаётся рабочим для ответов, где панель не собралась.
             */
            function buildWidgets(meta) {
                if (meta?.widgets?.length && window.createWidgetPanel) {
                    // На этой странице период панели можно менять: страница сама задаёт вопрос заново (см. ai:period-change).
                    const panel = window.createWidgetPanel(meta.widgets, { changePeriod: true });
                    addDashboardSaveToPanel(panel, meta?.frame);

                    return panel;
                }

                if (meta?.chart && window.createAiChart) {
                    return window.createAiChart(meta.chart);
                }

                return null;
            }

            /** Колонка показателей существует только на широком экране. */
            function dashboardIsVisible() {
                const panel = document.getElementById('dashboard-panel');

                return !!panel && panel.offsetParent !== null;
            }

            /**
             * Показать виджеты в колонке, заменив предыдущие.
             *
             * Панель именно заменяется, а не копится: она показывает последний
             * ответ, и накопленные графики за десять вопросов превратили бы её
             * в бесконечную ленту, где непонятно, что к чему относится.
             */
            function showInDashboard(panel) {
                const body = document.getElementById('dashboard-body');
                if (!body) return;

                window.destroyWidgetCharts?.(body);
                body.replaceChildren(panel);
                body.scrollTop = 0;
                document.getElementById('dashboard-hint')?.replaceChildren(
                    document.createTextNode('по последнему ответу'),
                );
            }

            // Заготовка пустой колонки: «Задайте вопрос о данных…».
            const dashboardEmptyTemplate = document.getElementById('dashboard-empty')?.cloneNode(true) ?? null;

            /** Вернуть колонку показателей в пустое состояние. */
            function clearDashboard(hint = 'все виджеты убраны') {
                const body = document.getElementById('dashboard-body');
                if (!body || !dashboardEmptyTemplate) return;

                window.destroyWidgetCharts?.(body);
                body.replaceChildren(dashboardEmptyTemplate.cloneNode(true));
                document.getElementById('dashboard-hint')?.replaceChildren(
                    document.createTextNode(hint),
                );
            }

            /**
             * Ответ по данным, у которого нет ни виджетов, ни графика.
             *
             * Колонка показывает последний ответ. Если у него показателей нет, а прежние остаются, число в чате
             * и период в колонке относятся к разным вопросам. Уточнение и ошибка данных не отвечают — панель
             * им не мешает и остаётся как есть.
             */
            function answerLeavesPanelStale(meta) {
                return meta?.is_data_query === true && meta.source !== 'clarification';
            }

            /**
             * Колонка показателей при смене беседы.
             *
             * Показатели прежней беседы не должны висеть рядом с чужой перепиской: если в открытой
             * беседе нет ответа с виджетами, колонка остаётся пустой, а не показывает чужие числа.
             */
            function resetDashboard() {
                const body = document.getElementById('dashboard-body');
                if (!body || !dashboardEmptyTemplate) return;

                window.destroyWidgetCharts?.(body);
                body.replaceChildren(dashboardEmptyTemplate.cloneNode(true));
                document.getElementById('dashboard-hint')?.replaceChildren(
                    document.createTextNode('по последнему ответу'),
                );
            }

            /**
             * Копирование текста ответа. Clipboard API работает только на защищённой странице
             * (HTTPS или localhost); на обычном HTTP остаётся запасной путь через скрытое поле.
             */
            async function copyToClipboard(value) {
                try {
                    if (navigator.clipboard && window.isSecureContext) {
                        await navigator.clipboard.writeText(value);

                        return true;
                    }
                } catch (_) {
                    // Доступ к буферу запрещён — пробуем запасной путь.
                }

                const field = document.createElement('textarea');
                field.value = value;
                field.setAttribute('readonly', '');
                field.style.cssText = 'position:fixed;top:-1000px;opacity:0';
                document.body.append(field);
                field.select();

                try {
                    return document.execCommand('copy');
                } catch (_) {
                    return false;
                } finally {
                    field.remove();
                }
            }

            function messageNode(role, content, meta = null, serverId = null) {
                const row = document.createElement('div');
                const isUser = role === 'user';
                const isError = role === 'error';
                row.className = `chat-message ${isUser ? 'user' : isError ? 'error' : 'ai'} message-enter`;
                if (!isUser) row.style.animationDelay = '0ms';
                // Сообщение, скопированное в ветку из исходного чата: чуть приглушается (см. .is-branch-copy в app.css).
                if (meta?.branch_copy === true) row.classList.add('is-branch-copy');
                row.dataset.msgRole = role;
                // Серверный номер сообщения нужен кнопке «Ответвить»: у загруженных из истории он известен сразу,
                // у только что полученных по потоку — подтягивается при нажатии (см. resolveServerMessageId).
                if (serverId !== null && serverId !== undefined) row.dataset.messageId = String(serverId);

                const avatar = document.createElement('span');
                avatar.className = `chat-avatar ${isUser ? 'user' : isError ? 'error' : 'ai'}`;
                if (isUser) {
                    avatar.textContent = 'Вы';
                } else if (isError) {
                    avatar.innerHTML = '<svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg>';
                } else {
                    avatar.innerHTML = '<svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>';
                }

                const body = document.createElement('div');
                body.className = `chat-bubble ${isUser ? 'user' : isError ? 'error' : 'ai'}`;

                const text = document.createElement('div');
                text.className = `chat-text ${!isUser && !isError ? 'chat-markdown' : ''}`;
                text.innerHTML = !isUser && !isError ? renderMarkdown(content) : escapeHtml(content);
                body.append(text);

                if (!isUser && !isError && typeof content === 'string' && content !== '') {
                    const actions = document.createElement('div');
                    actions.className = 'chat-actions';

                    const copy = document.createElement('button');
                    copy.type = 'button';
                    copy.className = 'chat-copy';
                    copy.textContent = 'Копировать';
                    copy.setAttribute('aria-label', 'Копировать ответ');
                    copy.addEventListener('click', async () => {
                        const copied = await copyToClipboard(content);
                        copy.textContent = copied ? 'Скопировано' : 'Не удалось скопировать';
                        setTimeout(() => { copy.textContent = 'Копировать'; }, 1800);
                    });
                    actions.append(copy);

                    if (role === 'assistant') {
                        row.chatContent = content;

                        const branch = document.createElement('button');
                        branch.type = 'button';
                        branch.className = 'chat-branch';
                        branch.innerHTML = BRANCH_ICON + '<span class="chat-branch-label">Ответвить</span>';
                        branch.setAttribute('aria-label', 'Ответвить в новом чате');
                        branch.title = 'Ответвить в новом чате';
                        branch.addEventListener('click', () => branchFromMessage(row, branch));
                        actions.append(branch);
                        syncBranchButton(branch);

                        // «В дашборд»: сохраняется не картинка и не числа, а сам запрос — дашборд пересчитает его при открытии.
                        // Кнопка есть только у ответа со сводным запросом: у справки и уточнений сохранять нечего.
                        const frame = meta?.frame;
                        if (frame?.plan?.tool === 'run_pivot_query' && frame.plan.arguments && typeof frame.plan.arguments === 'object') {
                            const save = document.createElement('button');
                            save.type = 'button';
                            save.className = 'chat-copy chat-save-dashboard';
                            save.textContent = 'В дашборд';
                            save.title = 'Сохранить этот запрос виджетом в дашборд';
                            save.setAttribute('aria-label', 'Сохранить запрос в дашборд');
                            save.addEventListener('click', () => openDashboardSaveDialog(frame, save));
                            actions.append(save);
                        }
                    }

                    body.append(actions);
                }

                // Уточняющий вопрос: варианты составил сервер и проверил планировщиком, поэтому
                // кнопка отправляет текст дословно — как подсказки «Что спросить дальше».
                // Клиент ничего не дописывает и не склеивает: правка текста здесь могла бы
                // увести вопрос с проверенного маршрута. Вид задают классы chat-clarify* в app.css.
                if (role === 'assistant' && Array.isArray(meta?.clarification?.options) && meta.clarification.options.length) {
                    const choices = document.createElement('div');
                    choices.className = 'chat-clarify';

                    const hint = document.createElement('span');
                    hint.className = 'chat-clarify-label';
                    hint.textContent = 'Выберите вариант или напишите свой';
                    choices.append(hint);

                    // Один путь отправки для чипа и для своего текста: через общую форму чата.
                    const submitChoice = (value) => {
                        if (!value || isSending) return;

                        elements.input.value = value;
                        autoResize();
                        clearSuggestions();
                        elements.form.requestSubmit();
                    };

                    meta.clarification.options.forEach((option) => {
                        if (typeof option !== 'string' || option.trim() === '') return;

                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'chat-clarify-chip';
                        button.textContent = option;
                        button.addEventListener('click', () => submitChoice(option));
                        choices.append(button);
                    });

                    // «Напишу сам»: варианты не подошли — поле ввода раскрывается прямо в пузыре,
                    // рядом с вопросом, на который человек отвечает.
                    const ownWay = document.createElement('button');
                    ownWay.type = 'button';
                    ownWay.className = 'chat-clarify-own';
                    ownWay.innerHTML = '<span aria-hidden="true">✎</span> Напишу сам';
                    ownWay.addEventListener('click', () => {
                        const opened = choices.querySelector('.chat-clarify-form');

                        if (opened) {
                            opened.querySelector('input').focus();
                            return;
                        }

                        const form = document.createElement('form');
                        form.className = 'chat-clarify-form';

                        const field = document.createElement('input');
                        field.type = 'text';
                        field.className = 'chat-clarify-field';
                        field.maxLength = 4000;
                        field.autocomplete = 'off';
                        field.placeholder = 'Напишите, что именно показать';
                        field.setAttribute('aria-label', 'Ваше уточнение');

                        const send = document.createElement('button');
                        send.type = 'submit';
                        send.className = 'chat-clarify-send';
                        send.textContent = 'Отправить';
                        send.disabled = true;

                        field.addEventListener('input', () => {
                            send.disabled = field.value.trim() === '';
                        });
                        field.addEventListener('keydown', (event) => {
                            if (event.key !== 'Escape') return;

                            form.remove();
                            ownWay.focus();
                        });
                        form.addEventListener('submit', (event) => {
                            event.preventDefault();
                            submitChoice(field.value.trim());
                        });

                        form.append(field, send);
                        choices.append(form);
                        field.focus();
                    });
                    choices.append(ownWay);

                    body.append(choices);
                }

                // График строится сервером из результатов инструментов и
                // приходит готовым описанием. Здесь он только рисуется —
                // ни одно значение на клиенте не вычисляется, иначе на
                // картинке появилось бы число, которого нет в 1С.
                if (role === 'assistant' && meta) {
                    // Описания приходят готовыми с сервера и здесь только
                    // рисуются: ни одно значение на клиенте не вычисляется.
                    const panel = buildWidgets(meta);

                    // Что делать с колонкой, решает chat-panel-state.js. Команда «убери…» оставила её пустой: без этого висели бы
                    // виджеты прошлого ответа, будто ничего не убрано. Ответ по данным без показателей: прежние виджеты
                    // относились бы к другому вопросу и периоду. Ответ без виджетов вообще (уточнение, отказ, «данных нет»,
                    // прогноз, предложение показать доступный период): скелет, поднятый на время ответа, снимается сейчас же,
                    // а не когда закончится всё, что идёт после ответа.
                    const columnAction = window.chatPanelAfterAnswer?.({
                        hasWidgets: !!panel,
                        widgetsReplaced: meta.widgets_replaced === true,
                        leavesStale: answerLeavesPanelStale(meta),
                        visible: dashboardIsVisible(),
                        skeletonShown: !!document.querySelector('#dashboard-body .ai-chart-skeleton'),
                    }) ?? (!panel && dashboardIsVisible()
                        // Модуль ещё не подключён (старая сборка): то же решение прежним способом.
                        ? (meta.widgets_replaced ? 'clear-replaced' : (answerLeavesPanelStale(meta) ? 'clear-stale' : (document.querySelector('#dashboard-body .ai-chart-skeleton') ? 'drop-skeleton' : 'keep')))
                        : 'keep');

                    if (columnAction === 'clear-replaced') {
                        clearDashboard();
                    } else if (columnAction === 'clear-stale') {
                        clearDashboard('для этого ответа показателей нет');
                    } else if (columnAction === 'drop-skeleton') {
                        resetDashboard();
                    }

                    if (panel) {
                        // На широком экране виджеты уходят в свою колонку,
                        // на узком остаются в сообщении: колонка там сжалась
                        // бы до нечитаемой ширины и скрыта стилями.
                        if (dashboardIsVisible()) {
                            showInDashboard(panel);
                        } else {
                            body.append(panel);
                        }
                    }
                }

                if (meta && role === 'assistant') {
                    const details = document.createElement('div');
                    details.className = 'chat-meta';
                    const llmName = meta.llm && meta.llm.model
                        ? `${meta.llm.kind === 'cloud' ? 'Облачная' : 'Локальная'} · ${modelName(meta.llm.model)}`
                        : null;
                    const analystName = meta.analyst && meta.analyst.label
                        ? `${meta.analyst.label}${meta.analyst.web ? ' · с источниками из интернета' : ''}`
                        : null;
                    const source = meta.source === 'llm' && llmName
                        ? (analystName ? `${analystName} · ${llmName}` : llmName)
                        : (meta.source ? (SOURCE_LABELS[meta.source] || 'Другое') : 'Амид AI');
                    const timing = meta.execution_time_ms ? `${meta.execution_time_ms} мс` : '';
                    const time = formatTime();
                    details.innerHTML = `
                        <span class="chat-meta-dot"></span>
                        ${escapeHtml(source)}
                        ${timing ? `<span class="chat-meta-sep" aria-hidden="true">·</span> ${timing}` : ''}
                        <span class="chat-meta-sep" aria-hidden="true">·</span> ${time}
                    `;
                    body.append(details);
                }

                row.append(avatar, body);
                return row;
            }

            // Список этапов: пока ответа нет, пользователь видит, что делает
            // агент и что уже сделано. Пройденный этап отмечается галочкой,
            // неудавшийся — крестиком, и тогда становится понятно, на чём
            // именно всё остановилось.
            function renderStage(row, stage) {
                if (!row) return;

                let list = row.querySelector('.agent-stages');

                if (!list) {
                    list = document.createElement('ul');
                    list.className = 'agent-stages';
                    const text = row.querySelector('#streaming-text');
                    (text && text.parentNode ? text.parentNode : row).insertBefore(list, text || null);
                }

                const id = 'stage-' + stage.id;
                let item = list.querySelector('#' + id);

                if (!item) {
                    item = document.createElement('li');
                    item.id = id;
                    const mark = document.createElement('span');
                    mark.className = 'agent-stage-mark';
                    mark.setAttribute('aria-hidden', 'true');
                    const title = document.createElement('span');
                    title.className = 'agent-stage-title';
                    item.append(mark, title);
                    list.append(item);
                }

                item.querySelector('.agent-stage-title').textContent = stage.title;
                item.dataset.status = stage.status;
            }

            // Когда пошёл текст ответа, перечень этапов больше не нужен:
            // он выполнил свою роль и только отвлекал бы от самого ответа.
            function clearStages(row) {
                const list = row && row.querySelector('.agent-stages');
                if (list) list.remove();
            }

            function createStreamingMessage() {
                const row = document.createElement('div');
                row.className = 'chat-message ai message-enter';
                row.id = 'streaming-message';

                const avatar = document.createElement('span');
                avatar.className = 'chat-avatar ai';
                avatar.innerHTML = '<svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>';

                const body = document.createElement('div');
                body.className = 'chat-bubble ai';

                const text = document.createElement('p');
                text.className = 'chat-text';
                text.id = 'streaming-text';
                body.append(text);

                // Typing indicator
                const indicator = document.createElement('span');
                indicator.className = 'typing-indicator';
                indicator.id = 'typing-indicator';
                indicator.innerHTML = '<span></span><span></span><span></span>';
                body.append(indicator);

                row.append(avatar, body);
                return row;
            }

            // The server returns threads newest-first; this only reshapes them for the
            // renderer. pinned_at отсутствует у старого бэкенда: такой чат просто не закреплён.
            function getChatSessions() {
                return conversations.map((conversation) => ({
                    chat_id: String(conversation.id),
                    title: conversation.title || 'Новый чат',
                    updatedAt: conversation.updated_at || null,
                    pinnedAt: conversation.pinned_at || null,
                    isBranch: conversation.is_branch === true,
                }));
            }
            let historyRequest = 0;
            async function fetchConversations() {
                const request = ++historyRequest;
                try {
                    const response = await apiFetch(conversationsEndpoint, {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    if (request !== historyRequest) return false;
                    if (!response.ok) throw new Error('Не удалось загрузить список чатов.');

                    conversations = Array.isArray(response.data?.conversations) ? response.data.conversations : [];
                    renderHistoryList();
                    return true;
                } catch (_) {
                    if (request !== historyRequest) return false;
                    setError('Не удалось загрузить историю чатов.');
                    renderHistoryList();
                    return false;
                }
            }

            const HISTORY_SECTIONS = [
                { id: 'pinned', title: 'Закреплённые' },
                { id: 'today', title: 'Сегодня' },
                { id: 'yesterday', title: 'Вчера' },
                { id: 'week', title: 'Предыдущие 7 дней' },
                { id: 'month', title: 'Предыдущие 30 дней' },
                { id: 'earlier', title: 'Ранее' },
            ];
            // Значки пунктов меню чата: один стиль (штрих 1,75, 16 px), скринридеру не озвучиваются.
            const menuIcon = (paths) => `<svg class="chat-history-menu-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;
            const MENU_ICONS = {
                pin: menuIcon('<path d="M12 17v5"/><path d="M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1z"/>'),
                unpin: menuIcon('<path d="M12 17v5"/><path d="M15 9.34V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H7.89"/><path d="m2 2 20 20"/><path d="M9 9v1.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h11"/>'),
                open: menuIcon('<path d="M7 17 17 7"/><path d="M7 7h10v10"/>'),
                rename: menuIcon('<path d="M12 20h9"/><path d="M16.376 3.622a1 1 0 0 1 3.002 3.002L7.368 18.635a2 2 0 0 1-.855.506l-2.872.838a.5.5 0 0 1-.62-.62l.838-2.872a2 2 0 0 1 .506-.854z"/>'),
                share: menuIcon('<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.59 13.51 6.83 3.98"/><path d="m15.41 6.51-6.82 3.98"/>'),
                clear: menuIcon('<path d="m7 21-4.3-4.3c-1-1-1-2.5 0-3.4l9.6-9.6c1-1 2.5-1 3.4 0l5.6 5.6c1 1 1 2.5 0 3.4L13 21"/><path d="M22 21H7"/><path d="m5 11 9 9"/>'),
                delete: menuIcon('<path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><path d="M10 11v6"/><path d="M14 11v6"/>'),
            };
            const DOTS_ICON = '<svg class="chat-history-icon" width="16" height="16" viewBox="0 0 24 24" fill="currentColor" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></svg>';
            // Значок ветки перед названием чата в истории: 14 px, штрих 1,75, скринридеру вместо него читается «Ветка».
            const HISTORY_BRANCH_MARK = '<span class="chat-history-branch-mark" title="Ветка" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><circle cx="6" cy="6" r="2.25"/><circle cx="6" cy="18" r="2.25"/><circle cx="18" cy="8" r="2.25"/><path d="M6 8.25v7.5M18 10.25V11a4 4 0 0 1-4 4H6"/></svg></span><span class="sr-only">Ветка. </span>';
            const CHEVRON_ICON ='<svg class="chat-history-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>';

            // Ключ кнопки, на которую после перерисовки списка нужно вернуть фокус.
            let historyFocusKey = null;
            const pinRequestsInFlight = new Set();

            function saveCollapsedHistorySections() {
                try { localStorage.setItem(HISTORY_COLLAPSED_KEY, JSON.stringify([...collapsedHistorySections])); } catch (_) {}
            }
            function historyDateBounds() {
                const startOfToday = new Date();
                startOfToday.setHours(0, 0, 0, 0);
                const startOfYesterday = new Date(startOfToday);
                startOfYesterday.setDate(startOfYesterday.getDate() - 1);
                const startOf7Days = new Date(startOfToday);
                startOf7Days.setDate(startOf7Days.getDate() - 7);
                const startOf30Days = new Date(startOfToday);
                startOf30Days.setDate(startOf30Days.getDate() - 30);

                return [startOfToday.getTime(), startOfYesterday.getTime(), startOf7Days.getTime(), startOf30Days.getTime()];
            }
            // Группы по границам календарных дней (как в ChatGPT): сегодня / вчера / 7 дней / 30 дней / ранее.
            function historyDateSectionId(session, bounds = historyDateBounds()) {
                const updatedAt = session.updatedAt ? new Date(session.updatedAt).getTime() : 0;
                if (updatedAt >= bounds[0]) return 'today';
                if (updatedAt >= bounds[1]) return 'yesterday';
                if (updatedAt >= bounds[2]) return 'week';
                if (updatedAt >= bounds[3]) return 'month';
                return 'earlier';
            }
            const timestampOf = (value) => {
                const time = value ? new Date(value).getTime() : 0;
                return Number.isNaN(time) ? 0 : time;
            };

            function renderHistoryList() {
                const sessions = getChatSessions().filter(
                    (session) => session.title.toLowerCase().includes(historyFilter.toLowerCase())
                );

                // Фокус внутри списка не должен теряться при перерисовке.
                const focusedKey = historyFocusKey ?? (elements.historyList.contains(document.activeElement)
                    ? (document.activeElement.dataset?.focusKey ?? null)
                    : null);
                historyFocusKey = null;

                if (!sessions.length) {
                    elements.historyList.innerHTML = `<p class="chat-history-empty">${historyFilter ? 'Ничего не найдено' : 'Чатов пока нет'}</p>`;
                    return;
                }

                const bounds = historyDateBounds();
                const bySection = new Map(HISTORY_SECTIONS.map((section) => [section.id, []]));
                sessions.forEach((session) => {
                    bySection.get(session.pinnedAt ? 'pinned' : historyDateSectionId(session, bounds)).push(session);
                });
                bySection.get('pinned').sort((a, b) => timestampOf(b.pinnedAt) - timestampOf(a.pinnedAt));
                HISTORY_SECTIONS.forEach((section) => {
                    if (section.id !== 'pinned') {
                        bySection.get(section.id).sort((a, b) => timestampOf(b.updatedAt) - timestampOf(a.updatedAt));
                    }
                });

                elements.historyList.replaceChildren(...HISTORY_SECTIONS.flatMap((section) => {
                    const items = bySection.get(section.id);
                    if (!items.length) {
                        return [];
                    }

                    // При поиске все разделы раскрыты, а сохранённое состояние не трогается.
                    const isCollapsed = !historyFilter && collapsedHistorySections.has(section.id);
                    const hasActive = items.some((session) => session.chat_id === activeChatId);
                    const bodyId = `history-section-${section.id}`;

                    const wrapper = document.createElement('section');
                    wrapper.className = 'chat-history-section';
                    wrapper.dataset.section = section.id;

                    const heading = document.createElement('button');
                    heading.type = 'button';
                    heading.className = `chat-history-group${historyFilter ? ' is-locked' : ''}${isCollapsed && hasActive ? ' has-active' : ''}`;
                    heading.dataset.focusKey = `section:${section.id}`;
                    heading.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
                    heading.setAttribute('aria-controls', bodyId);
                    heading.innerHTML = `<span class="chat-history-group-title"></span>${CHEVRON_ICON}`;
                    heading.querySelector('.chat-history-group-title').textContent = section.title;

                    const body = document.createElement('div');
                    body.id = bodyId;
                    body.className = 'chat-history-section-body';
                    body.hidden = isCollapsed;

                    heading.addEventListener('click', () => {
                        if (historyFilter) return;
                        const nowCollapsed = !collapsedHistorySections.has(section.id);
                        if (nowCollapsed) {
                            collapsedHistorySections.add(section.id);
                        } else {
                            collapsedHistorySections.delete(section.id);
                        }
                        saveCollapsedHistorySections();
                        body.hidden = nowCollapsed;
                        heading.setAttribute('aria-expanded', nowCollapsed ? 'false' : 'true');
                        heading.classList.toggle('has-active', nowCollapsed && items.some((session) => session.chat_id === activeChatId));
                    });

                    body.append(...items.map((session) => {
                        const isActive = session.chat_id === activeChatId;
                        const isPinned = session.pinnedAt !== null;
                        const safeTitle = escapeHtml(session.title);
                        const safeId = escapeHtml(session.chat_id);
                        const menuItemClass = 'chat-history-menu-item block w-full rounded-lg px-3 py-2 text-left text-sm text-graphite-700 hover:bg-graphite-100';
                        const card = document.createElement('div');
                        card.dataset.chatId = session.chat_id;
                        card.className = `chat-history-card chat-history-row${isActive ? ' is-active' : ''}${isPinned ? ' is-pinned' : ''}`;
                        card.innerHTML = `
                            <button type="button" class="chat-history-open chat-history-open-row" data-focus-key="open:${safeId}" title="${safeTitle}"${isActive ? ' aria-current="true"' : ''}>
                                ${session.isBranch ? HISTORY_BRANCH_MARK : ''}
                                <span class="chat-history-title">${safeTitle}</span>
                            </button>
                            <div class="chat-history-actions">
                                <button type="button" class="chat-history-menu-toggle" data-focus-key="menu:${safeId}" aria-label="Меню чата: ${safeTitle}" aria-haspopup="menu" title="Меню чата">${DOTS_ICON}</button>
                                <div data-menu role="menu" class="chat-history-menu hidden fixed z-50 w-56 rounded-2xl border border-graphite-200 bg-white p-1.5 shadow-lg ring-1 ring-graphite-900/5">
                                    <button type="button" role="menuitem" data-action="pin" class="${menuItemClass}">${isPinned ? MENU_ICONS.unpin : MENU_ICONS.pin}<span>${isPinned ? 'Открепить' : 'Закрепить'}</span></button>
                                    <button type="button" role="menuitem" data-action="open" class="${menuItemClass}">${MENU_ICONS.open}<span>Открыть</span></button>
                                    <button type="button" role="menuitem" data-action="rename" class="${menuItemClass}">${MENU_ICONS.rename}<span>Переименовать</span></button>
                                    <button type="button" role="menuitem" data-action="share" class="${menuItemClass}">${MENU_ICONS.share}<span>Передать</span></button>
                                    <button type="button" role="menuitem" data-action="clear" class="${menuItemClass}">${MENU_ICONS.clear}<span>Очистить диалог</span></button>
                                    <div class="my-1.5 h-px bg-graphite-200" role="separator"></div>
                                    <button type="button" role="menuitem" data-action="delete" class="chat-history-menu-item block w-full rounded-lg px-3 py-2 text-left text-sm font-semibold text-rose-700 hover:bg-rose-50">${MENU_ICONS.delete}<span>Удалить</span></button>
                                </div>
                            </div>
                        `;
                        const toggle = card.querySelector('.chat-history-menu-toggle');
                        const menu = card.querySelector('[data-menu]');

                        card.addEventListener('click', (event) => {
                            const target = event.target;
                            if (target.closest('[data-menu]') || target.closest('.chat-history-menu-toggle')) {
                                return;
                            }

                            openConversation(String(session.chat_id));
                        });

                        // Долгое нажатие на телефоне и правая кнопка мыши открывают то же меню, что «···».
                        card.addEventListener('contextmenu', (event) => {
                            event.preventDefault();
                            closeAllHistoryMenus();
                            menu.classList.remove('hidden');
                            placeHistoryMenu(menu, card);
                        });

                        toggle.addEventListener('click', (event) => {
                            event.stopPropagation();
                            const wasOpen = !menu.classList.contains('hidden');
                            closeAllHistoryMenus();
                            if (wasOpen) return;
                            menu.classList.remove('hidden');
                            placeHistoryMenu(menu, toggle);
                        });

                        const actions = {
                            pin: () => togglePinned(session.chat_id, !isPinned),
                            open: () => openConversation(session.chat_id),
                            rename: () => renameConversation(session.chat_id, session.title),
                            share: () => openShareDialog(session.chat_id),
                            clear: () => clearConversationMessages(session.chat_id),
                            delete: () => deleteConversation(session.chat_id),
                        };
                        menu.querySelectorAll('[data-action]').forEach((item) => {
                            item.addEventListener('click', (event) => {
                                event.stopPropagation();
                                menu.classList.add('hidden');
                                actions[item.dataset.action]?.();
                            });
                        });

                        return card;
                    }));

                    wrapper.append(heading, body);
                    return [wrapper];
                }));

                if (focusedKey !== null) {
                    [...elements.historyList.querySelectorAll('[data-focus-key]')]
                        .find((node) => node.dataset.focusKey === focusedKey)
                        ?.focus({ preventScroll: true });
                }
            }

            /**
             * Закрепить или открепить чат. Состояние меняется сразу (оптимистично), PATCH уходит следом;
             * при ошибке прежнее значение возвращается и показывается тост. Пока запрос по этому чату
             * идёт, повторные нажатия игнорируются.
             */
            async function togglePinned(chatId, shouldPin) {
                const id = String(chatId);
                if (pinRequestsInFlight.has(id)) return;

                const conversation = conversations.find((item) => String(item.id) === id);
                if (!conversation) return;

                const previous = conversation.pinned_at ?? null;
                const setPinnedAt = (value) => {
                    const current = conversations.find((item) => String(item.id) === id);
                    if (current) current.pinned_at = value;
                };

                // Строка уезжает в другой раздел: если он свёрнут, раскрываем его, чтобы чат не пропал из вида.
                const targetSection = shouldPin ? 'pinned' : historyDateSectionId(getChatSessions().find((session) => session.chat_id === id) ?? { updatedAt: null });
                if (collapsedHistorySections.delete(targetSection)) saveCollapsedHistorySections();

                pinRequestsInFlight.add(id);
                const optimistic = shouldPin ? new Date().toISOString() : null;
                conversation.pinned_at = optimistic;
                historyFocusKey = `open:${id}`;
                renderHistoryList();

                try {
                    const response = await apiFetch(`${conversationEndpoint(id)}/pin`, {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': csrfToken(),
                        },
                        body: JSON.stringify({ pinned: shouldPin }),
                    });

                    if (!response.ok) {
                        const failure = new Error('http');
                        failure.status = response.status;
                        failure.data = response.data;
                        throw failure;
                    }

                    const saved = response.data?.conversation;
                    setPinnedAt(saved && 'pinned_at' in saved ? (saved.pinned_at ?? null) : optimistic);
                } catch (error) {
                    setPinnedAt(previous);

                    const failedAction = shouldPin ? 'закрепить' : 'открепить';
                    let message = 'Нет связи с сервером. Попробуйте ещё раз.';
                    if (error.status === 409) {
                        message = 'Закрепление недоступно: администратору нужно применить миграции базы данных.';
                    } else if (error.status === 422) {
                        const detail = error.data?.errors?.pinned;
                        message = (Array.isArray(detail) ? detail[0] : detail) || `Не удалось ${failedAction} чат.`;
                    } else if (error.status === 404) {
                        message = 'Чат уже удалён. Обновите страницу.';
                    } else if (error.status === 419) {
                        message = 'Сессия устарела. Обновите страницу и повторите.';
                    } else if (error.status) {
                        message = `Не удалось ${failedAction} чат.`;
                    } else if (String(error.message).startsWith('Сессия истекла')) {
                        message = error.message;
                    }
                    showToast(message, 'warning');
                } finally {
                    pinRequestsInFlight.delete(id);
                }

                renderHistoryList();
            }
            const BRANCH_ICON = '<svg class="chat-branch-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><circle cx="6" cy="6" r="2.25"/><circle cx="6" cy="18" r="2.25"/><circle cx="18" cy="8" r="2.25"/><path d="M6 8.25v7.5M18 10.25V11a4 4 0 0 1-4 4H6"/></svg>';
            let isBranching = false;

            /**
             * Короткое уведомление внизу экрана. Область role="status" создаётся заранее и остаётся
             * в странице, поэтому скринридер озвучивает смену текста; через несколько секунд оно гаснет само.
             */
            const toastRegion = document.createElement('div');
            toastRegion.id = 'chat-toast';
            toastRegion.className = 'chat-toast';
            toastRegion.setAttribute('role', 'status');
            toastRegion.setAttribute('aria-live', 'polite');
            document.body.append(toastRegion);
            let toastTimer = null;
            function showToast(message, kind = 'success') {
                clearTimeout(toastTimer);
                toastRegion.textContent = message;
                toastRegion.dataset.kind = kind;
                toastRegion.classList.add('is-visible');
                toastTimer = setTimeout(() => toastRegion.classList.remove('is-visible'), kind === 'success' ? 3000 : 5000);
            }

            /** Кнопка «Ответвить» доступна, только когда диалог сохранён на сервере и ответ не идёт. */
            function syncBranchButton(button) {
                const reason = isSending ? 'Дождитесь окончания ответа'
                    : (isBranching ? 'Создаю ветку…' : (activeChatId === null ? 'Диалог ещё не сохранён' : ''));
                button.disabled = reason !== '';
                button.setAttribute('aria-disabled', reason !== '' ? 'true' : 'false');
                button.title = reason || 'Ответвить в новом чате';
                button.classList.toggle('is-busy', isBranching && button.dataset.busy === '1');
            }
            function syncBranchButtons() {
                elements.messages?.querySelectorAll('.chat-branch').forEach(syncBranchButton);
            }

            /**
             * Серверный id ответа. У сообщений из истории он уже в data-message-id. У ответа, полученного
             * по потоку, id в браузере нет (событие done его не несёт), поэтому перед веткой берётся
             * актуальный список сообщений диалога и n-й ответ ассистента в ленте сопоставляется с n-м
             * ответом ассистента на сервере. Если числа не совпали (например, остановленный ответ сервер
             * сохранил, а лента показала ошибку), сопоставление идёт по тексту ответа.
             */
            async function resolveServerMessageId(row, chatId) {
                if (row.dataset.messageId) return row.dataset.messageId;

                const response = await apiFetch(conversationEndpoint(chatId), {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (response.status === 404) throw new Error('Этот чат больше не существует.');
                if (!response.ok) throw new Error('Не удалось получить ответ с сервера. Повторите позже.');

                const stored = (Array.isArray(response.data?.messages) ? response.data.messages : [])
                    .filter((message) => message.role === 'assistant');
                const rows = [...elements.messages.querySelectorAll('.chat-message[data-msg-role="assistant"]')];
                const normalize = (value) => String(value ?? '').replace(/\r\n?/g, '\n').replace(/\s+/g, ' ').trim();

                if (rows.length === stored.length) {
                    rows.forEach((node, index) => {
                        if (!node.dataset.messageId && stored[index]?.id != null) node.dataset.messageId = String(stored[index].id);
                    });
                } else {
                    const used = new Set();
                    rows.forEach((node) => {
                        if (node.dataset.messageId) {
                            used.add(String(node.dataset.messageId));
                            return;
                        }
                        const match = stored.find((message) => ! used.has(String(message.id)) && normalize(message.content) === normalize(node.chatContent));
                        if (match) {
                            node.dataset.messageId = String(match.id);
                            used.add(String(match.id));
                        }
                    });
                }

                return row.dataset.messageId || null;
            }

            /**
             * «Ответвить в новом чате»: сервер копирует переписку до этого ответа включительно в новый диалог,
             * страница переключается на него. Исходный диалог не меняется. Дальше вопросы уходят с
             * conversation_id ветки (activeChatId): локальной копии переписки клиент не хранит.
             */
            // Кнопка «В дашборд» в шапке панели виджетов, рядом с «Во весь экран»: панель — то, на что смотрят, и сохранять
            // хочется её. Тот же диалог, что под текстом ответа; кнопка есть только там, где у ответа есть сводный запрос.
            function addDashboardSaveToPanel(panel, frame) {
                const bar = panel?.querySelector?.('.ai-panel-bar');
                if (!bar || frame?.plan?.tool !== 'run_pivot_query' || !frame.plan.arguments || typeof frame.plan.arguments !== 'object') return;

                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'ai-panel-btn ai-panel-save';
                button.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span>В дашборд</span>';
                button.title = 'Сохранить этот запрос виджетом в дашборд';
                button.addEventListener('click', () => openDashboardSaveDialog(frame, button));
                bar.append(button);
            }

            // Диалог «В дашборд»: выбрать свой дашборд или завести новый и назвать виджет. Запрос берётся из кадра ответа;
            // сервер повторно проверяет его (WidgetSpec) и отказывает, если дашборд не сможет показать те же числа.
            async function openDashboardSaveDialog(frame, opener) {
                document.querySelector('.dash-save-overlay')?.remove();

                const overlay = document.createElement('div');
                overlay.className = 'dash-save-overlay';
                overlay.setAttribute('role', 'dialog');
                overlay.setAttribute('aria-modal', 'true');
                overlay.setAttribute('aria-label', 'Сохранить в дашборд');

                const box = document.createElement('form');
                box.className = 'dash-save-box';
                const close = () => { overlay.remove(); opener?.focus(); };

                const heading = document.createElement('h3');
                heading.className = 'dash-save-title';
                heading.textContent = 'Сохранить в дашборд';

                const field = (labelText, control) => {
                    const wrap = document.createElement('label');
                    wrap.className = 'dash-save-field';
                    const caption = document.createElement('span');
                    caption.textContent = labelText;
                    wrap.append(caption, control);
                    return wrap;
                };

                const target = document.createElement('select');
                target.className = 'dash-save-input';
                const newTitle = document.createElement('input');
                newTitle.className = 'dash-save-input';
                newTitle.maxLength = 160;
                newTitle.placeholder = 'Например: Продажи по магазинам';
                const widgetTitle = document.createElement('input');
                widgetTitle.className = 'dash-save-input';
                widgetTitle.maxLength = 160;
                widgetTitle.value = String(frame.question || '').slice(0, 160);
                const newField = field('Название нового дашборда', newTitle);
                const status = document.createElement('p');
                status.className = 'dash-save-status';
                status.setAttribute('role', 'status');

                const actionsRow = document.createElement('div');
                actionsRow.className = 'dash-save-actions';
                const cancel = document.createElement('button');
                cancel.type = 'button';
                cancel.className = 'dash-save-cancel';
                cancel.textContent = 'Отмена';
                cancel.addEventListener('click', close);
                const submit = document.createElement('button');
                submit.type = 'submit';
                submit.className = 'dash-save-submit';
                submit.textContent = 'Сохранить';
                actionsRow.append(cancel, submit);

                box.append(heading, field('Куда сохранить', target), newField, field('Название виджета', widgetTitle), status, actionsRow);
                overlay.append(box);
                overlay.addEventListener('click', (event) => { if (event.target === overlay) close(); });
                overlay.addEventListener('keydown', (event) => { if (event.key === 'Escape') close(); });
                document.body.append(overlay);

                const syncTarget = () => { newField.hidden = target.value !== 'new'; };
                target.addEventListener('change', syncTarget);

                box.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    if (target.value === 'new' && newTitle.value.trim() === '') {
                        status.textContent = 'Назовите новый дашборд.';
                        newTitle.focus();
                        return;
                    }

                    submit.disabled = true;
                    status.textContent = 'Сохраняю…';

                    const body = { widget: { title: widgetTitle.value.trim(), tool: frame.plan.tool, arguments: frame.plan.arguments } };
                    if (target.value === 'new') body.new_title = newTitle.value.trim();
                    else body.dashboard_id = Number(target.value);

                    try {
                        const response = await apiFetch('/dashboards/widgets', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrfToken() },
                            body: JSON.stringify(body),
                        }, 20000);
                        const payload = response.data || {};

                        if (!response.ok) {
                            status.textContent = window.readableText(payload.message, 'Не удалось сохранить. Обновите страницу и повторите.');
                            submit.disabled = false;
                            return;
                        }

                        status.textContent = '';
                        const done = document.createElement('a');
                        done.href = payload.dashboard.url;
                        done.target = '_blank';
                        done.rel = 'noopener';
                        done.className = 'dash-save-link';
                        done.textContent = `Сохранено в «${payload.dashboard.title}». Открыть дашборд`;
                        status.replaceChildren(done);
                        submit.hidden = true;
                        cancel.textContent = 'Закрыть';
                    } catch (error) {
                        status.textContent = error?.message || 'Не удалось сохранить: нет связи с сервером.';
                        submit.disabled = false;
                    }
                });

                // «Новый дашборд» доступен сразу, список своих подгружается следом и встаёт перед ним.
                const fresh = document.createElement('option');
                fresh.value = 'new';
                fresh.textContent = 'Новый дашборд…';
                target.append(fresh);
                syncTarget();
                newTitle.focus();

                try {
                    const response = await apiFetch('/dashboards/options', { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    const list = response.ok ? (response.data?.dashboards || []) : [];
                    for (const item of list) {
                        const option = document.createElement('option');
                        option.value = String(item.id);
                        option.textContent = item.title;
                        target.insertBefore(option, fresh);
                    }
                    if (list.length > 0) {
                        target.value = String(list[0].id);
                        syncTarget();
                        target.focus();
                    }
                } catch (error) {
                    status.textContent = 'Список дашбордов не загрузился: можно завести новый.';
                }

            }

            async function branchFromMessage(row, button) {
                if (isSending || isBranching || activeChatId === null) return;

                const sourceChatId = activeChatId;
                const epoch = viewEpoch;
                isBranching = true;
                button.dataset.busy = '1';
                button.querySelector('.chat-branch-label')?.replaceChildren(document.createTextNode('Создаю ветку…'));
                syncBranchButtons();

                try {
                    const messageId = await resolveServerMessageId(row, sourceChatId);
                    if (! messageId) throw new Error('Не удалось определить этот ответ на сервере. Обновите чат и повторите.');

                    const response = await apiFetch(`${conversationEndpoint(sourceChatId)}/branch`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': csrfToken(),
                        },
                        body: JSON.stringify({ message_id: Number(messageId) }),
                    }, 30000);

                    if (response.status === 404) throw new Error('Исходный чат или ответ уже не существует. Обновите страницу.');
                    if (response.status === 422) throw new Error('Не удалось ответвиться от этого ответа. Обновите чат и повторите.');
                    if (response.status === 419) throw new Error('Сессия устарела. Обновите страницу и повторите.');
                    if (! response.ok) throw new Error('Не удалось создать ветку. Повторите позже.');

                    const created = response.data?.conversation;
                    if (! created || created.id === undefined || created.id === null) {
                        throw new Error('Не удалось создать ветку. Повторите позже.');
                    }

                    // Запись попадает в историю до ответа списка с сервера, поэтому ветка помечается сразу.
                    conversations = [{ ...created, is_branch: true }, ...conversations.filter((item) => String(item.id) !== String(created.id))];
                    isBranching = false;

                    if (epoch === viewEpoch) {
                        await openConversation(String(created.id));
                        elements.input.focus();
                    } else {
                        renderHistoryList();
                    }

                    showToast('Ветка создана');
                    fetchConversations();
                } catch (error) {
                    const message = error instanceof TypeError
                        ? 'Нет связи с сервером. Проверьте подключение и повторите.'
                        : window.readableText(error.message, 'Не удалось создать ветку. Повторите позже.');
                    showToast(message, 'warning');
                } finally {
                    isBranching = false;
                    delete button.dataset.busy;
                    button.querySelector('.chat-branch-label')?.replaceChildren(document.createTextNode('Ответвить'));
                    syncBranchButtons();
                }
            }

            /** Слово «сообщение» в нужной форме: 1 сообщение, 2 сообщения, 5 сообщений, 11 сообщений, 21 сообщение. */
            function messagesWord(count) {
                const lastTwo = count % 100;
                const last = count % 10;
                if (lastTwo >= 11 && lastTwo <= 14) return 'сообщений';
                if (last === 1) return 'сообщение';
                if (last >= 2 && last <= 4) return 'сообщения';
                return 'сообщений';
            }

            /** Всё, что не похоже на описание ветки, считается отсутствием ветки (старый ответ сервера). */
            function normalizeBranchInfo(value) {
                if (!value || typeof value !== 'object' || Array.isArray(value)) return null;

                const hasSource = value.from_id !== null && value.from_id !== undefined && value.from_id !== '';

                return {
                    from_id: hasSource ? String(value.from_id) : null,
                    from_title: typeof value.from_title === 'string' ? value.from_title.trim() : '',
                    copied: Number.isFinite(Number(value.copied)) ? Number(value.copied) : 0,
                };
            }

            /** Плашка над лентой: «Ветка от «…»» и ссылка на исходный чат (или пометка, что его уже нет). */
            function renderBranchBanner() {
                const banner = elements.branchBanner;
                if (!banner) return;

                const info = currentBranchInfo;
                if (!info) {
                    banner.hidden = true;
                    banner.replaceChildren();
                    return;
                }

                const icon = document.createElement('span');
                icon.className = 'chat-branch-banner-icon';
                icon.innerHTML = BRANCH_ICON;

                const text = document.createElement('span');
                text.className = 'chat-branch-banner-text';
                const label = info.from_title ? `Ветка от «${info.from_title}»` : 'Ветка от другого чата';
                text.textContent = label;
                text.title = label;

                banner.replaceChildren(icon, text);

                if (info.from_id !== null) {
                    const sourceId = info.from_id;
                    const open = document.createElement('button');
                    open.type = 'button';
                    open.className = 'chat-branch-banner-link';
                    open.textContent = 'Открыть исходный чат';
                    open.addEventListener('click', () => openConversation(sourceId));
                    banner.append(open);
                } else {
                    const gone = document.createElement('span');
                    gone.className = 'chat-branch-banner-gone';
                    gone.textContent = 'исходный чат удалён';
                    banner.append(gone);
                }

                banner.hidden = false;
            }

            function setBranchInfo(value) {
                currentBranchInfo = normalizeBranchInfo(value);
                renderBranchBanner();
            }

            /** Разделитель после скопированной части ветки; дальше в ленту добавляются уже собственные сообщения ветки. */
            function branchDividerNode(copiedCount) {
                const text = `Здесь началась ветка · скопировано ${copiedCount} ${messagesWord(copiedCount)}`;
                const divider = document.createElement('div');
                divider.className = 'chat-branch-divider';
                divider.setAttribute('role', 'separator');
                divider.setAttribute('aria-label', text);

                const label = document.createElement('span');
                label.className = 'chat-branch-divider-label';
                label.textContent = text;

                const before = document.createElement('span');
                before.className = 'chat-branch-divider-line';
                const after = before.cloneNode();

                divider.append(before, label, after);

                return divider;
            }

            async function openConversation(chatId) {
                closeSidebarOnNarrowScreen();
                const normalizedChatId = String(chatId);
                activeChatId = normalizedChatId;
                shownSuggestions = [];
                viewEpoch++;
                const epoch = viewEpoch;
                clearSuggestions();
                setError();
                // By id, not by the cached node: "Новый чат" renders a clone.
                document.getElementById('welcome-message')?.remove();
                renderHistoryList();
                const loading = document.createElement('p');
                loading.className = 'chat-loading';
                loading.textContent = 'Загрузка переписки...';
                window.destroyWidgetCharts?.(elements.messages);
                resetDashboard();
                elements.messages.replaceChildren(loading);
                // Плашка прежнего чата не должна висеть над новым, пока он грузится.
                setBranchInfo(null);

                try {
                    const response = await apiFetch(conversationEndpoint(normalizedChatId), {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });

                    // Пока шла загрузка, человек открыл другую беседу: этот ответ уже не нужен.
                    if (epoch !== viewEpoch) return;

                    if (response.status === 404) throw new Error('Этот чат больше не существует.');
                    if (!response.ok) throw new Error('Не удалось загрузить переписку.');

                    const messages = Array.isArray(response.data?.messages) ? response.data.messages : [];

                    elements.messages.replaceChildren();
                    setBranchInfo(response.data?.conversation?.branch);

                    // Разделитель встаёт сразу за последним скопированным сообщением; новые сообщения ветки
                    // дописываются в конец ленты, то есть всегда ниже него.
                    const copiedFlags = messages.map((message) => message?.meta?.branch_copy === true);
                    const copiedCount = copiedFlags.filter(Boolean).length;
                    const lastCopiedIndex = copiedFlags.lastIndexOf(true);
                    messages.forEach((message, index) => {
                        elements.messages.append(messageNode(message.role, message.content, message.meta, message.id));
                        if (index === lastCopiedIndex) elements.messages.append(branchDividerNode(copiedCount));
                    });
                    retireClarifications(true);

                    // По умолчанию строка сообщения прозрачна (.chat-message { opacity: 0 }), и видимой её
                    // делает класс message-enter-active. Новое сообщение получает его в appendMessage,
                    // а открытая из истории переписка — нигде: после перезагрузки страницы диалог был на
                    // месте, но невидим.
                    requestAnimationFrame(() => {
                        elements.messages.querySelectorAll('.chat-message').forEach((node) => node.classList.add('message-enter-active'));
                    });
                } catch (error) {
                    if (epoch !== viewEpoch) return;

                    elements.messages.replaceChildren();
                    setBranchInfo(null);
                    setError(window.readableText(error.message));
                    elements.messages.append(messageNode('error', window.readableText(error.message)));
                } finally {
                    // Belt and braces: whatever happened above, the spinner goes.
                    // Leaving it stuck is worse than showing an empty thread.
                    loading.remove();
                }

                elements.input.value = '';
                autoResize();
                scrollToBottom();
            }
            async function renameConversation(chatId, currentTitle) {
                const title = prompt('Новое название чата', currentTitle);
                if (title === null) return;

                const trimmed = title.trim();
                if (!trimmed || trimmed === currentTitle) return;

                try {
                    const response = await apiFetch(conversationEndpoint(chatId), {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': csrfToken(),
                        },
                        body: JSON.stringify({ title: trimmed }),
                    });
                    if (!response.ok) throw new Error('Не удалось переименовать чат.');

                    await fetchConversations();
                } catch (error) {
                    setError(window.readableText(error.message));
                }
            }
            async function deleteConversation(chatId) {
                if (!confirm('Удалить этот чат? Действие необратимо.')) return;

                try {
                    const response = await apiFetch(conversationEndpoint(chatId), {
                        method: 'DELETE',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': csrfToken(),
                        },
                    });
                    if (!response.ok) throw new Error('Не удалось удалить чат.');

                    if (activeChatId === String(chatId)) {
                        startNewChat();
                    } else if (currentBranchInfo?.from_id === String(chatId)) {
                        // Удалён исходный чат открытой ветки: ссылка на него больше никуда не ведёт.
                        setBranchInfo({ ...currentBranchInfo, from_id: null });
                    }
                    await fetchConversations();
                } catch (error) {
                    setError(window.readableText(error.message));
                }
            }
            /**
             * Очистить диалог: сообщения удаляются на сервере, сам диалог и его
             * название остаются. Если диалог открыт, экран и панель «Показатели» пустеют.
             */
            async function clearConversationMessages(chatId) {
                if (!confirm('Очистить диалог? Все сообщения будут удалены, сам диалог и его название останутся.')) return;

                try {
                    const response = await apiFetch(`${conversationEndpoint(chatId)}/messages`, {
                        method: 'DELETE',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': csrfToken(),
                        },
                    });
                    if (!response.ok) throw new Error('Не удалось очистить диалог.');

                    if (activeChatId === String(chatId)) {
                        viewEpoch++;
                        clearSuggestions();
                        setError();
                        window.destroyWidgetCharts?.(elements.messages);
                        resetDashboard();
                        elements.messages.replaceChildren();
                        // Сообщений нет — плашка и разделитель (он был в ленте) исчезают вместе с ними.
                        setBranchInfo(null);
                    }
                    await fetchConversations();
                } catch (error) {
                    setError(window.readableText(error.message));
                }
            }
            /**
             * Меню карточки лежит поверх списка (fixed), а не внутри него: список
             * прокручивается и обрезает всё, что выходит за край. Положение
             * считается по кнопке «···» и зажимается в границы окна.
             */
            function placeHistoryMenu(menu, anchor) {
                const rect = anchor.getBoundingClientRect();
                const width = menu.offsetWidth;
                const height = menu.offsetHeight;
                const sidebarBounds = anchor.closest('#chat-sidebar')?.getBoundingClientRect();
                const minLeft = sidebarBounds ? sidebarBounds.left + 8 : 8;
                const left = Math.min(Math.max(minLeft, rect.right - width), window.innerWidth - width - 8);
                let top = rect.bottom + 6;
                if (top + height > window.innerHeight - 8) {
                    top = Math.max(8, rect.top - height - 6);
                }
                menu.style.left = `${left}px`;
                menu.style.top = `${top}px`;
            }
            function closeAllHistoryMenus() {
                document.querySelectorAll('[data-menu]').forEach((menu) => menu.classList.add('hidden'));
                elements.historyHeaderMenu?.setAttribute('aria-expanded', 'false');
            }
            function startNewChat() {
                closeSidebarOnNarrowScreen();
                // Start a fresh conversation without clearing history.
                activeChatId = null;
                shownSuggestions = [];
                viewEpoch++;
                // Подсказки принадлежали прошлому ответу: в новом чате
                // и в открытой из истории цепочке им места нет.
                clearSuggestions();
                elements.input.value = '';
                autoResize();
                setError();
                window.destroyWidgetCharts?.(elements.messages);
                resetDashboard();
                elements.messages.replaceChildren();
                setBranchInfo(null);
                const welcome = elements.welcome.cloneNode(true);
                elements.messages.append(welcome);
                // Re-bind suggestion buttons
                welcome.querySelectorAll('[data-prompt]').forEach((button) =>
                    button.addEventListener('click', () => {
                        elements.input.value = button.dataset.prompt;
                        autoResize();
                        elements.input.focus();
                    })
                );
                renderHistoryList();
                elements.input.focus();
            }
            // Rendering only — the server persists every message as it streams.
            function appendMessage(role, content, meta = null) {
                // By id, not by the cached node: "Новый чат" renders a clone.
                document.getElementById('welcome-message')?.remove();
                const node = messageNode(role, content, meta);
                elements.messages.append(node);
                requestAnimationFrame(() => node.classList.add('message-enter-active'));
                scrollToBottom();
            }
            async function restoreHistory() {
                const epochAtStart = viewEpoch;

                await fetchConversations();

                // Человек уже начал новый чат, открыл беседу или отправил вопрос, пока список
                // грузился: возвращать его на «последнюю беседу» значило бы стереть то, что он
                // успел сделать, и потерять ответ на отправленный вопрос.
                if (viewEpoch !== epochAtStart || isSending || activeChatId !== null) return;

                // Открываем самую свежую беседу по дате обновления: закреплённые могут стоять в списке первыми.
                const [latest] = getChatSessions().sort((a, b) => timestampOf(b.updatedAt) - timestampOf(a.updatedAt));
                if (latest) {
                    await openConversation(latest.chat_id);
                }
            }
            // Пока идёт ответ, кнопка отправки работает как «Остановить»: единственный способ
            // прервать вопрос, который думает дольше, чем человек готов ждать.
            function setLoading(loading) {
                isSending = loading;
                elements.send.disabled = false;
                elements.send.classList.toggle('sending', loading);
                elements.send.innerHTML = loading ? STOP_ICON : SEND_ICON;
                elements.send.setAttribute('aria-label', loading ? 'Остановить ответ' : 'Отправить сообщение');
                elements.send.title = loading ? 'Остановить ответ' : 'Отправить (Enter)';
                elements.send.dataset.empty = loading ? 'false' : (elements.input.value.trim() === '' ? 'true' : 'false');
                elements.input.disabled = loading;
                voiceInput?.setDisabled(loading);
                syncBranchButtons();

                // Пока идёт ответ, пустая панель «Показатели» занята заготовкой-скелетоном; готовые
                // показатели прежнего ответа не трогаются. Если ответ закончился без виджетов,
                // панель возвращается в пустое состояние.
                const dashboardBody = document.getElementById('dashboard-body');
                if (dashboardBody) {
                    if (loading && dashboardBody.offsetParent !== null && window.createWidgetSkeleton && dashboardBody.querySelector('#dashboard-empty')) {
                        dashboardBody.replaceChildren(window.createWidgetSkeleton(3));
                    } else if (!loading && dashboardBody.querySelector('.ai-chart-skeleton')) {
                        resetDashboard();
                    }
                }
            }

            elements.send.addEventListener('click', (event) => {
                if (!isSending) return;

                // Не отправка формы, а остановка текущего ответа.
                event.preventDefault();
                stopRequested = true;
                streamController?.abort();
            });

            /**
             * Понятное сообщение об ошибке по ответу сервера.
             *
             * Тело ошибки бывает JSON (429, 422 от выбора модели) или потоком событий
             * («event: error / data: {...}», 422 проверки вопроса), а при протухшей сессии
             * или упавшем прокси — HTML. Раньше всё, что не JSON, превращалось в одно и то же
             * безликое «Не удалось обработать запрос».
             */
            function describeHttpError(status, text) {
                let message = null;

                try {
                    message = JSON.parse(text)?.error ?? null;
                } catch (_) {
                    const line = String(text).split('\n').find((item) => item.startsWith('data:'));

                    try { message = line ? JSON.parse(line.slice(5).trim())?.error ?? null : null; } catch (_) {}
                }

                if (typeof message === 'string' && message !== '') return message;
                if (status === 419) return 'Сессия устарела. Обновите страницу и повторите вопрос.';
                if (status === 401) return 'Сессия истекла. Войдите заново, чтобы продолжить.';
                if (status === 403) return 'Нет доступа к чату.';
                if (status === 429) return 'Слишком много запросов. Подождите немного и повторите.';
                if (status >= 500) return 'Сервер временно недоступен. Повторите вопрос чуть позже.';

                return 'Не удалось обработать запрос.';
            }

            // Варианты уточнения относятся к вопросу, на который они даны. Новый вопрос снимает
            // кнопки прежних: устаревший выбор рядом с новым ответом — только путаница.
            // При открытии истории остаются кнопки лишь у последнего сообщения.
            function retireClarifications(keepLast = false) {
                const rows = elements.messages.querySelectorAll('.chat-message');
                const lastRow = rows.length ? rows[rows.length - 1] : null;

                elements.messages.querySelectorAll('.chat-clarify').forEach((block) => {
                    if (keepLast && lastRow && lastRow.contains(block)) return;

                    block.remove();
                });
            }

            // Сколько ждать первых байт ответа и сколько терпеть тишину посреди потока.
            // Прежний предел снимался, как только приходили заголовки: оборвавшийся на полуслове
            // поток («сервер завис», «прокси держит соединение») оставлял страницу ждать вечно —
            // поле ввода заблокировано, ответа нет и не будет.
            // Оставляем запас на передачу первого события через прокси.
            const STREAM_CONNECT_TIMEOUT_MS = {{ (config('chat.request_timeout_seconds') + 10) * 1000 }};
            const STREAM_IDLE_TIMEOUT_MS = 180000;

            /**
             * Вопрос, на который дан ответ с этой панелью.
             *
             * Панель в колонке показывает последний ответ, а на узком экране лежит внутри самого сообщения;
             * в обоих случаях вопрос — ближайшая выше реплика пользователя.
             */
            function questionBehindPanel(panel) {
                let row = panel.closest('.chat-message')?.previousElementSibling ?? null;

                if (!panel.closest('.chat-message')) {
                    const rows = elements.messages.querySelectorAll('.chat-message');
                    row = rows.length ? rows[rows.length - 1] : null;
                }

                while (row && row.dataset.msgRole !== 'user') {
                    row = row.previousElementSibling;
                }

                return row?.querySelector('.chat-text')?.textContent?.trim() ?? '';
            }

            const periodNote = /\s*\(период: [^)]*\)\s*$/u;
            const dayMonthYearRu = (iso) => `${iso.slice(8, 10)}.${iso.slice(5, 7)}.${iso.slice(0, 4)}`;

            // Выбор дат на панели: тот же вопрос, но с точным периодом. Слов в вопросе для этого мало: «за ноябрь»
            // и даты с панели могли бы разойтись, поэтому даты уходят в запрос отдельным полем, а в самом вопросе
            // стоит пометка, чтобы в истории было видно, за какой период спрошено.
            document.addEventListener('ai:period-change', (event) => {
                const { start, end } = event.detail ?? {};
                if (isSending || !start || !end) return;

                const question = questionBehindPanel(event.target).replace(periodNote, '');
                if (!question) return;

                clearSuggestions();
                sendStream(`${question} (период: ${dayMonthYearRu(start)} – ${dayMonthYearRu(end)})`, { start, end });
            });

            async function sendStream(query, periodOverride = null) {
                setError();
                retireClarifications();
                appendMessage('user', query);
                setLoading(true);

                // By id, not by the cached node: "Новый чат" renders a clone.
                document.getElementById('welcome-message')?.remove();
                const existingStreaming = document.getElementById('streaming-message');
                if (existingStreaming) existingStreaming.remove();

                const streamRow = createStreamingMessage();
                elements.messages.append(streamRow);
                requestAnimationFrame(() => streamRow.classList.add('message-enter-active'));
                scrollToBottom();

                const textEl = streamRow.querySelector('#streaming-text');
                const indicator = streamRow.querySelector('#typing-indicator');
                let fullContent = '';
                let metadata = null;

                const epoch = viewEpoch;
                // Экран, на котором задан вопрос, сменился (другая беседа, «Новый чат»):
                // рисовать ответ уже негде, но сервер его сохранит в своей беседе.
                const screenChanged = () => epoch !== viewEpoch;

                const controller = new AbortController();
                streamController = controller;
                stopRequested = false;
                let timedOut = false;
                let watchdog = null;
                const armWatchdog = (ms) => {
                    clearTimeout(watchdog);
                    watchdog = setTimeout(() => { timedOut = true; controller.abort(); }, ms);
                };

                // Вопрос возвращается в поле ввода, если ответа не будет: повторить его — Enter, а не набор заново.
                const giveBackQuestion = () => {
                    if (elements.input.value.trim() === '') {
                        elements.input.value = query;
                        autoResize();
                    }
                };

                const fail = async (message) => {
                    streamRow.remove();

                    if (!screenChanged()) {
                        setError(message);
                        appendMessage('error', message);
                        giveBackQuestion();
                    }

                    // Список бесед обновляется в фоне: после «Остановить» сервер ещё дорабатывает прерванный запрос,
                    // и поле ввода не должно ждать его ответа (на живой проверке оно оставалось закрытым около 7 с).
                    fetchConversations();
                };

                try {
                    armWatchdog(STREAM_CONNECT_TIMEOUT_MS);

                    const response = await fetch('/chat/stream', {
                        method: 'POST',
                        credentials: 'same-origin',
                        signal: controller.signal,
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'text/event-stream',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': csrfToken(),
                        },
                        body: JSON.stringify({
                            query,
                            conversation_id: activeChatId ? Number(activeChatId) : null,
                            model: selectedLlm,
                            ...((periodOverride || shownSuggestions.length)
                                ? { options: { ...(periodOverride ? { period_override: periodOverride } : {}), ...(shownSuggestions.length ? { shown_suggestions: shownSuggestions } : {}) } }
                                : {}),
                        }),
                    });

                    if (!response.ok) {
                        const text = await response.text().catch(() => '');
                        throw new Error(describeHttpError(response.status, text));
                    }

                    // Сессия истекла: fetch молча проследовал за редиректом, и вместо потока пришла страница входа.
                    if (response.redirected && new URL(response.url).pathname.startsWith('/login')) {
                        throw new Error('Сессия истекла. Войдите заново, чтобы продолжить.');
                    }

                    const reader = response.body.getReader();
                    const decoder = new TextDecoder();
                    let buffer = '';
                    let failure = null;

                    const handle = (line) => {
                        if (!line.startsWith('data:')) return;

                        const payload = line.slice(5).trim();
                        if (payload === '' || payload === '[DONE]') return;

                        let data;
                        try {
                            data = JSON.parse(payload);
                        } catch (_) {
                            // Обрезанный кусок: целую строку дослали бы следующим чанком.
                            return;
                        }

                        if (!data || typeof data !== 'object') return;

                        // Sent before generation starts: bind to the thread
                        // the server created (or reused) for this message.
                        if (data.conversation_id && !screenChanged()) {
                            activeChatId = String(data.conversation_id);
                        }

                        // Этапы работы агента. Ответ на вопрос о данных
                        // готовится десятки секунд и до его появления
                        // экран был неотличим от зависшего запроса.
                        if (data.id && data.title && data.status) {
                            renderStage(streamRow, data);
                            if (!screenChanged()) scrollToBottom();
                        }

                        if (typeof data.token === 'string' && data.token !== '') {
                            fullContent += data.token;
                            textEl.textContent = fullContent;
                            clearStages(streamRow);
                            if (!screenChanged()) scrollToBottom();
                        }

                        // Сервер заменяет уже показанный текст целиком:
                        // так приходит ответ, приведённый к русскому
                        // языку после того, как модель начала отвечать
                        // на другом. Дописывать его следом нельзя —
                        // на экране остались бы оба варианта.
                        if (typeof data.replace === 'string') {
                            fullContent = data.replace;
                            textEl.textContent = fullContent;
                            if (!screenChanged()) scrollToBottom();
                        }

                        if (data.execution_time_ms !== undefined) {
                            metadata = data;
                        }

                        if (data.error) {
                            // Verification failed or server error — block the response
                            failure = String(data.error) || 'Не удалось обработать запрос.';
                        }
                    };

                    while (failure === null) {
                        const { done, value } = await reader.read();
                        if (done) break;

                        armWatchdog(STREAM_IDLE_TIMEOUT_MS);
                        buffer += decoder.decode(value, { stream: true });
                        const lines = buffer.split('\n');
                        buffer = lines.pop() || '';

                        for (const line of lines) {
                            handle(line);
                            if (failure !== null) break;
                        }
                    }

                    // Последняя строка без перевода строки в конце: поток закрыли сразу после неё.
                    if (failure === null && buffer !== '') handle(buffer);

                    clearTimeout(watchdog);

                    if (failure !== null) {
                        await reader.cancel().catch(() => {});
                        await fail(failure);

                        return;
                    }

                    if (screenChanged()) {
                        streamRow.remove();
                        void fetchConversations();

                        return;
                    }

                    // Remove typing indicator
                    if (indicator) {
                        indicator.style.opacity = '0';
                        setTimeout(() => indicator.remove(), 300);
                    }

                    if (!fullContent) {
                        // Поток закрылся, не дав ни ответа, ни ошибки: пустой пузырь остался бы
                        // висеть вечно, а человек не понял бы, что вопрос потерян.
                        await fail('Сервер закрыл соединение, не дав ответа. Повторите вопрос.');

                        return;
                    }

                    streamRow.remove();
                    appendMessage('assistant', fullContent, metadata);
                    // Подсказки относятся к последнему ответу и приходят
                    // вместе с ним — в том же событии done.
                    showSuggestions(metadata?.suggestions);

                    // Событие done несёт метаданные и приходит последним. Нет его — поток оборвался
                    // посреди ответа, и показанный текст может быть неполным.
                    if (metadata === null) {
                        setError('Соединение прервалось до конца ответа: текст может быть неполным.');
                    }

                    // Ответ уже показан. Снимаем индикатор и возвращаем ввод, пока список бесед обновляется в фоне.
                    void fetchConversations();
                } catch (error) {
                    clearTimeout(watchdog);

                    let message = window.readableText(error.message);

                    if (error.name !== 'AbortError') console.warn('[chat] stream failed', error);

                    if (error.name === 'AbortError') {
                        message = stopRequested
                            ? 'Ответ остановлен. Можно задать вопрос заново.'
                            : (timedOut
                                ? 'Сервис отвечает дольше обычного. Попробуйте повторить запрос.'
                                : 'Запрос прерван. Повторите вопрос.');
                    } else if (error instanceof TypeError) {
                        // fetch и чтение потока кидают TypeError при обрыве сети.
                        message = 'Нет связи с сервером. Проверьте подключение и повторите вопрос.';
                        setStatus(false);
                    }

                    await fail(message);
                } finally {
                    clearTimeout(watchdog);
                    if (streamController === controller) streamController = null;
                    setLoading(false);
                    if (!screenChanged()) elements.input.focus();
                }
            }

            elements.form.addEventListener('submit', (event) => {
                event.preventDefault();
                const query = elements.input.value.trim();
                if (!query || isSending) return;
                // Запоздавший результат распознавания не должен вписаться в уже очищенное поле.
                voiceInput?.cancel();
                // Подсказки прежнего ответа снимаются сразу: они относились
                // к нему, а разговор уже пошёл дальше.
                clearSuggestions();
                elements.input.value = '';
                autoResize();
                sendStream(query);
            });
            elements.input.addEventListener('input', autoResize);

            // Модули страницы подключаются отложенно, позже этого скрипта: микрофон встаёт на место, когда они готовы.
            const mountVoiceInput = () => {
                const button = document.getElementById('mic-button');
                if (!button || typeof window.createChatVoiceInput !== 'function') return;

                voiceInput = window.createChatVoiceInput({
                    input: elements.input,
                    button,
                    onStart: () => setError(''),
                    onError: setError,
                });
            };
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', mountVoiceInput);
            } else {
                mountVoiceInput();
            }

            // Высота поля считается по ширине колонки. При загрузке страницы колонка ещё
            // не заняла своё место (панель показателей, шрифты), плейсхолдер переносился на
            // вторую строку, и поле навсегда оставалось двойной высоты. Поэтому высота
            // пересчитывается, когда ширина поля меняется и когда загрузились шрифты.
            let lastInputWidth = 0;
            if (typeof ResizeObserver === 'function') {
                new ResizeObserver(() => {
                    if (elements.input.clientWidth === lastInputWidth) return;

                    lastInputWidth = elements.input.clientWidth;
                    autoResize();
                }).observe(elements.input);
            }
            document.fonts?.ready.then(autoResize);
            elements.input.addEventListener('keydown', (event) => {
                if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return;

                // Ввод через IME (isComposing) подтверждает слово, а не отправляет вопрос.
                event.preventDefault();
                elements.form.requestSubmit();
            });
            elements.clear?.addEventListener('click', async () => {
                if (conversations.length && !confirm('Удалить все чаты? Действие необратимо.')) return;

                try {
                    const response = await apiFetch(conversationsEndpoint, {
                        method: 'DELETE',
                        headers: {
                            'X-CSRF-TOKEN': csrfToken(),
                            'X-Requested-With': 'XMLHttpRequest',
                            Accept: 'application/json',
                        },
                    });
                    if (!response.ok) throw new Error('Не удалось очистить историю.');
                } catch (error) {
                    setError(window.readableText(error.message));
                    return;
                }

                startNewChat();
                await fetchConversations();
            });
            elements.newChat.addEventListener('click', startNewChat);
            document.getElementById('new-chat-compact')?.addEventListener('click', startNewChat);
            // Поле поиска всегда на виду; прежняя кнопка «Поиск цепочек» удалена.
            elements.historySearch?.addEventListener('input', () => {
                historyFilter = elements.historySearch.value.trim();
                renderHistoryList();
            });
            // Меню шапки истории («Очистить всю историю»): закрывается кликом вне и по Esc.
            elements.historyHeaderMenu?.addEventListener('click', (event) => {
                event.stopPropagation();
                const menu = document.getElementById('history-header-menu-list');
                if (!menu) return;
                const wasOpen = !menu.classList.contains('hidden');
                closeAllHistoryMenus();
                if (wasOpen) return;
                menu.classList.remove('hidden');
                elements.historyHeaderMenu.setAttribute('aria-expanded', 'true');
                placeHistoryMenu(menu, elements.historyHeaderMenu);
            });
            document.addEventListener('keydown', (event) => {
                if (event.key !== 'Escape') return;
                const headerMenuOpen = elements.historyHeaderMenu?.getAttribute('aria-expanded') === 'true';
                closeAllHistoryMenus();
                if (headerMenuOpen) elements.historyHeaderMenu.focus();
            });

            document.addEventListener('click', () => {
                closeAllHistoryMenus();
            });

            /*
             * Свёрнутая панель чатов.
             *
             * Состояние живёт классом на .chat-layout: раскладка — забота CSS,
             * а JS только переключает и запоминает выбор. Кнопка внутри панели
             * сворачивает, кнопка в шапке чата возвращает — одна кнопка тут
             * не годится, вместе с панелью она исчезает.
             */
            const SIDEBAR_KEY = 'amid-ai:sidebar-collapsed';

            const applySidebarState = (collapsed) => {
                elements.layout?.classList.toggle('sidebar-collapsed', collapsed);
                elements.collapseSidebar?.setAttribute('aria-expanded', String(!collapsed));
                elements.expandSidebar?.setAttribute('aria-expanded', String(!collapsed));
                // Chart.js перерисовывается по изменению размера контейнера сам,
                // но событие нужно послать: ширина меняется без изменения окна.
                window.dispatchEvent(new Event('resize'));
            };

            const setSidebarCollapsed = (collapsed) => {
                try { localStorage.setItem(SIDEBAR_KEY, collapsed ? '1' : '0'); } catch (_) {}
                applySidebarState(collapsed);
            };

            elements.collapseSidebar?.addEventListener('click', () => setSidebarCollapsed(true));
            elements.expandSidebar?.addEventListener('click', () => setSidebarCollapsed(false));

            // Ниже 1024px история стоит над чатом и занимает весь экран, поэтому там она закрыта
            // с самого начала и сама закрывается, когда выбран чат: сохранённый выбор действует
            // только на широком экране, где панель стоит сбоку.
            const narrowScreen = window.matchMedia('(max-width: 1023px)');

            closeSidebarOnNarrowScreen = () => {
                if (narrowScreen.matches) {
                    applySidebarState(true);
                }
            };

            document.getElementById('history-backdrop')?.addEventListener('click', () => closeSidebarOnNarrowScreen());
            const historyPanel = document.getElementById('chat-sidebar');
            let swipeFrom = null;
            historyPanel?.addEventListener('touchstart', (event) => { swipeFrom = event.touches[0]; }, { passive: true });
            historyPanel?.addEventListener('touchend', (event) => {
                const to = event.changedTouches[0];
                if (swipeFrom && to.clientX - swipeFrom.clientX < -60 && Math.abs(to.clientY - swipeFrom.clientY) < 40) {
                    closeSidebarOnNarrowScreen();
                }
                swipeFrom = null;
            }, { passive: true });

            // На 1024–1279px три колонки не помещаются: колонка показателей сжималась до полоски.
            // Пока пользователь сам не выбирал, история на таких экранах свёрнута (возврат — кнопкой).
            const compactScreen = window.matchMedia('(max-width: 1279px)');
            let storedSidebarChoice = null;
            try { storedSidebarChoice = localStorage.getItem(SIDEBAR_KEY); } catch (_) {}
            const sidebarCollapsed = narrowScreen.matches
                || storedSidebarChoice === '1'
                || (storedSidebarChoice === null && compactScreen.matches);
            applySidebarState(sidebarCollapsed);

            /*
             * Ширина колонки чата.
             *
             * Раскладка — сетка, третья колонка которой берёт ширину из
             * переменной --chat-width на .chat-layout; пока переменная не
             * задана, действует прежняя ширина по умолчанию. JS только двигает
             * переменную и запоминает выбор: чат становится шире за счёт
             * колонки показателей и наоборот.
             */
            const CHAT_WIDTH_KEY = 'amid-ai:chat-width';
            const CHAT_MIN_WIDTH = 340;
            const DASHBOARD_MIN_WIDTH = 360;
            const resizer = document.getElementById('chat-resizer');

            const chatWidthLimits = () => {
                const layout = elements.layout;
                if (! layout) return { min: CHAT_MIN_WIDTH, max: CHAT_MIN_WIDTH };
                const sidebar = document.getElementById('chat-sidebar');
                const sidebarWidth = layout.classList.contains('sidebar-collapsed') ? 0 : (sidebar?.offsetWidth ?? 0);
                const max = Math.max(CHAT_MIN_WIDTH, layout.clientWidth - sidebarWidth - DASHBOARD_MIN_WIDTH);

                return { min: CHAT_MIN_WIDTH, max };
            };

            const setChatWidth = (width, persist = true) => {
                const { min, max } = chatWidthLimits();
                const clamped = Math.round(Math.min(max, Math.max(min, width)));

                elements.layout?.style.setProperty('--chat-width', clamped + 'px');
                resizer?.setAttribute('aria-valuenow', String(clamped));
                resizer?.setAttribute('aria-valuemin', String(min));
                resizer?.setAttribute('aria-valuemax', String(max));

                if (persist) {
                    try { localStorage.setItem(CHAT_WIDTH_KEY, String(clamped)); } catch (_) {}
                }

                // Графики подстраиваются под колонку по событию размера окна.
                window.requestAnimationFrame(() => window.dispatchEvent(new Event('resize')));
            };

            const resetChatWidth = () => {
                elements.layout?.style.removeProperty('--chat-width');
                try { localStorage.removeItem(CHAT_WIDTH_KEY); } catch (_) {}
                window.requestAnimationFrame(() => window.dispatchEvent(new Event('resize')));
            };

            if (resizer && elements.layout) {
                let dragging = false;

                resizer.addEventListener('pointerdown', (event) => {
                    dragging = true;
                    resizer.setPointerCapture(event.pointerId);
                    elements.layout.classList.add('is-resizing');
                    event.preventDefault();
                });

                resizer.addEventListener('pointermove', (event) => {
                    if (! dragging) return;
                    // Правый край колонки чата — правый край раскладки.
                    setChatWidth(elements.layout.getBoundingClientRect().right - event.clientX);
                });

                const stopDragging = (event) => {
                    if (! dragging) return;
                    dragging = false;
                    elements.layout.classList.remove('is-resizing');
                    try { resizer.releasePointerCapture(event.pointerId); } catch (_) {}
                };

                resizer.addEventListener('pointerup', stopDragging);
                resizer.addEventListener('pointercancel', stopDragging);
                resizer.addEventListener('dblclick', resetChatWidth);

                resizer.addEventListener('keydown', (event) => {
                    const current = document.querySelector('.chat-container')?.getBoundingClientRect().width ?? 420;
                    const step = event.shiftKey ? 96 : 24;

                    if (event.key === 'ArrowLeft') { setChatWidth(current + step); event.preventDefault(); }
                    if (event.key === 'ArrowRight') { setChatWidth(current - step); event.preventDefault(); }
                    if (event.key === 'Home' || event.key === 'Escape') { resetChatWidth(); event.preventDefault(); }
                });

                let storedWidth = null;
                try { storedWidth = parseInt(localStorage.getItem(CHAT_WIDTH_KEY) ?? '', 10); } catch (_) {}
                if (Number.isFinite(storedWidth) && storedWidth > 0) setChatWidth(storedWidth, false);

                // Окно стало уже, чем сохранённая ширина позволяет: подтягиваем.
                window.addEventListener('resize', () => {
                    const current = parseInt(elements.layout.style.getPropertyValue('--chat-width'), 10);
                    if (! Number.isFinite(current)) return;
                    const { min, max } = chatWidthLimits();
                    if (current > max || current < min) {
                        elements.layout.style.setProperty('--chat-width', Math.min(max, Math.max(min, current)) + 'px');
                    }
                });
            }

            // Bind suggestion buttons
            document.querySelectorAll('[data-prompt]').forEach((button) =>
                button.addEventListener('click', () => {
                    elements.input.value = button.dataset.prompt;
                    autoResize();
                    elements.input.focus();
                })
            );

            /*
             * Передача диалога другому пользователю.
             *
             * Отправляется снимок: получатель прочитает переписку вместе
             * с графиками, но продолжить её не сможет — числа в снимке
             * относятся к моменту передачи.
             */
            const share = {
                button: document.getElementById('share-chat'),
                modal: document.getElementById('share-modal'),
                search: document.getElementById('share-search'),
                results: document.getElementById('share-results'),
                error: document.getElementById('share-error'),
                cancel: document.getElementById('share-cancel'),
                done: document.getElementById('share-done'),
            };

            let shareSearchTimer = null;
            // Диалог, который передаётся: берётся из меню карточки, а не только из открытого.
            let shareTargetId = null;

            /** Кнопка «Передать» (если она есть в разметке) живёт, пока есть что передавать. */
            const refreshShareButton = () => {
                if (! share.button) return;

                share.button.disabled = ! activeChatId;
            };

            const showShareError = (message) => {
                if (! share.error) return;

                share.error.textContent = message;
                share.error.classList.toggle('hidden', ! message);
            };

            const closeShare = () => {
                share.modal?.classList.add('hidden');
                share.modal?.classList.remove('flex');
                showShareError('');
            };

            const shareWith = async (recipientId, recipientName) => {
                showShareError('');

                try {
                    const response = await apiFetch(`/chat/conversations/${encodeURIComponent(shareTargetId)}/share`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken(),
                            'X-Requested-With': 'XMLHttpRequest',
                            Accept: 'application/json',
                        },
                        body: JSON.stringify({ recipient_id: recipientId }),
                    });

                    if (! response.ok) {
                        const message = response.data?.message
                            || Object.values(response.data?.errors ?? {}).flat()[0]
                            || 'Не удалось передать диалог.';

                        showShareError(message);

                        return;
                    }

                    // Окно не закрывается сразу: подтверждение показывается
                    // в нём же. Системный alert сообщал только об отправке
                    // и ничего — о том, увидел ли адресат.
                    const info = response.data?.export ?? {};

                    share.results.innerHTML = '';
                    share.search.value = '';
                    share.done.innerHTML =
                        `<div class="font-semibold">Диалог отправлен: ${escapeHtml(recipientName)}</div>`
                        + `<div class="mt-1">Передано сообщений: ${Number(info.messages) || 0}. `
                        + `Статус: <strong>ещё не открыт получателем</strong>.</div>`
                        + `<div class="mt-2">Когда он откроет диалог, отметка появится в разделе `
                        + `<a class="underline" href="${info.list_url ?? '/shared'}">«Переданные»</a>.</div>`;
                    share.done.classList.remove('hidden');
                } catch (error) {
                    showShareError(window.readableText(error.message));
                }
            };

            const renderRecipients = (recipients, needsQuery = false) => {
                if (! share.results) return;

                if (! recipients.length) {
                    share.results.innerHTML = needsQuery
                        ? '<p class="px-3 py-4 text-center text-sm text-graphite-500">Введите не меньше двух букв имени или почты.</p>'
                        : '<p class="px-3 py-4 text-center text-sm text-graphite-500">Никого не найдено.</p>';

                    return;
                }

                share.results.innerHTML = '';

                recipients.forEach((recipient) => {
                    const row = document.createElement('button');
                    row.type = 'button';
                    row.className = 'flex w-full flex-col items-start gap-0.5 border-b border-graphite-100 px-3 py-2 text-left last:border-0 hover:bg-graphite-50';
                    row.innerHTML = `<span class="text-sm font-medium text-graphite-900">${escapeHtml(recipient.name)}</span>`
                        + `<span class="text-xs text-graphite-500">${escapeHtml(recipient.email)}</span>`;
                    row.addEventListener('click', () => shareWith(recipient.id, recipient.name));
                    share.results.append(row);
                });
            };

            const loadRecipients = async (query) => {
                try {
                    const response = await apiFetch(`/chat/recipients?q=${encodeURIComponent(query)}`, {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });

                    renderRecipients(Array.isArray(response.data?.recipients) ? response.data.recipients : [], response.data?.needs_query === true);
                } catch (error) {
                    showShareError(window.readableText(error.message));
                }
            };

            /** Открыть окно передачи для конкретного диалога (из меню «···» карточки списка). */
            const openShareDialog = (chatId) => {
                if (! chatId) return;

                shareTargetId = String(chatId);
                share.modal?.classList.remove('hidden');
                share.modal?.classList.add('flex');
                share.search.value = '';
                share.done?.classList.add('hidden');
                showShareError('');
                loadRecipients('');
                share.search.focus();
            };

            share.button?.addEventListener('click', () => openShareDialog(activeChatId));

            share.cancel?.addEventListener('click', closeShare);

            share.modal?.addEventListener('click', (event) => {
                if (event.target === share.modal) closeShare();
            });

            share.search?.addEventListener('input', () => {
                clearTimeout(shareSearchTimer);
                shareSearchTimer = setTimeout(() => loadRecipients(share.search.value.trim()), 250);
            });

            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') closeShare();
            });

            // Состояние кнопки обновляется вместе с историей: пока диалог
            // не создан на сервере, передавать нечего.
            elements.historyList?.addEventListener('scroll', closeAllHistoryMenus, { passive: true });
            window.addEventListener('resize', closeAllHistoryMenus);
            document.addEventListener('click', (event) => {
                if (! event.target.closest('[data-menu]') && ! event.target.closest('.chat-history-menu-toggle')) closeAllHistoryMenus();
            });
            const shareObserver = new MutationObserver(refreshShareButton);
            shareObserver.observe(elements.messages, { childList: true });

            /*
             * Источник данных: подключённая 1С/SQL/витрина либо один
             * из загруженных файлов — активен ровно один.
             *
             * Разбор файла идёт в очереди (см. IngestUploadedDatasetJob),
             * поэтому сразу после загрузки статус — «в обработке», и список
             * опрашивается заново, пока хотя бы один файл в этом статусе.
             * Само правило «какой источник отвечает сейчас» живёт на
             * сервере (ActiveSourceResolver) — клиент только показывает
             * то, что сервер вернул, и ничего не решает сам.
             */
            const ds = {
                badge: document.getElementById('source-badge'),
                badgeText: document.getElementById('source-badge-text'),
                modal: document.getElementById('datasets-modal'),
                list: document.getElementById('datasets-list'),
                error: document.getElementById('datasets-error'),
                close: document.getElementById('datasets-close'),
                connected: document.getElementById('dataset-select-connected'),
                connectedCheck: document.getElementById('dataset-connected-check'),
                connectedDetail: document.getElementById('dataset-connected-detail'),
                martNote: document.getElementById('dataset-mart-note'),
                syncRow: document.getElementById('dataset-sync-row'),
                syncButton: document.getElementById('dataset-sync-button'),
                syncStatus: document.getElementById('dataset-sync-status'),
                uploadTrigger: document.getElementById('datasets-upload-trigger'),
                fileInput: document.getElementById('dataset-file-input'),
            };
            let datasetsPollTimer = null;
            let syncPollTimer = null;

            const statusLabel = (status) => ({
                processing: 'обрабатывается…',
                ready: 'готов',
                failed: 'ошибка разбора',
            }[status] || status);

            const kindIcon = (kind) => kind === 'document' ? '📄' : '📊';

            /*
             * Вторая строка файла в списке: сколько строк загружено, до какого
             * числа он хранится и — если загрузка чем-то отличалась от «как есть» —
             * что именно (исключённые итоги, столбцы, загруженные текстом).
             * Всё это считает сервер; здесь только показ.
             */
            function datasetNote(item) {
                if (item.status !== 'ready') {
                    return item.status === 'failed' ? (item.error_message || 'Не удалось разобрать файл') : statusLabel(item.status);
                }

                const parts = [item.row_count ? Number(item.row_count).toLocaleString('ru-RU') + ' строк' : 'готов'];
                const report = item.report;

                if (report && report.excluded_totals_count > 0) {
                    parts.push('итоговых строк исключено: ' + report.excluded_totals_count);
                }

                if (item.expires_at) {
                    parts.push('до ' + new Date(item.expires_at).toLocaleDateString('ru-RU'));
                }

                if (report && report.warnings && report.warnings.length > 0) {
                    parts.push('⚠ ' + report.warnings.length);
                }

                return parts.join(' · ');
            }

            /* Подсказка к файлу: полный отчёт о загрузке одним текстом. */
            function datasetTitle(item) {
                if (item.status === 'failed') return item.error_message || 'Не удалось разобрать файл';
                const report = item.report;
                if (!report) return '';

                const lines = [`Прочитано строк: ${report.rows_read}, загружено: ${report.rows_loaded}` + (report.verified ? ' (сверено с витриной)' : '')];

                (report.excluded_totals || []).forEach((total) => {
                    const values = Object.entries(total.values || {}).map(([name, value]) => `${name}: ${value}`).join(', ');
                    lines.push(`Итоговая строка ${total.row} «${total.label}» исключена из данных${values ? ' (' + values + ')' : ''}`);
                });

                (report.control || []).forEach((row) => {
                    lines.push(`Итог файла по «${row.column}»: ${row.file_total} — ${row.match ? 'совпал' : 'НЕ совпал'} с суммой строк (${row.loaded_sum})`);
                });

                (report.warnings || []).forEach((warning) => lines.push('⚠ ' + warning));

                return lines.join('\n');
            }

            /*
             * Подпись подключённой базы: «MySQL · one_c_supermarkets». Строится
             * из ответа сервера (ConnectedSource), клиент ничего не додумывает.
             */
            function renderConnected(connected) {
                if (!connected) return { label: '1С / витрина', title: 'Источник данных чата' };

                const lines = connected.connections.map((c) => `${c.type}: ${c.name}` + (c.server ? ` (${c.server})` : ''));
                ds.connectedDetail.textContent = connected.configured ? lines.join(' · ') : 'База не подключена — настройки на странице «1С».';
                ds.connectedDetail.title = lines.join(' | ');

                const mart = connected.mart;
                ds.martNote.classList.toggle('hidden', !mart);

                if (mart) {
                    ds.martNote.textContent = `Данные в витрине выгружены из: ${mart.type} · ${mart.name} (${mart.exported_at})`
                        + (connected.mismatched ? '. Это не та база, что подключена сейчас: до новой выгрузки чат отвечает данными прежней.' : '.');
                    ds.martNote.className = 'mt-2 text-xs ' + (connected.mismatched ? 'font-semibold text-amber-700' : 'text-graphite-500');
                }

                renderSync(connected);

                return {
                    label: connected.label,
                    title: 'Источник данных чата: ' + (connected.configured ? lines.join('; ') : 'база не подключена')
                        + (connected.mismatched ? ' — витрина выгружена из другой базы' : ''),
                };
            }

            /*
             * Загрузка данных подключённой базы в витрину: ход, итог или ошибка.
             * Пока она идёт, состояние опрашивается заново каждые несколько секунд.
             */
            function renderSync(connected) {
                const sync = connected.sync;
                const running = sync && sync.state === 'running';

                ds.syncRow.classList.toggle('hidden', !connected.can_sync && !sync);
                ds.syncRow.classList.toggle('flex', Boolean(connected.can_sync || sync));
                ds.syncButton.classList.toggle('hidden', !connected.can_sync);
                ds.syncButton.disabled = Boolean(running);

                if (!sync) {
                    ds.syncStatus.textContent = '';
                } else if (running) {
                    ds.syncStatus.textContent = 'Идёт загрузка: ' + (sync.stage || 'подготовка') + '…';
                } else if (sync.state === 'done') {
                    ds.syncStatus.textContent = 'Загружено: ' + Number(sync.sales_rows || 0).toLocaleString('ru-RU') + ' строк продаж.';
                } else {
                    ds.syncStatus.textContent = 'Загрузка не удалась: ' + (sync.message || 'причина не указана');
                }

                clearTimeout(syncPollTimer);
                if (running) {
                    syncPollTimer = setTimeout(loadDatasets, 5000);
                }
            }

            function renderDatasets(datasets, connected) {
                const active = datasets.find((item) => item.is_active) || null;
                const link = renderConnected(connected);

                ds.badgeText.textContent = active ? `Файл: ${active.original_name}` : link.label;
                // Текст в бейдже обрезается многоточием (см. .chat-source-badge),
                // поэтому полное имя файла остаётся доступным через наведение.
                ds.badge.title = active ? `Источник данных чата: файл «${active.original_name}»` : link.title;
                ds.connectedCheck.classList.toggle('hidden', Boolean(active));

                if (datasets.length === 0) {
                    ds.list.innerHTML = '<p class="py-3 text-sm text-graphite-500">Файлов пока нет.</p>';
                } else {
                    ds.list.innerHTML = '';
                    datasets.forEach((item) => {
                        const row = document.createElement('div');
                        row.className = 'flex items-center justify-between gap-2 rounded-xl border px-3 py-2 text-sm '
                            + (item.is_active ? 'border-brand-300 bg-brand-50' : 'border-graphite-200');

                        const info = document.createElement('button');
                        info.type = 'button';
                        info.className = 'flex min-w-0 flex-1 items-center gap-2 text-left disabled:cursor-not-allowed disabled:opacity-60';
                        info.disabled = item.status !== 'ready';
                        info.title = datasetTitle(item);
                        info.innerHTML = `<span>${kindIcon(item.kind)}</span>`
                            + `<span class="min-w-0 flex-1"><span class="block truncate font-semibold text-graphite-900">${escapeHtml(item.original_name)}</span>`
                            + `<span class="block text-xs ${item.status === 'failed' ? 'text-red-600' : 'text-graphite-500'}">${escapeHtml(datasetNote(item))}</span></span>`
                            + (item.is_active ? '<span class="text-brand-600">✓</span>' : '');
                        info.addEventListener('click', () => activateDataset(item.id));

                        const remove = document.createElement('button');
                        remove.type = 'button';
                        remove.className = 'shrink-0 rounded-lg p-1.5 text-graphite-400 hover:bg-red-50 hover:text-red-600';
                        remove.title = 'Удалить файл';
                        remove.innerHTML = '<svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>';
                        remove.addEventListener('click', () => deleteDataset(item.id));

                        row.append(info, remove);
                        ds.list.appendChild(row);
                    });
                }

                const stillProcessing = datasets.some((item) => item.status === 'processing');
                clearTimeout(datasetsPollTimer);
                if (stillProcessing) {
                    datasetsPollTimer = setTimeout(loadDatasets, 3000);
                }
            }

            async function startSync() {
                ds.syncButton.disabled = true;
                const { ok, data } = await apiFetch('/one-c/sync', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
                });
                if (!ok) {
                    ds.syncStatus.textContent = window.readableText(data?.message, 'Не удалось запустить загрузку.');
                    ds.syncButton.disabled = false;
                    return;
                }
                await loadDatasets();
            }

            ds.syncButton.addEventListener('click', startSync);

            async function loadDatasets() {
                const { ok, data } = await apiFetch('/chat/datasets', { headers: { Accept: 'application/json' } });
                if (ok && data) renderDatasets(data.datasets || [], data.connected || null);
            }

            async function activateDataset(id) {
                ds.error.classList.add('hidden');
                const { ok, data } = await apiFetch(`/chat/datasets/${encodeURIComponent(id)}/activate`, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
                });
                if (ok) { closeDatasets(); await loadDatasets(); }
                else { ds.error.textContent = data?.message || 'Не удалось переключить источник.'; ds.error.classList.remove('hidden'); }
            }

            async function deactivateDataset() {
                await apiFetch('/chat/datasets/deactivate', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
                });
                closeDatasets();
                await loadDatasets();
            }

            async function deleteDataset(id) {
                if (!confirm('Удалить файл насовсем? Разговоры, ссылавшиеся на него, продолжат хранить только текст прежних ответов.')) return;
                ds.error.classList.add('hidden');
                // Прежде отказ сервера молча терялся: список перезагружался, файл оставался, и непонятно почему.
                try {
                    // Таблицу в витрине сервер удаляет отдельным процессом: десяти секунд общего предела мало.
                    const { ok, data } = await apiFetch(`/chat/datasets/${encodeURIComponent(id)}`, {
                        method: 'DELETE',
                        headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
                    }, 90000);
                    if (!ok) {
                        ds.error.textContent = data?.message || 'Не удалось удалить файл. Попробуйте ещё раз.';
                        ds.error.classList.remove('hidden');
                    }
                } catch (error) {
                    ds.error.textContent = window.readableText(error.message, 'Не удалось удалить файл. Попробуйте ещё раз.');
                    ds.error.classList.remove('hidden');
                }
                await loadDatasets();
            }

            async function uploadDataset(file) {
                ds.error.classList.add('hidden');
                const formData = new FormData();
                formData.append('file', file);
                // Content-Type НЕ выставляется вручную: для multipart его
                // обязан поставить сам браузер — вместе с границей (boundary),
                // которую сервер использует для разбора частей запроса.
                // Таблица разбирается сразу и запрос ждёт результата: для файла в сотню
                // тысяч строк это десятки секунд, поэтому предел ожидания — десять минут.
                const idleLabel = ds.uploadTrigger.textContent;
                ds.uploadTrigger.textContent = 'Разбираю файл…';
                ds.uploadTrigger.style.pointerEvents = 'none';
                try {
                    const { ok, data } = await apiFetch('/chat/datasets', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
                        body: formData,
                    }, 600000);
                    if (ok) {
                        await loadDatasets();
                        // Несколько листов — несколько источников; неудачные видны в списке с причиной.
                        const failed = (data?.datasets || []).filter((item) => item.status === 'failed');
                        if (failed.length > 0) {
                            ds.error.textContent = failed.map((item) => `«${item.original_name}»: ${window.readableText(item.error_message, 'не удалось разобрать')}`).join(' ');
                            ds.error.classList.remove('hidden');
                        }
                    } else {
                        const message = window.readableText(data?.errors ? Object.values(data.errors).flat().join(' ') : data?.message, 'Не удалось загрузить файл.');
                        ds.error.textContent = message;
                        ds.error.classList.remove('hidden');
                    }
                } finally {
                    ds.uploadTrigger.textContent = idleLabel;
                    ds.uploadTrigger.style.pointerEvents = '';
                }
            }

            function openDatasets() {
                ds.modal.classList.remove('hidden');
                ds.modal.classList.add('flex');
                ds.error.classList.add('hidden');
                loadDatasets();
            }

            function closeDatasets() {
                ds.modal.classList.add('hidden');
                ds.modal.classList.remove('flex');
            }

            ds.badge?.addEventListener('click', openDatasets);
            ds.close?.addEventListener('click', closeDatasets);
            ds.connected?.addEventListener('click', deactivateDataset);
            ds.uploadTrigger?.addEventListener('click', () => ds.fileInput.click());
            ds.modal?.addEventListener('click', (event) => { if (event.target === ds.modal) closeDatasets(); });
            ds.fileInput?.addEventListener('change', () => {
                if (ds.fileInput.files[0]) uploadDataset(ds.fileInput.files[0]);
                ds.fileInput.value = '';
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') closeDatasets();
            });

            // Плашка о наполнении витрины. Тексты (и минуты) приходят готовыми с сервера: тот же
            // текст стоит в начале ответа, и расходиться плашка с ним не должна. Пока витрина
            // заполняется, состояние опрашивается чаще; когда заполнена — раз в две минуты, чтобы
            // заметить новую загрузку, не дожидаясь вопроса.
            const sourceBanner = document.getElementById('source-banner');
            // Широкий экран: плашка вверху панели «Показатели». Узкий: панели нет
            // (display: none), поэтому плашка стоит над перепиской, где стояла раньше.
            const placeSourceBanner = () => {
                const panel = document.getElementById('dashboard-panel');
                const slot = document.getElementById('source-banner-slot');
                if (! sourceBanner) return;

                if (window.matchMedia('(min-width: 1280px)').matches) {
                    if (panel && sourceBanner.parentElement !== panel) panel.prepend(sourceBanner);
                } else if (slot && sourceBanner.parentElement !== slot) {
                    slot.append(sourceBanner);
                }
            };
            placeSourceBanner();
            window.matchMedia('(min-width: 1280px)').addEventListener('change', placeSourceBanner);
            let sourceBannerTimer = null;
            let sourceWasLoading = false;

            const applySourceStatus = (status) => {
                if (!sourceBanner) return 120000;

                const title = document.getElementById('source-banner-title');
                const detail = document.getElementById('source-banner-detail');
                const busy = status && status.state && status.state !== 'ready';

                if (busy) {
                    sourceWasLoading = status.state === 'loading';
                    title.textContent = status.title || '';
                    detail.textContent = status.detail || '';
                    sourceBanner.dataset.state = status.state;
                    sourceBanner.classList.remove('hidden');

                    return status.state === 'loading' ? 15000 : 60000;
                }

                if (sourceWasLoading) {
                    // Загрузка закончилась, пока страница была открыта: сказать об этом, а не просто
                    // убрать плашку — иначе человек не поймёт, можно ли уже доверять числам.
                    sourceWasLoading = false;
                    title.textContent = 'Данные обновлены.';
                    detail.textContent = 'Витрина заполнена, числа актуальны.';
                    sourceBanner.dataset.state = 'ready';
                    sourceBanner.classList.remove('hidden');
                    setTimeout(() => {
                        if (sourceBanner.dataset.state === 'ready') sourceBanner.classList.add('hidden');
                    }, 8000);

                    return 120000;
                }

                sourceBanner.classList.add('hidden');

                return 120000;
            };

            const pollSourceStatus = async () => {
                let next = 120000;

                try {
                    const response = await fetch('/chat/source-status', {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });

                    if (response.ok) next = applySourceStatus(await response.json());
                } catch (_) {
                    // Нет связи с сервером — плашка остаётся как была; следующая попытка по расписанию.
                }

                clearTimeout(sourceBannerTimer);
                sourceBannerTimer = setTimeout(pollSourceStatus, next);
            };

            pollSourceStatus();
            // История рисуется функциями из модульного бандла (разметка, экранирование). Модуль
            // исполняется после этого встроенного скрипта; на занятом сервере бандл приходит позже
            // ответа со списком чатов, и страница падала с «escapeChatHtml is not a function»,
            // показывая «Не удалось загрузить историю чатов». Событие load наступает после модулей.
            // Вопрос с главной страницы: /chat?prompt=… только подставляется в поле (не отправляется),
            // чтобы его можно было поправить. Текст попадает в value, а не в разметку; длина ограничена.
            // Параметр убирается из адреса. Подстановка повторяется после восстановления истории,
            // потому что открытие последней беседы очищает поле.
            let pendingPrompt = null;
            try {
                const promptParams = new URLSearchParams(window.location.search);
                if (promptParams.has('prompt')) {
                    pendingPrompt = (promptParams.get('prompt') || '').trim().slice(0, 500) || null;
                    promptParams.delete('prompt');
                    const restQuery = promptParams.toString();
                    window.history.replaceState(null, '', window.location.pathname + (restQuery ? '?' + restQuery : '') + window.location.hash);
                }
            } catch (_) {
                pendingPrompt = null;
            }
            const applyPendingPrompt = (final) => {
                if (pendingPrompt === null) return;
                if (elements.input.value.trim() === '' && !isSending) {
                    elements.input.value = pendingPrompt;
                    autoResize();
                    elements.input.focus();
                    elements.input.setSelectionRange(pendingPrompt.length, pendingPrompt.length);
                }
                if (final) pendingPrompt = null;
            };

            if (typeof window.escapeChatHtml === 'function' && typeof window.renderChatMarkdown === 'function') {
                restoreHistory().finally(() => applyPendingPrompt(true));
            } else {
                window.addEventListener('load', () => restoreHistory().finally(() => applyPendingPrompt(true)), { once: true });
            }

            autoResize();
            applyPendingPrompt(false);
            refreshShareButton();
            loadLlmChoices();
            loadDatasets();
            fetch('/api/v1/health', { headers: { Accept: 'application/json' } })
                .then((response) => setStatus(response.ok))
                .catch(() => setStatus(false));
        })();
    </script>
</x-app-layout>

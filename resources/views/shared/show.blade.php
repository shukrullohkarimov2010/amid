<x-app-layout>
    {{--
        Переданный диалог. Читается только — дописать сюда нельзя:
        снимок обязан остаться тем, что видел отправитель.

        Сообщения и их графики отдаются странице одним JSON и рисуются тем же
        кодом, что и в чате: window.renderChatMarkdown для текста,
        window.createWidgetPanel / window.createAiChart для показателей.
        Своей отрисовки здесь нет намеренно — вторая копия разошлась бы
        с первой при первой же правке.
    --}}
    {{--
        Ширина страницы задаётся здесь, а не классами чата.

        В чате пузырь ограничен 760 пикселями, а строка — 1024: это верно
        для переписки, где текст читают глазами по строчкам. Здесь под тем же
        пузырём стоит график на восемь виджетов, и в 760 пикселях он
        нечитаем — подписи сжимаются, столбцы сливаются. Ограничения снимаются
        только внутри #shared-messages, чтобы чат остался таким, как был.
    --}}
    <style>
        #shared-messages .chat-message { max-width: none; }
        #shared-messages .chat-bubble.ai { max-width: 100%; width: 100%; }
        /* Вопрос — короткая строка, и во всю ширину он читался бы хуже. */
        #shared-messages .chat-bubble.user { max-width: min(100%, 640px); }
        #shared-messages .shared-widgets { width: 100%; }

        /*
            Один график в строке, во всю ширину.

            Стояли по двое — и сразу были приняты за две копии одного:
            слева выручка, справа количество, столбцы одинаковой формы,
            заголовки различаются одним словом. Рядом такие пары
            не сравнивают, а путают. Во всю ширину каждый читается сам
            по себе, и подписи товаров помещаются целиком.

            Это то же правило, что и в панели чата (grid-column: 1 / -1),
            и трогать его здесь не нужно вовсе — оставлена только высота:
            в 1700 пикселях ширины график вытягивается в полосу.
        */
        /*
            Высота ставится ОБЁРТКЕ холста, а не самому холсту.

            Размеры холста задаёт Chart.js; правило на canvas растягивает
            уже нарисованное — подписи оси уезжали за карточку и налезали
            на заголовок следующего виджета. Ровно об этом предупреждает
            комментарий у .ai-widget-canvas в app.css, и я в него наступил.
        */
        #shared-messages .shared-widgets .ai-widget-canvas { height: 380px; }

        /* На широкой странице карточки стояли впритык — воздуха между ними. */
        #shared-messages .shared-widgets .ai-chart-container { gap: 1rem; }
    </style>

    <div class="w-full">
        {{--
            Заголовок держится наверху при прокрутке: диалог с восемью
            виджетами на ответ занимает несколько экранов, и без него
            читатель теряет, какой разговор перед ним.
        --}}
        <div class="sticky top-[var(--header-h)] z-10 -mx-4 mb-5 border-b border-line bg-canvas/90 px-4 py-3.5 backdrop-blur sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <p class="eyebrow">Переданный диалог</p>
                    <h1 class="mt-0.5 truncate text-xl font-bold tracking-[-0.01em] text-graphite-950">{{ $export->title }}</h1>
                </div>
                <a href="{{ route('shared.index') }}" class="btn-secondary flex-none">
                    <x-page.icon name="arrow-left" class="h-4 w-4" /> Ко всем переданным
                </a>
            </div>
        </div>

        {{--
            Кто и когда передал — видно всегда.

            Содержимое передаётся как есть, без урезания по правам получателя:
            так решено осознанно, и отвечает за передачу отправитель. Раз
            ограничения нет, обязан быть след — эта строка и запись в журнале.
        --}}
        <details class="alert-warning mb-4 block !px-5" open>
            <summary class="cursor-pointer list-none font-medium marker:content-none">
                Диалог передал <strong>{{ $export->sender?->name ?? 'неизвестный пользователь' }}</strong>@if ($export->sender_role) ({{ \App\Enums\WorkspaceRole::titlesFor($export->sender_role) }})@endif
                {{ $export->created_at?->companyTime()->format('d.m.Y в H:i') }}
                <span class="ml-1 text-amber-800/80">— подробности</span>
            </summary>
            <p class="mt-2 text-amber-900">
                Это снимок переписки на тот момент: числа в нём не пересчитываются и могут отличаться
                от сегодняшних. Содержимое могло быть собрано с правами отправителя.
            </p>
        </details>

        {{--
            Показатели стоят под своим ответом, а не в боковой колонке.

            В чате колонка уместна: она показывает ПОСЛЕДНИЙ ответ, и что
            к чему относится — понятно. Здесь переписка уже закончена и
            читается сверху вниз: собранные в одну колонку виджеты восьми
            ответов теряют связь с вопросом, а в 360 пикселях ширины график
            становится нечитаемым. Под ответом они занимают всю ширину
            и остаются при своём вопросе.
        --}}
        <div id="shared-messages" class="chat-messages card px-5 py-6 sm:px-8"></div>
    </div>

    @php
        // Снимок уходит в страницу как есть: сообщения вместе с meta,
        // где лежат chart и widgets, собранные из результатов инструментов.
        $snapshot = collect($export->messages())->map(fn (array $message): array => [
            'role' => $message['role'] ?? 'assistant',
            'content' => ($message['role'] ?? 'assistant') === 'assistant'
                ? \App\Support\PlainTerms::clean((string) ($message['content'] ?? ''))
                : (string) ($message['content'] ?? ''),
            'meta' => \App\Support\PlainTerms::meta(is_array($message['meta'] ?? null) ? $message['meta'] : null),
            'created_at' => $message['created_at'] ?? null,
        ])->values();
    @endphp

    <script type="application/json" id="shared-payload">@json($snapshot)</script>

    <script>
        /*
         * Отрисовка ждёт загрузки модулей.
         *
         * Директива vite стоит в <head> и отдаёт script type="module" — модуль
         * ОТЛОЖЕН: он выполняется после разбора документа. Этот скрипт
         * обычный и без ожидания отрабатывал раньше модуля, когда
         * window.renderChatMarkdown ещё не существует: страница открывалась
         * с пустым диалогом и пустой панелью показателей — данные при этом
         * были на месте, до отрисовки просто не доходило.
         *
         * В чате той же беды нет, потому что там разметка вызывается
         * из асинхронных обработчиков, а к тому времени модуль уже загружен.
         *
         * DOMContentLoaded подходит точно: отложенные скрипты выполняются
         * до него, то есть к этому моменту модуль гарантированно отработал.
         */
        const renderSharedThread = () => {
            const payload = JSON.parse(document.getElementById('shared-payload').textContent || '[]');
            const list = document.getElementById('shared-messages');

            /**
             * Показатели ответа — тем же сборщиком, что и в чате.
             *
             * Панель виджетов, если она была собрана; иначе одиночный график.
             */
            const buildWidgets = (meta) => {
                if (meta?.widgets?.length && window.createWidgetPanel) {
                    return window.createWidgetPanel(meta.widgets);
                }

                if (meta?.chart && window.createAiChart) {
                    return window.createAiChart(meta.chart);
                }

                return null;
            };

            const time = (value) => {
                if (! value) return '';

                const date = new Date(value);

                return Number.isNaN(date.getTime())
                    ? ''
                    : date.toLocaleString('ru-RU', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
            };

            payload.forEach((message) => {
                const isUser = message.role === 'user';

                const row = document.createElement('div');
                // message-enter-active обязателен: в стилях чата .chat-message
                // стоит с opacity: 0 и проявляется этим классом. В чате его
                // добавляет анимация появления, здесь появляться нечему —
                // без него страница открывалась пустой при сообщениях,
                // лежащих в DOM целыми.
                row.className = `chat-message message-enter-active ${isUser ? 'user' : 'ai'}`;

                const avatar = document.createElement('span');
                avatar.className = `chat-avatar ${isUser ? 'user' : 'ai'}`;
                avatar.innerHTML = isUser
                    ? 'Вы'
                    : '<svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>';

                // Аватар отправителя подписывается его именем: читает диалог
                // другой человек, и «Вы» здесь означало бы не того.
                if (isUser) {
                    avatar.textContent = @json(mb_substr((string) ($export->sender?->name ?? '—'), 0, 2));
                    avatar.title = @json((string) ($export->sender?->name ?? ''));
                }

                const body = document.createElement('div');
                body.className = `chat-bubble ${isUser ? 'user' : 'ai'}`;

                const text = document.createElement('div');
                text.className = `chat-text ${isUser ? '' : 'chat-markdown'}`;

                // Текст пользователя разметкой не рисуется — только экранируется.
                //
                // Если модуль разметки не загрузился, текст всё равно
                // показывается — простой подстановкой. Пустая страница
                // прячет и сбой, и переписку; текст без разметки честно
                // показывает и то, что передали, и то, что оформление
                // не отработало.
                if (isUser || typeof window.renderChatMarkdown !== 'function') {
                    text.textContent = message.content;
                } else {
                    text.innerHTML = window.renderChatMarkdown(message.content);
                }

                body.append(text);

                // Показатели встают под своим ответом и во всю его ширину.
                if (! isUser && message.meta) {
                    const panel = buildWidgets(message.meta);

                    if (panel) {
                        const block = document.createElement('div');
                        block.className = 'shared-widgets mt-4 border-t border-graphite-100 pt-4';
                        block.append(panel);
                        body.append(block);
                    }
                }

                const stamp = time(message.created_at);

                if (stamp) {
                    const meta = document.createElement('div');
                    // На тёмном пузыре вопроса серый по серому не читается.
                    meta.className = `mt-2 text-xs ${isUser ? 'text-white/80' : 'text-graphite-600'}`;
                    meta.textContent = stamp;
                    body.append(meta);
                }

                row.append(avatar, body);
                list.append(row);
            });

            // Пустой снимок — сам по себе сообщение: молчащая страница
            // неотличима от поломки отрисовки, а разница между ними
            // для читателя существенная.
            if (! list.children.length) {
                list.innerHTML = '<p class="py-8 text-center text-sm text-graphite-600">В переданном диалоге нет сообщений.</p>';
            }
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', renderSharedThread);
        } else {
            // Документ уже разобран — модули отработали, ждать нечего.
            renderSharedThread();
        }
    </script>
</x-app-layout>

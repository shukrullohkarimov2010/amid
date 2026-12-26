{{--
    Данные в витрине: загрузка подключённой базы, её ход и итог сверки.

    Чат отвечает по витрине, а не по самой базе. Здесь видно, чем витрина
    наполнена, и здесь же запускается загрузка. Загрузка идёт отдельным
    процессом, без воркера очереди, и продолжается с последнего сверенного
    дня, если оборвалась. Пока она идёт, чат отвечает по прежним полным данным.

    Сверху — крупный статус простыми словами: есть ли в витрине данные и до какого числа
    (поле coverage из one-c.sync-status). Первая отрисовка берёт $martCoverage из кэша,
    если он есть, дальше панель обновляется опросом вместе с ходом загрузки.

    «Данные за последний час (из источника)» читает продажи НАПРЯМУЮ из базы-источника, минуя
    витрину (one-c.live-hour), и показывает их под кнопкой. Строка «Автообновление» отвечает на
    вопрос «как обновляется витрина» и предупреждает, если планировщик молчит.

    Не менять: id (mart-panel, mart-message, mart-sync, mart-live, mart-live-box, mart-state, mart-content,
    mart-verified, mart-coverage, mart-cov-*, mart-refresh*) и data-status-url / data-sync-url / data-live-url /
    data-coverage — на них опирается скрипт ниже.
--}}
<section class="card" id="mart-panel" data-status-url="{{ route('one-c.sync-status') }}" data-sync-url="{{ route('one-c.sync') }}" data-live-url="{{ route('one-c.live-hour') }}" data-coverage="{{ ! empty($martCoverage) ? json_encode($martCoverage, JSON_UNESCAPED_UNICODE) : '' }}">
    <div class="p-5 sm:p-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="flex min-w-0 items-start gap-3.5">
                <span class="stat-icon"><x-page.icon name="refresh" /></span>
                <div class="min-w-0">
                    <h2 class="card-title">Данные в витрине</h2>
                    <p class="mt-1 max-w-2xl text-sm leading-6 text-graphite-600">
                        Чат отвечает по витрине. Загрузка копирует в неё данные подключённой базы, сверяет каждый день с источником и
                        подменяет таблицы, только когда всё сошлось. Пока она идёт, чат отвечает по прежним данным. Более ранняя история
                        той же розничной базы на SQL Server сохраняется.
                    </p>
                </div>
            </div>
            <div class="flex w-full min-w-0 flex-wrap items-center gap-3 sm:w-auto sm:shrink-0">
                <span id="mart-message" class="hidden text-sm font-medium text-graphite-700" role="status"></span>
                <button type="button" id="mart-live" class="btn-secondary h-auto max-w-full whitespace-normal py-2 text-left" aria-controls="mart-live-box" aria-expanded="false">
                    <x-page.icon name="refresh" class="h-4 w-4" />
                    <span>Данные за последний час (из источника)</span>
                </button>
                <button type="button" id="mart-sync" class="btn-primary">
                    <x-page.icon name="refresh" class="h-4 w-4" />
                    <span>Загрузить данные</span>
                </button>
            </div>
        </div>

        {{-- Есть ли данные и до какого числа: цвет статуса зелёный / янтарный / нейтральный, красного нет намеренно. --}}
        <div id="mart-coverage" role="status" aria-live="polite" data-state="loading" class="mt-5 rounded-control border border-line bg-graphite-50 px-4 py-3.5">
            <p id="mart-cov-headline" class="text-base font-bold leading-6 text-graphite-900 sm:text-lg"><span class="skeleton-text block w-2/3"></span></p>
        </div>

        <div class="mt-3 overflow-hidden rounded-control border border-line">
            <table class="w-full text-left text-sm">
                <tbody class="divide-y divide-line">
                    <tr hidden>
                        <th scope="row" class="w-1/3 bg-graphite-50 px-4 py-2.5 font-medium text-graphite-700">Продажи по отчётам розницы</th>
                        <td id="mart-cov-reports" class="px-4 py-2.5 text-graphite-900">—</td>
                    </tr>
                    <tr>
                        <th scope="row" class="w-1/3 bg-graphite-50 px-4 py-2.5 font-medium text-graphite-700">Продажи по чекам</th>
                        <td id="mart-cov-sales" class="px-4 py-2.5 text-graphite-900">—</td>
                    </tr>
                    <tr>
                        <th scope="row" class="bg-graphite-50 px-4 py-2.5 font-medium text-graphite-700">Остатки на дату</th>
                        <td id="mart-cov-stock" class="px-4 py-2.5 tabular-nums text-graphite-900">—</td>
                    </tr>
                    <tr>
                        <th scope="row" class="bg-graphite-50 px-4 py-2.5 font-medium text-graphite-700">Товаров</th>
                        <td id="mart-cov-products" class="px-4 py-2.5 tabular-nums text-graphite-900">—</td>
                    </tr>
                    <tr>
                        <th scope="row" class="bg-graphite-50 px-4 py-2.5 font-medium text-graphite-700">Магазинов</th>
                        <td id="mart-cov-stores" class="px-4 py-2.5 tabular-nums text-graphite-900">—</td>
                    </tr>
                    <tr>
                        <th scope="row" class="bg-graphite-50 px-4 py-2.5 font-medium text-graphite-700">Загружено</th>
                        <td id="mart-cov-loaded" class="px-4 py-2.5 tabular-nums text-graphite-900">—</td>
                    </tr>
                </tbody>
            </table>
        </div>

        {{-- Как обновляется витрина. Янтарное предупреждение — если автообновление включено, но давно не срабатывало. --}}
        <div id="mart-refresh" class="mt-3 rounded-control border border-line px-4 py-3 text-sm leading-6 text-graphite-800">
            <p id="mart-refresh-line"><span class="skeleton-text block w-3/4"></span></p>
            <p id="mart-refresh-warning" class="mt-1.5 hidden font-semibold text-amber-900" role="alert"></p>
        </div>

        {{-- Живые данные из источника: заполняются скриптом через textContent, без разметки из ответа. --}}
        <div id="mart-live-box" class="mt-3 hidden rounded-control border border-line bg-white" aria-live="polite">
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-line px-4 py-3">
                <div class="min-w-0">
                    <p id="mart-live-title" class="text-base font-bold leading-6 text-graphite-900"></p>
                    <p id="mart-live-asof" class="mt-0.5 text-sm tabular-nums text-graphite-700"></p>
                </div>
                <button type="button" id="mart-live-refresh" class="btn-secondary btn-sm">
                    <x-page.icon name="refresh" class="h-4 w-4" />
                    <span>Обновить</span>
                </button>
            </div>
            <div id="mart-live-body" class="space-y-4 px-4 py-4"></div>
            <p class="border-t border-line px-4 py-2.5 text-xs leading-5 text-graphite-600">
                Данные читаются напрямую из базы-источника, минуя витрину.
            </p>
        </div>

        <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
            <div class="rounded-control border border-line bg-brand-50/60 px-4 py-3">
                <dt class="text-eyebrow uppercase text-graphite-600">Состояние</dt>
                <dd id="mart-state" class="mt-1.5 font-semibold text-graphite-900"><span class="skeleton-text block w-28"></span></dd>
            </div>
            <div class="rounded-control border border-line bg-brand-50/60 px-4 py-3">
                <dt class="text-eyebrow uppercase text-graphite-600">В витрине сейчас</dt>
                <dd id="mart-content" class="mt-1.5 break-words font-semibold text-graphite-900"><span class="skeleton-text block w-40"></span></dd>
            </div>
            <div class="rounded-control border border-line bg-brand-50/60 px-4 py-3">
                <dt class="text-eyebrow uppercase text-graphite-600">Сверка с источником</dt>
                <dd id="mart-verified" class="mt-1.5 font-semibold text-graphite-900"><span class="skeleton-text block w-24"></span></dd>
            </div>
        </dl>
    </div>
</section>

<script>
    (() => {
        const panel = document.getElementById('mart-panel');
        if (!panel) return;

        const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        const $ = (id) => document.getElementById(id);
        const button = $('mart-sync');
        let timer = null;

        const fmt = (n) => Number(n || 0).toLocaleString('ru-RU');
        const dash = '—';

        // «2026-11-15» → «15.11.2026»; «2026-11-15 14:15:09» → «15.11.2026 14:15».
        function fmtDate(value, withTime) {
            const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(value || ''));
            if (!m) return null;
            return `${m[3]}.${m[2]}.${m[1]}` + (withTime && m[4] ? ` ${m[4]}:${m[5]}` : '');
        }

        const count = (n) => (n === null || n === undefined ? dash : fmt(n));

        function days(n) {
            const mod10 = n % 10, mod100 = n % 100;
            const word = mod10 === 1 && mod100 !== 11 ? 'день' : (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14) ? 'дня' : 'дней');
            return `${n} ${word}`;
        }

        // «2026-11-17 14:35:40» → «14:35:40» (время сервера базы, без пересчёта в пояс браузера).
        function fmtClock(value, seconds) {
            const m = /[ T](\d{2}):(\d{2}):(\d{2})/.exec(String(value || ''));
            return m ? (seconds ? `${m[1]}:${m[2]}:${m[3]}` : `${m[1]}:${m[2]}`) : null;
        }

        const money = (n, currency) => Number(n || 0).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + (currency ? ' ' + currency : '');
        const qty = (n) => Number(n || 0).toLocaleString('ru-RU', { maximumFractionDigits: 3 });

        const toneClasses = {
            good: ['border-brand-200', 'bg-brand-50', 'text-brand-900'],
            warn: ['border-amber-200', 'bg-amber-50', 'text-amber-900'],
            calm: ['border-line', 'bg-graphite-50', 'text-graphite-900'],
        };

        // Что и каким тоном сказать про витрину. Текст без технических деталей.
        function headline(c) {
            const sales = c.sales || {};
            const first = fmtDate(c.retail_reports?.first_date || sales.first_date), last = fmtDate(sales.last_date);
            const lag = typeof sales.lag_days === 'number' ? sales.lag_days : null;

            switch (c.state) {
                case 'fresh':
                    return {
                        tone: 'good',
                        text: `Данные есть: продажи с ${first ?? dash} по ${last ?? dash}` + (lag === null ? '' : (lag === 0 ? ' (данные за сегодня)' : ` (отстаёт на ${days(lag)})`)),
                    };
                case 'stale':
                    return {
                        tone: 'warn',
                        text: (c.retail_reports ? `Данные устарели: продажи с ${first ?? dash} по ${last ?? dash}` : `Данные устарели: последняя продажа ${last ?? dash}`) + (lag === null ? '' : ` (отстаёт на ${lag} дн.)`),
                    };
                case 'empty':
                    return { tone: 'calm', text: 'Витрина пуста — данных нет, загрузите данные' };
                case 'unavailable':
                    return { tone: 'calm', text: 'Витрина недоступна (ClickHouse не отвечает)' };
                case 'unknown':
                    return { tone: 'calm', text: 'Данные есть, но дата последней продажи неизвестна' };
                default:
                    return null;
            }
        }

        function renderCoverage(c) {
            const box = $('mart-coverage');
            if (!c || !box) return;

            const said = headline(c);
            if (!said) return;

            box.dataset.state = c.state;
            Object.values(toneClasses).flat().forEach((cls) => box.classList.remove(cls));
            box.classList.remove('border-line', 'bg-graphite-50');
            toneClasses[said.tone].forEach((cls) => box.classList.add(cls));
            $('mart-cov-headline').textContent = said.text;

            const reports = c.retail_reports;
            $('mart-cov-reports').closest('tr').hidden = !reports;
            $('mart-cov-reports').textContent = reports
                ? `${fmtDate(reports.first_date)} — ${fmtDate(reports.last_date)}, отчётов: ${count(reports.rows)}. Числа чеков и среднего чека за эти дни в базе нет.`
                : dash;
            const sales = c.sales || {};
            const first = fmtDate(sales.first_date), last = fmtDate(sales.last_date);
            const partial = reports && reports.first_check_stores < reports.first_report_stores
                ? `. За ${first} чеки есть по ${reports.first_check_stores} магазинам, отчёты — по ${reports.first_report_stores}. Выручка за этот день неполная.`
                : '';
            $('mart-cov-sales').textContent = first && last
                ? `${first} — ${last}, строк: ${count(sales.rows)}` + partial
                : (sales.rows ? `строк: ${count(sales.rows)}` : dash);
            $('mart-cov-stock').textContent = fmtDate((c.stock || {}).balance_date) ?? dash;
            $('mart-cov-products').textContent = count(c.nomenclature_rows);
            $('mart-cov-stores').textContent = count(c.stores_rows);
            $('mart-cov-loaded').textContent = fmtDate(c.loaded_at, true) ?? dash;
        }

        function text(element, value, tone) {
            element.textContent = value;
            element.className = 'mt-1.5 break-words font-semibold ' + (tone === 'bad' ? 'text-rose-700' : tone === 'good' ? 'text-brand-700' : 'text-graphite-900');
        }

        // Строка «как обновляется витрина».
        function renderRefresh(r) {
            const line = $('mart-refresh-line'), warn = $('mart-refresh-warning'), box = $('mart-refresh');
            if (!r || !line) return;

            const when = (iso, withDate) => {
                const d = iso ? new Date(iso) : null;
                if (!d || Number.isNaN(d.getTime())) return null;
                const time = d.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' });
                return withDate ? d.toLocaleDateString('ru-RU') + ' ' + time : time;
            };

            let textLine;
            if (!r.enabled) {
                textLine = 'Автообновление: выключено (MART_AUTO_REFRESH). Витрина обновляется только полной загрузкой и ночной выгрузкой.';
            } else {
                const last = r.last;
                let lastText = 'запусков ещё не было';
                if (last && last.at) {
                    const at = when(last.at, true);
                    lastText = last.state === 'done' ? `${at}, успешно` : `${at}, завершился ошибкой`;
                }
                const next = when(r.next_expected_at, false);
                textLine = r.nightly_at
                    ? `Продажи обновляются ежедневно в ${r.nightly_at} (${r.timezone}). Остатки обновляются с ${r.stock_from} до ${r.stock_to} каждые ${r.interval_minutes} мин. Последнее отдельное обновление остатков — ${lastText}.`
                    : `Автообновление: включено (каждые ${r.interval_minutes} минут, перечитываются последние ${days(r.days)}); последний запуск: ${lastText}`
                        + (next ? `; ближайший ожидается ≈ ${next}` : '') + '.';
            }

            line.textContent = textLine;
            warn.classList.toggle('hidden', !r.stale);
            warn.textContent = r.stale
                ? 'Давно не было успешного обновления. Проверьте расписание, подключение к 1С и журнал загрузки.'
                : '';

            ['border-line', 'bg-white', 'border-amber-200', 'bg-amber-50'].forEach((cls) => box.classList.remove(cls));
            (r.stale ? ['border-amber-200', 'bg-amber-50'] : ['border-line', 'bg-white']).forEach((cls) => box.classList.add(cls));
        }

        // ---- Данные за последний час прямо из источника ----
        const live = { button: $('mart-live'), box: $('mart-live-box'), body: $('mart-live-body'), busy: false };

        function el(tag, cls, content) {
            const node = document.createElement(tag);
            if (cls) node.className = cls;
            if (content !== undefined && content !== null) node.textContent = content;
            return node;
        }

        function kpiCard(label, value) {
            const card = el('div', 'rounded-control border border-line bg-graphite-50 px-3.5 py-2.5');
            card.append(el('p', 'text-eyebrow uppercase text-graphite-600', label), el('p', 'mt-1 text-lg font-bold tabular-nums text-graphite-900', value));
            return card;
        }

        function topList(title, rows, withSku, currency) {
            const box = el('div', 'min-w-0');
            box.append(el('p', 'mb-1.5 text-sm font-semibold text-graphite-800', title));
            if (!rows.length) {
                box.append(el('p', 'text-sm text-graphite-600', 'Нет данных'));
                return box;
            }
            const list = el('ol', 'divide-y divide-line rounded-control border border-line text-sm');
            rows.forEach((row, i) => {
                const item = el('li', 'flex items-baseline justify-between gap-3 px-3 py-2');
                const name = el('span', 'min-w-0 break-words text-graphite-900', `${i + 1}. ${row.name || row.sku || dash}`);
                const sum = el('span', 'shrink-0 tabular-nums text-graphite-700', `${money(row.revenue, currency)} · ${qty(row.units)} ед.`);
                item.append(name, sum);
                list.append(item);
            });
            box.append(list);
            return box;
        }

        function linesTable(rows, withTime, currency) {
            const wrap = el('div', 'min-w-0');
            wrap.append(el('p', 'mb-1.5 text-sm font-semibold text-graphite-800', 'Последние продажи'));
            if (!rows.length) {
                wrap.append(el('p', 'text-sm text-graphite-600', 'Нет данных'));
                return wrap;
            }
            const scroll = el('div', 'overflow-x-auto rounded-control border border-line');
            const table = el('table', 'w-full min-w-[34rem] text-left text-sm');
            const head = el('tr', 'bg-graphite-50 text-graphite-700');
            [withTime ? 'Время' : 'Дата', 'Документ', 'Товар', 'Склад', 'Кол-во', 'Сумма'].forEach((title) => head.append(el('th', 'px-3 py-2 font-medium', title)));
            const thead = el('thead'); thead.append(head);
            const tbody = el('tbody', 'divide-y divide-line');
            rows.forEach((row) => {
                const tr = el('tr', 'text-graphite-900');
                const when = withTime ? fmtClock(row.at, false) : fmtDate(row.at);
                [when ?? dash, row.document || dash, row.product || dash, row.warehouse || dash, qty(row.quantity), money(row.amount, currency)].forEach((value, i) => {
                    tr.append(el('td', 'px-3 py-2' + (i >= 4 ? ' tabular-nums text-right' : '') + (i === 2 ? ' break-words' : ''), value));
                });
                tbody.append(tr);
            });
            table.append(thead, tbody);
            scroll.append(table);
            wrap.append(scroll);
            return wrap;
        }

        function sliceBlocks(slice, withTime, currency) {
            const k = slice.kpi || {};
            const kpis = el('div', 'grid grid-cols-2 gap-3 lg:grid-cols-4');
            kpis.append(
                kpiCard('Чеков', fmt(k.documents)),
                kpiCard('Строк', fmt(k.lines)),
                kpiCard('Единиц', qty(k.units)),
                kpiCard('Выручка', money(k.revenue, currency)),
            );
            const tops = el('div', 'grid gap-4 lg:grid-cols-2');
            tops.append(topList('Топ-5 товаров', slice.top_products || [], true, currency), topList('Топ-5 магазинов / складов', slice.top_warehouses || [], false, currency));
            return [kpis, tops, linesTable(slice.lines || [], withTime, currency)];
        }

        function renderLive(data) {
            const body = live.body;
            body.replaceChildren();
            live.box.classList.remove('hidden');
            live.button.setAttribute('aria-expanded', 'true');

            const currency = data.currency || '';
            const clock = fmtClock(data.as_of, true);
            const asOf = data.as_of ? `актуально на ${clock ?? dash} (время сервера базы, ${fmtDate(data.as_of) ?? dash})` : '';
            $('mart-live-asof').textContent = asOf;

            const note = (text, tone) => body.append(el('p', 'rounded-control border px-3.5 py-3 text-sm leading-6 ' + (tone === 'warn' ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-line bg-graphite-50 text-graphite-800'), text));

            switch (data.state) {
                case 'ok':
                case 'empty': {
                    const w = data.window || {};
                    $('mart-live-title').textContent = data.state === 'ok' ? 'Продажи за последний час' : 'За последний час продаж не было';
                    body.append(el('p', 'text-sm tabular-nums text-graphite-700', `Окно: с ${fmtClock(w.from, true) ?? dash} по ${fmtClock(w.to, true) ?? dash} (${fmtDate(w.to) ?? dash})`));
                    sliceBlocks(data, true, currency).forEach((node) => body.append(node));
                    break;
                }
                case 'no_time': {
                    $('mart-live-title').textContent = 'Данные за сегодня (не за час)';
                    note(window.readableText(data.message, ''), 'warn');
                    const today = data.today || {};
                    body.append(el('p', 'text-sm font-semibold text-graphite-800', `За сегодня, ${fmtDate(today.date) ?? dash}`));
                    if (today.has_sales) {
                        sliceBlocks(today, false, currency).forEach((node) => body.append(node));
                    } else {
                        body.append(el('p', 'rounded-control border border-line bg-graphite-50 px-3.5 py-3 text-sm text-graphite-800', 'За сегодня продаж ещё нет.'));
                    }
                    break;
                }
                default:
                    $('mart-live-title').textContent = data.state === 'unavailable' ? 'Источник недоступен' : (data.state === 'unsupported' ? 'Недоступно для этого подключения' : 'Подключение не настроено');
                    note(window.readableText(data.message, 'Не удалось прочитать данные источника.'), data.state === 'unavailable' ? 'warn' : undefined);
            }
        }

        async function loadLive() {
            if (live.busy) return;
            live.busy = true;
            live.button.disabled = true;
            $('mart-live-refresh').disabled = true;
            live.box.classList.remove('hidden');
            if (!live.body.children.length) {
                live.body.append(el('span', 'skeleton-text block w-2/3'));
            }

            try {
                const response = await fetch(panel.dataset.liveUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
                if (response.status === 429) {
                    live.body.replaceChildren(el('p', 'text-sm text-graphite-800', 'Слишком часто: подождите минуту и повторите.'));
                } else if (response.ok) {
                    renderLive(await response.json());
                } else {
                    live.body.replaceChildren(el('p', 'text-sm text-graphite-800', 'Не удалось прочитать данные источника.'));
                }
            } catch (_) {
                live.body.replaceChildren(el('p', 'text-sm text-graphite-800', 'Не удалось прочитать данные источника.'));
            } finally {
                live.busy = false;
                live.button.disabled = false;
                $('mart-live-refresh').disabled = false;
            }
        }

        live.button.addEventListener('click', loadLive);
        $('mart-live-refresh').addEventListener('click', loadLive);

        function render(data) {
            const sync = data.sync;
            const running = sync && sync.state === 'running';

            button.disabled = running || !data.can_sync;
            button.classList.toggle('hidden', !data.can_sync);

            if (!sync) {
                text($('mart-state'), 'Загрузок ещё не было');
            } else if (running) {
                text($('mart-state'), 'Идёт: ' + (sync.stage || 'подготовка') + '…');
            } else if (sync.state === 'done') {
                text($('mart-state'), 'Готово', 'good');
            } else {
                text($('mart-state'), sync.message || 'Загрузка не удалась', 'bad');
            }

            const mart = data.mart;
            text($('mart-content'), mart
                ? `${mart.type} · ${mart.name}, выгружено ${mart.exported_at}` + (data.mismatched ? ' — это не та база, что подключена сейчас' : '')
                : 'Отметки о выгрузке нет', data.mismatched ? 'bad' : undefined);

            if (sync && sync.state === 'done' && sync.verified) {
                text($('mart-verified'), sync.summary || 'Сошлось', 'good');
            } else if (sync && sync.state === 'done') {
                text($('mart-verified'), 'Сверка не выполнялась');
            } else {
                text($('mart-verified'), '—');
            }

            renderCoverage(data.coverage);
            renderRefresh(data.refresh);

            // Пока идёт загрузка — опрос раз в четыре секунды; в покое — раз в минуту (кэш витрины живёт 90 секунд).
            clearTimeout(timer);
            timer = setTimeout(load, running ? 4000 : 60000);
        }

        async function load() {
            try {
                const response = await fetch(panel.dataset.statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (response.ok) render(await response.json());
            } catch (_) {
                // Сеть на миг пропала — следующий опрос всё исправит.
                timer = setTimeout(load, 6000);
            }
        }

        button.addEventListener('click', async () => {
            button.disabled = true;
            const message = $('mart-message');
            message.classList.remove('hidden');
            message.textContent = 'Запускаю…';

            try {
                const response = await fetch(panel.dataset.syncUrl, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => ({}));
                message.textContent = window.readableText(data.message, response.ok ? 'Запущено.' : 'Не удалось запустить загрузку.');
            } catch (_) {
                message.textContent = 'Не удалось запустить загрузку.';
            }

            await load();
        });

        // Первая отрисовка из кэша сервера; нет его — заглушка, и load() ниже запросит статус.
        try {
            if (panel.dataset.coverage) renderCoverage(JSON.parse(panel.dataset.coverage));
        } catch (_) {
            // Битые данные не мешают: панель получит их опросом.
        }

        load();
    })();
</script>

/**
 * Окно «по магазинам» для строки товара в таблице показателей.
 *
 * Ничего здесь не считается: окно отправляет на сервер точное наименование товара и период панели,
 * а сервер без участия языковой модели складывает продажи товара по магазинам из витрины. Клиент
 * только рисует ответ и подпись «Как получено», поэтому число в окне совпадает с запросом к базе,
 * а не с чьим-то пересказом.
 *
 * Оформление — строками style: файл resources/css/app.css правит один редактор, а окну нужны всего
 * несколько правил. Цвета темы берутся с панели, из которой окно открыто: переменные заданы на
 * контейнере панели, а само окно лежит в body (у панели contain: paint обрезал бы его по границе).
 */

import { createPager, rangeLabel } from './ai-table-pager';
import { amount, el, getCurrency, percent, setCurrency, show, showAligned } from './ai-viz-core';

const THEME_VARIABLES = ['--ai-line', '--ai-text', '--ai-muted', '--ai-ink', '--ai-surface', '--ai-plane', '--ai-accent'];

const ISO_DAY = /^\d{4}-\d{2}-\d{2}$/;

const RU_MONTHS = ['янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];

/** «2026-11-04» → «4 ноя 2026». Строка разбирается как текст: даты без часового пояса сдвигались бы на сутки. */
const dayMonthYear = (iso) => (ISO_DAY.test(iso ?? '') ? `${Number(iso.slice(8, 10))} ${RU_MONTHS[Number(iso.slice(5, 7)) - 1]} ${iso.slice(0, 4)}` : '');

const dmy = (iso) => (ISO_DAY.test(iso ?? '') ? `${iso.slice(8, 10)}.${iso.slice(5, 7)}.${iso.slice(0, 4)}` : '');

const COLUMNS = [
    { key: 'store', title: 'Магазин', numeric: false },
    { key: 'revenue', title: 'Выручка', numeric: true, money: true },
    { key: 'margin', title: 'Маржа', numeric: true, money: true },
    { key: 'quantity', title: 'Количество', numeric: true },
    { key: 'orders', title: 'Чеков', numeric: true },
    { key: 'share_percent', title: 'Доля магазина в продажах товара', numeric: true, share: true },
];

/** Закрыть окно, открытое раньше: два окна друг над другом читаются как ошибка. */
function closeOpenDrilldown() {
    document.querySelector('.ai-drilldown-backdrop')?.dispatchEvent(new Event('ai-drilldown-close'));
}

/**
 * Оболочка окна: подложка, заголовок, полоса периода, закрытие по Esc / клику вне окна / кнопке.
 *
 * Содержимое и запрос к серверу задаёт вызывающий: оболочка только открывает окно и ведёт загрузку, не пуская
 * в него устаревший ответ (если период сменили раньше, чем пришёл предыдущий).
 *
 * @param {{kicker: string, title: string, ariaLabel: string, period: {start: string, end: string, data_first?: string|null, data_last?: string|null}, anchor?: HTMLElement, endpoint: string, loadingText: string, failureText: string, requestBody: object, render: (payload: object, view: object) => void}} options
 */
function openDrilldownShell({ kicker: kickerText, title, ariaLabel, period = {}, searchable = false, anchor, endpoint, loadingText, failureText, requestBody, render }) {
    closeOpenDrilldown();

    const opener = document.activeElement;
    const backdrop = el('div', 'ai-drilldown-backdrop');
    backdrop.style.cssText = 'position:fixed;inset:0;z-index:100000;display:flex;align-items:center;justify-content:center;'
        + 'padding:1rem;background:rgba(10,14,10,.55);box-sizing:border-box;';

    // Цвета темы: берутся с панели, из которой открыто окно; без неё — светлая палитра по умолчанию.
    const source = anchor ? getComputedStyle(anchor) : null;
    const fallback = {
        '--ai-line': 'rgba(32,40,32,.12)', '--ai-text': '#4a544a', '--ai-muted': '#6b756b', '--ai-ink': '#202820',
        '--ai-surface': '#ffffff', '--ai-plane': '#f7f8f7', '--ai-accent': '#347f24',
    };
    THEME_VARIABLES.forEach((name) => {
        const value = source?.getPropertyValue(name).trim();
        backdrop.style.setProperty(name, value || fallback[name]);
    });

    const dialog = el('div', 'ai-drilldown');
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-label', ariaLabel);
    dialog.tabIndex = -1;
    dialog.style.cssText = 'width:min(96vw,60rem);max-height:90vh;overflow:auto;box-sizing:border-box;padding:1rem 1.125rem 1.125rem;'
        + 'background:var(--ai-surface);color:var(--ai-text);border:1px solid var(--ai-line);border-radius:.875rem;'
        + 'box-shadow:0 1.5rem 3rem rgba(0,0,0,.35);font-size:.8125rem;line-height:1.4;';

    const head = el('div', 'ai-drilldown-head');
    head.style.cssText = 'display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;margin-bottom:.75rem;';
    const titles = el('div');
    const kicker = el('div', null, kickerText);
    kicker.style.cssText = 'color:var(--ai-muted);font-size:.75rem;';
    const name = el('div', null, title);
    name.style.cssText = 'color:var(--ai-ink);font-weight:700;font-size:1rem;overflow-wrap:anywhere;';
    titles.append(kicker, name);

    const close = document.createElement('button');
    close.type = 'button';
    close.textContent = '✕';
    close.setAttribute('aria-label', 'Закрыть');
    close.style.cssText = 'flex:none;width:2rem;height:2rem;border:1px solid var(--ai-line);border-radius:.5rem;background:var(--ai-surface);'
        + 'color:var(--ai-ink);font:inherit;cursor:pointer;';
    head.append(titles, close);

    const bar = el('div', 'ai-drilldown-period');
    bar.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:.5rem .75rem;margin-bottom:.75rem;padding:.5rem .75rem;'
        + 'background:var(--ai-plane);border:1px solid var(--ai-line);border-radius:.625rem;';

    const periodText = el('span', null, '');
    periodText.style.cssText = 'color:var(--ai-ink);font-weight:600;flex:1 1 12rem;';

    const dateInput = (value, label) => {
        const input = document.createElement('input');
        input.type = 'date';
        input.value = value;
        input.setAttribute('aria-label', label);
        if (period.data_first) input.min = period.data_first;
        if (period.data_last) input.max = period.data_last;
        input.style.cssText = 'padding:.25rem .5rem;border:1px solid var(--ai-line);border-radius:.5rem;background:var(--ai-surface);'
            + 'color:var(--ai-ink);font:inherit;font-size:.75rem;';

        return input;
    };

    // В поле — то, что реально считается: начало, не покрытое данными, подставлять нельзя.
    const from = dateInput(period.data_first && period.start < period.data_first ? period.data_first : period.start, 'Начало периода');
    const to = dateInput(period.data_last && period.end > period.data_last ? period.data_last : period.end, 'Конец периода');

    const apply = document.createElement('button');
    apply.type = 'button';
    apply.textContent = 'Показать';
    apply.style.cssText = 'padding:.25rem .75rem;border:1px solid var(--ai-accent);border-radius:.5rem;background:var(--ai-accent);'
        + 'color:#fff;font:inherit;font-size:.75rem;font-weight:600;cursor:pointer;';

    bar.append(periodText, from, to, apply);

    const body = el('div', 'ai-drilldown-body');
    const method = el('div', 'ai-drilldown-method');
    method.style.cssText = 'margin-top:.75rem;color:var(--ai-muted);font-size:.75rem;';

    const dated = Boolean(period.start && period.end);
    const search = el('input');
    const navigation = el('div');
    dialog.append(head);
    if (dated) dialog.append(bar);
    if (searchable) {
        search.type = 'search';
        search.maxLength = 100;
        search.placeholder = 'Найти товар по названию, коду или артикулу';
        search.setAttribute('aria-label', search.placeholder);
        search.style.cssText = 'width:100%;font:inherit;padding:.5rem;border-radius:.5rem;background:var(--ai-surface);color:var(--ai-ink);border:1px solid var(--ai-line);';
        dialog.append(search, navigation);
    }
    dialog.append(body, method);
    backdrop.append(dialog);
    document.body.append(backdrop);

    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    let closed = false;
    let request = 0;

    const shut = () => {
        if (closed) return;
        closed = true;
        document.removeEventListener('keydown', onKey, true);
        backdrop.remove();
        document.body.style.overflow = previousOverflow;
        if (opener && typeof opener.focus === 'function' && document.contains(opener)) opener.focus();
    };

    const onKey = (event) => {
        if (event.key === 'Escape') {
            event.stopPropagation();
            shut();
        }
    };

    document.addEventListener('keydown', onKey, true);
    backdrop.addEventListener('ai-drilldown-close', shut);
    backdrop.addEventListener('mousedown', (event) => {
        if (event.target === backdrop) shut();
    });
    close.addEventListener('click', shut);

    const message = (text, isError = false) => {
        const box = el('div', null, text);
        box.style.cssText = `padding:1rem;text-align:center;color:${isError ? '#c0392b' : 'var(--ai-muted)'};`;
        body.replaceChildren(box);
    };

    const appendNotes = (notes) => {
        if (notes.length === 0) return;
        const line = el('div', null, notes.join(' · '));
        line.style.cssText = 'margin-top:.5rem;color:var(--ai-muted);font-size:.75rem;';
        body.append(line);
    };

    const view = { body, method, periodText, message, appendNotes };

    const load = async (page = 1) => {
        if (closed) return;
        const own = ++request;
        const start = from.value;
        const end = to.value;

        periodText.textContent = `Период: ${dayMonthYear(start)} – ${dayMonthYear(end)}`;
        method.textContent = '';

        if (dated && (!ISO_DAY.test(start) || !ISO_DAY.test(end) || start > end)) {
            message('Укажите период: дата начала не позже даты конца.', true);

            return;
        }

        navigation.replaceChildren();
        message(loadingText);
        apply.disabled = true;

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify({ ...requestBody, ...(dated ? { start, end } : {}), ...(searchable ? { page, search: search.value.trim() } : {}) }),
            });
            const payload = await response.json().catch(() => null);

            if (closed || own !== request) return;

            if (!response.ok || !payload) {
                message(payload?.message ?? failureText, true);

                return;
            }

            render(payload, view);
            if (searchable && payload.total > payload.size && payload.size > 0) {
                const pager = createPager({ pages: Math.ceil(payload.total / payload.size), load });
                pager.show(payload.page);
                navigation.append(pager.element);
            }
            dialog.scrollTop = 0;
        } catch {
            if (!closed && own === request) message('Не удалось связаться с сервером. Попробуйте ещё раз.', true);
        } finally {
            if (!closed && own === request) apply.disabled = false;
        }
    };

    let timer;
    search.addEventListener('input', () => {
        ++request;
        clearTimeout(timer);
        navigation.replaceChildren();
        timer = setTimeout(() => load(), 250);
    });
    apply.addEventListener('click', () => load());
    [from, to].forEach((input) => input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') load();
    }));

    load();
    dialog.focus();
}

/**
 * Открыть окно с продажами товара по магазинам.
 *
 * @param {{product: string, period: {start: string, end: string, data_first?: string|null, data_last?: string|null}, currency?: string|null, anchor?: HTMLElement}} options
 */
export function openProductStores({ product, period, currency, anchor }) {
    const render = (payload, { body, method, periodText, message, appendNotes }) => {
        // Знак валюты приходит с сервера и кладётся перед отрисовкой: клиент его не знает и не предполагает.
        const previousCurrency = getCurrency();
        setCurrency(payload.currency === undefined ? currency : payload.currency);

        try {
            periodText.textContent = `Период: ${dayMonthYear(payload.period.start)} – ${dayMonthYear(payload.period.end)}`;
            method.textContent = payload.method ?? '';

            const notes = [];
            if (payload.data_first && payload.period.start < payload.data_first) notes.push(`начало периода раньше данных: учтено с ${dmy(payload.data_first)}`);
            if (payload.data_last && payload.period.end > payload.data_last) notes.push(`конец периода позже данных: учтено по ${dmy(payload.data_last)}`);
            if (payload.data_first && payload.data_last) notes.unshift(`В данных: ${dmy(payload.data_first)} – ${dmy(payload.data_last)}`);

            const stores = Array.isArray(payload.stores) ? payload.stores : [];

            // Магазины, у которых часть продаж без себестоимости: маржа там равна выручке и завышена — об этом говорим прямо.
            const uncosted = stores.filter((row) => Number(row.cost_missing_percent) > 0);
            const markUncosted = (td, percentValue) => {
                if (!(Number(percentValue) > 0)) return;
                const star = el('sup', null, ' *');
                star.title = `У ${percent(percentValue)} выручки нет себестоимости (или она ничтожна): маржа по ним почти равна выручке и завышена.`;
                star.style.cssText = 'color:#c0392b;font-weight:700;cursor:help;';
                td.append(star);
            };
            if (uncosted.length > 0) notes.push('* у части продаж в данных нет себестоимости (или она ничтожна): маржа по ним почти равна выручке и завышена');

            if (stores.length === 0) {
                message('За выбранный период этот товар не продавался ни в одном магазине.');
                appendNotes(notes);

                return;
            }

            const formats = Object.fromEntries(COLUMNS.filter((c) => c.numeric).map((c) => [
                c.key,
                showAligned([...stores.map((row) => row[c.key]), payload.totals?.[c.key]]),
            ]));
            const cell = (column, value) => {
                if (value === null || value === undefined) return '—';
                if (column.share) return percent(value);

                return column.money ? amount(Number(value), 'money') : formats[column.key](value);
            };

            const scroll = el('div');
            scroll.style.cssText = 'overflow:auto;border:1px solid var(--ai-line);border-radius:.625rem;';
            const table = el('table');
            table.style.cssText = 'width:100%;border-collapse:collapse;font-size:.8125rem;';

            const headRow = el('tr');
            COLUMNS.forEach((column) => {
                const th = el('th', null, column.title);
                th.style.cssText = `padding:.5rem .625rem;text-align:${column.numeric ? 'right' : 'left'};color:var(--ai-muted);font-weight:600;`
                    + 'border-bottom:1px solid var(--ai-line);background:var(--ai-plane);position:sticky;top:0;';
                headRow.append(th);
            });
            const thead = el('thead');
            thead.append(headRow);

            const tbody = el('tbody');
            const topShare = Math.max(...stores.map((row) => Number(row.share_percent) || 0), 0);

            stores.forEach((row) => {
                const tr = el('tr');
                COLUMNS.forEach((column) => {
                    const td = el('td', null, column.key === 'store' ? String(row.store ?? '') : cell(column, row[column.key]));
                    td.style.cssText = `padding:.4375rem .625rem;border-bottom:1px solid var(--ai-line);text-align:${column.numeric ? 'right' : 'left'};`
                        + `${column.numeric ? 'font-variant-numeric:tabular-nums;white-space:nowrap;' : 'color:var(--ai-ink);'}`;

                    if (column.key === 'margin') markUncosted(td, row.cost_missing_percent);

                    if (column.share && topShare > 0 && Number(row.share_percent) > 0) {
                        // Полоска — только оформление: ширина в долях самой большой доли, подпись остаётся числом.
                        const track = el('div');
                        track.style.cssText = 'height:.25rem;margin-top:.25rem;border-radius:.125rem;background:var(--ai-plane);';
                        const fill = el('div');
                        fill.style.cssText = `height:100%;width:${Math.max(2, (Number(row.share_percent) / topShare) * 100).toFixed(1)}%;`
                            + 'border-radius:.125rem;background:var(--ai-accent);';
                        track.append(fill);
                        td.append(track);
                    }

                    tr.append(td);
                });
                tbody.append(tr);
            });

            const tfoot = el('tfoot');
            const totalRow = el('tr');
            COLUMNS.forEach((column) => {
                const text = column.key === 'store'
                    ? `Итого: магазинов ${show(payload.totals?.stores ?? stores.length)}`
                    : cell(column, column.share ? (payload.totals?.share_percent ?? null) : payload.totals?.[column.key]);
                const td = el('td', null, text);
                if (column.key === 'margin') markUncosted(td, payload.totals?.cost_missing_percent);
                td.style.cssText = `padding:.5rem .625rem;text-align:${column.numeric ? 'right' : 'left'};font-weight:700;color:var(--ai-ink);`
                    + `${column.numeric ? 'font-variant-numeric:tabular-nums;white-space:nowrap;' : ''}`;
                totalRow.append(td);
            });
            tfoot.append(totalRow);

            table.append(thead, tbody, tfoot);
            scroll.append(table);
            body.replaceChildren(scroll);
            appendNotes(notes);
        } finally {
            setCurrency(previousCurrency);
        }
    };

    openDrilldownShell({
        kicker: 'Продажи товара по магазинам',
        title: product,
        ariaLabel: `Продажи товара по магазинам: ${product}`,
        period,
        anchor,
        endpoint: '/chat/product-stores',
        loadingText: 'Загружаю продажи по магазинам…',
        failureText: 'Не удалось получить продажи по магазинам. Попробуйте ещё раз.',
        requestBody: { product },
        render,
    });
}

const SHORTAGE_COLUMNS = [
    { key: 'product', title: 'Товар', numeric: false },
    { key: 'category', title: 'Категория', numeric: false },
    { key: 'status', title: 'Состояние', numeric: false },
    { key: 'available', title: 'Остаток', numeric: true },
    { key: 'average_daily_sales', title: 'Продаётся в день', numeric: true },
    { key: 'days_of_supply', title: 'Хватит дней', numeric: true },
    { key: 'revenue', title: 'Выручка за период', numeric: true, money: true },
];

const STATUS_TEXT = { sold_out: 'Закончилось', running_low: 'Скоро закончится' };

/**
 * Открыть окно «чего не хватает» для магазина: товары, которые в нём продаются, а остатка нет или он на исходе.
 *
 * Как и окно товара, ничего не считает: сервер без языковой модели отбирает позиции из витрины, клиент рисует
 * ответ и подпись «Как получено».
 *
 * @param {{store: string, period: {start: string, end: string, data_first?: string|null, data_last?: string|null}, currency?: string|null, anchor?: HTMLElement}} options
 */
export function openStoreShortages({ store, period, currency, anchor }) {
    const render = (payload, { body, method, periodText, message, appendNotes }) => {
        const previousCurrency = getCurrency();
        setCurrency(payload.currency === undefined ? currency : payload.currency);

        try {
            periodText.textContent = `Период продаж: ${dayMonthYear(payload.period.start)} – ${dayMonthYear(payload.period.end)}`;
            method.textContent = payload.method ?? '';

            const notes = [];
            if (payload.data_first && payload.period.start < payload.data_first) notes.push(`начало периода раньше данных: учтено с ${dmy(payload.data_first)}`);
            if (payload.data_last && payload.period.end > payload.data_last) notes.push(`конец периода позже данных: учтено по ${dmy(payload.data_last)}`);
            if (payload.data_first && payload.data_last) notes.unshift(`В данных о продажах: ${dmy(payload.data_first)} – ${dmy(payload.data_last)}`);

            const items = Array.isArray(payload.items) ? payload.items : [];
            const totals = payload.totals ?? {};

            if (items.length === 0) {
                message('В этом магазине нет товаров, которым не хватает остатка: всё, что продавалось за период, лежит с запасом.');
                appendNotes(notes);

                return;
            }

            const summary = el('div', null, `Закончилось: ${show(totals.sold_out ?? 0)} · скоро закончится (менее ${show(payload.threshold_days)} дн.): ${show(totals.running_low ?? 0)}`
                + (totals.total > items.length ? ` · показаны ${show(items.length)} самых важных из ${show(totals.total)}` : ''));
            summary.style.cssText = 'margin-bottom:.5rem;color:var(--ai-ink);font-weight:600;';

            const formats = Object.fromEntries(SHORTAGE_COLUMNS.filter((c) => c.numeric && !c.money && c.key !== 'days_of_supply').map((c) => [
                c.key,
                showAligned(items.map((row) => row[c.key])),
            ]));

            const cell = (column, row) => {
                const value = row[column.key];

                if (column.key === 'status') return STATUS_TEXT[value] ?? '';
                if (column.key === 'days_of_supply') {
                    if (value === null || value === undefined) return '—';

                    return Number(value) < 1 ? 'меньше 1' : show(value);
                }
                if (!column.numeric) return String(value ?? '');
                if (value === null || value === undefined) return '—';

                return column.money ? amount(Number(value), 'money') : formats[column.key](value);
            };

            const scroll = el('div');
            scroll.style.cssText = 'overflow:auto;max-height:60vh;border:1px solid var(--ai-line);border-radius:.625rem;';
            const table = el('table');
            table.style.cssText = 'width:100%;border-collapse:collapse;font-size:.8125rem;';

            const headRow = el('tr');
            SHORTAGE_COLUMNS.forEach((column) => {
                const th = el('th', null, column.title);
                th.style.cssText = `padding:.5rem .625rem;text-align:${column.numeric ? 'right' : 'left'};color:var(--ai-muted);font-weight:600;`
                    + 'border-bottom:1px solid var(--ai-line);background:var(--ai-plane);position:sticky;top:0;';
                headRow.append(th);
            });
            const thead = el('thead');
            thead.append(headRow);

            const tbody = el('tbody');
            items.forEach((row) => {
                const tr = el('tr');
                SHORTAGE_COLUMNS.forEach((column) => {
                    const td = el('td', null, cell(column, row));
                    td.style.cssText = `padding:.4375rem .625rem;border-bottom:1px solid var(--ai-line);text-align:${column.numeric ? 'right' : 'left'};`
                        + `${column.numeric ? 'font-variant-numeric:tabular-nums;white-space:nowrap;' : 'color:var(--ai-ink);'}`;

                    if (column.key === 'status') {
                        td.style.fontWeight = '600';
                        td.style.whiteSpace = 'nowrap';
                        td.style.color = row.status === 'sold_out' ? '#c0392b' : '#b9770e';
                    }

                    tr.append(td);
                });
                tbody.append(tr);
            });

            table.append(thead, tbody);
            scroll.append(table);
            body.replaceChildren(summary, scroll);
            appendNotes(notes);
        } finally {
            setCurrency(previousCurrency);
        }
    };

    openDrilldownShell({
        kicker: 'Чего не хватает в магазине',
        title: store,
        ariaLabel: `Чего не хватает в магазине: ${store}`,
        period,
        anchor,
        endpoint: '/chat/store-shortages',
        loadingText: 'Загружаю товары, которых не хватает…',
        failureText: 'Не удалось получить список товаров. Попробуйте ещё раз.',
        requestBody: { store },
        render,
    });
}

const DEAD_STOCK_COLUMNS = [
    { key: 'product', title: 'Товар', numeric: false },
    { key: 'category', title: 'Категория', numeric: false },
    { key: 'available', title: 'Остаток', numeric: true },
    { key: 'unit_cost', title: 'Себестоимость ед.', numeric: true, money: true },
    { key: 'value', title: 'Себестоимость остатка', numeric: true, money: true },
];

/**
 * Открыть окно «что залежалось» для магазина или склада: товары, которых за период не продали нигде в сети,
 * а здесь они лежат.
 *
 * Клиент ничего не считает: сервер без языковой модели отбирает позиции из витрины. Стоимость — по учётной себестоимости 1С; где её
 * в источнике нет, окно пишет «нет себестоимости», а не «0,00».
 *
 * @param {{store: string, period: {start: string, end: string, data_first?: string|null, data_last?: string|null}, currency?: string|null, anchor?: HTMLElement}} options
 */
export function openStoreDeadStock({ store, period, currency, anchor }) {
    const render = (payload, { body, method, periodText, message, appendNotes }) => {
        const previousCurrency = getCurrency();
        setCurrency(payload.currency === undefined ? currency : payload.currency);

        try {
            periodText.textContent = `Период без продаж: ${dayMonthYear(payload.period.start)} – ${dayMonthYear(payload.period.end)}`;
            method.textContent = payload.method ?? '';

            const notes = [];
            if (payload.data_first && payload.period.start < payload.data_first) notes.push(`начало периода раньше данных: учтено с ${dmy(payload.data_first)}`);
            if (payload.data_last && payload.period.end > payload.data_last) notes.push(`конец периода позже данных: учтено по ${dmy(payload.data_last)}`);
            if (payload.data_first && payload.data_last) notes.unshift(`В данных о продажах: ${dmy(payload.data_first)} – ${dmy(payload.data_last)}`);

            const items = Array.isArray(payload.items) ? payload.items : [];
            const totals = payload.totals ?? {};

            const virtual = totals.virtual_excluded ?? null;
            if (virtual && virtual.positions > 0) {
                notes.push(`Не учтён условный остаток 1С по собственному производству: ${show(virtual.positions)} поз., ${show(virtual.quantity)} ед. — это не товар на полке, а условный слой учёта`);
            }

            if (items.length === 0) {
                message('Здесь нет залежавшихся товаров: всё, что лежит, за этот период где-то в сети продавалось.');
                appendNotes(notes);

                return;
            }

            const summary = el('div', null, `Залежавшихся позиций: ${show(totals.positions ?? items.length)} · остаток ${show(totals.quantity ?? 0)} ед.`
                + (totals.value ? ` · себестоимость ${amount(Number(totals.value), 'money')}` : ' · себестоимость неизвестна')
                + (totals.positions > items.length ? ` · показаны ${show(items.length)} первых` : ''));
            summary.style.cssText = 'margin-bottom:.5rem;color:var(--ai-ink);font-weight:600;';

            const quantityFormat = showAligned(items.map((row) => row.available));

            const cell = (column, row) => {
                const value = row[column.key];

                if (!column.numeric) return String(value ?? '');
                if (value === null || value === undefined) return 'нет себестоимости';

                return column.money ? amount(Number(value), 'money') : quantityFormat(value);
            };

            const scroll = el('div');
            scroll.style.cssText = 'overflow:auto;max-height:60vh;border:1px solid var(--ai-line);border-radius:.625rem;';
            const table = el('table');
            table.style.cssText = 'width:100%;border-collapse:collapse;font-size:.8125rem;';

            const headRow = el('tr');
            DEAD_STOCK_COLUMNS.forEach((column) => {
                const th = el('th', null, column.title);
                th.style.cssText = `padding:.5rem .625rem;text-align:${column.numeric ? 'right' : 'left'};color:var(--ai-muted);font-weight:600;`
                    + 'border-bottom:1px solid var(--ai-line);background:var(--ai-plane);position:sticky;top:0;';
                headRow.append(th);
            });
            const thead = el('thead');
            thead.append(headRow);

            const tbody = el('tbody');
            items.forEach((row) => {
                const tr = el('tr');
                DEAD_STOCK_COLUMNS.forEach((column) => {
                    const td = el('td', null, cell(column, row));
                    td.style.cssText = `padding:.4375rem .625rem;border-bottom:1px solid var(--ai-line);text-align:${column.numeric ? 'right' : 'left'};`
                        + `${column.numeric ? 'font-variant-numeric:tabular-nums;white-space:nowrap;' : 'color:var(--ai-ink);'}`;
                    if (column.numeric && (row[column.key] === null || row[column.key] === undefined)) td.style.color = 'var(--ai-muted)';
                    tr.append(td);
                });
                tbody.append(tr);
            });

            table.append(thead, tbody);
            scroll.append(table);
            body.replaceChildren(summary, scroll);
            appendNotes(notes);
        } finally {
            setCurrency(previousCurrency);
        }
    };

    openDrilldownShell({
        kicker: 'Что залежалось в магазине',
        title: store,
        ariaLabel: `Что залежалось в магазине: ${store}`,
        period,
        anchor,
        endpoint: '/chat/store-dead-stock',
        loadingText: 'Загружаю залежавшиеся товары…',
        failureText: 'Не удалось получить список товаров. Попробуйте ещё раз.',
        requestBody: { store },
        render,
    });
}

export function openCategoryProducts({ category, period, anchor, source, selection }) {
    const context = { nomenclature: 'Номенклатура', sales: 'Товары с продажами', stock: 'Товары в остатках' };
    openDrilldownShell({
        kicker: context[source],
        title: category,
        ariaLabel: `Товары категории «${category}»`,
        period: source === 'sales' ? period ?? {} : {},
        searchable: true,
        anchor,
        endpoint: '/chat/category-products',
        loadingText: 'Загружаю товары…',
        failureText: 'Не удалось получить товары категории.',
        requestBody: { category, source, selection },
        render(payload, { body, method }) {
            const { items, total, page, size } = payload;
            const first = (page - 1) * size + 1;
            const count = el('p', null, `Товаров в выборке — ${show(total)}`);
            count.style.cssText = 'font-weight:600;margin:.75rem 0;color:var(--ai-ink)';
            count.setAttribute('role', 'status');
            if (total > size) count.append(' · ' + rangeLabel(first, first + items.length - 1, total));
            body.replaceChildren(count);
            method.textContent = 'Каждый код товара учтён один раз.' + (payload.scope?.limited ? ' Действуют ограничения доступа.' : '');
            if (!items.length) return;
            const scroll = el('div', 'ai-table-scroll');
            scroll.style.overflow = 'auto';
            const table = el('table', 'ai-table');
            const head = el('thead');
            const header = el('tr');
            const columns = { name: 'Товар', sku: 'Код', article: 'Артикул', unit: 'Ед. изм.' };
            if (source !== 'nomenclature') columns.quantity = source === 'sales' ? 'Продано' : 'Остаток по учёту';
            Object.values(columns).forEach(label => header.append(el('th', null, label)));
            head.append(header);
            const rows = el('tbody');
            items.forEach(item => {
                const row = el('tr');
                Object.keys(columns).forEach(key => {
                    const value = key === 'quantity' ? show(item[key]) : String(item[key] ?? '');
                    row.append(el('td', key === 'quantity' ? 'is-num' : null, value || '—'));
                });
                rows.append(row);
            });
            table.append(head, rows);
            scroll.append(table);
            body.append(scroll);
        },
    });
}

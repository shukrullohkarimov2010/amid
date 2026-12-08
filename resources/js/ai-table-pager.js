/**
 * Страницы таблицы «Все показатели»: «‹ 1 2 3 … N ›», «Показано 11–20 из 23 169» и переход по номеру.
 *
 * Ничего здесь не считается: строки и итог страницы приходят с сервера (POST /chat/table-page) — тем же запросом
 * к витрине, что дал первую страницу, со сдвигом. Клиент только рисует и подписывает «Показано …»; число страниц
 * и общее число позиций сообщил сервер.
 *
 * Оформление — строками style: файл resources/css/app.css правит один редактор. Цвета берутся из переменных
 * темы панели, в которой лежит таблица.
 */

import { el } from './ai-viz-core';

const BUTTON = 'min-width:2rem;padding:.25rem .5rem;border:1px solid var(--ai-line);border-radius:.5rem;background:var(--ai-surface);'
    + 'color:var(--ai-text);font:inherit;font-size:.75rem;font-variant-numeric:tabular-nums;cursor:pointer;';

const CURRENT = 'min-width:2rem;padding:.25rem .5rem;border:1px solid var(--ai-accent);border-radius:.5rem;background:var(--ai-accent);'
    + 'color:#fff;font:inherit;font-size:.75rem;font-weight:600;font-variant-numeric:tabular-nums;cursor:default;';

/** «23169» → «23 169»: разряды отбиваются неразрывным пробелом, число не переносится по строкам. */
export const spaced = (n) => Math.trunc(Number(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');

/** «Показано 11–20 из 23 169». */
export const rangeLabel = (from, to, total) => `Показано ${spaced(from)}–${spaced(to)} из ${spaced(total)}`;

/**
 * Какие номера показать: первая и последняя страницы, текущая с двумя соседями с каждой стороны, между ними «…».
 * Разрыв в одну страницу номером закрывается: «1 … 3» читается хуже, чем «1 2 3».
 *
 * @returns {Array<number|'…'>}
 */
export function pageWindow(page, pages) {
    const wanted = new Set([1, pages]);
    for (let n = page - 2; n <= page + 2; n++) {
        if (n >= 1 && n <= pages) wanted.add(n);
    }

    const sorted = [...wanted].sort((a, b) => a - b);
    const out = [];
    sorted.forEach((n, i) => {
        const gap = i > 0 ? n - sorted[i - 1] : 1;
        if (gap === 2) out.push(n - 1);
        else if (gap > 2) out.push('…');
        out.push(n);
    });

    return out;
}

/**
 * Панель страниц под таблицей.
 *
 * @param {{ pages: number, load: (page: number) => Promise<void> }} options load сам рисует страницу и сообщает об ошибке
 * @returns {{ element: HTMLElement, show: (page: number) => void, busy: (on: boolean) => void, fail: (message: string) => void }}
 */
export function createPager({ pages, load }) {
    const root = el('nav', 'ai-table-pager');
    root.setAttribute('aria-label', 'Страницы таблицы');
    root.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:.375rem .75rem;margin-top:.625rem;';

    const numbers = el('div', 'ai-table-pager-numbers');
    numbers.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:.25rem;';

    const jump = el('form', 'ai-table-pager-jump');
    jump.style.cssText = 'display:flex;align-items:center;gap:.375rem;margin-left:auto;font-size:.75rem;color:var(--ai-muted);';
    jump.noValidate = true;

    const input = document.createElement('input');
    input.type = 'number';
    input.min = '1';
    input.max = String(pages);
    input.inputMode = 'numeric';
    input.placeholder = '№';
    input.setAttribute('aria-label', `Номер страницы, от 1 до ${pages}`);
    input.style.cssText = 'width:4.5rem;padding:.25rem .5rem;border:1px solid var(--ai-line);border-radius:.5rem;background:var(--ai-surface);'
        + 'color:var(--ai-ink);font:inherit;font-size:.75rem;';

    const go = document.createElement('button');
    go.type = 'submit';
    go.textContent = 'Перейти';
    go.style.cssText = BUTTON;

    const status = el('div', 'ai-table-pager-status', '');
    status.setAttribute('role', 'status');
    status.style.cssText = 'flex-basis:100%;font-size:.75rem;color:var(--ai-muted);';
    status.hidden = true;

    jump.append(input, el('span', null, `из ${spaced(pages)}`), go);
    root.append(numbers, jump, status);

    let current = 1;
    let working = false;

    const button = (text, target, { label, disabled = false, active = false } = {}) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = text;
        b.style.cssText = active ? CURRENT : BUTTON;
        if (label) b.setAttribute('aria-label', label);
        if (active) b.setAttribute('aria-current', 'page');
        if (disabled || working) {
            b.disabled = true;
            if (!active) b.style.opacity = '.5';
            if (!active) b.style.cursor = 'default';
        }
        if (!active) b.addEventListener('click', () => load(target));

        return b;
    };

    const draw = () => {
        numbers.replaceChildren(
            button('‹', current - 1, { label: 'Предыдущая страница', disabled: current <= 1 }),
            ...pageWindow(current, pages).map((n) => {
                if (n === '…') {
                    const gap = el('span', null, '…');
                    gap.style.cssText = 'padding:0 .25rem;color:var(--ai-muted);';
                    gap.setAttribute('aria-hidden', 'true');

                    return gap;
                }

                return button(spaced(n), n, { label: `Страница ${n}`, active: n === current });
            }),
            button('›', current + 1, { label: 'Следующая страница', disabled: current >= pages }),
        );
        input.disabled = working;
        go.disabled = working;
        root.setAttribute('aria-busy', String(working));
    };

    jump.addEventListener('submit', (event) => {
        event.preventDefault();
        const raw = input.value.trim();
        const target = Number(raw);

        if (raw === '' || !Number.isInteger(target) || target < 1 || target > pages) {
            status.hidden = false;
            status.style.color = 'var(--ai-ink)';
            status.textContent = `Введите номер страницы от 1 до ${spaced(pages)}.`;
            input.focus();

            return;
        }

        if (target !== current) load(target);
    });

    draw();

    return {
        element: root,
        show(page) {
            current = page;
            status.hidden = true;
            input.value = '';
            draw();
        },
        busy(on) {
            working = on;
            draw();
        },
        fail(message) {
            status.hidden = false;
            status.style.color = 'var(--ai-ink)';
            status.textContent = message;
        },
    };
}

/**
 * Запросить страницу у сервера.
 *
 * @returns {Promise<{rows: object[], footer: object, page: number, pages: number, from: number, to: number, total: number}>}
 */
export async function fetchTablePage(token, page) {
    let response;

    try {
        response = await fetch('/chat/table-page', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ token, page }),
        });
    } catch {
        throw new Error('Нет связи с сервером. Проверьте соединение и повторите.');
    }

    let body = null;

    try {
        body = await response.json();
    } catch {
        body = null;
    }

    if (!response.ok) {
        const first = body?.errors ? Object.values(body.errors).flat()[0] : null;

        throw new Error(body?.message ?? first ?? 'Страницу получить не удалось. Повторите попытку позже.');
    }

    return body;
}

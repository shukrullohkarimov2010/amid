/**
 * Виджеты страниц «Обзор», «Аналитика» и кабинетов ролей.
 *
 * 1. [data-source-status] — состояние источника данных: один запрос к тому же
 *    маршруту, что использует плашка в чате (только чтение), без повторов.
 * 2. [data-page-chart] — интерактивные графики Chart.js. Данные приходят в
 *    data-chart уже готовыми; здесь они только рисуются. null — «данных нет»:
 *    линия разрывается, ноль не подставляется.
 *
 * Цвета — из ai-viz-core (единая палитра: зелёный бренда только первый ряд).
 * Chart.js и его части регистрирует ai-chart.js.
 */

import { Chart } from 'chart.js';
import './ai-chart';
import { color, theme } from './ai-viz-core';

const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;

/* ---------- Состояние источника ---------- */

// state сервера -> [тон, короткое слово для пилюли, заголовок и пояснение по умолчанию].
// Недоступность показывается янтарным, не красным: чат и документы при этом работают.
const STATUS_TEXT = {
    ready: ['ready', 'Данные готовы', 'Данные готовы к работе', 'Источник отвечает, предупреждений об актуальности нет.'],
    unavailable: ['warn', 'Источник данных недоступен', 'Аналитическая витрина недоступна', 'Вопросы по продажам и остаткам сейчас могут быть недоступны.'],
    stale: ['warn', 'Данные устарели', 'Данные витрины устарели', ''],
    loading: ['info', 'Данные обновляются', 'Данные обновляются', ''],
};

function applyStatus(root, payload) {
    const known = STATUS_TEXT[payload.state];
    const [tone, label, fallbackTitle, fallbackDetail] = known ?? ['warn', 'Данные могут быть неактуальны', 'Данные могут быть неактуальны', ''];

    root.dataset.state = tone;
    root.querySelector('[data-status-label]').textContent = label;
    root.querySelector('[data-status-title]').textContent = payload.title || fallbackTitle;
    root.querySelector('[data-status-detail]').textContent = payload.detail || fallbackDetail;
}

/* Один запрос на адрес за страницу: пилюля, героя и карточки состояния питает один и тот же ответ. */
const jsonCache = new Map();

function loadJson(url) {
    if (!jsonCache.has(url)) {
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), 10000);

        jsonCache.set(
            url,
            fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal,
            })
                .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
                .finally(() => window.clearTimeout(timer)),
        );
    }

    return jsonCache.get(url);
}

function initSourceStatus(root) {
    loadJson(root.dataset.url)
        .then((payload) => applyStatus(root, payload))
        .catch(() => {
            root.dataset.state = 'unknown';
            root.querySelector('[data-status-label]').textContent = 'Статус данных не проверен';
            root.querySelector('[data-status-title]').textContent = 'Состояние источника не удалось проверить';
            root.querySelector('[data-status-detail]').textContent = 'Откройте чат: там статус данных показывается в шапке.';
        });
}

/* ---------- «Спросите ассистента»: чипы только при доступном источнике ---------- */

const AVAILABLE_STATES = ['ready', 'stale'];

function initAsk(root) {
    const chips = root.querySelector('[data-ask-chips]');
    const skeleton = root.querySelector('[data-ask-skeleton]');
    const hint = (name) => root.querySelector(`[data-hint="${name}"]`);
    const settle = (shown) => {
        skeleton?.setAttribute('hidden', '');
        shown?.removeAttribute('hidden');
    };

    loadJson(root.dataset.url)
        .then((payload) => settle(AVAILABLE_STATES.includes(payload.state) ? chips : hint('unavailable')))
        .catch(() => settle(hint('error')));
}

/* ---------- Карточки «Состояние данных» ---------- */

const MS_DAY = 86400000;
const nf = new Intl.NumberFormat('ru-RU');

const pad2 = (n) => String(n).padStart(2, '0');
const formatDate = (iso) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso ?? '');

    return m ? `${m[3]}.${m[2]}.${m[1]}` : null;
};
const formatMoment = (iso) => {
    if (!iso) {
        return null;
    }

    const date = new Date(String(iso).replace(' ', 'T'));

    return Number.isNaN(date.getTime())
        ? null
        : `${pad2(date.getDate())}.${pad2(date.getMonth() + 1)} в ${pad2(date.getHours())}:${pad2(date.getMinutes())}`;
};
const lagDaysFrom = (iso) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso ?? '');

    if (!m) {
        return null;
    }

    const now = new Date();
    const today = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate());

    return Math.max(0, Math.round((today - Date.UTC(+m[1], +m[2] - 1, +m[3])) / MS_DAY));
};

function fillCard(card, { tone = 'neutral', value = '', hint = '', badge = false }) {
    card.dataset.tone = tone;
    card.classList.remove('is-loading');
    card.querySelector('[data-card-value]').textContent = value;
    card.querySelector('[data-card-hint]').textContent = hint;
    const badgeNode = card.querySelector('[data-card-badge]');
    if (badgeNode) {
        badgeNode.hidden = !badge;
    }
}

const SHORT_STATE = { ready: 'Данные готовы', stale: 'Данные устарели', loading: 'Данные обновляются', unavailable: 'Витрина недоступна' };

function describeFreshness(source, coverage) {
    const lastDate = coverage?.sales?.last_date ?? source?.data_until ?? null;
    const lag = coverage?.sales?.lag_days ?? lagDaysFrom(lastDate);

    if (coverage && coverage.has_data === false) {
        return { value: 'Данных пока нет', hint: 'Загрузите данные на странице «1С».' };
    }

    if (!lastDate) {
        return { value: 'Дата неизвестна', hint: source?.title || 'Свежесть данных не определена.' };
    }

    const stale = source?.state === 'stale' || (lag !== null && lag > 2);
    const hint = lag === null ? '' : lag === 0 ? 'Актуально на сегодня' : `Отстаёт на ${lag} дн.`;

    return { tone: stale ? 'warn' : 'ok', value: formatDate(lastDate), hint };
}

function describeSource(source, sync, admin) {
    if (admin) {
        const mart = sync?.mart;
        const rows = sync?.coverage?.sales?.rows;

        if (!mart) {
            return { value: 'Не подключён', hint: 'Подключите базу на странице «1С».' };
        }

        return {
            tone: source?.state === 'ready' ? 'ok' : 'warn',
            value: [mart.type, mart.name].filter(Boolean).join(' · '),
            hint: rows ? `В витрине ${nf.format(rows)} строк продаж` : 'Витрина подключена',
        };
    }

    let tone = 'neutral';
    if (source?.state === 'ready') {
        tone = 'ok';
    } else if (AVAILABLE_STATES.includes(source?.state) || source?.state === 'loading') {
        tone = 'warn';
    }

    return {
        tone,
        value: SHORT_STATE[source?.state] ?? 'Данные могут быть неактуальны',
        hint: source?.detail || (source?.state === 'ready' ? 'Источник отвечает, предупреждений нет.' : source?.title || ''),
    };
}

function describeRefresh(refresh) {
    if (!refresh) {
        return { value: 'Нет сведений', hint: '' };
    }

    if (!refresh.enabled) {
        return { value: 'Выключено', hint: 'Витрина обновляется только вручную.' };
    }

    const last = formatMoment(refresh.last_success_at);

    return {
        tone: refresh.stale ? 'warn' : 'ok',
        value: `Каждые ${refresh.interval_minutes} мин`,
        hint: last ? `Последний запуск ${last}` : 'Запусков пока не было',
        badge: refresh.stale === true,
    };
}

function initDataCards(root) {
    const grid = root.querySelector('[data-data-cards]');
    const error = root.querySelector('[data-data-error]');
    const card = (name) => root.querySelector(`[data-card="${name}"]`);
    const admin = Boolean(root.dataset.syncUrl);

    const requests = [loadJson(root.dataset.sourceUrl)];
    if (admin) {
        requests.push(loadJson(root.dataset.syncUrl));
    }

    Promise.allSettled(requests).then(([sourceResult, syncResult]) => {
        grid.setAttribute('aria-busy', 'false');

        if (sourceResult.status !== 'fulfilled') {
            grid.hidden = true;
            error.hidden = false;

            return;
        }

        const source = sourceResult.value;
        const sync = syncResult?.status === 'fulfilled' ? syncResult.value : null;

        fillCard(card('freshness'), describeFreshness(source, sync?.coverage));
        fillCard(card('source'), describeSource(source, sync, admin && sync !== null));

        const refreshCard = card('refresh');
        if (refreshCard) {
            fillCard(refreshCard, describeRefresh(sync?.refresh));
        }
    });
}

/* ---------- Графики ---------- */

const numberFormat = (decimals) => new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 0, maximumFractionDigits: decimals });

function fillGradient(chart, hex) {
    const { ctx, chartArea } = chart;
    const rgb = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)).join(', ');

    if (!chartArea || chartArea.bottom === chartArea.top) {
        return `rgba(${rgb}, 0.12)`;
    }

    const gradient = ctx.createLinearGradient(0, chartArea.top, 0, chartArea.bottom);
    gradient.addColorStop(0, `rgba(${rgb}, 0.20)`);
    gradient.addColorStop(1, `rgba(${rgb}, 0.01)`);

    return gradient;
}

function lineConfig(spec, fmt) {
    const t = theme();
    const single = spec.datasets.length === 1;

    return {
        type: 'line',
        data: {
            labels: spec.labels,
            datasets: spec.datasets.map((dataset, i) => {
                const hex = color(dataset.color ?? i).line;
                const area = dataset.area ?? (i === 0);

                return {
                    label: dataset.label,
                    data: dataset.data,
                    borderColor: hex,
                    borderWidth: 2.5,
                    borderDash: dataset.dashed ? [5, 4] : [],
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    pointBackgroundColor: t.surface,
                    pointBorderColor: hex,
                    pointBorderWidth: 2,
                    tension: 0.3,
                    spanGaps: false,
                    fill: area,
                    backgroundColor: (context) => fillGradient(context.chart, hex),
                };
            }),
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: reducedMotion() ? false : { duration: 500 },
            interaction: { mode: 'index', intersect: false },
            layout: { padding: { top: 4, right: 8 } },
            plugins: {
                legend: single
                    ? { display: false }
                    : { position: 'top', align: 'start', labels: { color: t.text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 16, font: { size: 12 } } },
                tooltip: {
                    backgroundColor: 'rgba(32, 40, 32, 0.95)',
                    padding: 10,
                    cornerRadius: 8,
                    usePointStyle: true,
                    callbacks: {
                        title: (items) => spec.tooltipTitles?.[items[0].dataIndex] ?? items[0].label,
                        label: (item) => ` ${item.dataset.label}: ${fmt.format(item.parsed.y)}${spec.unit ? ' ' + spec.unit : ''}`,
                    },
                },
            },
            scales: {
                x: { grid: { display: false }, border: { color: t.axis }, ticks: { color: t.text, font: { size: 11 }, maxRotation: 0, autoSkipPadding: 12 } },
                y: {
                    beginAtZero: true,
                    grace: '12%',
                    border: { display: false },
                    grid: { color: t.grid },
                    ticks: { color: t.muted, font: { size: 11 }, precision: spec.decimals === 0 ? 0 : undefined, maxTicksLimit: 6, callback: (value) => fmt.format(value) },
                },
            },
        },
    };
}

function doughnutConfig(spec, fmt) {
    const t = theme();
    const dataset = spec.datasets[0];
    const total = dataset.data.reduce((sum, value) => sum + (Number(value) || 0), 0);
    const colors = (dataset.color ?? dataset.data.map((_, i) => i)).map((index) => color(index).line);

    return {
        type: 'doughnut',
        data: {
            labels: spec.labels,
            datasets: [{ label: dataset.label, data: dataset.data, backgroundColor: colors, borderColor: t.surface, borderWidth: 3, hoverOffset: 6 }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: reducedMotion() ? false : { duration: 500 },
            cutout: '64%',
            plugins: {
                legend: { position: 'bottom', labels: { color: t.text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14, font: { size: 12 } } },
                tooltip: {
                    backgroundColor: 'rgba(32, 40, 32, 0.95)',
                    padding: 10,
                    cornerRadius: 8,
                    usePointStyle: true,
                    callbacks: {
                        label: (item) => {
                            const share = total > 0 ? Math.round((item.parsed / total) * 100) : 0;

                            return ` ${item.label}: ${fmt.format(item.parsed)}${spec.unit ? ' ' + spec.unit : ''} (${share}%)`;
                        },
                    },
                },
            },
        },
    };
}

function initChart(wrap) {
    const canvas = wrap.querySelector('canvas');
    let spec;

    try {
        spec = JSON.parse(wrap.dataset.chart);
    } catch {
        return;
    }

    if (!canvas || !spec?.labels?.length || !spec.datasets?.length || Chart.getChart(canvas)) {
        return;
    }

    const fmt = numberFormat(spec.decimals ?? 0);
    const config = spec.type === 'doughnut' ? doughnutConfig(spec, fmt) : lineConfig(spec, fmt);

    new Chart(canvas.getContext('2d'), config);
}

function closeStatusOnOutside() {
    document.addEventListener('click', (event) => {
        document.querySelectorAll('details[data-source-status][open]').forEach((node) => {
            if (!node.contains(event.target)) {
                node.open = false;
            }
        });
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            document.querySelectorAll('details[data-source-status][open]').forEach((node) => {
                node.open = false;
                node.querySelector('summary')?.focus();
            });
        }
    });
}

function boot() {
    closeStatusOnOutside();
    document.querySelectorAll('[data-source-status]').forEach(initSourceStatus);
    document.querySelectorAll('[data-ask]').forEach(initAsk);
    document.querySelectorAll('[data-data-state]').forEach(initDataCards);
    document.querySelectorAll('[data-page-chart]').forEach(initChart);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}

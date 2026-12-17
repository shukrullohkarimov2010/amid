/**
 * Виджеты, привязанные к теме запроса.
 *
 * Получают готовое описание с сервера (TopicWidgets.php, InsightWidgets.php,
 * WidgetBuilder.php) и только рисуют его: доли, приросты, итоги и подписи
 * приходят посчитанными. Ширина полосы, дуга шкалы и радиус пузыря —
 * оформление, а не утверждение, и подписью не выводятся.
 *
 * Направление изменения всегда обозначено значком и словом, а не одним
 * цветом: цвет читают не все, а в чёрно-белой печати он исчезает.
 */

import { Chart } from 'chart.js';
import {
    amount, axisNumber, color, compact, el, frame, percent, show, STATUS, svgEl, theme,
} from './ai-viz-core';
import { canvasBox, note, options as chartOptions } from './ai-insight-widgets';

/** Значение с единицей: проценты, деньги или просто число. */
const fmt = (value, unit) => (unit === 'percent' ? percent(value) : amount(value, unit));

const tone = (value) => (value === null || value === undefined || value === 0 ? 'flat' : value > 0 ? 'up' : 'down');
const arrow = (value) => (tone(value) === 'up' ? '▲' : tone(value) === 'down' ? '▼' : '►');

/** Ширина полосы в процентах: оформление, а не данные. */
const ratio = (value, max) => (!max || max <= 0 ? 0 : Math.max(0, Math.min(100, (value / max) * 100)));

/* ------------------------------------------------------------------ */
/* Карточки чисел                                                      */
/* ------------------------------------------------------------------ */

/** Число, его прирост к прошлому периоду и разница в единицах. */
function kpiDelta(spec) {
    const box = frame(spec, 'ai-widget-kpi');
    const valueText = amount(spec.value, spec.unit);
    box.append(el('div', `ai-kpi-value${valueText.length > 9 ? ' is-long' : ''}`, valueText));

    const direction = tone(spec.delta_percent ?? spec.delta);
    const badge = el('div', `ai-kpi-delta ${direction}`);
    badge.append(
        el('span', 'ai-kpi-arrow', arrow(spec.delta_percent ?? spec.delta)),
        el('span', null, spec.delta_percent === null || spec.delta_percent === undefined
            ? '—'
            : percent(spec.delta_percent, { sign: true })),
    );
    box.append(badge);

    if (spec.delta !== null && spec.delta !== undefined) {
        box.append(el('div', 'ai-kpi-caption', `${spec.delta > 0 ? '+' : ''}${amount(spec.delta, spec.unit)} ${spec.caption ?? ''}`.trim()));
    } else if (spec.caption) {
        box.append(el('div', 'ai-kpi-caption', spec.caption));
    }

    // Результат движка причин: база сравнения, значимость и что проверить дальше приходят с сервера готовыми.
    if (spec.basis_value !== undefined && spec.basis_value !== null) {
        box.append(el('div', 'ai-kpi-caption', `База: ${amount(spec.basis_value, spec.unit)}`));
    }

    if (spec.significant === false) {
        box.append(el('div', 'ai-kpi-caption', 'Изменение итога в пределах обычных колебаний.'));
    }

    if (Array.isArray(spec.next_checks) && spec.next_checks.length) {
        const list = el('ul', 'ai-evidence-list');
        spec.next_checks.forEach((text) => list.append(el('li', null, text)));
        box.append(el('div', 'ai-kpi-caption', 'Что проверить дальше:'), list);
    }

    return box;
}

/** Итог с линией хода: число и его ряд читаются одним взглядом. */
function kpiSparkline(spec) {
    const box = frame(spec, 'ai-widget-kpi');
    const valueText = show(spec.value);
    box.append(el('div', `ai-kpi-value${valueText.length > 9 ? ' is-long' : ''}`, valueText));

    const points = spec.series ?? [];

    if (points.length > 1) {
        const min = Math.min(...points);
        const max = Math.max(...points);
        const span = max - min || 1;
        const path = points
            .map((p, i) => `${(i / (points.length - 1)) * 100},${28 - ((p - min) / span) * 26}`)
            .join(' ');

        const svg = svgEl('svg', { viewBox: '0 0 100 30', preserveAspectRatio: 'none', class: 'ai-sparkline' });
        svg.append(svgEl('polyline', { points: path }));
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', `Ход показателя: от ${show(points[0])} до ${show(points[points.length - 1])}`);
        box.append(svg);

        if (spec.from_label && spec.to_label) {
            const axis = el('div', 'ai-spark-axis');
            axis.append(el('span', null, spec.from_label), el('span', null, spec.to_label));
            box.append(axis);
        }
    }

    if (spec.caption) box.append(el('div', 'ai-kpi-caption', spec.caption));

    return box;
}

/** Значок динамики за весь период: направление словом, значком и числом. */
function trendBadge(spec) {
    const box = frame(spec, 'ai-widget-trend');
    const direction = tone(spec.value);
    const badge = el('div', `ai-trend ${direction}`);

    badge.append(
        el('span', 'ai-kpi-arrow', arrow(spec.value)),
        el('span', 'ai-kpi-value', percent(spec.value, { sign: true })),
    );
    box.append(badge);
    box.append(el('div', 'ai-kpi-caption', `${direction === 'up' ? 'Рост' : direction === 'down' ? 'Снижение' : 'Без изменений'} ${spec.caption ?? ''}`.trim()));

    return box;
}

/** Было и стало крупно, с приростом между двумя числами. */
function comparison(spec) {
    const box = frame(spec, 'ai-widget-comparison');
    const pair = el('div', 'ai-compare');

    const side = (title, value, strong) => {
        const cell = el('div', 'ai-compare-side');
        cell.append(el('div', 'ai-kpi-caption', title), el('div', `ai-kpi-value${strong ? '' : ' is-muted'}`, amount(value, spec.unit)));

        return cell;
    };

    pair.append(
        side(spec.before_label ?? 'Было', spec.before, false),
        el('div', 'ai-compare-arrow', '→'),
        side(spec.after_label ?? 'Стало', spec.after, true),
    );
    box.append(pair);

    const growth = spec.growth_percent;
    const chip = el('span', `ai-growth-chip ${tone(growth)}`, growth === null || growth === undefined ? '—' : `${arrow(growth)} ${percent(growth, { sign: true })}`);
    const row = el('div', 'ai-compare-foot');
    row.append(chip);
    if (growth === null || growth === undefined) row.append(el('span', 'ai-widget-note', 'Нулевая база: прирост от нуля не определён.'));
    box.append(row);

    return box;
}

/* ------------------------------------------------------------------ */
/* Шкалы                                                               */
/* ------------------------------------------------------------------ */

/** Полукруг: доля от нуля до максимума, число под дугой. */
function gauge(spec) {
    const box = frame(spec, 'ai-widget-gauge');
    const svg = svgEl('svg', { viewBox: '0 0 100 56', class: 'ai-gauge', role: 'img' });
    svg.setAttribute('aria-label', `${spec.title}: ${fmt(spec.value, spec.unit)}`);

    const arc = (cls, portion) => {
        const path = svgEl('path', { d: 'M 8 50 A 42 42 0 0 1 92 50', class: cls, pathLength: 100 });
        if (portion !== undefined) path.setAttribute('stroke-dasharray', `${portion} 100`);

        return path;
    };

    svg.append(arc('ai-gauge-track'), arc('ai-gauge-fill', ratio(spec.value, spec.max)));
    box.append(svg, el('div', 'ai-kpi-value ai-gauge-value', fmt(spec.value, spec.unit)));

    if (spec.caption) box.append(el('div', 'ai-kpi-caption', spec.caption));

    return box;
}

/** Полоса заполнения: доля от целого. */
function progress(spec) {
    // Название стоит подписью самой полосы, а не отдельным заголовком над ней:
    // карточка из одной полосы с двумя строками текста выглядит пустой.
    const box = frame({ ...spec, title: '' }, 'ai-widget-progress');
    const row = el('div', 'ai-progress-row');
    row.append(el('span', 'ai-progress-label', spec.caption ?? spec.title), el('span', 'ai-progress-value', fmt(spec.value, spec.unit)));

    const track = el('div', 'ai-progress-track');
    const bar = el('div', 'ai-progress-bar');
    bar.style.width = `${ratio(spec.value, spec.max)}%`;
    track.append(bar);
    box.append(row, track);

    return box;
}

/* ------------------------------------------------------------------ */
/* Воронка, водопад, матрица                                           */
/* ------------------------------------------------------------------ */

/** Ступени и доля каждой от первой: где теряется поток. */
function funnel(spec) {
    const box = frame(spec, 'ai-widget-funnel');
    const max = Math.max(...(spec.stages ?? []).map((stage) => Number(stage.value) || 0), 0);

    (spec.stages ?? []).forEach((stage, index) => {
        const row = el('div', 'ai-funnel-row');
        const bar = el('div', 'ai-funnel-bar');
        bar.style.width = `${ratio(stage.value, max)}%`;
        bar.style.background = color(index).line;
        bar.title = `${stage.label}: ${show(stage.value)}`;

        const value = el('span', 'ai-funnel-value', show(stage.value));

        if (index > 0 && stage.share_of_first_percent !== null && stage.share_of_first_percent !== undefined) {
            value.append(el('span', 'ai-funnel-share', ` · ${percent(stage.share_of_first_percent)}`));
        }

        row.append(el('span', 'ai-funnel-label', stage.label), bar, value);
        box.append(row);
    });

    note(box, 'Доля считается от первой ступени.');

    return box;
}

/** Вклад со знаком: что тянет итог вверх, а что вниз. Ноль — по центру. */
function waterfall(spec) {
    const box = frame(spec, 'ai-widget-diverging');
    const reach = Math.max(...(spec.steps ?? []).map((step) => Math.abs(step.value)), 0) || 1;

    (spec.steps ?? []).forEach((step) => {
        const direction = tone(step.value);
        const row = el('div', 'ai-diverge-row is-wide');
        row.append(el('span', 'ai-diverge-label', step.label));

        const track = el('div', 'ai-diverge-track');
        const bar = el('div', `ai-diverge-bar ${direction}`);
        bar.style.width = `${(Math.abs(step.value) / reach) * 50}%`;
        bar.style.background = direction === 'down' ? STATUS.critical : STATUS.good;
        bar.style[direction === 'down' ? 'right' : 'left'] = '50%';
        track.append(bar);

        const value = el('span', `ai-growth-chip ${direction}`, `${direction === 'down' ? '↓' : '↑'} ${compact(step.value, spec.unit)}`);
        value.title = amount(step.value, spec.unit);
        row.append(track, value);
        box.append(row);
    });

    const net = el('div', 'ai-waterfall-net');
    net.append(
        el('span', null, 'Итого'),
        el('span', `ai-growth-chip ${tone(spec.net)}`, `${tone(spec.net) === 'down' ? '↓' : '↑'} ${amount(spec.net, spec.unit)}`),
    );
    box.append(net);

    note(box, `Вверх — ${spec.positive}, вниз — ${spec.negative} из ${spec.items_count}.`
        + (spec.items_count > spec.steps.length ? ` Показаны ${spec.steps.length} крупнейших по величине.` : ''));

    return box;
}

/** Матрица двух признаков: число в клетке, яркость — величина. */
function heatmap(spec) {
    const box = frame(spec, 'ai-widget-heatmap');
    const values = (spec.rows ?? []).flatMap((row) => row.values.map(Number).filter(Number.isFinite));
    const min = Math.min(...values);
    const max = Math.max(...values);
    const span = max - min || 1;

    const grid = el('div', 'ai-heat-grid');
    grid.style.gridTemplateColumns = `2.25rem repeat(${(spec.columns ?? []).length}, minmax(3rem, 1fr))`;
    grid.append(el('div', 'ai-heat-corner'));
    (spec.columns ?? []).forEach((column) => grid.append(el('div', 'ai-heat-col', String(column))));

    (spec.rows ?? []).forEach((row) => {
        grid.append(el('div', 'ai-heat-row', String(row.label)));

        row.values.forEach((value, index) => {
            const cell = el('div', 'ai-heat-cell', show(value));
            const level = (Number(value) - min) / span;

            // Ступень насыщенности — оформление; цвет цифры переключается
            // по светлоте заливки, иначе на тёмных клетках она пропадает.
            cell.style.background = `rgba(${hexToRgb(color(0).line)}, ${0.1 + level * 0.85})`;
            cell.style.color = level > 0.5 ? '#ffffff' : 'var(--ai-ink)';
            cell.title = row.hints?.[index] ?? `${row.label}: ${show(value)}`;
            cell.setAttribute('tabindex', '0');
            cell.setAttribute('aria-label', cell.title);
            grid.append(cell);
        });
    });

    box.append(grid);
    note(box, spec.note);

    return box;
}

const hexToRgb = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)).join(', ');

/* ------------------------------------------------------------------ */
/* Таблицы                                                             */
/* ------------------------------------------------------------------ */

/**
 * Таблица с подписанными колонками: числа справа и с единицей, текст слева
 * и с переносом. Причина и действие в одну строку не помещаются, а обрезанные
 * они не читаются.
 */
function dataTable(spec) {
    const box = frame(spec, 'ai-widget-table');
    const scroll = el('div', 'ai-table-scroll');
    const table = el('table', 'ai-table');
    const head = el('tr');
    const columns = spec.columns ?? [];
    const isNumber = (value) => typeof value === 'number' && Number.isFinite(value);

    columns.forEach((column) => head.append(el('th', (spec.rows ?? []).some((row) => isNumber(row[column])) ? 'is-num' : null, spec.column_titles?.[column] ?? column)));
    const thead = el('thead');
    thead.append(head);

    const body = el('tbody');

    (spec.rows ?? []).forEach((row) => {
        const tr = el('tr');

        columns.forEach((column) => {
            const value = row[column];
            const numeric = isNumber(value);
            const cell = el('td', numeric ? 'ai-cell-number' : 'ai-cell-text', numeric ? fmt(value, spec.units?.[column]) : String(value ?? ''));
            tr.append(cell);
        });

        body.append(tr);
    });

    table.append(thead, body);

    if (spec.footer) {
        const foot = el('tfoot');
        const tr = el('tr');

        columns.forEach((column) => {
            const value = spec.footer[column];
            const numeric = isNumber(value);
            tr.append(el('td', numeric ? 'ai-cell-number' : 'ai-cell-text', numeric ? fmt(value, spec.units?.[column]) : String(value ?? '')));
        });

        foot.append(tr);
        table.append(foot);
    }

    scroll.append(table);
    box.append(scroll);

    return box;
}

/* ------------------------------------------------------------------ */
/* Пустое состояние                                                    */
/* ------------------------------------------------------------------ */

/** Инструмент отработал, а показывать нечего: об этом сказано прямо. */
function emptyState(spec) {
    const box = frame(spec, 'ai-widget-empty');
    box.append(el('div', 'ai-empty-text', spec.caption ?? 'Данных нет'));
    if (spec.hint) box.append(el('div', 'ai-empty-hint', spec.hint));

    return box;
}

/* ------------------------------------------------------------------ */
/* Пузыри                                                              */
/* ------------------------------------------------------------------ */

/** Три показателя разом: по осям и площадью пузыря. */
function bubble(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 300);
    const t = theme();
    const base = chartOptions();
    const biggest = Math.max(...spec.points.map((point) => point.size), 0) || 1;

    // Радиус — площадь, поэтому корень: пузырь вдвое крупнее по значению
    // не должен выглядеть вчетверо. Числа радиуса — оформление.
    const radius = (size) => 4 + Math.sqrt(Math.max(0, size) / biggest) * 16;

    new Chart(canvas.getContext('2d'), {
        type: 'bubble',
        data: {
            datasets: [{
                label: spec.size_label,
                data: spec.points.map((point) => ({ x: point.x, y: point.y, r: radius(point.size), point })),
                backgroundColor: color(0).fill.replace('0.10', '0.55'),
                borderColor: color(0).line,
                borderWidth: 1.5,
                hoverBorderWidth: 2.5,
            }],
        },
        options: {
            ...base,
            plugins: {
                ...base.plugins,
                tooltip: {
                    ...base.plugins.tooltip,
                    callbacks: {
                        title: (items) => items[0].raw.point.label,
                        label: (item) => [
                            ` ${spec.x_label}: ${amount(item.raw.point.x, spec.x_unit)}`,
                            ` ${spec.y_label}: ${amount(item.raw.point.y, spec.y_unit)}`,
                            ` ${spec.size_label}: ${amount(item.raw.point.size, spec.size_unit)}`,
                        ],
                    },
                },
            },
            scales: {
                x: {
                    ...base.scales.x,
                    beginAtZero: false,
                    title: { display: true, text: spec.x_label, color: t.muted, font: { size: 11 } },
                    ticks: { ...base.scales.x.ticks, callback: (v) => axisNumber(v) },
                },
                y: {
                    ...base.scales.y,
                    beginAtZero: false,
                    title: { display: true, text: spec.y_label, color: t.muted, font: { size: 11 } },
                },
            },
        },
    });

    note(box, `Размер пузыря — «${spec.size_label}». Показаны ${spec.points.length} из ${spec.items_count} позиций, самые крупные по размеру.`);

    return box;
}

export const TOPIC_WIDGETS = {
    'kpi-delta': kpiDelta,
    'kpi-sparkline': kpiSparkline,
    'trend-badge': trendBadge,
    comparison,
    gauge,
    progress,
    funnel,
    waterfall,
    heatmap,
    table: dataTable,
    'summary-table': dataTable,
    empty: emptyState,
    bubble,
};

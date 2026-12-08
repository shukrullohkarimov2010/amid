/**
 * Профессиональные аналитические виджеты.
 *
 * Получают готовое описание с сервера (ProfessionalWidgets.php) и только
 * рисуют его. Ни одно число здесь не вычисляется: клиент подписывает,
 * раскладывает и красит. Позиция маркера на шкале, ширина полосы, ступень
 * цвета — оформление, а не утверждение, и подписью не выводится.
 *
 * Направление изменения всегда обозначено знаком и словом, а не одним
 * цветом: цвет читают не все, а в чёрно-белой печати он исчезает.
 */

import { Chart } from 'chart.js';
import {
    amount, axisNumber, color, compact, el, frame, percent, plural, rgbOf,
    show, STATUS, theme,
} from './ai-viz-core';
import { canvasBox, note, options as chartOptions } from './ai-insight-widgets';

const WEEKDAYS_SHORT = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];

/** Знак изменения: значок и оттенок по направлению. */
const tone = (value) => (value === null || value === undefined || value === 0 ? 'flat' : value > 0 ? 'up' : 'down');
const arrow = (value) => (tone(value) === 'up' ? '↑' : tone(value) === 'down' ? '↓' : '→');

/** Плашка прироста: «↑ +12,5 %», а для неопределённого прироста — прочерк. */
function chip(value) {
    return el('span', `ai-growth-chip ${tone(value)}`, value === null || value === undefined ? '—' : `${arrow(value)} ${percent(value, { sign: true })}`);
}

/** Легенда из цветных точек и подписей. */
function legend(items) {
    const row = el('div', 'ai-pro-legend');

    items.forEach(({ label, swatch, kind }) => {
        const item = el('span', 'ai-pro-legend-item');
        const mark = el('span', `ai-pro-legend-mark ${kind ?? 'dot'}`);
        mark.style.background = swatch;
        item.append(mark, document.createTextNode(label));
        row.append(item);
    });

    return row;
}

/** Общие опции линейных графиков: подписи легенды сверху слева. */
function withLegend(base) {
    const t = theme();

    return {
        ...base,
        plugins: {
            ...base.plugins,
            legend: {
                display: true,
                position: 'top',
                align: 'start',
                labels: { color: t.text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, boxHeight: 8, padding: 16, font: { size: 12 } },
            },
        },
    };
}

/** Метка периода для оси: обрезается до даты, если пришло время. */
const tick = (label) => String(label).slice(0, 10);

/* ------------------------------------------------------------------ */
/* 1. Сводка                                                           */
/* ------------------------------------------------------------------ */

function statSummary(spec) {
    const box = frame(spec, 'ai-widget-stats');
    const grid = el('div', 'ai-stat-grid');

    const cells = [
        ['Значений', show(spec.count)],
        spec.sum !== null ? ['Итого', amount(spec.sum, spec.unit)] : null,
        ['Среднее', amount(spec.mean, spec.unit)],
        ['Медиана', amount(spec.median, spec.unit)],
        ['Минимум', amount(spec.min, spec.unit), spec.min_label],
        ['Максимум', amount(spec.max, spec.unit), spec.max_label],
        spec.deviation !== null ? ['Разброс (σ)', amount(spec.deviation, spec.unit)] : null,
        spec.variation_percent !== null ? ['Вариация', percent(spec.variation_percent)] : null,
    ].filter(Boolean);

    cells.forEach(([label, value, hint]) => {
        const cell = el('div', 'ai-stat');
        cell.append(el('span', 'ai-stat-label', label), el('span', 'ai-stat-value', value));
        if (hint) cell.append(el('span', 'ai-stat-hint', hint));
        grid.append(cell);
    });

    box.append(grid);
    note(box, 'Вариация — разброс в процентах от среднего: чем она выше, тем менее показательно среднее.');

    return box;
}

/* ------------------------------------------------------------------ */
/* 2. Связь показателей                                                */
/* ------------------------------------------------------------------ */

function correlation(spec) {
    const box = frame(spec, 'ai-widget-table');
    const count = spec.measures.length;
    const grid = el('div', 'ai-corr-grid');
    grid.style.gridTemplateColumns = `minmax(4rem, 8rem) repeat(${count}, minmax(2.25rem, 1fr))`;

    grid.append(el('span', 'ai-corr-corner'));
    spec.measures.forEach((name) => grid.append(el('span', 'ai-corr-head', name)));

    spec.matrix.forEach((cells, row) => {
        grid.append(el('span', 'ai-corr-rowname', spec.measures[row]));

        cells.forEach((r, column) => {
            const cell = el('span', 'ai-corr-cell', r === null ? '—' : show(r));

            if (r !== null) {
                // Знак — оттенок (синий вверх, оранжевый вниз), сила — насыщенность.
                const strength = Math.abs(r);
                cell.style.background = `rgba(${rgbOf(color(r >= 0 ? 0 : 1).line)}, ${Math.max(0.06, strength * 0.9)})`;
                cell.style.color = strength > 0.55 ? '#ffffff' : 'var(--ai-ink)';
                cell.title = `${spec.measures[row]} и ${spec.measures[column]}: ${show(r)}`;
            }

            if (row === column) cell.classList.add('is-self');
            grid.append(cell);
        });
    });

    box.append(grid);

    if (spec.strongest) {
        const { a, b, r } = spec.strongest;
        note(box, `Сильнее всего связаны «${a}» и «${b}»: ${show(r)} (${r >= 0 ? 'растут вместе' : 'один растёт, другой падает'}). `
            + `По ${spec.observations} наблюдениям. Связь показателей не означает, что один вызывает другой.`);
    }

    return box;
}

/* ------------------------------------------------------------------ */
/* 3. Против среднего                                                  */
/* ------------------------------------------------------------------ */

function bullet(spec) {
    const box = frame(spec, 'ai-widget-bullet');
    const scale = Math.max(...spec.items.map((item) => item.value), spec.mean, spec.median) || 1;
    const at = (value) => `${Math.max(0, Math.min(100, (value / scale) * 100))}%`;

    box.append(legend([
        { label: 'Значение', swatch: color(0).line, kind: 'bar' },
        { label: `Среднее ${compact(spec.mean, spec.unit)}`, swatch: color(1).line, kind: 'line' },
        { label: `Медиана ${compact(spec.median, spec.unit)}`, swatch: color(4).line, kind: 'line' },
    ]));

    spec.items.forEach((item) => {
        const row = el('div', 'ai-bullet-row');
        row.append(Object.assign(el('span', 'ai-bullet-label', item.label), { title: item.label }));

        const track = el('div', 'ai-bullet-track');
        const bar = el('div', 'ai-bullet-bar');
        bar.style.width = at(item.value);
        bar.style.background = color(0).line;

        const mean = el('div', 'ai-bullet-marker');
        mean.style.left = at(spec.mean);
        mean.style.background = color(1).line;

        const median = el('div', 'ai-bullet-marker is-median');
        median.style.left = at(spec.median);
        median.style.background = color(4).line;

        track.append(bar, median, mean);
        row.append(track, el('span', 'ai-bullet-value', compact(item.value, spec.unit)));
        row.title = `${item.label}: ${amount(item.value, spec.unit)}`;
        box.append(row);
    });

    note(box, `Показаны ${spec.items.length} из ${spec.items_count}. Среднее и медиана посчитаны по всем позициям.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 4. Отклонение от среднего                                           */
/* ------------------------------------------------------------------ */

function divergingBar(spec) {
    const box = frame(spec, 'ai-widget-diverging');
    const reach = Math.max(...spec.items.map((item) => Math.abs(item.deviation_percent ?? 0))) || 1;

    box.append(el('div', 'ai-widget-subtitle', `Ноль — среднее: ${amount(spec.mean, spec.unit)}`));

    spec.items.forEach((item) => {
        const deviation = item.deviation_percent ?? 0;
        const direction = tone(deviation);
        const row = el('div', 'ai-diverge-row');
        row.append(Object.assign(el('span', 'ai-diverge-label', item.label), { title: item.label }));

        const track = el('div', 'ai-diverge-track');
        const bar = el('div', `ai-diverge-bar ${direction}`);
        const length = `${(Math.abs(deviation) / reach) * 50}%`;

        bar.style.width = length;
        bar.style.background = direction === 'down' ? STATUS.critical : STATUS.good;

        if (direction === 'down') {
            bar.style.right = '50%';
        } else {
            bar.style.left = '50%';
        }

        track.append(bar);
        row.append(track, chip(item.deviation_percent));
        row.title = `${item.label}: ${amount(item.value, spec.unit)}`;
        box.append(row);
    });

    note(box, spec.truncated
        ? `Показаны пять сильнее и пять слабее среднего из ${spec.items_count} позиций.`
        : `Показаны все ${spec.items_count} ${plural(spec.items_count, ['позиция', 'позиции', 'позиций'])}.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 5. Ящик с усами                                                     */
/* ------------------------------------------------------------------ */

function boxplot(spec) {
    const box = frame(spec, 'ai-widget-boxplot');
    const span = spec.max - spec.min || 1;
    const at = (value) => `${((value - spec.min) / span) * 100}%`;
    const field = el('div', 'ai-box-field');

    const line = el('div', 'ai-box-whisker');
    line.style.left = at(spec.whisker_low);
    line.style.width = `${((spec.whisker_high - spec.whisker_low) / span) * 100}%`;

    const body = el('div', 'ai-box-body');
    body.style.left = at(spec.q1);
    body.style.width = `${Math.max(0.6, ((spec.q3 - spec.q1) / span) * 100)}%`;
    body.style.background = color(0).fill;
    body.style.borderColor = color(0).line;

    const median = el('div', 'ai-box-median');
    median.style.left = at(spec.median);
    median.style.background = color(0).line;

    field.append(line, body, median);

    spec.outliers.forEach((point) => {
        const dot = el('div', 'ai-box-outlier');
        dot.style.left = at(point.value);
        dot.style.background = STATUS.critical;
        dot.title = `${point.label}: ${amount(point.value, spec.unit)}`;
        field.append(dot);
    });

    box.append(field);

    const axis = el('div', 'ai-box-axis');
    axis.append(el('span', null, compact(spec.min, spec.unit)), el('span', null, compact(spec.max, spec.unit)));
    box.append(axis);

    const table = el('div', 'ai-stat-grid is-compact');
    [
        ['Минимум', spec.min], ['Q1', spec.q1], ['Медиана', spec.median], ['Q3', spec.q3], ['Максимум', spec.max],
    ].forEach(([label, value]) => {
        const cell = el('div', 'ai-stat');
        cell.append(el('span', 'ai-stat-label', label), el('span', 'ai-stat-value', compact(value, spec.unit)));
        cell.title = amount(value, spec.unit);
        table.append(cell);
    });
    box.append(table);

    const outside = spec.outliers_count > 0
        ? ` За пределами усов — ${spec.outliers_count} ${plural(spec.outliers_count, ['позиция', 'позиции', 'позиций'])}, они отмечены точками.`
        : ' За пределами усов ничего нет.';

    note(box, `Ящик — средняя половина значений (от Q1 до Q3), усы — обычный разброс (до 1,5 размаха ящика).${outside}`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 6. ABC-классы                                                       */
/* ------------------------------------------------------------------ */

const ABC_COLORS = () => [color(0).line, color(4).line, color(7).line];

function abcClasses(spec) {
    const box = frame(spec, 'ai-widget-abc');
    const colors = ABC_COLORS();
    const strip = el('div', 'ai-abc-strip');

    spec.classes.forEach((group, index) => {
        const part = el('div', 'ai-abc-part', group.class);
        part.style.width = `${group.share_percent}%`;
        part.style.background = colors[index] ?? colors[2];
        part.title = `Класс ${group.class}: ${percent(group.share_percent)} итога`;
        strip.append(part);
    });

    box.append(strip);

    spec.classes.forEach((group, index) => {
        const row = el('div', 'ai-abc-row');
        const badge = el('span', 'ai-abc-badge', group.class);
        badge.style.background = colors[index] ?? colors[2];

        const text = el('div', 'ai-abc-text');
        text.append(
            el('span', 'ai-abc-main', `${group.items} ${plural(group.items, ['позиция', 'позиции', 'позиций'])} · ${percent(group.items_percent)} ассортимента`),
            el('span', 'ai-abc-sub', `${percent(group.share_percent)} итога · ${compact(group.value, spec.unit)}`),
        );

        row.append(badge, text);
        box.append(row);
    });

    note(box, `Класс A — позиции до ${spec.threshold_a} % накопленного итога, B — до ${spec.threshold_b} %, C — остальные. Границы те же, что у правила 80/20.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 7. Водопад вклада                                                   */
/* ------------------------------------------------------------------ */

function contributionWaterfall(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, Math.min(420, 120 + (spec.steps.length + 1) * 34));
    const t = theme();
    const labels = [...spec.steps.map((step) => step.label), 'Итого'];
    const base = chartOptions();

    new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels,
            datasets: [{
                label: 'Вклад',
                data: [...spec.steps.map((step) => [step.start, step.end]), [0, spec.total]],
                backgroundColor: [...spec.steps.map(() => color(0).line), color(2).line],
                borderRadius: 4,
                borderSkipped: false,
                maxBarThickness: 22,
            }],
        },
        options: {
            ...base,
            indexAxis: 'y',
            plugins: {
                ...base.plugins,
                tooltip: {
                    ...base.plugins.tooltip,
                    callbacks: {
                        label: (item) => {
                            const step = spec.steps[item.dataIndex];

                            return step
                                ? [` Вклад: ${amount(step.value, spec.unit)}`, ` Доля итога: ${percent(step.share_percent)}`, ` Набрано к этому шагу: ${amount(step.end, spec.unit)}`]
                                : [` Итого: ${amount(spec.total, spec.unit)}`];
                        },
                    },
                },
            },
            scales: {
                x: { ...base.scales.y, ticks: { ...base.scales.y.ticks, callback: (v) => axisNumber(v) } },
                y: { ...base.scales.x, grid: { display: false }, ticks: { color: t.muted, font: { size: 11 } } },
            },
        },
    });

    note(box, `Каждая ступень начинается там, где закончилась предыдущая; последняя — итог ${amount(spec.total, spec.unit)}.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 8. Кривая Лоренца                                                   */
/* ------------------------------------------------------------------ */

function lorenz(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 280);
    const t = theme();
    const base = chartOptions();

    new Chart(canvas.getContext('2d'), {
        type: 'scatter',
        data: {
            datasets: [
                {
                    label: 'Как есть',
                    data: spec.points.map((point) => ({ x: point.items_percent, y: point.value_percent })),
                    showLine: true,
                    borderColor: color(0).line,
                    backgroundColor: color(0).fill,
                    fill: 'origin',
                    borderWidth: 2,
                    pointRadius: 0,
                    pointHitRadius: 10,
                    tension: 0,
                },
                {
                    label: 'Если бы все были равны',
                    data: [{ x: 0, y: 0 }, { x: 100, y: 100 }],
                    showLine: true,
                    borderColor: t.axis,
                    borderWidth: 1.5,
                    pointRadius: 0,
                    pointHitRadius: 0,
                },
            ],
        },
        options: withLegend({
            ...base,
            interaction: { mode: 'nearest', intersect: false },
            plugins: {
                ...base.plugins,
                tooltip: {
                    ...base.plugins.tooltip,
                    callbacks: {
                        title: () => '',
                        label: (item) => ` ${percent(item.parsed.x)} позиций дают ${percent(item.parsed.y)} итога`,
                    },
                },
            },
            scales: {
                x: {
                    ...base.scales.x,
                    type: 'linear',
                    min: 0,
                    max: 100,
                    title: { display: true, text: 'Позиции от меньших к большим, %', color: t.muted, font: { size: 11 } },
                    ticks: { ...base.scales.x.ticks, callback: (v) => `${v}` },
                },
                y: {
                    ...base.scales.y,
                    max: 100,
                    title: { display: true, text: 'Накопленная доля итога, %', color: t.muted, font: { size: 11 } },
                    ticks: { ...base.scales.y.ticks, callback: (v) => `${v}` },
                },
            },
        }),
    });

    note(box, `Индекс Джини ${show(spec.gini)}: 0 — итог поровну между всеми ${spec.items_count} позициями, 1 — весь итог у одной. Чем сильнее прогиб кривой, тем больше держится на немногих.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 9. Последний период                                                 */
/* ------------------------------------------------------------------ */

function momentum(spec) {
    const box = frame(spec, 'ai-widget-momentum');

    const head = el('div', 'ai-momentum-head');
    head.append(
        el('span', 'ai-kpi-value', amount(spec.last.value, spec.unit)),
        el('span', 'ai-kpi-caption', tick(spec.last.label)),
    );
    box.append(head);

    const rows = [
        {
            title: `К предыдущему (${tick(spec.previous.label)})`,
            base: amount(spec.previous.value, spec.unit),
            delta: spec.delta,
            growth: spec.growth_percent,
        },
        {
            title: `К среднему за ${spec.baseline_periods} ${plural(spec.baseline_periods, ['предыдущий период', 'предыдущих периода', 'предыдущих периодов'])}`,
            base: amount(spec.baseline, spec.unit),
            delta: spec.baseline_delta,
            growth: spec.baseline_growth_percent,
        },
    ];

    rows.forEach((row) => {
        const line = el('div', 'ai-momentum-row');
        const text = el('div', 'ai-momentum-text');
        text.append(el('span', 'ai-momentum-title', row.title), el('span', 'ai-momentum-base', `${row.base} · разница ${amount(row.delta, spec.unit)}`));
        line.append(text, chip(row.growth));
        box.append(line);
    });

    if (rows.some((row) => row.growth === null)) {
        note(box, 'Прочерк означает нулевую базу: прирост от нуля не определён.');
    }

    return box;
}

/* ------------------------------------------------------------------ */
/* 10. Лучший и худший периоды                                         */
/* ------------------------------------------------------------------ */

function extremes(spec) {
    const box = frame(spec, 'ai-widget-extremes');
    const grid = el('div', 'ai-extremes-grid');

    [['Лучший', spec.best, 'up'], ['Худший', spec.worst, 'down']].forEach(([name, point, direction]) => {
        const cell = el('div', `ai-extreme ${direction}`);
        cell.append(
            el('span', 'ai-extreme-name', `${direction === 'up' ? '↑' : '↓'} ${name}`),
            el('span', 'ai-extreme-when', tick(point.label)),
            el('span', 'ai-kpi-value', amount(point.value, spec.unit)),
            chip(point.vs_mean_percent),
        );
        cell.append(el('span', 'ai-extreme-hint', 'к среднему'));
        grid.append(cell);
    });

    box.append(grid);
    note(box, `Среднее за период — ${amount(spec.mean, spec.unit)}. Выше среднего ${spec.above_mean} из ${spec.periods} периодов.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 11. Линия тренда                                                    */
/* ------------------------------------------------------------------ */

const TREND_WORDS = { up: 'Рост', down: 'Снижение', flat: 'Явного тренда нет' };

function trendLine(spec) {
    const box = frame(spec, 'ai-widget-chart');

    const head = el('div', 'ai-trend-head');
    head.append(el('span', `ai-growth-chip ${spec.direction}`, `${arrow(spec.direction === 'up' ? 1 : spec.direction === 'down' ? -1 : 0)} ${TREND_WORDS[spec.direction]}`));
    head.append(el('span', 'ai-trend-detail', `${amount(spec.slope, spec.unit)} за шаг${spec.slope_percent !== null ? ` (${percent(spec.slope_percent, { sign: true })})` : ''} · R² ${show(spec.r_squared)}`));
    box.append(head);

    const canvas = canvasBox(box, 260);
    const base = chartOptions();

    new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: {
            labels: spec.labels.map(tick),
            datasets: [
                {
                    label: 'Факт',
                    data: spec.values,
                    borderColor: color(0).line,
                    backgroundColor: color(0).line,
                    borderWidth: 1.5,
                    pointRadius: 3,
                    tension: 0,
                },
                {
                    label: 'Линия тренда',
                    data: spec.fitted,
                    borderColor: color(1).line,
                    borderWidth: 2.5,
                    pointRadius: 0,
                    tension: 0,
                },
            ],
        },
        options: withLegend({
            ...base,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                ...base.plugins,
                tooltip: { ...base.plugins.tooltip, callbacks: { label: (item) => ` ${item.dataset.label}: ${axisNumber(item.parsed.y)}` } },
            },
            scales: { ...base.scales, y: { ...base.scales.y, beginAtZero: false } },
        }),
    });

    note(box, 'Линия описывает прошлое и за последнюю точку не продолжается — прогноза здесь нет. R² показывает, какая доля колебаний объясняется наклоном: близко к нулю — ряд шумит, и прямая мало что значит.');

    return box;
}

/* ------------------------------------------------------------------ */
/* 12. Скользящее среднее                                              */
/* ------------------------------------------------------------------ */

function movingAverage(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 260);
    const base = chartOptions();

    new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: {
            labels: spec.labels.map(tick),
            datasets: [
                {
                    label: 'Факт',
                    data: spec.values,
                    borderColor: color(0).line,
                    backgroundColor: color(0).fill,
                    borderWidth: 1.25,
                    pointRadius: 0,
                    pointHitRadius: 8,
                    tension: 0,
                },
                {
                    label: `Скользящее среднее (${spec.window})`,
                    data: spec.average,
                    borderColor: color(1).line,
                    borderWidth: 2.75,
                    pointRadius: 0,
                    pointHitRadius: 8,
                    spanGaps: false,
                    tension: 0.25,
                },
            ],
        },
        options: withLegend({
            ...base,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                ...base.plugins,
                tooltip: { ...base.plugins.tooltip, callbacks: { label: (item) => ` ${item.dataset.label}: ${axisNumber(item.parsed.y)}` } },
            },
        }),
    });

    note(box, `Каждая точка среднего — по ${spec.window} последним значениям; первые ${spec.window - 1} точки без значения, потому что окно у них неполное.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 13. Прирост к предыдущему периоду                                   */
/* ------------------------------------------------------------------ */

function growthBars(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 240);
    const base = chartOptions();
    const missing = spec.items.some((item) => item.growth_percent === null);

    new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels: spec.items.map((item) => tick(item.label)),
            datasets: [{
                label: 'Прирост, %',
                data: spec.items.map((item) => item.growth_percent),
                backgroundColor: spec.items.map((item) => ((item.growth_percent ?? 0) >= 0 ? STATUS.good : STATUS.critical)),
                borderRadius: 3,
                maxBarThickness: 22,
            }],
        },
        options: {
            ...base,
            plugins: {
                ...base.plugins,
                tooltip: {
                    ...base.plugins.tooltip,
                    callbacks: { label: (item) => ` ${item.parsed.y > 0 ? '↑' : item.parsed.y < 0 ? '↓' : '→'} ${percent(item.parsed.y, { sign: true })}` },
                },
            },
            scales: {
                ...base.scales,
                y: { ...base.scales.y, beginAtZero: true, ticks: { ...base.scales.y.ticks, callback: (v) => `${axisNumber(v)} %` } },
            },
        },
    });

    note(box, 'Столбец вверх — рост к предыдущему периоду, вниз — снижение.' + (missing ? ' Пропуск — нулевая база: прирост от нуля не определён.' : ''));

    return box;
}

/* ------------------------------------------------------------------ */
/* 14. Накопленный итог                                                */
/* ------------------------------------------------------------------ */

function cumulative(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 240);
    const base = chartOptions();

    new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: {
            labels: spec.labels.map(tick),
            datasets: [{
                label: 'Накоплено',
                data: spec.cumulative,
                borderColor: color(0).line,
                backgroundColor: color(0).fill,
                fill: 'origin',
                borderWidth: 2.25,
                pointRadius: 0,
                pointHitRadius: 8,
                tension: 0.2,
            }],
        },
        options: {
            ...base,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                ...base.plugins,
                tooltip: {
                    ...base.plugins.tooltip,
                    callbacks: {
                        label: (item) => [` Накоплено: ${amount(item.parsed.y, spec.unit)}`, ` За период: ${amount(spec.values[item.dataIndex], spec.unit)}`],
                    },
                },
            },
        },
    });

    note(box, `К концу ряда набрано ${amount(spec.total, spec.unit)}. Крутизна линии — темп: где она выполаживается, шаги были слабее.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 15. Профиль по дням недели                                          */
/* ------------------------------------------------------------------ */

function weekdayProfile(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 230);
    const base = chartOptions();

    new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels: spec.days.map((day) => WEEKDAYS_SHORT[day.weekday]),
            datasets: [{
                label: 'Среднее за день',
                data: spec.days.map((day) => day.average),
                backgroundColor: spec.days.map((day) => (day.name === spec.best ? color(0).line : `rgba(${rgbOf(color(0).line)}, 0.45)`)),
                borderColor: color(0).line,
                borderWidth: 1,
                borderRadius: 4,
                maxBarThickness: 36,
            }],
        },
        options: {
            ...base,
            aiReferences: [{ axis: 'y', value: spec.mean }],
            plugins: {
                ...base.plugins,
                tooltip: {
                    ...base.plugins.tooltip,
                    callbacks: {
                        title: (items) => spec.days[items[0].dataIndex].name,
                        label: (item) => [` Среднее: ${amount(item.parsed.y, spec.unit)}`, ` Дней в основе: ${spec.days[item.dataIndex].observations}`],
                    },
                },
            },
        },
    });

    note(box, `Линия — среднее за день по всему периоду: ${amount(spec.mean, spec.unit)}. Сильнее всего — ${spec.best.toLowerCase()}, слабее всего — ${spec.worst.toLowerCase()}. Это положение относительно других дней недели за показанный период, а не закономерность.`);

    return box;
}

export const PRO_WIDGETS = {
    'stat-summary': statSummary,
    correlation,
    bullet,
    'diverging-bar': divergingBar,
    boxplot,
    'abc-classes': abcClasses,
    'contribution-waterfall': contributionWaterfall,
    lorenz,
    momentum,
    extremes,
    'trend-line': trendLine,
    'moving-average': movingAverage,
    'growth-bars': growthBars,
    cumulative,
    'weekday-profile': weekdayProfile,
};

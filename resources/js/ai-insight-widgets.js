/**
 * Аналитические виджеты: концентрация, распределение, структура, сравнение.
 *
 * Каждый получает готовое описание с сервера (InsightWidgets.php) и только
 * рисует его. Ни одно число здесь не вычисляется — расчёт на клиенте стал бы
 * единственным местом системы, где величина появляется без проверки
 * происхождения, причём в самом убедительном виде: нарисованном.
 *
 * Оформительские величины — исключение: ширина плитки в процентах, координата
 * точки, ступень цвета. Они не выводятся подписью и ничего не утверждают.
 */

import { Chart } from 'chart.js';
import {
    amount, axisNumber, color, compact, el, frame, isDark, percent, plural,
    sequentialColor, sequentialInk, show, STATUS, svgEl, theme,
} from './ai-viz-core';
import { createPager, rangeLabel } from './ai-table-pager';

/**
 * Опорная линия на графике: порог, среднее, медиана.
 *
 * Рисуется сплошной тонкой линией цвета осей. Пунктир здесь неуместен — он
 * читается как «прогноз», тогда как это заданная величина.
 */
const referenceLines = {
    id: 'aiReferenceLines',
    afterDatasetsDraw(chart) {
        const lines = chart.options.aiReferences ?? [];

        if (lines.length === 0) return;

        const { ctx, chartArea, scales } = chart;

        lines.forEach((line) => {
            const scale = scales[line.axis];

            if (! scale) return;

            const position = scale.getPixelForValue(line.value);
            const vertical = line.axis === 'x';

            ctx.save();
            ctx.beginPath();
            ctx.lineWidth = 1;
            ctx.strokeStyle = theme().axis;

            if (vertical) {
                ctx.moveTo(position, chartArea.top);
                ctx.lineTo(position, chartArea.bottom);
            } else {
                ctx.moveTo(chartArea.left, position);
                ctx.lineTo(chartArea.right, position);
            }

            ctx.stroke();

            if (line.label) {
                ctx.fillStyle = theme().muted;
                ctx.font = '11px system-ui, sans-serif';
                ctx.textAlign = vertical ? 'center' : 'right';
                ctx.fillText(line.label, vertical ? position : chartArea.right, vertical ? chartArea.top - 2 : position - 4);
            }

            ctx.restore();
        });
    },
};

Chart.register(referenceLines);

/** Общие опции маленьких графиков этой семьи. */
export function options(extra = {}) {
    const t = theme();

    return {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'nearest', intersect: false },
        layout: { padding: { top: 10, right: 12 } },
        plugins: {
            legend: { display: false },
            tooltip: {
                backgroundColor: t.tip,
                padding: 12,
                cornerRadius: 10,
                titleFont: { size: 12, weight: '600' },
                bodyFont: { size: 12 },
                usePointStyle: true,
                boxPadding: 6,
            },
        },
        scales: {
            x: {
                border: { color: t.axis },
                grid: { display: false },
                ticks: { color: t.muted, font: { size: 11 }, maxRotation: 0, autoSkipPadding: 10 },
            },
            y: {
                beginAtZero: true,
                border: { display: false },
                grid: { color: t.grid, drawTicks: false },
                ticks: { color: t.muted, font: { size: 11 }, padding: 8, callback: (v) => axisNumber(v) },
            },
        },
        ...extra,
    };
}

/** Холст фиксированной высоты внутри карточки. */
export function canvasBox(box, height = 300) {
    const wrap = el('div', 'ai-widget-canvas');
    if (height !== 300) wrap.style.height = `${height}px`;
    const canvas = document.createElement('canvas');
    wrap.append(canvas);
    box.append(wrap);

    return canvas;
}

/** Пояснение под графиком — там, где вывод нужно назвать словами. */
export function note(box, text) {
    if (text) box.append(el('p', 'ai-widget-note', text));
}

/* ------------------------------------------------------------------ */
/* 1. Парето: на скольких позициях держится итог                       */
/* ------------------------------------------------------------------ */

function pareto(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box);
    const t = theme();

    // Сто столбцов с подписями не читаются: позиции показываются страницами. Накопленная доля считалась сервером
    // по всем позициям, поэтому на каждой странице кривая — тот же кусок той же кривой.
    const size = Math.max(1, Number(spec.page_size) || 20);
    const pages = Math.max(1, Math.ceil(spec.items.length / size));
    const pageItems = (page) => spec.items.slice((page - 1) * size, page * size);
    const first = pageItems(1);

    // Столбцы и накопленная кривая — обе в процентах, поэтому живут на одной
    // оси. Вторая ось дала бы «связь», задаваемую масштабом, а не данными.
    const chart = new Chart(canvas.getContext('2d'), {
        data: {
            labels: first.map((item) => item.label),
            datasets: [
                {
                    type: 'bar',
                    label: 'Доля позиции, %',
                    data: first.map((item) => item.share_percent),
                    backgroundColor: color(0).line,
                    borderRadius: 4,
                    borderSkipped: 'start',
                    maxBarThickness: 24,
                },
                {
                    type: 'line',
                    label: 'Накопленная доля, %',
                    data: first.map((item) => item.cumulative_percent),
                    borderColor: color(1).line,
                    borderWidth: 2,
                    pointRadius: 3,
                    pointBackgroundColor: color(1).line,
                    pointBorderColor: t.surface,
                    pointBorderWidth: 2,
                    tension: 0.25,
                    fill: false,
                },
            ],
        },
        options: {
            ...options(),
            aiReferences: [{ axis: 'y', value: spec.threshold, label: `${spec.threshold} %` }],
            plugins: {
                ...options().plugins,
                legend: {
                    display: true,
                    position: 'top',
                    align: 'start',
                    labels: { color: t.text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, boxHeight: 8, padding: 16, font: { size: 12 } },
                },
                tooltip: {
                    ...options().plugins.tooltip,
                    callbacks: { label: (item) => ` ${item.dataset.label}: ${axisNumber(item.parsed.y)}` },
                },
            },
            scales: {
                ...options().scales,
                // Названия позиций длинные: при автопропуске оставалась одна подпись на десять столбцов.
                // Подписываются все, сокращённо и с наклоном; полное название — в подсказке.
                x: {
                    ...options().scales.x,
                    ticks: {
                        ...options().scales.x.ticks,
                        autoSkip: false,
                        maxRotation: 50,
                        minRotation: 30,
                        callback(value) {
                            const text = String(this.getLabelForValue(value));

                            return text.length > 14 ? `${text.slice(0, 13)}…` : text;
                        },
                    },
                },
                // Доля — от нуля до ста: без нижней границы ось уходила в минус из-за одного отрицательного значения.
                y: { ...options().scales.y, min: 0, max: 100, ticks: { ...options().scales.y.ticks, callback: (v) => `${v} %` } },
            },
        },
    });

    if (pages > 1) {
        const range = el('p', 'ai-widget-note', rangeLabel(1, first.length, spec.items.length));
        range.setAttribute('role', 'status');

        const pager = createPager({
            pages,
            load(page) {
                const items = pageItems(page);

                chart.data.labels = items.map((item) => item.label);
                chart.data.datasets[0].data = items.map((item) => item.share_percent);
                chart.data.datasets[1].data = items.map((item) => item.cumulative_percent);
                chart.update();

                range.textContent = rangeLabel((page - 1) * size + 1, (page - 1) * size + items.length, spec.items.length);
                pager.show(page);
            },
        });

        pager.element.setAttribute('aria-label', 'Страницы графика');
        box.append(range, pager.element);
    }

    const positions = plural(spec.covering_items, ['позиция', 'позиции', 'позиций']);

    note(box, spec.covering_items > 0
        ? `${spec.threshold} % итога дают ${spec.covering_items} ${positions} из ${spec.items_count}.`
        : `Ни одна группа позиций не набирает ${spec.threshold} % итога — распределение ровное.`);

    if (spec.excluded_items > 0) {
        const skipped = plural(spec.excluded_items, ['позиция', 'позиции', 'позиций']);

        note(box, `Не учтено ${spec.excluded_items} ${skipped} с отрицательным значением (например, возвраты): доля у них не определена.`);
    }

    return box;
}

/* ------------------------------------------------------------------ */
/* 2. Концентрация: доли верхних групп и индекс                        */
/* ------------------------------------------------------------------ */

function concentration(spec) {
    const box = frame(spec, 'ai-widget-concentration');

    spec.levels.forEach((level) => {
        const row = el('div', 'ai-conc-row');
        row.append(el('span', 'ai-conc-label', `Топ-${level.items}`));

        const track = el('div', 'ai-conc-track');
        const fill = el('div', 'ai-conc-fill');
        fill.style.width = `${Math.max(0, Math.min(100, level.share_percent ?? 0))}%`;
        fill.style.background = color(0).line;
        track.append(fill);

        row.append(track);
        row.append(el('span', 'ai-conc-value', `${show(level.share_percent)} %`));
        box.append(row);
    });

    const index = el('div', 'ai-conc-index');
    index.append(el('span', 'ai-conc-index-value', show(spec.hhi)));
    index.append(el('span', 'ai-conc-index-hint', spec.hhi_hint));
    box.append(index);

    return box;
}

/* ------------------------------------------------------------------ */
/* 3. Структура: площадь плитки равна доле                             */
/* ------------------------------------------------------------------ */

/**
 * Раскладка «квадратиками»: делит прямоугольник, укладывая плитки полосами
 * так, чтобы они выходили ближе к квадрату. Вытянутые полоски сравнивать
 * глазом невозможно — площадь у них читается как длина.
 */
function squarify(items, x, y, width, height) {
    const tiles = [];
    const total = items.reduce((sum, item) => sum + item.value, 0) || 1;
    let rest = items.map((item) => ({ ...item, area: (item.value / total) * width * height }));
    let box = { x, y, width, height };

    while (rest.length > 0) {
        const horizontal = box.width >= box.height;
        const side = horizontal ? box.height : box.width;
        const row = [];
        let rowArea = 0;
        let best = Infinity;

        for (const item of rest) {
            const nextArea = rowArea + item.area;
            const thickness = nextArea / side;
            const worst = Math.max(
                ...[...row, item].map((candidate) => {
                    const length = candidate.area / thickness;
                    return Math.max(thickness / length, length / thickness);
                }),
            );

            if (worst > best && row.length > 0) break;

            row.push(item);
            rowArea = nextArea;
            best = worst;
        }

        const thickness = rowArea / side;
        let offset = horizontal ? box.y : box.x;

        row.forEach((item) => {
            const length = item.area / thickness;

            tiles.push({
                ...item,
                x: horizontal ? box.x : offset,
                y: horizontal ? offset : box.y,
                width: horizontal ? thickness : length,
                height: horizontal ? length : thickness,
            });

            offset += length;
        });

        if (horizontal) {
            box = { x: box.x + thickness, y: box.y, width: box.width - thickness, height: box.height };
        } else {
            box = { x: box.x, y: box.y + thickness, width: box.width, height: box.height - thickness };
        }

        rest = rest.slice(row.length);
    }

    return tiles;
}

/**
 * Структура итога: площадь плитки — доля.
 *
 * Рисуется разметкой, а не SVG. Прежняя редакция масштабировала полотно
 * 600×260 на всю ширину колонки: вместе с плитками растягивался и шрифт,
 * подписи вырастали до двадцати пикселей и обрезались многоточием на
 * середине слова — «Масло подсолнеч…». Разметка сохраняет размер шрифта
 * при любой ширине, обрезает по месту средствами браузера и даёт готовую
 * подсказку.
 */
function treemap(spec) {
    const box = frame(spec, 'ai-widget-treemap');
    const values = spec.items.filter((item) => !item.is_rest).map((item) => item.value);
    const min = Math.min(...values);
    const max = Math.max(...values);
    const field = el('div', 'ai-treemap');

    // Раскладка считается в долях полотна: проценты не зависят от того,
    // какой ширины окажется колонка.
    squarify(spec.items, 0, 0, 100, 100).forEach((tile) => {
        const rest = tile.is_rest === true;
        const cell = el('div', `ai-treemap-tile${rest ? ' is-rest' : ''}`);

        cell.style.left = `${tile.x}%`;
        cell.style.top = `${tile.y}%`;
        cell.style.width = `${tile.width}%`;
        cell.style.height = `${tile.height}%`;

        if (!rest) {
            cell.style.background = sequentialColor(tile.value, min, max);
            cell.style.color = sequentialInk(tile.value, min, max);
        }

        // Полное значение всегда доступно наведением — и в подсказке оно
        // точное, без сокращения до миллионов.
        cell.title = `${tile.label}\n${amount(tile.value, spec.unit)} · ${percent(tile.share_percent)}`;

        cell.append(
            el('span', 'ai-treemap-name', tile.label),
            el('span', 'ai-treemap-share', percent(tile.share_percent)),
            el('span', 'ai-treemap-value', compact(tile.value, spec.unit)),
        );

        field.append(cell);
    });

    box.append(field);
    fitTreemapLabels(field);
    note(box, `Площадь плитки — доля в итоге: ${amount(spec.total, spec.unit)}. Точное значение — в подсказке.`);

    return box;
}

/**
 * Прятать подписи, которым не хватило места.
 *
 * Решение принимается по настоящим пикселям после раскладки, а не по доле
 * площади: одна и та же доля на узкой колонке и на широком экране — разное
 * число пикселей. Пустая плитка без единой буквы (так выглядели три плитки
 * на живом ответе) хуже плитки без цифры: цвет без подписи не сообщает
 * ничего.
 */
function fitTreemapLabels(field) {
    const measure = () => {
        field.querySelectorAll('.ai-treemap-tile').forEach((cell) => {
            const { width, height } = cell.getBoundingClientRect();

            cell.classList.toggle('is-compact', height < 58 || width < 132);
            cell.classList.toggle('is-bare', height < 30 || width < 64);
        });
    };

    if (typeof ResizeObserver === 'function') {
        const observer = new ResizeObserver(measure);
        observer.observe(field);
        // Ссылка живёт на самом узле. Без неё наблюдатель оставался
        // единственной переменной вышедшей из области видимости функции,
        // и после сборки мусора карта переставала пересчитывать подписи:
        // на узком экране плитки продолжали показывать всё подряд.
        field.aiFitObserver = observer;
    }

    // Изменение размера окна — второй, независимый повод пересчитать.
    // Наблюдатель точнее (он видит и перестройку колонки), но полагаться
    // на один механизм здесь не на что: подписи либо помещаются, либо нет.
    window.addEventListener('resize', measure, { passive: true });

    // Первый замер делается не один раз, а на двух ближайших кадрах.
    //
    // На первом кадре после вставки раскладка ещё не всегда посчитана: на
    // живой проверке плитки в этот момент возвращали ширину всего поля,
    // проверка «помещается ли подпись» проходила, и на узком экране подписи
    // оставались висеть в плитках, куда они не влезают. Второй кадр идёт
    // уже по посчитанной раскладке.
    requestAnimationFrame(() => {
        measure();
        requestAnimationFrame(measure);
    });

    // Таймер — на случай, когда кадров нет вовсе: во вкладке за пределами
    // экрана requestAnimationFrame не вызывается, и панель, построенная
    // в фоне, осталась бы с подписями не по размеру до первого же
    // изменения окна.
    setTimeout(measure, 0);
}

/* ------------------------------------------------------------------ */
/* 4. Распределение значений                                           */
/* ------------------------------------------------------------------ */

function histogram(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 260);

    new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels: spec.bins.map((bin) => `${axisNumber(bin.from)}–${axisNumber(bin.to)}`),
            datasets: [{
                label: 'Позиций',
                data: spec.bins.map((bin) => bin.count),
                backgroundColor: color(0).line,
                borderRadius: 4,
                borderSkipped: 'start',
                maxBarThickness: 40,
            }],
        },
        options: {
            ...options(),
            plugins: {
                ...options().plugins,
                tooltip: {
                    ...options().plugins.tooltip,
                    callbacks: {
                        title: (items) => `Интервал ${items[0].label}`,
                        label: (item) => ` Позиций: ${item.parsed.y}`,
                    },
                },
            },
        },
    });

    note(box, `Наблюдений: ${spec.observations}. Среднее ${show(spec.mean)}, медиана ${show(spec.median)}.`
        + (spec.mean !== null && spec.median !== null && Math.abs(spec.mean - spec.median) > Math.abs(spec.median) * 0.15
            ? ' Среднее заметно отличается от медианы — распределение перекошено, и «средний» показатель здесь мало что описывает.'
            : ''));

    return box;
}

/* ------------------------------------------------------------------ */
/* 5. Выбросы                                                          */
/* ------------------------------------------------------------------ */

function outliers(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 260);
    const t = theme();

    new Chart(canvas.getContext('2d'), {
        type: 'scatter',
        data: {
            datasets: [{
                label: 'Значение',
                data: spec.points.map((point, index) => ({ x: index + 1, y: point.value, point })),
                // Цвет состояния означает именно состояние — «выбивается».
                // Рядом с ним стоит подпись, потому что цветом одним смысл
                // не передаётся.
                backgroundColor: spec.points.map((point) => (point.outlier ? STATUS.critical : color(0).line)),
                borderColor: t.surface,
                borderWidth: 2,
                pointRadius: spec.points.map((point) => (point.outlier ? 7 : 5)),
                pointHoverRadius: 9,
                pointHitRadius: 14,
            }],
        },
        options: {
            ...options(),
            aiReferences: [{ axis: 'y', value: spec.mean, label: `среднее ${axisNumber(spec.mean)}` }],
            plugins: {
                ...options().plugins,
                tooltip: {
                    ...options().plugins.tooltip,
                    callbacks: {
                        title: (items) => items[0].raw.point.label,
                        label: (item) => [
                            ` Значение: ${axisNumber(item.parsed.y)}`,
                            ` Отклонение: ${show(item.raw.point.z)} σ`,
                            item.raw.point.outlier ? ' Выбивается из ряда' : ' В пределах обычного',
                        ],
                    },
                },
            },
            scales: {
                ...options().scales,
                x: { ...options().scales.x, ticks: { display: false }, border: { display: false } },
            },
        },
    });

    const list = spec.points.filter((point) => point.outlier).map((point) => point.label).join(', ');
    note(box, `Выбивается ${spec.found} ${plural(spec.found, ['позиция', 'позиции', 'позиций'])}: ${list}. Порог — ${spec.threshold} стандартных отклонения от среднего; `
        + 'это положение относительно остальных, а не оценка «хорошо/плохо».');

    return box;
}

/* ------------------------------------------------------------------ */
/* 6. Матрица двух показателей                                         */
/* ------------------------------------------------------------------ */

function quadrant(spec) {
    const box = frame(spec, 'ai-widget-chart');
    const canvas = canvasBox(box, 300);
    const t = theme();

    new Chart(canvas.getContext('2d'), {
        type: 'scatter',
        data: {
            datasets: [{
                label: 'Позиции',
                data: spec.points.map((point) => ({ x: point.x, y: point.y, label: point.label })),
                backgroundColor: color(0).line,
                borderColor: t.surface,
                borderWidth: 2,
                pointRadius: 5,
                pointHoverRadius: 8,
                pointHitRadius: 14,
            }],
        },
        options: {
            ...options(),
            // Медианы, а не средние: один крупный товар сдвигает среднее
            // и перекраивает разбиение на четверти.
            aiReferences: [
                { axis: 'y', value: spec.y_median, label: `медиана ${axisNumber(spec.y_median)}` },
                { axis: 'x', value: spec.x_median, label: `медиана ${axisNumber(spec.x_median)}` },
            ],
            plugins: {
                ...options().plugins,
                tooltip: {
                    ...options().plugins.tooltip,
                    callbacks: {
                        title: (items) => items[0].raw.label,
                        label: (item) => [
                            ` ${spec.x_label}: ${axisNumber(item.parsed.x)}`,
                            ` ${spec.y_label}: ${axisNumber(item.parsed.y)}`,
                        ],
                    },
                },
            },
            scales: {
                x: {
                    ...options().scales.x,
                    title: { display: true, text: spec.x_label, color: t.muted, font: { size: 11 } },
                    ticks: { ...options().scales.x.ticks, callback: (v) => axisNumber(v) },
                },
                y: {
                    ...options().scales.y,
                    beginAtZero: false,
                    title: { display: true, text: spec.y_label, color: t.muted, font: { size: 11 } },
                },
            },
        },
    });

    note(box, `Деление — по медианам обоих показателей: ${spec.x_label} ${show(spec.x_median)}, ${spec.y_label} ${show(spec.y_median)}.`);

    return box;
}

/* ------------------------------------------------------------------ */
/* 7. Календарь                                                        */
/* ------------------------------------------------------------------ */

const WEEKDAYS = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];

function calendarHeatmap(spec) {
    const box = frame(spec, 'ai-widget-calendar');
    const grid = el('div', 'ai-calendar-grid');
    const first = spec.days[0];

    // Пустые клетки до первого дня недели: без них столбец недели съезжает,
    // и «понедельник» оказывается в строке вторника.
    const cells = [];
    for (let i = 0; i < first.weekday; i++) cells.push(null);
    spec.days.forEach((day) => cells.push(day));

    WEEKDAYS.forEach((name, index) => {
        const rowLabel = el('div', 'ai-calendar-weekday', name);
        rowLabel.style.gridRow = String(index + 1);
        rowLabel.style.gridColumn = '1';
        grid.append(rowLabel);
    });

    cells.forEach((day, index) => {
        // Неделя клетки приходит с сервера: считать её по порядку клеток нельзя, пропущенный день
        // сдвигал бы все следующие.
        const week = day && Number.isInteger(day.week) ? day.week : Math.floor(index / 7);
        const weekday = day ? day.weekday : index % 7;
        const cell = el('div', day ? 'ai-calendar-cell' : 'ai-calendar-cell empty');
        cell.style.gridRow = String(weekday + 1);
        cell.style.gridColumn = String(week + 2);

        if (day) {
            cell.style.background = sequentialColor(day.value, spec.min, spec.max);
            cell.title = `${day.date}: ${show(day.value)}`;
            cell.setAttribute('tabindex', '0');
            cell.setAttribute('aria-label', `${day.date}: ${show(day.value)}`);
        }

        grid.append(cell);
    });

    box.append(grid);

    const legend = el('div', 'ai-calendar-legend');
    legend.append(el('span', 'ai-calendar-legend-label', `${show(spec.min)}`));

    [0, 0.25, 0.5, 0.75, 1].forEach((t) => {
        const swatch = el('span', 'ai-calendar-swatch');
        swatch.style.background = sequentialColor(spec.min + (spec.max - spec.min) * t, spec.min, spec.max);
        legend.append(swatch);
    });

    legend.append(el('span', 'ai-calendar-legend-label', `${show(spec.max)}`));
    box.append(legend);

    return box;
}

/* ------------------------------------------------------------------ */
/* 8. Фасеты                                                           */
/* ------------------------------------------------------------------ */

function smallMultiples(spec) {
    const box = frame(spec, 'ai-widget-multiples');
    const grid = el('div', 'ai-multiples-grid');

    spec.charts.forEach((series, index) => {
        const cell = el('div', 'ai-multiple');
        cell.append(el('div', 'ai-multiple-title', series.label));

        const wrap = el('div', 'ai-multiple-canvas');
        const canvas = document.createElement('canvas');
        wrap.append(canvas);
        cell.append(wrap);
        grid.append(cell);

        // Собственная шкала у каждой фасеты: общая сплющила бы ряды с меньшим
        // порядком величины в линию у нуля, а сравниваются здесь формы.
        new Chart(canvas.getContext('2d'), {
            type: spec.kind === 'line' ? 'line' : 'bar',
            data: {
                labels: spec.labels,
                datasets: [{
                    label: series.label,
                    data: series.data,
                    borderColor: color(index).line,
                    backgroundColor: color(index).line,
                    borderWidth: spec.kind === 'line' ? 2 : 0,
                    pointRadius: 0,
                    tension: 0.35,
                    borderRadius: spec.kind === 'line' ? 0 : 3,
                    borderSkipped: 'start',
                    maxBarThickness: 18,
                }],
            },
            options: {
                ...options(),
                layout: { padding: { top: 4, right: 4 } },
                scales: {
                    x: { ...options().scales.x, ticks: { ...options().scales.x.ticks, display: false } },
                    y: { ...options().scales.y, ticks: { ...options().scales.y.ticks, maxTicksLimit: 3 } },
                },
            },
        });
    });

    box.append(grid);
    note(box, 'У каждого показателя своя шкала: сравниваются формы рядов, а не высоты столбцов.');

    return box;
}

/* ------------------------------------------------------------------ */
/* 9. Таблица изменений                                                */
/* ------------------------------------------------------------------ */

function deltaTable(spec) {
    const box = frame(spec, 'ai-widget-table');

    if (spec.period_previous || spec.period_current) {
        const periods = el('div', 'ai-widget-subtitle ai-period-line');
        periods.append(
            el('span', 'ai-period-from', spec.period_previous ?? 'прошлый период'),
            el('span', 'ai-period-arrow', '→'),
            el('span', 'ai-period-to', spec.period_current ?? 'текущий период'),
        );
        box.append(periods);
    }

    const scroll = el('div', 'ai-table-scroll');
    const table = el('table', 'ai-table');
    const head = el('tr');

    ['Показатель', 'Было', 'Стало', 'Изменение', 'Прирост'].forEach((name, index) => head.append(el('th', index > 0 ? 'is-num' : null, name)));
    const thead = el('thead');
    thead.append(head);

    const body = el('tbody');

    spec.rows.forEach((row) => {
        const tr = el('tr');
        tr.append(el('td', 'ai-cell-name', row.measure));
        tr.append(el('td', 'ai-cell-number', amount(row.previous, row.unit)));
        tr.append(el('td', 'ai-cell-number ai-cell-strong', amount(row.current, row.unit)));

        // Направление обозначено значком и словом, а не одним цветом:
        // цвет читают не все, и в чёрно-белой печати он исчезает вовсе.
        const up = row.delta > 0;
        const flat = row.delta === 0;
        const tone = flat ? 'flat' : up ? 'up' : 'down';
        const delta = el('td', 'ai-delta-cell ai-cell-number');
        const mark = el('span', `ai-delta-mark ${tone}`);
        mark.textContent = flat ? '→' : up ? '↑' : '↓';
        delta.append(mark, el('span', null, amount(row.delta, row.unit)));
        tr.append(delta);

        // Прирост — главная цифра строки, поэтому у неё своя плашка:
        // в сплошном столбце цифр глаз ищет её дольше, чем читает.
        const growth = el('td', 'ai-cell-number');

        if (row.growth_percent === null) {
            growth.textContent = '—';
        } else {
            growth.append(el('span', `ai-growth-chip ${tone}`, percent(row.growth_percent, { sign: true })));
        }

        tr.append(growth);
        body.append(tr);
    });

    table.append(thead, body);
    scroll.append(table);
    box.append(scroll);

    if (spec.rows.some((row) => row.growth_percent === null)) {
        note(box, 'Прочерк в приросте означает нулевую базу: прирост от нуля не определён.');
    }

    return box;
}

/* ------------------------------------------------------------------ */
/* 10. Наклон: было и стало                                            */
/* ------------------------------------------------------------------ */

/**
 * Было и стало.
 *
 * Прежняя редакция рисовала классический наклон в SVG с полотном 520×108,
 * которое растягивалось на всю ширину колонки: две почти горизонтальные
 * линии занимали треть экрана и сообщали ровно то же, что таблица выше,
 * — «изменилось на три процента». Здесь на строку показателя приходится
 * строка разметки: два столбика в масштабе величин, значения по краям
 * и прирост плашкой. Место занято по делу, текст не масштабируется.
 */
function slope(spec) {
    const box = frame(spec, "ai-widget-slope");

    const head = el("div", "ai-slope-head");
    head.append(
        el("span", "ai-slope-period", spec.from_label),
        el("span", "ai-slope-arrow", "→"),
        el("span", "ai-slope-period", spec.to_label),
    );
    box.append(head);

    // Масштаб один на все показатели: столбики сравнимы между строками
    // только при общей шкале.
    const scale = Math.max(
        ...spec.points.flatMap((point) => [Math.abs(point.from), Math.abs(point.to)]),
    ) || 1;

    spec.points.forEach((point, index) => {
        const growth = point.growth_percent;
        const tone = growth === null || growth === 0 ? "flat" : growth > 0 ? "up" : "down";
        const row = el("div", "ai-slope-row");

        row.append(el("div", "ai-slope-name", point.label));

        const pair = el("div", "ai-slope-pair");

        [["from", point.from, spec.from_label], ["to", point.to, spec.to_label]].forEach(([kind, value, when]) => {
            const line = el("div", `ai-slope-line ${kind}`);
            const track = el("div", "ai-slope-track");
            const bar = el("div", `ai-slope-bar ${kind}`);

            bar.style.width = `${Math.max(2, (Math.abs(value) / scale) * 100)}%`;
            bar.style.background = kind === "to" ? color(index).line : color(index).fill;
            track.append(bar);

            line.append(track, el("span", "ai-slope-value", amount(value, point.unit)));
            line.title = `${when}: ${amount(value, point.unit)}`;
            pair.append(line);
        });

        row.append(pair);
        row.append(el("div", `ai-growth-chip ${tone}`, growth === null ? "—" : percent(growth, { sign: true })));
        box.append(row);
    });

    void isDark;

    return box;
}
export const INSIGHT_WIDGETS = {
    pareto,
    concentration,
    treemap,
    histogram,
    outliers,
    quadrant,
    'calendar-heatmap': calendarHeatmap,
    'small-multiples': smallMultiples,
    'delta-table': deltaTable,
    slope,
};

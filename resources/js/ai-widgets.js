/**
 * Библиотека виджетов для ответов ассистента.
 *
 * Каждый виджет получает готовое описание с сервера и только рисует его.
 * Ни одно значение здесь не вычисляется и не достраивается: все проверки
 * достоверности работают на сервере по результатам инструментов, внутрь
 * картинки они не заглядывают. Посчитай виджет что-нибудь сам — и это
 * стало бы единственным местом в системе, где число появляется из ниоткуда.
 *
 * Исключение сделано только для чисто оформительских величин: ширины
 * полоски в процентах, угла стрелки, положения цвета в шкале. Они не
 * показываются как данные и подписью не выводятся.
 */

import {
    ArcElement, BarController, BarElement, BubbleController, CategoryScale, Chart,
    DoughnutController, Filler, Legend, LineController, LineElement, LinearScale,
    PieController, PointElement, PolarAreaController, RadarController, RadialLinearScale,
    ScatterController, Tooltip,
} from 'chart.js';

Chart.register(
    ArcElement, BarController, BarElement, BubbleController, CategoryScale,
    DoughnutController, Filler, Legend, LineController, LineElement, LinearScale,
    PieController, PointElement, PolarAreaController, RadarController,
    RadialLinearScale, ScatterController, Tooltip,
);

import { readableText } from './readable';
import { INSIGHT_WIDGETS, note } from "./ai-insight-widgets";
import { openCategoryProducts, openProductStores, openStoreDeadStock, openStoreShortages } from "./ai-drilldown";
import { createPager, fetchTablePage, rangeLabel } from "./ai-table-pager";
import { parsedValue, radarDataset } from "./ai-radar";
import { PRO_WIDGETS } from "./ai-pro-widgets";
import { TOPIC_WIDGETS } from "./ai-topic-widgets";
import { RESULT_WIDGETS } from "./ai-result-widgets";
import {
    axisNumber, color, el, frame, isDark, sequentialColor, sequentialInk, setCurrency, show, showAligned, theme,
} from "./ai-viz-core";

/* ------------------------------------------------------------------ */
/* Оформление                                                          */
/* ------------------------------------------------------------------ */

/**
 * Подпись поля берётся из ответа сервера.
 *
 * Здесь был свой словарь русских названий — копия того, что лежит в
 * `Measures::TITLES`. Копии разошлись, как расходятся копии: в легенде
 * ABC/XYZ стояло «Выручка», а рядом «rank», «periods_with_sales»,
 * «periods_total», и первая колонка таблицы называлась «item».
 *
 * Теперь подписывает сервер: `dataset.title` для рядов, `column_titles`
 * для колонок. Клиент показывает готовое и ничего не переводит — новый
 * показатель получает русское имя в одном месте, а не в трёх.
 */
const label = (key, titles) => titles?.[key] ?? key;

function gradient(ctx, area, c) {
    if (!area || area.bottom === area.top) return c.fill;
    const g = ctx.createLinearGradient(0, area.top, 0, area.bottom);
    g.addColorStop(0, c.fill);
    g.addColorStop(1, c.fill.replace(/[\d.]+\)$/, '0.02)'));
    return g;
}

/* ------------------------------------------------------------------ */
/* Виджеты на Chart.js                                                 */
/* ------------------------------------------------------------------ */

const instances = new WeakMap();

/**
 * Типы диаграмм, между которыми пользователь переключает виджет.
 *
 * Переключение меняет только отрисовку: данные (labels/datasets) приходят
 * с сервера и остаются теми же — ни одно значение не пересчитывается.
 */
const CHART_TYPES = [
    { kind: 'bar', label: 'Столбцы' },
    { kind: 'hbar', label: 'Горизонтальные', needs: 'categories' },
    { kind: 'line', label: 'Линия', needs: 'time' },
    { kind: 'area', label: 'Область', needs: 'time' },
    { kind: 'stepped', label: 'Ступенчатая', needs: 'time' },
    { kind: 'stacked', label: 'С накоплением', needs: 'series' },
    { kind: 'mixed', label: 'Столбцы и линия', needs: 'series' },
    { kind: 'radar', label: 'Радар', radial: true, needs: 'radar' },
    { kind: 'doughnut', label: 'Кольцевая', noScales: true, needs: 'parts' },
    { kind: 'pie', label: 'Круговая', noScales: true, needs: 'parts' },
    { kind: 'polarArea', label: 'Полярная', noScales: true, needs: 'parts' },
];


/**
 * Формы, в которых имеет смысл рисовать именно этот срез.
 *
 * Меню было одинаковым для любых данных и предлагало круговую диаграмму
 * для тридцати дат — «доля вторника в июле» не значит ничего, а нарисованная
 * доля выглядит осмысленной. Форма, которая заведомо врёт о данных,
 * не должна быть доступна одним нажатием.
 */
function chartTypesFor(spec) {
    const series = (spec.datasets ?? []).length;
    const points = (spec.labels ?? []).length;
    const negative = (spec.datasets ?? []).some((set) => (set.data ?? []).some((value) => Number(value) < 0));

    // Ось времени: флаг ставит сервер; у сохранённых прежде ответов его нет,
    // и там ось опознаётся по имени поля.
    const time = spec.label_is_time ?? spec.label_field === 'date';

    // Части целого: один ряд, немного категорий, никаких отрицательных
    // значений и никакой оси времени — доля дня в периоде не показатель.
    const parts = series === 1
        && points >= 2
        // Больше долей, чем разрешил сервер (spec.max_slices), в круге неразличимы. Ответ без предела круга не предлагает.
        && points <= Number(spec.max_slices ?? 0)
        && ! negative
        && ! time;

    return CHART_TYPES.filter(({ needs }) => {
        if (needs === 'parts') return parts;
        // Линия, область и ступени соединяют точки: между категориями
        // «склад А» и «склад Б» промежуточных значений нет, и наклон отрезка
        // между ними ничего не значит. Горизонтальные столбцы, напротив,
        // ломают хронологию слева направо.
        if (needs === 'time') return time;
        if (needs === 'categories') return ! time;
        // Накопление и сочетание сравнивают ряды между собой: с единственным
        // рядом они совпадают со столбцами.
        if (needs === 'series') return series >= 2 && ! negative;
        // Радар читается на 3–12 осях: на двух это отрезок, на тридцати — шерсть.
        if (needs === 'radar') return series >= 2 && ! negative && ! time && points >= 3 && points <= 12;

        return true;
    });
}

/** Закрыть все открытые меню типов диаграмм. */
function closeChartMenus() {
    document.querySelectorAll('.ai-chart-menu').forEach((menu) => menu.classList.add('hidden'));
}

/**
 * Длинную подпись горизонтальной полосы переносят на строки по словам: иначе ось обрезает её слева
 * («о белое полусладкое…»). Не больше трёх строк, остаток — многоточие.
 */
function wrapAxisLabel(text, width = 26) {
    const words = String(text).split(/\s+/);
    const lines = [];
    let current = '';

    words.forEach((word) => {
        if (current && (current + ' ' + word).length > width) {
            lines.push(current);
            current = word;
        } else {
            current = current ? current + ' ' + word : word;
        }
    });
    lines.push(current);

    return lines.length <= 3 ? lines : [...lines.slice(0, 2), lines.slice(2).join(' ').slice(0, width - 1) + '…'];
}

/** Телефон: подпись строки рейтинга стоит над столбцами во всю ширину, а не слева в три строки. */
const isPhone = () => window.matchMedia?.('(max-width: 639px)').matches ?? false;

/** Высота строки рейтинга на телефоне и доля, которую в ней занимают столбцы: над ними остаётся место подписи. */
function phoneRow(series) {
    const bars = 13 * Math.max(1, series);

    return { height: 34 + bars, share: bars / (34 + bars) };
}

/** Текст в одну строку заданной ширины, лишнее — многоточием. */
function fitted(ctx, text, width) {
    if (ctx.measureText(text).width <= width) return text;

    let end = text.length;
    while (end > 1 && ctx.measureText(text.slice(0, end) + '…').width > width) end--;

    return text.slice(0, end).trimEnd() + '…';
}

/** Названия строк над столбцами: titles — расшифровки артикулов, share — доля строки под столбцами. */
function phoneRowLabels(titles, share) {
    return {
        id: 'aiRowLabels',
        afterDatasetsDraw(chart) {
            const { ctx, chartArea, scales: { y } } = chart;
            const half = (chartArea.height / Math.max(1, chart.data.labels.length)) * share / 2;

            ctx.save();
            ctx.font = `600 11.5px ${Chart.defaults.font.family}`;
            ctx.fillStyle = theme().text;
            ctx.textAlign = 'left';
            ctx.textBaseline = 'bottom';
            chart.data.labels.forEach((label, i) => {
                const text = titles[label] ? `${label} — ${titles[label]}` : String(label);
                ctx.fillText(fitted(ctx, text, chartArea.right - chartArea.left), chartArea.left + 1, y.getPixelForTick(i) - half - 3);
            });
            ctx.restore();
        },
    };
}

/**
 * Ось значений: у горизонтальных столбцов это X, у остальных — Y.
 */
const valueAxis = (spec) => (spec.horizontal ? 'x' : 'y');

/**
 * Вертикальная линия под курсором на линиях и областях.
 *
 * Помогает соотнести точку с подписью на оси — на графике из тридцати дат
 * это единственный способ понять, о каком дне подсказка.
 */
const crosshair = {
    id: 'aiCrosshair',
    afterDatasetsDraw(chart) {
        const active = chart.tooltip?.getActiveElements?.() ?? [];

        if (active.length === 0 || ! chart.options.aiCrosshair) return;

        const { ctx, chartArea } = chart;
        const x = active[0].element.x;

        ctx.save();
        ctx.beginPath();
        ctx.lineWidth = 1;
        ctx.strokeStyle = theme().axis;
        ctx.moveTo(x, chartArea.top);
        ctx.lineTo(x, chartArea.bottom);
        ctx.stroke();
        ctx.restore();
    },
};

/**
 * Зазор между легендой и областью графика.
 *
 * Без него верхняя подпись оси вплотную под легендой. Высота легенды
 * увеличивается один раз, на экземпляре, — остальные графики не затрагиваются.
 */
const legendGap = {
    id: 'aiLegendGap',
    beforeLayout(chart) {
        const legend = chart.legend;

        if (! legend || legend.aiGapped) return;

        legend.aiGapped = true;
        const fit = legend.fit;
        legend.fit = function fitWithGap() {
            fit.call(this);

            if (this.isHorizontal()) this.height += 10;
        };
    },
};

Chart.register(crosshair, legendGap);

function baseOptions(spec, { radial = false, noScales = false } = {}) {
    const t = theme();
    const line = ['line', 'area', 'stepped'].includes(spec.kind);
    const valueScale = {
        // Ступени — это цена или остаток, и от нуля их шкала прячет сами ступени:
        // изменение на пять рублей из ста пятидесяти выглядит прямой линией.
        beginAtZero: spec.kind !== 'stepped',
        border: { display: false },
        grid: { color: t.grid, drawTicks: false, tickLength: 0 },
        ticks: { color: t.muted, font: { size: 11 }, padding: 8, callback: (v) => axisNumber(v) },
    };
    const time = spec.label_is_time ?? spec.label_field === 'date';
    const fewCategories = ! spec.horizontal && ! time && (spec.labels ?? []).length <= 8;
    const categoryScale = {
        stacked: !! spec.stacked,
        border: { color: t.axis },
        grid: { display: false },
        // Немного категорий подписываются все, с наклоном: пропуск подписей
        // через одну оставлял под шестью столбцами два названия из шести.
        // В рейтинге горизонтальных полос подписана каждая строка: пропуск через одну оставлял
        // половину столбцов без названия, и понять, чей это результат, было нельзя.
        ticks: fewCategories || spec.horizontal
            ? { color: t.muted, font: { size: 11 }, padding: 6, autoSkip: false, maxRotation: spec.horizontal ? 0 : 40, minRotation: 0, ...(spec.horizontal ? { callback(value) { const label = String(this.getLabelForValue(value)); return spec.labels.length > 20 ? (label.length > 34 ? label.slice(0, 33) + '…' : label) : wrapAxisLabel(label); } } : {}) }
            : { color: t.muted, font: { size: 11 }, padding: 6, maxRotation: 0, autoSkipPadding: 12 },
    };

    if (spec.horizontal && isPhone()) {
        categoryScale.ticks = { display: false };
        categoryScale.border = { display: false };
        // Числа под столбцами не наклоняются: их меньше.
        Object.assign(valueScale.ticks, { maxRotation: 0, maxTicksLimit: 4 });
    }

    return {
        responsive: true,
        maintainAspectRatio: false,
        indexAxis: spec.horizontal ? 'y' : 'x',
        // Курсор ловит ближайшую точку по всей высоте полотна: попадать
        // в восьмипиксельную точку мышью — не работа читателя.
        // У радара оси расходятся по кругу, и ближайшая ищется по обеим координатам, а не по горизонтали.
        interaction: { mode: noScales ? 'nearest' : 'index', intersect: false, ...(radial && ! noScales ? { axis: 'xy' } : {}) },
        aiCrosshair: line && ! noScales,
        layout: { padding: { top: 8, right: 12, bottom: 0, left: 0 } },
        // Полосы тоньше слота: остаток ширины — воздух, а не данные.
        categoryPercentage: 0.72,
        barPercentage: 0.86,
        plugins: {
            legend: {
                // Один ряд легендой не подписывается: там и так один цвет,
                // а название уже стоит в заголовке карточки.
                display: spec.datasets.length > 1 || noScales,
                // На узком экране легенда под кругом: справа она отнимает у диаграммы половину ширины.
                position: noScales ? (window.matchMedia?.('(max-width: 640px)').matches ? 'bottom' : 'right') : 'top',
                align: 'start',
                labels: {
                    color: t.text,
                    usePointStyle: true,
                    pointStyle: 'circle',
                    boxWidth: 8,
                    boxHeight: 8,
                    padding: 16,
                    font: { size: 12 },
                },
            },
            tooltip: {
                backgroundColor: t.tip,
                padding: 12,
                cornerRadius: 10,
                titleFont: { size: 12, weight: '600' },
                bodyFont: { size: 12 },
                bodySpacing: 6,
                displayColors: true,
                usePointStyle: true,
                boxPadding: 6,
                // Значение в подсказке — данные, поэтому переносится как есть,
                // с разделением разрядов и без округления.
                callbacks: {
                    // В заголовке подсказки — артикул и, если он известен,
                    // человеческое название: на оси помещается только код,
                    // а «что это за товар» спрашивают о каждой второй строке.
                    title: (items) => {
                        const label = items[0]?.label ?? '';
                        const title = (spec.label_titles ?? {})[label];

                        return title ? `${label} — ${title}` : label;
                    },
                    label: (item) => ` ${item.dataset.label}: ${axisNumber(parsedValue(item.parsed, spec.horizontal))}`,
                    afterBody: (items) => ((spec.partial_labels ?? []).includes(String(items[0]?.label)) ? ['Неполный период'] : []),
                },
            },
        },
        scales: noScales
            // Полярная диаграмма рисует радиальную шкалу сама, и её числа ложатся
            // на сектора: секторы подписаны легендой и подсказкой.
            ? (spec.kind === 'polarArea' ? { r: { grid: { color: t.grid }, ticks: { display: false } } } : {})
            : radial
                ? {
                    r: {
                        // Центр — это ноль: иначе наименьшее значение стягивается в точку и читается как «ничего».
                        beginAtZero: true,
                        angleLines: { color: t.grid },
                        grid: { color: t.grid },
                        pointLabels: { color: t.text, font: { size: 11 } },
                        ticks: { display: false },
                    },
                }
                : spec.horizontal
                    ? { x: { ...valueScale, stacked: !! spec.stacked }, y: categoryScale }
                    : { x: categoryScale, y: { ...valueScale, stacked: !! spec.stacked } },
    };
}

function chartDatasets(spec, kind) {
    return spec.datasets.map((dataset, i) => {
        const c = color(i);
        const round = ['pie', 'doughnut', 'polarArea'].includes(kind);
        // В сочетании ряд рисуется столбцами или линией: сервер называет,
        // какие ряды линии (ожидание), а при ручном переключении линией
        // становятся все, кроме первого.
        const mixedAs = kind === 'mixed' ? (dataset.as ?? (i === 0 ? 'bar' : 'line')) : undefined;

        if (kind === 'radar') {
            return radarDataset(dataset, c, theme().surface);
        }

        if (round) {
            return {
                label: dataset.title ?? dataset.label,
                data: dataset.data,
                backgroundColor: spec.labels.map((_, j) => (kind === 'polarArea' ? color(j).fill.replace(/[\d.]+\)$/, '0.7)') : color(j).line)),
                borderColor: theme().ring,
                borderWidth: 2,
                hoverOffset: 10,
            };
        }

        const line = kind === 'line' || kind === 'area' || kind === 'stepped' || mixedAs === 'line';
        const bar = ! line && ! round;
        const partial = new Set(spec.partial_labels ?? []);
        const isPartial = (index) => partial.has(String(spec.labels[index]));

        return {
            type: mixedAs,
            label: dataset.title ?? dataset.label,
            data: dataset.data,
            borderColor: c.line,
            borderWidth: line ? 2 : 0,
            // Точка не меньше восьми пикселей в поперечнике и с кольцом цвета
            // фона: там, где линии пересекаются, без кольца точки сливаются.
            // На длинном ряду точки сливаются в «бусы»: рисуются только одиночные
            // (без соседей), остальные видны при наведении.
            pointRadius: ! line ? 0 : (ctx) => {
                if ((spec.labels ?? []).length <= 24) return 4;

                const isEmpty = (v) => v === null || v === undefined;

                return isEmpty(dataset.data[ctx.dataIndex - 1]) && isEmpty(dataset.data[ctx.dataIndex + 1]) ? 4 : 0;
            },
            pointHoverRadius: line ? 6 : 0,
            // Неполный шаг ряда — полая точка и пунктир: линия, падающая до нуля в первом месяце окна,
            // иначе читалась как обвал продаж.
            pointBackgroundColor: (ctx) => (isPartial(ctx.dataIndex) ? theme().surface : c.line),
            pointBorderColor: (ctx) => (isPartial(ctx.dataIndex) ? c.line : theme().surface),
            pointBorderWidth: line ? 2 : 0,
            segment: partial.size > 0
                ? { borderDash: (ctx) => (isPartial(ctx.p0DataIndex) || isPartial(ctx.p1DataIndex) ? [5, 4] : undefined) }
                : undefined,
            pointHitRadius: 12,
            // Ожидание по категориям — ломаная без сглаживания: между «молочными»
            // и «напитками» промежуточных значений нет, и сплайн их выдумывал.
            tension: kind === 'stepped' || kind === 'mixed' ? 0 : line ? 0.35 : 0,
            stepped: kind === 'stepped',
            fill: kind === 'area' || (kind === 'line' && spec.datasets.length === 1),
            // Скругляется только конец полосы; у основания она остаётся прямой,
            // иначе столбец отрывается от нулевой линии.
            borderRadius: bar ? 4 : 0,
            borderSkipped: bar ? 'start' : false,
            // Толстая полоса читается тяжело: ограничение сверху оставляет
            // графику воздух и на трёх категориях, и на тридцати.
            maxBarThickness: 24,
            backgroundColor: (ctx) => (round ? c.line : line ? gradient(ctx.chart.ctx, ctx.chart.chartArea, c) : (isPartial(ctx.dataIndex) ? `${c.line}66` : c.line)),
            hoverBackgroundColor: c.line,
        };
    });
}

/** Рисует Chart.js в существующем холсте и держит экземпляр в WeakMap. */
function categoryDetail(spec, category, anchor) {
    if (spec.drill?.kind !== 'category-products' || !category || spec.labels?.[spec.rest?.index] === category) return;
    openCategoryProducts({ category: String(category), period: spec.period, anchor,
        source: spec.drill.source, selection: spec.drill.selection });
}

function drawChart(box, canvas, spec, kind, options = {}) {
    const chartType = { area: 'line', stepped: 'line', hbar: 'bar', stacked: 'bar', mixed: 'bar' }[kind] ?? kind;
    const rows = kind === 'hbar' && isPhone() ? phoneRow(spec.datasets.length) : null;
    const chart = new Chart(canvas.getContext('2d'), {
        type: chartType,
        data: { labels: spec.labels, datasets: chartDatasets(spec, kind) },
        options: {
            ...baseOptions({ ...spec, kind, horizontal: kind === 'hbar', stacked: kind === 'stacked' }, options),
            ...(spec.drill?.kind === 'category-products' ? {
                onClick: (_, points) => {
                    if (points.length) categoryDetail(spec, spec.labels[points[0].index], box);
                },
            } : {}),
            ...(rows ? { categoryPercentage: rows.share, barPercentage: 0.9 } : {}),
        },
        plugins: rows ? [phoneRowLabels(spec.label_titles ?? {}, rows.share)] : [],
    });

    instances.set(box, chart);
    box.chart = chart;
}

/**
 * Уничтожить все графики внутри узла.
 *
 * Панель, убранная из страницы вместе с ответом, оставляла свои Chart.js живыми:
 * экземпляры, холсты и наблюдатели за размером копились при каждом вопросе и каждом
 * открытии беседы. Страница зовёт это перед тем, как заменить или стереть панель.
 */
function destroyWidgetCharts(root) {
    if (!root || typeof root.querySelectorAll !== 'function') return;

    root.querySelectorAll('canvas').forEach((canvas) => Chart.getChart(canvas)?.destroy());
}

/** Сколько графиков сейчас живо: для проверки, что замена панели ничего не оставляет. */
function countLiveCharts() {
    return Object.keys(Chart.instances).length;
}

/** Уничтожить прежний Chart.js, если он был, чтобы холст и подписки не текли. */
function destroyChart(box) {
    const previous = instances.get(box);
    if (previous) previous.destroy();
}

/** Есть ли у категориального ряда подписи, которым тесно под вертикальным столбцом. */
function hasLongLabels(spec) {
    const labels = spec.labels ?? [];

    if (spec.label_is_time || labels.length === 0) {
        return false;
    }

    const longest = Math.max(...labels.map((label) => String(label).length));

    return longest > 24 || (labels.length > 6 && longest > 14);
}

/**
 * Рейтинг горизонтальными столбцами на больших данных.
 *
 * На сотне с лишним категорий подписи оси, выведенные все до одной, ложились друг
 * на друга: на строку приходилось пять-шесть пикселей при кегле одиннадцать. Поэтому
 * по умолчанию рисуются первые строки рейтинга (он отсортирован), а остальные
 * открываются кнопкой «Показать все»: тогда полотно растёт по высоте вместе с данными.
 * Усечение всегда подписано, молча обрезанный график выдавал бы часть за целое.
 */
const HBAR_COLLAPSED_ROWS = 40;
const HBAR_MAX_ROWS = 300;
const HBAR_ROW_MIN_PX = 22;

/** Первые n строк ряда: подписи и значения каждого набора данных. */
function chartRows(spec, start, n) {
    return {
        ...spec,
        labels: (spec.labels ?? []).slice(start, start + n),
        datasets: (spec.datasets ?? []).map((dataset) => ({ ...dataset, data: (dataset.data ?? []).slice(start, start + n) })),
    };
}

/** Высота полотна горизонтальных столбцов для rows строк, px. */
function hbarHeight(spec, rows, expanded) {
    const series = Math.max(1, (spec.datasets ?? []).length);

    // 96 px — легенда в две строки и ось значений под столбцами.
    if (isPhone()) {
        return Math.min(6000, Math.max(220, 96 + rows * phoneRow(series).height));
    }

    const wrapped = rows <= 20 && (spec.labels ?? []).some((label) => String(label).length > 26);
    const perRow = Math.max(8 + 11 * series, wrapped ? 44 : 0, expanded ? HBAR_ROW_MIN_PX : 0);

    return Math.min(expanded ? 6000 : wrapped ? 1100 : 680, Math.max(300, 56 + rows * perRow));
}

/** Один отрисовщик на все графические виджеты — различия только в опциях. */
function chartWidget(declaredKind, { radial = false, noScales = false } = {}) {
    return (spec) => {
        // Вертикальные столбцы с длинными подписями («Вино белое полусладкое «Пивоварня Град» 1 л») заставляют ось
        // наклонять подписи так, что они налезают друг на друга и съедают высоту графика: такой ряд рисуется горизонтально.
        const kind = declaredKind === 'bar' && hasLongLabels(spec) ? 'hbar' : declaredKind;
        const box = frame(spec, 'ai-widget-chart');
        const toolbar = el('div', 'ai-widget-toolbar');

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'ai-widget-chart-toggle';
        toggle.title = 'Изменить тип диаграммы';
        toggle.setAttribute('aria-label', 'Сменить тип диаграммы');
        toggle.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>';

        const menu = el('div', 'ai-chart-menu hidden');
        menu.setAttribute('role', 'menu');
        menu.setAttribute('aria-label', 'Тип диаграммы');

        let currentKind = kind;

        chartTypesFor(spec).forEach(({ kind: optionKind, label, noScales: round, radial: round3d }) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'ai-chart-menu-item';
            item.textContent = label;
            item.addEventListener('click', (event) => {
                event.stopPropagation();
                if (optionKind !== currentKind) {
                    render(optionKind, { radial: !! round3d, noScales: !! round });
                }
                menu.classList.add('hidden');
            });
            menu.append(item);
        });

        toggle.addEventListener('click', (event) => {
            event.stopPropagation();
            closeChartMenus();
            menu.classList.toggle('hidden');
        });

        toolbar.append(toggle, menu);
        box.append(toolbar);

        const canvasBox = el('div', 'ai-widget-canvas');
        const canvas = document.createElement('canvas');
        canvasBox.append(canvas);
        box.append(canvasBox);

        // Подпись под графиком и кнопка раскрытия: есть только у рейтинга полосами на больших данных.
        const total = (spec.labels ?? []).length;
        const foot = el('div', 'ai-widget-note');
        const expand = document.createElement('button');
        expand.type = 'button';
        expand.className = 'ai-chart-expand';
        expand.style.cssText = 'background:none;border:0;padding:0;margin-left:6px;font:inherit;color:inherit;text-decoration:underline;cursor:pointer;';
        const note = el('span', 'ai-chart-expand-note');
        foot.append(note, expand);
        box.append(foot);

        let expanded = false;
        let offset = 0;
        let remote = null;
        let revision = 0;
        let activeOptions = { radial, noScales };
        const pageSize = spec.chart_pages?.size ?? 30;
        const navigation = el('div');
        box.insertBefore(navigation, canvasBox);

        /** Сколько строк рисуется в горизонтальных столбцах сейчас. */
        const hbarRows = () => Math.min(total, expanded ? HBAR_MAX_ROWS : HBAR_COLLAPSED_ROWS);

        const render = (drawKind, options) => {
            destroyChart(box);
            const horizontal = drawKind === 'hbar';
            activeOptions = options;
            const generation = ++revision;
            const count = remote?.total ?? spec.chart_pages?.total ?? total;
            const pageable = count > pageSize && !options.noScales && !options.radial;
            if (!pageable) {
                offset = 0;
                remote = null;
            }
            const shown = pageable ? Math.min(count - offset, pageSize) : horizontal ? hbarRows() : total;
            const view = remote ? {
                ...spec,
                labels: remote.rows.map(row => row[spec.label_field]),
                datasets: spec.datasets.map(dataset => ({ ...dataset, data: remote.rows.map(row => row[dataset.label]) })),
            } : shown < total ? chartRows(spec, offset, shown) : spec;
            navigation.replaceChildren();
            if (pageable) {
                const pager = createPager({
                    pages: Math.ceil(count / pageSize),
                    load: async page => {
                        if (spec.chart_pages) {
                            pager.busy(true);
                            try {
                                const result = await fetchTablePage(spec.chart_pages.token, page);
                                if (revision !== generation) return;
                                remote = result;
                            } catch (error) {
                                pager.busy(false);
                                pager.fail(readableText(error.message));
                                return;
                            }
                        }
                        offset = (page - 1) * pageSize;
                        render(currentKind, activeOptions);
                    },
                });
                pager.show(Math.floor(offset / pageSize) + 1);
                navigation.append(el('div', 'ai-widget-note', rangeLabel(offset + 1, offset + view.labels.length, count)), pager.element);
            }

            // Горизонтальные столбцы растут вместе с данными: на фиксированных
            // 300px пятнадцать позиций по три ряда слипались в штриховку,
            // а на пятидесяти подписи оси пропускались через одну.
            if (horizontal) {
                canvasBox.style.setProperty('height', `${hbarHeight(view, shown, expanded)}px`, expanded ? 'important' : '');
            } else {
                canvasBox.style.removeProperty('height');
            }

            drawChart(box, canvas, view, drawKind, options);
            currentKind = drawKind;

            const limited = !pageable && horizontal && total > HBAR_COLLAPSED_ROWS;
            foot.classList.toggle('hidden', ! limited);
            foot.style.display = limited ? '' : 'none';

            if (limited) {
                note.textContent = shown < total ? `Показаны первые ${shown} из ${total}.` : '';
                expand.textContent = expanded ? 'Свернуть' : `Показать ${total > HBAR_MAX_ROWS ? `первые ${HBAR_MAX_ROWS}` : `все ${total}`}`;
            }
        };

        expand.addEventListener('click', (event) => {
            event.stopPropagation();
            expanded = ! expanded;
            render('hbar', {});
        });

        render(kind, { radial, noScales });

        return box;
    };
}

// Клик в любом месте страницы закрывает открытое меню.
document.addEventListener('click', closeChartMenus);

/* ------------------------------------------------------------------ */
/* Виджеты-карточки                                                    */
/* ------------------------------------------------------------------ */

/** Ширина полоски — оформление, не данные: подписью не выводится. */
const ratio = (value, max) => (!max || max <= 0 ? 0 : Math.max(0, Math.min(100, (value / max) * 100)));

function kpi(spec) {
    const box = frame(spec, 'ai-widget-kpi');
    const value = show(spec.value);
    const text = spec.unit === '%' && value !== '—' && !value.endsWith('%') ? `${value} %` : value;
    // Длинная сумма («266 435 639,07 ₽») не помещается в узкую карточку крупным кеглем и не должна рваться по цифрам.
    box.append(el('div', `ai-kpi-value${text.length > 9 ? ' is-long' : ''}`, text));
    if (spec.caption) box.append(el('div', 'ai-kpi-caption', spec.caption));
    return box;
}

function topList(spec) {
    const box = frame(spec, 'ai-widget-toplist');
    const max = Math.max(...(spec.items ?? []).map((i) => Number(i.value) || 0), 0);
    const format = showAligned((spec.items ?? []).map((i) => i.value));
    const entries = [];
    (spec.items ?? []).forEach((item, i) => {
        const row = el('div', 'ai-top-row');
        if (spec.drill?.kind === 'category-products') {
            row.tabIndex = 0;
            row.setAttribute('role', 'button');
            row.style.cursor = 'pointer';
            row.addEventListener('click', () => categoryDetail(spec, item.label, box));
            row.addEventListener('keydown', event => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    row.click();
                }
            });
        }
        const head = el('div', 'ai-top-head');
        head.append(el('span', 'ai-top-name', item.label), el('span', 'ai-top-value', format(item.value)));
        const track = el('div', 'ai-top-track');
        const bar = el('div', 'ai-top-bar');
        bar.style.width = `${ratio(item.value, max)}%`;
        bar.style.background = color(0).line;
        track.append(bar);
        row.append(head, track);
        entries.push(row);
    });
    const size = 50;
    if (entries.length > size) {
        const pager = createPager({
            pages: Math.ceil(entries.length / size),
            load: page => {
                entries.forEach((row, index) => {
                    row.style.display = Math.floor(index / size) === page - 1 ? '' : 'none';
                });
                pager.show(page);
            },
        });
        entries.slice(size).forEach(row => { row.style.display = 'none'; });
        box.append(pager.element);
    }
    box.append(...entries);
    return box;
}

function shareBar(spec) {
    const box = frame(spec, 'ai-widget-sharebar');
    const total = (spec.items ?? []).reduce((sum, i) => sum + (Number(i.value) || 0), 0);
    const track = el('div', 'ai-share-track');
    const legend = el('div', 'ai-share-legend');
    (spec.items ?? []).forEach((item, i) => {
        const seg = el('div', 'ai-share-seg');
        seg.style.width = `${ratio(item.value, total)}%`;
        seg.style.background = color(i).line;
        seg.title = `${item.label}: ${show(item.value)}`;
        track.append(seg);
        const chip = el('span', 'ai-share-chip');
        const dot = el('span', 'ai-share-dot');
        dot.style.background = color(i).line;
        chip.append(dot, el('span', null, `${item.label} · ${show(item.value)}`));
        legend.append(chip);
    });
    box.append(track, legend);
    return box;
}

/*
 * Разброс значений: минимум, среднее, максимум.
 *
 * Тремя колонками эти числа не помещаются. В панели показателей карточке
 * достаётся около четырёхсот пикселей; делённые на три, они дают сто с
 * небольшим на число — а выручка это десять знаков. Числа наезжали друг
 * на друга и читались как одно длинное: «2534289.93501698.24992190.89».
 *
 * Поэтому подпись и значение стоят в строке: подпись слева, число справа,
 * по одному на строку. Такая раскладка не ломается ни на каком числе
 * и ни на какой ширине.
 */
function range(spec) {
    const box = frame(spec, 'ai-widget-range');

    const format = showAligned([spec.min, spec.avg, spec.max]);

    [['Минимум', spec.min], ['Среднее', spec.avg], ['Максимум', spec.max]].forEach(([name, value]) => {
        const item = el('div', 'ai-range-item');
        item.append(el('span', 'ai-range-label', name), el('span', 'ai-range-value', format(value)));
        box.append(item);
    });

    return box;
}

/*
 * Шкала величины живёт в общем модуле (ai-viz-core): один оттенок от
 * светлого к тёмному и правило выбора цвета цифры внутри залитой ячейки.
 * Здесь остаются только вызовы — копия ступеней разошлась бы с палитрой
 * графиков при первой же правке.
 */
const heatColor = sequentialColor;
const heatInk = sequentialInk;


/** Что делает клик по строке таблицы: подписи и окно для каждого вида (spec.drill.kind). */
const DRILL_TEXT = {
    'category-products': {
        label: (name) => `${name} — показать товары категории`,
        title: 'Открыть список товаров категории',
        hint: 'Выберите категорию, чтобы увидеть товары и их количество.',
        open: openCategoryProducts,
    },
    'product-stores': {
        label: (name) => `${name}: показать продажи по магазинам`,
        title: 'Показать, в каких магазинах продавался товар',
        hint: 'Нажмите на строку товара — покажу, в каких магазинах он продавался.',
        open: openProductStores,
    },
    'store-shortages': {
        label: (name) => `${name}: показать, чего не хватает в магазине`,
        title: 'Показать, каких товаров не хватает в этом магазине',
        hint: 'Нажмите на строку магазина — покажу, каких товаров в нём не хватает.',
        open: openStoreShortages,
    },
    'store-dead-stock': {
        label: (name) => `${name}: показать, что залежалось`,
        title: 'Показать, какие товары залежались в этом магазине',
        hint: 'Нажмите на строку магазина — покажу, какие товары в нём залежались.',
        open: openStoreDeadStock,
    },
};

function table(spec, { heat = false } = {}) {
    const box = frame(spec, 'ai-widget-table');
    const columns = spec.columns ?? [];
    const scroll = el('div', 'ai-table-scroll');
    const t = el('table', 'ai-table');
    const thead = el('thead');
    const hr = el('tr');
    columns.forEach((c) => hr.append(el('th', null, label(c, spec.column_titles))));
    thead.append(hr);

    // Строка с товаром открывает окно «по магазинам», строка магазина в таблице нехватки — окно «чего не хватает»:
    // сервер называет вид окна и поле с названием (spec.drill), а период берётся с панели, чтобы окно и таблица
    // считались за одни и те же даты.
    if (spec.directory && !spec.drill && columns.includes('category')) {
        spec = { ...spec, drill: { kind: 'category-products', field: 'category', source: 'nomenclature' } };
    }
    const drillKind = spec.drill?.kind === 'category-products' ? 'category-products' : ['product-stores', 'store-shortages', 'store-dead-stock'].includes(spec.drill?.kind) && spec.period?.start && spec.period?.end ? spec.drill.kind : null;
    const drillField = drillKind !== null ? spec.drill.field : null;

    // Страницы таблицы: сервер дал ключ запроса, число позиций и размер страницы. Ряды первой страницы уже в spec.
    const paging = spec.pagination?.token && spec.pagination.total > spec.pagination.size && spec.pagination.size > 0
        ? { ...spec.pagination, pages: Math.ceil(spec.pagination.total / spec.pagination.size) }
        : null;

    const tbody = el('tbody');
    const tfoot = el('tfoot');
    let drillRows = 0;

    /*
     * Тело и итог одной страницы. Шкала тепла и разрядность столбцов считаются по строкам именно этой страницы:
     * цвет — относительная величина среди показанного, а «267 264» рядом с «193 163,9» читается как разная точность.
     */
    const fill = (rows, footer, footerLabel) => {
        const numbers = heat
            ? rows.flatMap((r) => columns.map((c) => Number(r[c])).filter(Number.isFinite))
            : [];
        const min = numbers.length ? Math.min(...numbers) : 0;
        const max = numbers.length ? Math.max(...numbers) : 0;

        const formats = Object.fromEntries(columns.map((c) => [c, showAligned([...rows.map((r) => r[c]), footer?.[c]])]));

        // Столбец чисел выравнивается вправо: разряды выстраиваются друг под другом.
        const isNumeric = Object.fromEntries(columns.map((c) => {
            const values = rows.map((r) => r[c]).filter((v) => v !== null && v !== undefined && v !== '');

            return [c, values.length > 0 && values.every((v) => Number.isFinite(Number(v)) && String(Number(v)) === String(v).trim())];
        }));
        hr.childNodes.forEach((th, i) => th.classList.toggle('is-num', Boolean(isNumeric[columns[i]])));

        drillRows = 0;
        tbody.replaceChildren();
        rows.forEach((row) => {
            const tr = el('tr');
            const product = drillField ? String(row[drillField] ?? '').trim() : '';

            if (product !== '' && product !== '—') {
                drillRows++;
                tr.style.cursor = 'pointer';
                tr.tabIndex = 0;
                tr.setAttribute('role', 'button');
                tr.setAttribute('aria-label', DRILL_TEXT[drillKind].label(product));
                tr.title = DRILL_TEXT[drillKind].title;

                const open = () => drillKind === 'category-products'
                    ? categoryDetail(spec, product, box)
                    : DRILL_TEXT[drillKind].open({ [drillKind === 'product-stores' ? 'product' : 'store']: product, period: spec.period, currency: spec.currency, anchor: box });
                const mark = (on) => {
                    tr.style.outline = on ? '2px solid var(--ai-accent)' : '';
                    tr.style.outlineOffset = '-2px';
                };

                tr.addEventListener('click', open);
                tr.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        open();
                    }
                });
                tr.addEventListener('mouseenter', () => mark(true));
                tr.addEventListener('mouseleave', () => mark(false));
                tr.addEventListener('focus', () => mark(true));
                tr.addEventListener('blur', () => mark(false));
            }
            columns.forEach((c) => {
                const td = el('td', isNumeric[c] ? 'is-num' : null, spec.directory ? String(row[c] ?? '') : formats[c](row[c]));
                if (heat && Number.isFinite(Number(row[c]))) {
                    td.style.background = heatColor(Number(row[c]), min, max);
                    td.style.color = heatInk(Number(row[c]), min, max);
                }
                tr.append(td);
            });
            tbody.append(tr);
        });

        tfoot.replaceChildren();
        if (footer) {
            const fr = el('tr');
            columns.forEach((c, i) => {
                const value = i === 0 && footerLabel ? footerLabel : footer[c] ?? '';
                fr.append(el('td', isNumeric[c] ? 'is-num' : null, i === 0 && footerLabel ? value : formats[c](value)));
            });
            tfoot.append(fr);
        }
    };

    t.append(thead, tbody, tfoot);
    scroll.append(t);
    box.append(scroll);

    const hint = el('div', 'ai-table-hint', DRILL_TEXT[drillKind ?? 'product-stores'].hint);
    hint.style.cssText = 'margin-top:.375rem;color:var(--ai-muted);font-size:.75rem;';
    if (drillKind === 'category-products') {
        box.insertBefore(hint, scroll);
    } else {
        box.append(hint);
    }

    const firstTo = paging ? Math.min(paging.total, (spec.rows ?? []).length) : 0;
    if (!paging && (spec.directory || (spec.rows?.length ?? 0) > 50)) {
        const input = el('input', 'ai-directory-search');
        input.type = 'search';
        input.placeholder = spec.directory ? 'Поиск по всему списку' : 'Поиск в таблице';
        input.setAttribute('aria-label', input.placeholder);
        input.style.cssText = 'width:100%;padding:.5rem .75rem;border:1px solid var(--ai-line);border-radius:.5rem;background:var(--ai-surface);color:var(--ai-ink);font:inherit;';
        const status = el('div', 'ai-directory-count');
        status.setAttribute('role', 'status');
        status.style.cssText = 'color:var(--ai-muted);font-size:.8rem;margin:.375rem 0;';
        const navigation = el('div');
        box.insertBefore(input, scroll);
        box.insertBefore(status, scroll);
        box.insertBefore(navigation, scroll);
        const normalize = value => String(value).toLowerCase().replaceAll('ё', 'е');
        const fields = spec.directory ? columns.slice(0, 1) : columns;
        const entries = (spec.rows ?? []).map(row => ({ row, name: normalize(fields.map(c => row[c]).join(' ')) }));
        const size = 50;
        const search = () => {
            const words = normalize(input.value).trim().split(/\s+/);
            const rows = entries.filter(entry => words.every(word => entry.name.includes(word))).map(entry => entry.row);
            const pages = Math.ceil(rows.length / size);
            let pager;
            const load = page => {
                const start = (page - 1) * size;
                fill(rows.slice(start, start + size), input.value.trim() ? null : spec.footer, null);
                scroll.scrollTop = 0;
                status.textContent = rows.length ? rangeLabel(start + 1, Math.min(rows.length, start + size), rows.length) : 'В списке нет совпадений';
                box.dataset.page = String(page);
                pager?.show(page);
            };
            navigation.replaceChildren();
            if (pages > 1) {
                pager = createPager({ pages, load });
                navigation.append(pager.element);
            }
            load(1);
        };
        input.addEventListener('input', search);
        search();
    } else {
        fill(spec.rows ?? [], spec.footer, paging ? rangeLabel(1, firstTo, paging.total) : null);
    }
    hint.hidden = drillRows === 0;

    if (paging) {
        let ticket = 0;

        const pager = createPager({
            pages: paging.pages,
            load: async (page) => {
                const mine = ++ticket;
                pager.busy(true);
                t.style.opacity = '.55';
                t.setAttribute('aria-busy', 'true');

                try {
                    const result = await fetchTablePage(paging.token, page);
                    if (mine !== ticket) return;

                    fill(result.rows ?? [], result.footer ?? {}, rangeLabel(result.from, result.to, result.total));
                    scroll.scrollTop = 0;
                    hint.hidden = drillRows === 0;
                    box.dataset.page = String(result.page);
                    pager.show(result.page);
                } catch (error) {
                    if (mine === ticket) pager.fail(readableText(error.message));
                } finally {
                    if (mine === ticket) {
                        t.style.opacity = '';
                        t.removeAttribute('aria-busy');
                        pager.busy(false);
                    }
                }
            },
        });

        box.dataset.page = '1';
        box.insertBefore(pager.element, scroll);
    }

    return box;
}

/* ------------------------------------------------------------------ */
/* Реестр                                                              */
/* ------------------------------------------------------------------ */

export const WIDGETS = {
    // Аналитические виджеты живут отдельным модулем: у них своя
    // серверная часть (InsightWidgets.php) и своя логика отрисовки.
    ...INSIGHT_WIDGETS,
    // Профессиональные разборы: ProfessionalWidgets.php и ai-pro-widgets.js.
    ...PRO_WIDGETS,
    // Виджеты, привязанные к теме запроса: ai-topic-widgets.js.
    ...TOPIC_WIDGETS,
    // Результат движка причин: мост вкладов, карточки находки и рекомендации (ai-result-widgets.js).
    ...RESULT_WIDGETS,

    // Графики
    line: chartWidget('line'),
    area: chartWidget('area'),
    stepped: chartWidget('stepped'),
    bar: chartWidget('bar'),
    hbar: chartWidget('hbar'),
    'stacked-bar': chartWidget('stacked'),
    'grouped-bar': chartWidget('bar'),
    'mixed-bar-line': chartWidget('mixed'),
    pie: chartWidget('pie', { noScales: true }),
    doughnut: chartWidget('doughnut', { noScales: true }),
    'polar-area': chartWidget('polarArea', { radial: true }),
    radar: chartWidget('radar', { radial: true }),
    // Точечная — та же матрица, что у quadrant: точки по двум показателям.
    scatter: INSIGHT_WIDGETS.quadrant,

    // Карточки и таблицы
    kpi,
    'top-list': topList,
    'share-bar': shareBar,
    range,
    table: (spec) => spec.directory || spec.pagination?.token || spec.drill?.kind || spec.rows?.length > 50 ? table(spec) : TOPIC_WIDGETS.table(spec),
    'heat-table': (spec) => table(spec, { heat: true }),
};

/**
 * Отрисовать один виджет по описанию.
 *
 * @param {{type: string}} spec
 * @returns {HTMLElement|null}
 */
export function createWidget(spec) {
    const render = spec && WIDGETS[spec.type];

    if (!render) {
        return null;
    }

    try {
        // Деньги рисуются в валюте базы, с которой пришёл ответ.
        setCurrency(spec.currency);
        const node = render(spec);

        // Неполные периоды ряда названы словами под самим виджетом: сервер исключил их из сравнения,
        // и читатель должен знать, почему «худший месяц» не тот, что виден на графике.
        if (node && spec.partial_note) {
            note(node, spec.partial_note);
        }

        // Подсказки графика считаются при наведении, когда на экране уже могла
        // появиться панель с другой валютой: знак возвращается вместе с курсором.
        if (node) {
            const own = spec.currency;
            node.addEventListener('pointerenter', () => setCurrency(own));
        }

        return node;
    } catch (error) {
        // Сломанный виджет не должен уносить с собой весь ответ: текст уже
        // проверен и полезен сам по себе.
        console.error('widget render failed', spec.type, error);
        return null;
    }
}

/** Виджеты разбора глубже основного ответа: по умолчанию свёрнуты. */
const DEEP_ANALYSIS = new Set([
    'pareto', 'concentration', 'treemap', 'histogram', 'outliers',
    'quadrant', 'small-multiples', 'calendar-heatmap', 'heat-table', 'bubble', 'waterfall',
    // Профессиональные разборы. Сводка, последний период и лучший/худший
    // периоды остаются наверху: они короткие и отвечают сразу.
    'correlation', 'bullet', 'diverging-bar', 'boxplot', 'abc-classes',
    'contribution-waterfall', 'lorenz', 'trend-line', 'moving-average',
    'growth-bars', 'cumulative', 'weekday-profile',
]);

/**
 * Отрисовать набор виджетов в одну панель.
 *
 * @param {Array<object>} specs
 * @returns {HTMLElement|null}
 */
export function createWidgetPanel(specs, { changePeriod = false } = {}) {
    if (!Array.isArray(specs) || specs.length === 0) {
        return null;
    }

    const panel = el('div', 'ai-chart-container');
    const deeper = [];
    let rendered = 0;

    specs.forEach((spec) => {
        const node = createWidget(spec);
        if (!node) {
            return;
        }

        rendered++;

        if (DEEP_ANALYSIS.has(spec.type) && !spec.pagination && !spec.drill) {
            deeper.push(node);
        } else {
            panel.append(node);
        }
    });

    // Главное — показатели, график, лидеры — стоит сразу. Разбор глубже
    // (Парето, доли, распределение, выбросы, таблица всех значений) прячется
    // в сворачиваемый блок: четырнадцать карточек подряд превращали панель
    // в ленту на пять тысяч пикселей, где основного ответа не найти.
    if (deeper.length > 0) {
        const more = el('details', 'ai-widget-more');
        const summary = el('summary', 'ai-widget-more-summary');
        summary.append(
            el('span', 'ai-widget-more-label', 'Подробный анализ'),
            el('span', 'ai-widget-more-count', String(deeper.length)),
        );
        more.append(summary);

        const body = el('div', 'ai-widget-more-body');
        body.append(...deeper);
        more.append(body);
        panel.append(more);
    }

    if (rendered === 0) {
        return null;
    }

    decorateWidgets(panel);
    panel.prepend(fullscreenBar(panel));

    // Период один на всю панель: все её виджеты — части одного ответа и считаются за одни и те же даты.
    const period = specs.find((spec) => spec?.period)?.period ?? null;
    if (period) panel.querySelector('.ai-panel-bar')?.after(periodBar(period, panel, changePeriod));

    return panel;
}

/* ------------------------------------------------------------------ */
/* Период панели                                                       */
/* ------------------------------------------------------------------ */

const RU_MONTHS = ['янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];

/** «2026-11-04» → «04.11.2026». Строка разбирается как текст: даты без часового пояса сдвигались бы на сутки. */
const dmy = (iso) => (/^\d{4}-\d{2}-\d{2}$/.test(iso ?? '') ? `${iso.slice(8, 10)}.${iso.slice(5, 7)}.${iso.slice(0, 4)}` : '');

/** «2026-11-04» → «4 ноя 2026». */
const dayMonthYear = (iso) => (/^\d{4}-\d{2}-\d{2}$/.test(iso ?? '') ? `${Number(iso.slice(8, 10))} ${RU_MONTHS[Number(iso.slice(5, 7)) - 1]} ${iso.slice(0, 4)}` : '');

/** Сдвиг даты в днях. Через UTC, чтобы переход на летнее время не терял и не добавлял сутки. */
function shiftDay(iso, days) {
    const date = new Date(`${iso}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
}

/**
 * Окно, которое можно показать в полях периода: запрошенное, подрезанное к данным.
 *
 * Оба края подрезаются вместе: начало, поднятое к первому дню выгрузки, оставалось позже конца, стоявшего в январе
 * («Начало периода позже конца»). Период целиком вне данных (январь до начала выгрузки, «вчера» после её конца)
 * подрезать нечем — вместо него берётся ближайшее окно той же длины внутри данных, а `outside` говорит об этом.
 *
 * @returns {{outside: boolean, from: string, to: string}}
 */
function windowInData(period, first, last) {
    const outside = Boolean((first && period.end < first) || (last && period.start > last));
    const clamp = (iso) => (first && iso < first ? first : (last && iso > last ? last : iso));
    if (!outside) return { outside, from: clamp(period.start), to: clamp(period.end) };

    const span = Math.max(1, Math.round((Date.parse(`${period.end}T00:00:00Z`) - Date.parse(`${period.start}T00:00:00Z`)) / 86400000) + 1);
    if (last && period.start > last) {
        const start = shiftDay(last, -(span - 1));

        return { outside, from: first && start < first ? first : start, to: last };
    }
    const end = shiftDay(first, span - 1);

    return { outside, from: first, to: last && end > last ? last : end };
}

/**
 * Полоса «Период» над панелью: за какие даты числа на экране и, если разрешено, выбор других дат.
 *
 * Даты выбираются внутри того, что есть в витрине: за её пределами ответ был бы пустым. Выбор не пересчитывается
 * на клиенте: полоса сообщает событием `ai:period-change` точные даты, а страница задаёт вопрос заново, и сервер
 * считает и виджеты, и текст за этот отрезок. Без права менять период (общая ссылка) показывается только сам период.
 */
function periodBar(period, panel, changeable) {
    const bar = el('div', 'ai-period-bar');
    bar.style.cssText = 'grid-column:1/-1;display:flex;flex-wrap:wrap;align-items:center;gap:.5rem .875rem;padding:.625rem .875rem;'
        + 'background:var(--ai-surface);border:1px solid var(--ai-line);border-radius:.75rem;color:var(--ai-text);';

    const first = period.data_first ?? null;
    const last = period.data_last ?? null;
    const same = period.start === period.end;

    const head = el('div', 'ai-period-head');
    head.style.cssText = 'display:flex;flex-direction:column;gap:.125rem;min-width:0;flex:1 1 14rem;';
    const title = el('span', 'ai-period-text', same ? `Период: ${dayMonthYear(period.start)}` : `Период: ${dayMonthYear(period.start)} – ${dayMonthYear(period.end)}`);
    title.style.cssText = 'color:var(--ai-ink);font-weight:600;font-size:.8125rem;';
    head.append(title);

    const { outside, from: fromValue, to: toValue } = windowInData(period, first, last);

    // Что есть в витрине и чего за выбранный период нет: без этого неполный период читался бы полным.
    const notes = [];
    if (first && last) notes.push(`В данных: ${dmy(first)} – ${dmy(last)}`);
    if (outside) notes.push('запрошенный период вне данных');
    if (!outside && first && period.start < first) notes.push(`начало периода раньше данных: учтено с ${dmy(first)}`);
    if (!outside && last && period.end > last) notes.push(`конец периода позже данных: учтено по ${dmy(last)}`);
    if (notes.length > 0) {
        const note = el('span', 'ai-period-note', notes.join(' · '));
        note.style.cssText = 'color:var(--ai-muted);font-size:.75rem;';
        head.append(note);
    }
    bar.append(head);

    if (!changeable) return bar;

    const controls = el('div', 'ai-period-controls');
    controls.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:.5rem;';

    const dateInput = (value, label) => {
        const input = document.createElement('input');
        input.type = 'date';
        input.value = value;
        input.setAttribute('aria-label', label);
        if (first) input.min = first;
        if (last) input.max = last;
        input.style.cssText = 'padding:.25rem .5rem;border:1px solid var(--ai-line);border-radius:.5rem;background:var(--ai-surface);'
            + 'color:var(--ai-ink);font:inherit;font-size:.75rem;';

        return input;
    };

    // В поле — то, что реально считалось: запрошенное, но не покрытое данными подставлять нельзя.
    const from = dateInput(fromValue, 'Начало периода');
    const to = dateInput(toValue, 'Конец периода');

    const buttonStyle = 'padding:.25rem .625rem;border:1px solid var(--ai-line);border-radius:.5rem;background:var(--ai-surface);'
        + 'color:var(--ai-text);font:inherit;font-size:.75rem;cursor:pointer;';

    const apply = document.createElement('button');
    apply.type = 'button';
    apply.textContent = 'Показать';
    apply.style.cssText = 'padding:.25rem .75rem;border:1px solid var(--ai-accent);border-radius:.5rem;background:var(--ai-accent);'
        + 'color:#fff;font:inherit;font-size:.75rem;font-weight:600;cursor:pointer;';

    const hint = el('span', 'ai-period-hint', '');
    hint.style.cssText = 'flex-basis:100%;color:var(--ai-muted);font-size:.75rem;';
    hint.hidden = true;

    /** Ошибка выбора словами; пустая строка — выбор допустим. */
    const problem = () => {
        if (!from.value || !to.value) return 'Выберите обе даты.';
        if (from.value > to.value) return 'Начало периода позже конца.';
        if (first && from.value < first) return `В данных нет дней до ${dmy(first)}.`;
        if (last && to.value > last) return `В данных нет дней после ${dmy(last)}.`;

        return '';
    };

    const refresh = () => {
        const message = problem();
        hint.textContent = message;
        hint.hidden = message === '';
        apply.disabled = message !== '';
        apply.style.opacity = message === '' ? '1' : '.5';
        apply.style.cursor = message === '' ? 'pointer' : 'not-allowed';
    };

    const submit = (start, end) => {
        panel.dispatchEvent(new CustomEvent('ai:period-change', { bubbles: true, detail: { start, end } }));
    };

    from.addEventListener('input', refresh);
    to.addEventListener('input', refresh);
    apply.addEventListener('click', () => { if (problem() === '') submit(from.value, to.value); });

    controls.append(from, el('span', 'ai-period-dash', '–'), to, apply);

    // Быстрые периоды считаются от последнего дня данных, а не от сегодня: витрина отстаёт от календаря,
    // и «последние 7 дней» от сегодняшней даты были бы пустыми.
    if (last) {
        const lowest = (iso) => (first && iso < first ? first : iso);
        const quick = [
            ['7 дней', () => [lowest(shiftDay(last, -6)), last]],
            ['30 дней', () => [lowest(shiftDay(last, -29)), last]],
            ['С начала месяца', () => [lowest(`${last.slice(0, 8)}01`), last]],
        ];
        if (first) quick.push(['Весь период', () => [first, last]]);

        const row = el('div', 'ai-period-quick');
        row.style.cssText = 'display:flex;flex-wrap:wrap;gap:.375rem;flex-basis:100%;';

        quick.forEach(([label, range]) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.style.cssText = buttonStyle;
            button.addEventListener('click', () => {
                const [start, end] = range();
                from.value = start;
                to.value = end;
                refresh();
                submit(start, end);
            });
            row.append(button);
        });

        controls.append(row);
    }

    controls.append(hint);
    refresh();
    bar.append(controls);

    return bar;
}

/**
 * Группы для фильтра на полном экране: по чему читатель ищет нужное.
 * Число на карточке, картинка, строки таблицы — три разных занятия.
 */
const GROUPS = [
    { key: 'numbers', label: 'Показатели', classes: ['kpi', 'trend', 'gauge', 'progress', 'comparison', 'stats', 'momentum', 'extremes', 'range'] },
    { key: 'tables', label: 'Таблицы', classes: ['table', 'heatmap', 'toplist', 'slope', 'empty'] },
];

const ICON_ZOOM = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/></svg>';
const ICON_SAVE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0l-4-4m4 4l4-4M4 17v3h16v-3"/></svg>';

/** К какой группе относится виджет: по его классу, остальное — графики. */
function groupOf(widget) {
    const found = GROUPS.find(({ classes }) => classes.some((name) => widget.classList.contains(`ai-widget-${name}`)));

    return found?.key ?? 'charts';
}

/**
 * Инструменты отдельного виджета: увеличить и сохранить картинкой.
 *
 * Видны только на полном экране (правило в CSS): в узкой колонке они
 * занимали бы место, которого и так нет. Увеличение растягивает виджет на
 * всю строку, а не открывает копию — график остаётся тем же объектом.
 */
function decorateWidgets(panel) {
    panel.querySelectorAll('.ai-widget').forEach((widget) => {
        widget.dataset.group = groupOf(widget);

        const tools = el('div', 'ai-widget-tools');
        const zoom = document.createElement('button');
        zoom.type = 'button';
        zoom.className = 'ai-widget-tool';
        zoom.title = 'Увеличить на всю ширину';
        zoom.setAttribute('aria-label', 'Увеличить виджет');
        zoom.innerHTML = ICON_ZOOM;
        zoom.addEventListener('click', () => {
            const zoomed = widget.classList.toggle('is-zoomed');
            zoom.setAttribute('aria-pressed', String(zoomed));
            zoom.title = zoomed ? 'Вернуть обычный размер' : 'Увеличить на всю ширину';

            if (zoomed) widget.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

            window.dispatchEvent(new Event('resize'));
        });
        tools.append(zoom);

        if (widget.querySelector('canvas')) {
            const save = document.createElement('button');
            save.type = 'button';
            save.className = 'ai-widget-tool';
            save.title = 'Сохранить картинкой (PNG)';
            save.setAttribute('aria-label', 'Сохранить график картинкой');
            save.innerHTML = ICON_SAVE;
            save.addEventListener('click', () => saveAsPng(widget));
            tools.append(save);
        }

        widget.append(tools);
    });
}

/** График в PNG: холст на белой подложке, сверху — название виджета. */
function saveAsPng(widget) {
    const source = widget.querySelector('canvas');
    const title = widget.querySelector('.ai-widget-title')?.textContent ?? 'график';

    if (! source) return;

    const ratio = source.width / Math.max(1, source.clientWidth);
    const head = Math.round(40 * ratio);
    const out = document.createElement('canvas');
    out.width = source.width;
    out.height = source.height + head;

    const ctx = out.getContext('2d');
    ctx.fillStyle = getComputedStyle(widget).backgroundColor || '#ffffff';
    ctx.fillRect(0, 0, out.width, out.height);
    ctx.fillStyle = getComputedStyle(widget).color;
    ctx.font = `600 ${Math.round(14 * ratio)}px system-ui, sans-serif`;
    ctx.textBaseline = 'middle';
    ctx.fillText(title, Math.round(16 * ratio), head / 2);
    ctx.drawImage(source, 0, head);

    out.toBlob((blob) => {
        if (! blob) return;

        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `${title.replace(/[^\p{L}\p{N}]+/gu, '_').replace(/^_|_$/g, '') || 'график'}.png`;
        link.click();
        URL.revokeObjectURL(link.href);
    }, 'image/png');
}

/**
 * Фильтр по группам: «Все · Показатели · Графики · Таблицы».
 *
 * Прячет лишнее атрибутом hidden, а не удаляет: графики остаются живыми,
 * и возврат к «Все» ничего не перерисовывает. Группа без виджетов в
 * фильтре не появляется — кнопка, дающая пустой экран, хуже её отсутствия.
 */
function buildFilters(panel) {
    const box = el('div', 'ai-panel-filters');
    const widgets = [...panel.querySelectorAll('.ai-widget')];
    const options = [
        { key: 'all', label: 'Все' },
        { key: 'numbers', label: 'Показатели' },
        { key: 'charts', label: 'Графики' },
        { key: 'tables', label: 'Таблицы' },
    ];
    const buttons = new Map();

    const apply = (key) => {
        widgets.forEach((widget) => { widget.hidden = key !== 'all' && widget.dataset.group !== key; });
        panel.querySelectorAll('.ai-widget-more').forEach((more) => {
            more.hidden = ! [...more.querySelectorAll('.ai-widget')].some((widget) => ! widget.hidden);
        });
        buttons.forEach((button, name) => button.setAttribute('aria-pressed', String(name === key)));
    };

    options.forEach(({ key, label }) => {
        const count = key === 'all' ? widgets.length : widgets.filter((widget) => widget.dataset.group === key).length;

        if (key !== 'all' && count === 0) return;

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'ai-panel-chip';
        button.innerHTML = `${label}<span>${count}</span>`;
        button.addEventListener('click', () => {
            apply(key);
            window.dispatchEvent(new Event('resize'));
        });
        buttons.set(key, button);
        box.append(button);
    });

    apply('all');
    box.reset = () => apply('all');

    return box;
}

const ICON_EXPAND = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg>';
const ICON_COLLAPSE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg>';

/**
 * Панель с кнопкой «Во весь экран».
 *
 * Открывает саму панель, а не копию: графики остаются теми же живыми
 * объектами, а не перерисовываются заново, и ничего не пересчитывается.
 * Основной путь — настоящий полноэкранный режим браузера (Esc выходит сам);
 * там, где его нет, панель растягивается поверх страницы, и Esc закрывает
 * её обработчиком ниже.
 *
 * Свёрнутый блок «Подробный анализ» на полном экране раскрывается — места
 * хватает, — а при выходе возвращается в то состояние, в каком был.
 */
// Один обработчик Esc на страницу, а не по одному на каждую панель: панели
// создаются с каждым ответом, а убранная из страницы свой слушатель не снимает.
// Панель, растянутая поверх страницы, закрывается её же кнопкой «Свернуть».
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;

    document.querySelector('.ai-chart-container.is-overlay.is-full .ai-panel-btn')?.click();
});

function fullscreenBar(panel) {
    const bar = el('div', 'ai-panel-bar');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'ai-panel-btn';
    const filters = buildFilters(panel);
    bar.append(filters, button);

    let detailsWereOpen = null;
    let overlay = false;

    const paint = (full) => {
        button.innerHTML = `${full ? ICON_COLLAPSE : ICON_EXPAND}<span>${full ? 'Свернуть' : 'Во весь экран'}</span>`;
        button.setAttribute('aria-pressed', String(full));
        button.title = full ? 'Вернуть панель на место (Esc)' : 'Показать все виджеты на весь экран';
    };

    const isFull = () => panel.classList.contains('is-full');

    const enter = () => {
        panel.classList.add('is-full');
        detailsWereOpen = [...panel.querySelectorAll('details')].map((details) => details.open);
        panel.querySelectorAll('details').forEach((details) => { details.open = true; });
        paint(true);
        window.dispatchEvent(new Event('resize'));
    };

    const leave = () => {
        panel.classList.remove('is-full', 'is-overlay');
        panel.querySelectorAll('details').forEach((details, index) => { details.open = detailsWereOpen?.[index] ?? false; });
        overlay = false;
        // Фильтр и увеличение действуют только на полном экране: в колонке
        // скрытый виджет выглядел бы потерянным.
        filters.reset();
        panel.querySelectorAll('.ai-widget.is-zoomed').forEach((widget) => widget.classList.remove('is-zoomed'));
        paint(false);
        // Графики Chart.js подстраиваются под контейнер сами, но событие
        // изменения окна заставляет пересчитаться и те, что меряют вручную.
        window.dispatchEvent(new Event('resize'));
    };

    panel.addEventListener('fullscreenchange', () => {
        if (document.fullscreenElement === panel) enter();
        else if (isFull() && ! overlay) leave();
    });


    button.addEventListener('click', async () => {
        if (isFull()) {
            if (document.fullscreenElement === panel) await document.exitFullscreen();
            else leave();

            return;
        }

        if (typeof panel.requestFullscreen === 'function') {
            try {
                await panel.requestFullscreen();

                return;
            } catch {
                // Браузер не дал полноэкранный режим (встроенное окно, запрет
                // политики) — остаётся растяжка поверх страницы.
            }
        }

        overlay = true;
        panel.classList.add('is-overlay');
        enter();
    });

    paint(false);

    return bar;
}

/**
 * Заготовка панели на время ожидания ответа: серые полосы вместо карточек.
 * Ничего не рисует из данных — только занимает место, чтобы страница не прыгала.
 */
export function createWidgetSkeleton(count = 3) {
    const panel = el('div', 'ai-chart-container ai-chart-skeleton');
    panel.setAttribute('aria-busy', 'true');
    panel.setAttribute('aria-label', 'Загрузка данных');

    for (let i = 0; i < count; i++) {
        const card = el('div', 'ai-widget');
        card.append(el('span', 'ai-skeleton-line is-title'), el('span', `ai-skeleton-line ${i === 0 ? 'is-block' : 'is-value'}`));
        panel.append(card);
    }

    return panel;
}

window.createWidget = createWidget;
window.createWidgetSkeleton = createWidgetSkeleton;
window.createWidgetPanel = createWidgetPanel;
window.destroyWidgetCharts = destroyWidgetCharts;
window.countLiveCharts = countLiveCharts;

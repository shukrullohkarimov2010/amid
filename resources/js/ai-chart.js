/**
 * Графики для ответов ассистента.
 *
 * Данные приходят из результатов инструментов и уже прошли проверку
 * достоверности на сервере. Здесь они только рисуются: ни одно значение
 * не вычисляется и не достраивается — иначе на картинке появилось бы
 * число, которого нет в 1С.
 */

import {
    ArcElement,
    BarController,
    BarElement,
    CategoryScale,
    Chart,
    DoughnutController,
    Filler,
    Legend,
    LineController,
    LineElement,
    LinearScale,
    PointElement,
    Tooltip,
} from 'chart.js';
import { color as paletteColor, isDark } from './ai-viz-core';

// Регистрируются только используемые части: полная сборка тянет контроллеры
// всех типов диаграмм, которые здесь не нужны.
Chart.register(
    ArcElement, BarController, BarElement, CategoryScale, DoughnutController,
    Filler, Legend, LineController, LineElement, LinearScale, PointElement, Tooltip,
);

const themeColors = () =>
    isDark()
        ? { text: '#c3c9c2', grid: 'rgba(163, 184, 160, 0.16)', tooltipBg: 'rgba(18, 24, 18, 0.94)' }
        : { text: '#4a544a', grid: 'rgba(100, 116, 100, 0.14)', tooltipBg: 'rgba(32, 40, 32, 0.94)' };

/**
 * Вертикальный градиент под линию или столбец.
 *
 * Создаётся только когда область рисования уже измерена: до первого layout
 * высота равна нулю и createLinearGradient вернул бы пустую заливку.
 */
function gradient(ctx, area, color) {
    if (!area || area.bottom === area.top) {
        return color.fill;
    }

    const g = ctx.createLinearGradient(0, area.top, 0, area.bottom);
    g.addColorStop(0, color.fill);
    g.addColorStop(1, color.fill.replace(/[\d.]+\)$/, '0.02)'));

    return g;
}

/**
 * Подпись ряда приходит с сервера.
 *
 * Здесь был свой словарь русских названий — третья копия того, что лежит
 * в `Measures::TITLES`. Копии разошлись: в легенде рядом с «Выручка»
 * стояли «rank» и «variation_percent». Подписывает сервер, клиент
 * показывает готовое.
 */
function humanize(dataset) {
    return dataset.title ?? dataset.label;
}

function buildDatasets(spec) {
    const round = spec.type === 'doughnut';

    return spec.datasets.map((dataset, index) => {
        const color = paletteColor(index);

        if (round) {
            return {
                label: humanize(dataset),
                data: dataset.data,
                backgroundColor: spec.labels.map((_, i) => paletteColor(i).line),
                borderColor: isDark() ? '#121812' : '#ffffff',
                borderWidth: 2,
                hoverOffset: 10,
            };
        }

        return {
            label: humanize(dataset),
            data: dataset.data,
            borderColor: color.line,
            borderWidth: 2,
            pointRadius: spec.type === 'line' ? 3 : 0,
            pointHoverRadius: 6,
            pointBackgroundColor: color.line,
            // Сглаживание Безье: линия читается как тренд, а не как ломаная.
            tension: spec.type === 'line' ? 0.35 : 0,
            fill: spec.type === 'line',
            borderRadius: spec.type === 'bar' ? 6 : 0,
            backgroundColor: (context) =>
                gradient(context.chart.ctx, context.chart.chartArea, color),
        };
    });
}

function options(spec) {
    const colors = themeColors();
    const round = spec.type === 'doughnut';

    return {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: round ? 'nearest' : 'index', intersect: false },
        plugins: {
            legend: {
                position: round ? 'right' : 'top',
                labels: {
                    color: colors.text,
                    usePointStyle: true,
                    pointStyle: 'circle',
                    boxWidth: 8,
                    padding: 14,
                    font: { size: 12 },
                },
            },
            tooltip: {
                backgroundColor: colors.tooltipBg,
                padding: 10,
                cornerRadius: 8,
                titleFont: { size: 12 },
                bodyFont: { size: 12 },
                displayColors: true,
                usePointStyle: true,
            },
        },
        scales: round
            ? {}
            : {
                x: {
                    ticks: { color: colors.text, font: { size: 11 }, maxRotation: 45 },
                    grid: { display: false },
                },
                y: {
                    beginAtZero: true,
                    ticks: { color: colors.text, font: { size: 11 } },
                    grid: { color: colors.grid, drawBorder: false },
                },
            },
    };
}

/** Уже отрисованные графики — чтобы обновлять, а не плодить копии. */
const instances = new WeakMap();

/**
 * Отрисовать или обновить график в контейнере.
 *
 * @param {HTMLElement} container элемент с классом ai-chart-container
 * @param {{type: string, labels: string[], datasets: {label: string, data: number[]}[]}} spec
 * @returns {Chart|null}
 */
export function renderAiChart(container, spec) {
    if (!container || !spec || !Array.isArray(spec.labels) || spec.labels.length === 0) {
        return null;
    }

    const existing = instances.get(container);

    if (existing) {
        existing.data.labels = spec.labels;
        existing.data.datasets = buildDatasets(spec);
        existing.options = options(spec);
        existing.update();

        return existing;
    }

    const canvas = container.querySelector('canvas') ?? document.createElement('canvas');
    if (!canvas.parentElement) {
        container.appendChild(canvas);
    }

    const chart = new Chart(canvas.getContext('2d'), {
        type: spec.type,
        data: { labels: spec.labels, datasets: buildDatasets(spec) },
        options: options(spec),
    });

    instances.set(container, chart);
    // Ссылка на контейнере — чтобы график можно было обновить или проверить
    // снаружи, не заводя глобального реестра.
    container.chart = chart;

    return chart;
}

/**
 * Собрать контейнер под график и отрисовать его.
 *
 * @param {{type: string, labels: string[], datasets: object[]}} spec
 * @returns {HTMLElement|null}
 */
export function createAiChart(spec) {
    if (!spec || !Array.isArray(spec.labels) || spec.labels.length === 0) {
        return null;
    }

    const container = document.createElement('div');
    container.className = 'ai-chart-container';
    // Высота задаётся контейнеру, а не canvas: Chart.js с
    // maintainAspectRatio:false растягивает холст по родителю, и без
    // заданной высоты тот схлопывается в ноль.
    container.appendChild(document.createElement('canvas'));

    renderAiChart(container, spec);

    return container;
}

window.renderAiChart = renderAiChart;
window.createAiChart = createAiChart;

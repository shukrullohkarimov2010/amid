/**
 * Радар и круговые диаграммы: что делает фигуры видимыми и откуда берётся значение подсказки.
 *
 * Отдельный модуль без импортов: правила проверяются выполнением под Node, а не поиском по тексту.
 */

/**
 * Ряд радара: обводка, точки на осях и лёгкая заливка.
 *
 * Радар получал оформление столбцов — без обводки, точек и заливки: фигуры
 * рисовались, но видны были только сетка и подписи.
 */
export function radarDataset(dataset, c, surface) {
    return {
        label: dataset.title ?? dataset.label,
        data: dataset.data,
        borderColor: c.line,
        borderWidth: 2,
        backgroundColor: c.fill,
        fill: true,
        pointRadius: 3,
        pointHoverRadius: 5,
        pointHitRadius: 12,
        pointBackgroundColor: c.line,
        pointBorderColor: surface,
        pointBorderWidth: 1,
    };
}

/**
 * Значение под курсором. У круговой и кольцевой это само число, у радара и
 * полярной оно лежит в `r`, у столбцов и линий — в `y` (у горизонтальных в `x`).
 */
export function parsedValue(parsed, horizontal = false) {
    if (typeof parsed === 'number') return parsed;

    return parsed?.r ?? parsed?.[horizontal ? 'x' : 'y'];
}

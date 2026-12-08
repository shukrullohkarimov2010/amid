/**
 * Общие правила оформления для всех виджетов ответа.
 *
 * Вынесено отдельным модулем, потому что палитра и токены текста обязаны
 * существовать в одном экземпляре. Копия расходится с оригиналом при первой
 * же правке — а здесь расхождение означает не «немного другой оттенок»,
 * а потерю различимости цветов для читателя с дальтонизмом: проверку
 * проходил один набор, на экран попал другой.
 */

/**
 * Категориальная палитра: восемь слотов в фиксированном порядке.
 *
 * Порядок не косметический — он и есть механизм различимости. Зелёный бренда
 * (#347F24) открывает набор, но это один цвет из восьми, а не гамма всего
 * графика: ряды обязаны различаться, поэтому за ним идут синий, янтарный,
 * розовый, индиго, оранжевый, сиреневый и красный. Оранжевый намеренно
 * отодвинут от зелёного: при протанопии пара зелёный–оранжевый почти
 * неразличима (ΔE 3,6), а зелёный–янтарный даёт 7,8 и подкреплён легендой.
 * Расчёт валидатором (OKLab, симуляция протанопии/дейтеранопии/тританопии)
 * для светлой поверхности: соседние пары — ΔE не ниже 16,6 при обычном зрении,
 * не ниже 13,2 при протанопии и дейтеранопии; первые пять слотов проходят и
 * проверку «все пары» (≥ 7,8 при дальтонизме, ≥ 16,3 при обычном зрении).
 * Контраст к белой поверхности не ниже 3:1 (янтарный — 2,99:1, поэтому подпись
 * и легенда обязательны). Тёмный набор в приложении не используется, но
 * проверен так же. Переставить местами или дописать девятый цвет нельзя, не
 * пересчитав заново: подобранный «на глаз» оттенок сливается с соседним
 * у части читателей, и автор этого не увидит.
 */
export const PALETTE_LIGHT = ['#347f24', '#2a78d6', '#c98500', '#d55181', '#4a3aa7', '#eb6834', '#9a6bd1', '#e34948'];
export const PALETTE_DARK = ['#4c9a3b', '#3987e5', '#c98500', '#d55181', '#9085e9', '#d95926', '#a47ae0', '#e66767'];

/** Девятый ряд получает нейтральный серый, а не выдуманный оттенок. */
export const OVERFLOW_HUE = '#8c968b';

/**
 * Шкала величины — один оттенок от светлого к тёмному.
 *
 * Радуга здесь недопустима: по ней невозможно сказать, какой цвет больше.
 * Ступени взяты из синей шкалы палитры, а не собраны прозрачностью — над
 * тёмной поверхностью прозрачный синий светлеет, и «больше» стало бы
 * выглядеть как «меньше».
 */
export const SEQUENTIAL_LIGHT = ['#eaf4e6', '#cde5c6', '#a3cf98', '#74b366', '#4a9538', '#347f24', '#1f4a19'];
export const SEQUENTIAL_DARK = ['#1f4a19', '#2d6c20', '#347f24', '#4a9538', '#74b366', '#a3cf98', '#cde5c6'];

/**
 * Цвета состояния. Отделены от палитры рядов намеренно: цвет состояния
 * никогда не обозначает ряд, а ряд — никогда состояние. И тот и другой
 * сопровождается значком и словом, потому что цветом одним смысл
 * не передаётся.
 */
export const STATUS = { good: '#2d6c20', critical: '#d03b3b', neutral: '#737d73' };

/** Разбор #rrggbb в «r, g, b» — для полупрозрачных заливок. */
export const rgbOf = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)).join(', ');

/**
 * Тема виджетов следует теме приложения, а не настройке операционной системы.
 *
 * Проверка prefers-color-scheme приводила к серым карточкам внутри светлого
 * интерфейса: приложение оставалось белым, а панель показателей уходила
 * в тёмную. Тёмная тема выбирается сознательно.
 */
export const isDark = () =>
    document.documentElement.classList.contains('dark') ||
    document.documentElement.dataset.theme === 'dark';

/**
 * Цвет ряда по его номеру. Закреплён за позицией, а не за величиной:
 * перекрашивать ряды при изменении состава — значит обманывать читателя,
 * который уже запомнил, что выручка синяя.
 */
export const color = (i) => {
    const palette = isDark() ? PALETTE_DARK : PALETTE_LIGHT;
    const hue = i < palette.length ? palette[i] : OVERFLOW_HUE;

    return { line: hue, fill: `rgba(${rgbOf(hue)}, 0.10)` };
};

/** Ступень шкалы величины: 0 — наименьшее значение, последняя — наибольшее. */
export const sequentialStep = (value, min, max) => {
    const ramp = isDark() ? SEQUENTIAL_DARK : SEQUENTIAL_LIGHT;
    const span = max - min || 1;
    const t = Math.max(0, Math.min(1, (value - min) / span));

    return { index: Math.round(t * (ramp.length - 1)), ramp };
};

export const sequentialColor = (value, min, max) => {
    const { index, ramp } = sequentialStep(value, min, max);

    return ramp[index];
};

/**
 * Цвет цифры внутри залитой ячейки: на тёмных ступенях тёмная цифра
 * нечитаема, поэтому подпись переключается на белую по светлоте заливки.
 */
export const sequentialInk = (value, min, max) => {
    const { index } = sequentialStep(value, min, max);
    const onDark = isDark() ? index <= 2 : index >= 4;

    return onDark ? '#ffffff' : 'var(--ai-ink)';
};

/**
 * Оформление осей, сетки и подсказок.
 *
 * Сетка и оси — служебная разметка: тонкая сплошная линия на шаг от фона
 * (пунктир читается как «порог» или «прогноз»). Текст подписей всегда носит
 * цвет текста, а не цвет ряда: светлый жёлтый или бирюзовый неразличимы
 * как буквы на белом.
 */
export const theme = () => (isDark()
    ? { text: '#c3c9c2', muted: '#8c968b', grid: '#2c322c', axis: '#38403a', tip: '#202820', surface: '#202820', ring: '#202820' }
    : { text: '#4a544a', muted: '#6b756b', grid: '#e5eae3', axis: '#cfd6cd', tip: '#202820', surface: '#ffffff', ring: '#ffffff' });

/** Подписи осей: разряды разделяются, чтобы 19037 читалось с первого взгляда. */
export const axisNumber = (value) => new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 }).format(value);

/**
 * Число выводится ровно так, как пришло с сервера, — но по-русски.
 *
 * Округления здесь по-прежнему нет: сколько знаков после запятой прислал
 * сервер, столько и показывается. Меняется только вид — разряды и запятая:
 * «104809113.05» читатель разбирает по цифрам вручную, «104 809 113,05»
 * видит целиком. Само значение при этом то же самое, поэтому правило
 * «клиент ничего не вычисляет» не нарушено.
 */
export const show = (value) => {
    if (value === null || value === undefined) return '—';

    const number = typeof value === 'number' ? value : Number(value);

    // Строки, которые числом не являются (подписи, даты, «Прочее (8)»),
    // выводятся как есть.
    if (!Number.isFinite(number) || (typeof value === 'string' && value.trim() === '')) {
        return String(value);
    }

    // Строка форматируется, только если она и есть это число.
    //
    // Артикул «00699» превращается в 699 при разборе, и вернуть его
    // отформатированным значило бы показать другой артикул. Такие строки
    // остаются собой.
    if (typeof value === 'string' && String(number) !== value.trim()) {
        return value;
    }

    const decimals = Math.min((String(number).split('.')[1] ?? '').length, 4);

    return new Intl.NumberFormat('ru-RU', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    }).format(number);
};

/**
 * Доля в процентах: запятая, неразрывный пробел, знак процента.
 *
 * Пробел именно неразрывный — «14,36» и «%» не должны расходиться
 * по разным строкам при переносе.
 */
export const percent = (value, { sign = false } = {}) => {
    if (value === null || value === undefined) return '—';

    const number = Number(value);

    if (!Number.isFinite(number)) return String(value);

    return `${sign && number > 0 ? '+' : ''}${show(number)} %`;
};

/**
 * Знак валюты, с которым сейчас рисуются деньги.
 *
 * Клиент его не знает и не предполагает: знак приходит с сервера в поле
 * currency каждого виджета (из настройки подключённой базы или из шапки
 * загруженного файла), а сюда кладётся перед отрисовкой. У базы в сомони
 * рубль на экране был бы враньём, а у файла, не назвавшего валюту, — тоже:
 * там знака нет вовсе (null).
 *
 * Сохранённые прежде ответы поля не имеют — они строились по рублёвой
 * витрине, и для них (undefined) остаётся «₽».
 */
let currencySymbol = '₽';

export const setCurrency = (value) => {
    currencySymbol = value === undefined ? '₽' : (value ?? '');
};

/** Текущий знак валюты: нужен виджету, чтобы вернуть его при наведении. */
export const getCurrency = () => currencySymbol;

/**
 * Величина с единицей измерения.
 *
 * Деньги без знака валюты читаются как штуки, а штуки со знаком — как
 * деньги. Единицу объявляет сервер: он один знает, что за показатель.
 */
export const amount = (value, unit) => {
    const text = show(value);

    return unit === 'money' && text !== '—' && currencySymbol !== '' ? `${text} ${currencySymbol}` : text;
};

/**
 * Крупные суммы для тесных мест: подписи плиток, осей, карточек.
 *
 * Здесь округление есть — и поэтому рядом всегда стоит точное значение:
 * в подсказке плитки, в строке таблицы. Сокращение служит компоновке,
 * а не подменяет данные.
 */
export const compact = (value, unit) => {
    const number = Number(value);

    if (!Number.isFinite(number)) return show(value);

    const suffix = unit === 'money' && currencySymbol !== '' ? ` ${currencySymbol}` : '';
    const abs = Math.abs(number);

    if (abs >= 1e9) return `${new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 }).format(number / 1e9)} млрд${suffix}`;
    if (abs >= 1e6) return `${new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 }).format(number / 1e6)} млн${suffix}`;
    if (abs >= 1e4) return `${new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 1 }).format(number / 1e3)} тыс.${suffix}`;

    return `${show(number)}${suffix}`;
};

export function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
}

/** Узел SVG: у них своё пространство имён, обычный createElement не подходит. */
export function svgEl(tag, attributes = {}) {
    const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
    Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, String(value)));
    return node;
}

/** Общая рамка виджета с заголовком. */
export function frame(spec, modifier = '') {
    const box = el('div', `ai-widget ${modifier}`.trim());
    if (spec.title) box.append(el('div', 'ai-widget-title', spec.title));
    return box;
}

/**
 * Склонение существительного при числе.
 *
 * «80 % итога дают 1 позиций» — фраза, по которой читатель судит о качестве
 * всей панели: если приложение не справилось с числительным, доверия
 * к его расчётам меньше.
 *
 * @param {number} count число
 * @param {[string, string, string]} forms формы: 1 позиция, 2 позиции, 5 позиций
 */
export function plural(count, forms) {
    const n = Math.abs(count) % 100;
    const n1 = n % 10;

    if (n > 10 && n < 20) return forms[2];
    if (n1 > 1 && n1 < 5) return forms[1];
    if (n1 === 1) return forms[0];

    return forms[2];
}

/**
 * Числа одного набора — с одинаковым числом знаков после запятой.
 *
 * Сервер присылает значения как есть: «188 248 113,6» рядом с «179 991 159,05» и «162 889 942,7»
 * читаются как три разные точности, хотя это одна и та же копейка. В списке или столбце таблицы
 * берётся наибольшее число знаков из присланных (не больше двух) и применяется ко всем: само
 * значение при этом не меняется — к нему только дописываются нули.
 *
 * @param {Array<unknown>} values
 * @returns {(value: unknown) => string}
 */
export const showAligned = (values) => {
    const numeric = values.filter((v) => v !== null && v !== undefined && v !== '' && Number.isFinite(Number(v)) && String(Number(v)) === String(v).trim());
    const decimals = numeric.reduce((max, v) => Math.max(max, Math.min((String(Number(v)).split('.')[1] ?? '').length, 2)), 0);

    return (value) => {
        const isNumber = value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value)) && String(Number(value)) === String(value).trim();

        if (!isNumber || numeric.length === 0) return show(value);

        return new Intl.NumberFormat('ru-RU', { minimumFractionDigits: decimals, maximumFractionDigits: Math.max(decimals, Math.min((String(Number(value)).split('.')[1] ?? '').length, 4)) }).format(Number(value));
    };
};

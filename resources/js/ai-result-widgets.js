/**
 * Виджеты результата движка причин (`insight.result/1`, контракт C9).
 *
 * Серверная часть — InsightResultWidgets.php: описание приходит с числами движка, клиент их только форматирует.
 * Ни одно число здесь не считается; сумма ступеней моста и «не объяснено» тоже пришли с сервера.
 *
 * Класс находки, направление изменения и степень уверенности названы словами, а не одним цветом.
 */

import { amount, el, frame, percent, show, STATUS } from './ai-viz-core';
import { note } from './ai-insight-widgets';

const fmt = (value, unit) => (unit === 'percent' ? percent(value) : amount(value, unit));

const tone = (value) => (value === null || value === undefined || value === 0 ? 'flat' : value > 0 ? 'up' : 'down');

const signed = (value, unit) => `${value > 0 ? '+' : ''}${fmt(value, unit)}`;

/** Подпись с числом: «Период — 114 143 306,48 ₽». */
function line(label, value) {
    const row = el('div', 'ai-fact-row');
    row.append(el('span', 'ai-fact-label', label), el('span', 'ai-fact-value', value));

    return row;
}

/* ------------------------------------------------------------------ */
/* Мост вкладов                                                         */
/* ------------------------------------------------------------------ */

const STEP_STATUS_WORDS = { new_store: 'открыт в периоде' };

/** База → вклады → период. Ступени — изменения со знаком; под ними сверка с изменением итога. */
function bridgeWaterfall(spec) {
    const box = frame(spec, 'ai-widget-bridge');
    box.append(line(spec.start.label, amount(spec.start.value, spec.unit)));

    const rows = [
        ...(spec.steps ?? []),
        ...(spec.rest ? [{ label: spec.rest.label, value: spec.rest.value, rest: true }] : []),
        ...(spec.unexplained ? [{ label: spec.unexplained.label, value: spec.unexplained.value, unexplained: true }] : []),
    ];
    const reach = Math.max(...rows.map((step) => Math.abs(step.value)), 0) || 1;

    rows.forEach((step) => {
        const direction = tone(step.value);
        const row = el('div', `ai-diverge-row is-wide${step.rest ? ' is-rest' : ''}${step.unexplained ? ' is-unexplained' : ''}`);
        const label = el('span', 'ai-diverge-label', step.label);

        if (step.status && STEP_STATUS_WORDS[step.status]) {
            label.append(el('span', 'ai-step-status', ` (${STEP_STATUS_WORDS[step.status]})`));
        }

        label.title = step.label;
        row.append(label);

        const track = el('div', 'ai-diverge-track');
        const bar = el('div', `ai-diverge-bar ${direction}`);
        bar.style.width = `${(Math.abs(step.value) / reach) * 50}%`;
        bar.style.background = direction === 'down' ? STATUS.critical : STATUS.good;
        bar.style[direction === 'down' ? 'right' : 'left'] = '50%';
        track.append(bar);

        const chip = el('span', `ai-growth-chip ${direction}`, `${direction === 'down' ? '↓' : '↑'} ${signed(step.value, spec.unit)}`);
        chip.title = step.share_percent === null || step.share_percent === undefined ? amount(step.value, spec.unit) : `${amount(step.value, spec.unit)} · ${percent(step.share_percent)} изменения итога`;
        row.append(track, chip);
        box.append(row);
    });

    box.append(line(spec.end.label, amount(spec.end.value, spec.unit)));

    const net = el('div', 'ai-waterfall-net');
    net.append(
        el('span', null, 'Изменение итога'),
        el('span', `ai-growth-chip ${tone(spec.check.delta)}`, `${tone(spec.check.delta) === 'down' ? '↓' : '↑'} ${signed(spec.check.delta, spec.unit)}`),
    );
    box.append(net);

    note(box, spec.check.ok
        ? `Сумма ступеней ${signed(spec.check.sum_of_steps, spec.unit)} сходится с изменением итога (допуск ${show(spec.check.tolerance)}).`
        : `Ступени дают ${signed(spec.check.sum_of_steps, spec.unit)}, изменение итога — ${signed(spec.check.delta, spec.unit)}: не объяснено ${signed(spec.check.diff, spec.unit)}, это разница, которую разбор не отнёс ни к одной ступени.`);

    if (spec.groups_total && spec.rest) {
        note(box, `Показаны крупнейшие по вкладу; остальные ${spec.rest.groups} из ${spec.groups_total} сложены в одну строку, а не отброшены.`);
    }

    return box;
}

/* ------------------------------------------------------------------ */
/* Находка                                                              */
/* ------------------------------------------------------------------ */

const CLASS_HINTS = {
    fact: 'проверено данными, сверка сошлась',
    hypothesis: 'вероятное объяснение, данными не доказано',
    unverifiable: 'по этим данным не проверить',
};

function significanceText(significance) {
    if (!significance) return null;

    const parts = [];

    if (significance.t !== undefined) {
        parts.push(`критерий t = ${show(significance.t)}${significance.critical_t !== undefined ? `, порог ${show(significance.critical_t)}` : ''}`);
    }

    if (significance.peer_z !== undefined) {
        parts.push(`отличие от остальных групп z = ${show(significance.peer_z)}`);
    }

    return parts.length ? `Значимость: ${parts.join('; ')}.` : null;
}

function evidenceList(evidence, unit) {
    const list = el('ul', 'ai-evidence-list');

    evidence.forEach((item) => {
        const text = [
            item.label,
            item.value === null || item.value === undefined ? null : signed(item.value, unit),
            item.rows ? `строк: ${show(item.rows)}` : null,
            item.query_id ? `запрос ${item.query_id}` : null,
        ].filter(Boolean).join(' · ');
        list.append(el('li', null, text));
    });

    return list;
}

/** Находка: класс словами, числа, значимость, из чего сложилась и как посчитана. */
function findingCard(spec) {
    const box = frame({ title: null }, `ai-widget-finding is-${spec.class}`);
    const head = el('div', 'ai-finding-head');
    head.append(el('span', `ai-finding-class ${spec.class}`, spec.class_label), el('span', 'ai-finding-kind', spec.title));

    if (spec.confidence_label) {
        head.append(el('span', 'ai-finding-confidence', `уверенность: ${spec.confidence_label}`));
    }

    box.append(head);
    const hint = CLASS_HINTS[spec.class];

    if (hint) box.append(el('div', 'ai-finding-hint', hint));

    box.append(el('p', 'ai-finding-statement', spec.statement));

    if ((spec.numbers ?? []).length) {
        const facts = el('div', 'ai-fact-list');
        spec.numbers.forEach((n) => facts.append(line(n.label, n.unit === 'percent' ? percent(n.value, { sign: true }) : (n.key === 'delta' ? signed(n.value, n.unit) : fmt(n.value, n.unit)))));
        box.append(facts);
    }

    const significance = significanceText(spec.significance);

    if (significance) box.append(el('p', 'ai-finding-significance', significance));

    if ((spec.drivers ?? []).length) {
        box.append(el('div', 'ai-finding-subtitle', 'Что внутри'));
        const list = el('ul', 'ai-driver-list');

        spec.drivers.forEach((driver) => {
            const item = el('li', null);
            item.append(el('span', 'ai-driver-label', driver.label), ' ', el('span', 'ai-driver-value', driver.delta === null ? '—' : signed(driver.delta, spec.unit)));

            if (driver.items?.length) {
                const inner = el('ul', 'ai-driver-items');
                driver.items.forEach((child) => inner.append(el('li', null, `${child.label}: ${child.delta === null ? '—' : signed(child.delta, spec.unit)}`)));
                item.append(inner);
            }

            list.append(item);
        });

        box.append(list);

        if (spec.drivers_more > 0 || spec.rest) {
            note(box, `${spec.drivers_more > 0 ? `Ещё ${spec.drivers_more} в списке движка. ` : ''}${spec.rest ? `Остальные (${spec.rest.groups}): ${signed(spec.rest.delta, spec.unit)}.` : ''}`.trim());
        }
    }

    (spec.caveats ?? []).forEach((text) => box.append(el('p', 'ai-finding-caveat', `Вывод не подтверждён данными целиком: ${text}`)));

    const how = el('details', 'ai-finding-how');
    how.append(el('summary', null, 'Как получено'));

    const period = spec.how_computed?.period;
    const basis = spec.how_computed?.basis;

    if (period) how.append(line('Период', `${period.start} — ${period.end}`));
    if (basis) how.append(line('База', `${basis.start} — ${basis.end}`));
    if ((spec.evidence ?? []).length) how.append(evidenceList(spec.evidence, spec.unit));
    if ((spec.how_computed?.query_ids ?? []).length) how.append(el('p', 'ai-finding-queries', `Запросы: ${spec.how_computed.query_ids.join(', ')}`));
    box.append(how);

    return box;
}

/* ------------------------------------------------------------------ */
/* Рекомендация                                                         */
/* ------------------------------------------------------------------ */

/** Рекомендация со всеми семью полями: что делать, на чём основана, чего ждать, как проверить. */
function recommendationCard(spec) {
    const box = frame({ title: null }, 'ai-widget-recommendation');
    const head = el('div', 'ai-finding-head');
    head.append(el('span', 'ai-finding-class recommendation', spec.title));

    if (spec.confidence_label) head.append(el('span', 'ai-finding-confidence', `уверенность: ${spec.confidence_label}`));

    box.append(head, el('p', 'ai-finding-statement', spec.action));
    box.append(el('div', 'ai-finding-subtitle', `Основание — находка ${spec.finding_id}${spec.finding_class_label ? ` (${spec.finding_class_label.toLowerCase()})` : ''}`));
    box.append(evidenceList(spec.evidence, spec.unit));

    box.append(el('div', 'ai-finding-subtitle', 'Ожидаемый эффект'));

    if (spec.effect && spec.effect.low !== null && spec.effect.high !== null) {
        box.append(el('p', 'ai-finding-statement', `от ${amount(spec.effect.low, spec.unit)} до ${amount(spec.effect.high, spec.unit)}`));
        box.append(el('p', 'ai-finding-hint', spec.effect.formula));

        if (spec.effect.assumptions?.length) {
            const list = el('ul', 'ai-driver-items');
            spec.effect.assumptions.forEach((text) => list.append(el('li', null, text)));
            box.append(el('div', 'ai-finding-hint', 'Допущения:'), list);
        }
    } else {
        box.append(el('p', 'ai-finding-hint', 'Числа эффекта нет: данных для честной оценки недостаточно.'));
    }

    box.append(el('div', 'ai-finding-subtitle', 'Как проверить'));
    box.append(el('p', 'ai-finding-hint', `Показатель «${spec.how_to_verify.metric_label}»${spec.how_to_verify.within_days ? ` в течение ${show(spec.how_to_verify.within_days)} дн.` : ''}`));

    return box;
}

export const RESULT_WIDGETS = {
    'bridge-waterfall': bridgeWaterfall,
    'finding-card': findingCard,
    'recommendation-card': recommendationCard,
};

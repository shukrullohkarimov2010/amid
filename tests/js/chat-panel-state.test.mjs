import assert from 'node:assert/strict';
import { test } from 'node:test';
import { panelAfterAnswer } from '../../resources/js/chat-panel-state.js';

const answer = (overrides = {}) => ({ hasWidgets: false, widgetsReplaced: false, leavesStale: false, visible: true, skeletonShown: true, ...overrides });

test('an answer with widgets puts them in the column, skeleton or not', () => {
    assert.equal(panelAfterAnswer(answer({ hasWidgets: true })), 'show');
    assert.equal(panelAfterAnswer(answer({ hasWidgets: true, skeletonShown: false })), 'show');
});

/**
 * Каждый вид ответа без показателей: скелет, поднятый на время ответа, снимается сразу, а не остаётся рядом с текстом.
 * Различаются они только тем, трогает ли ответ прежние виджеты.
 */
test('every kind of answer without widgets takes the skeleton down', () => {
    const kinds = {
        'уточнение': { leavesStale: false },
        'отказ': { leavesStale: false },
        'данных за период нет': { leavesStale: true },
        'прогноз не строится': { leavesStale: true },
        'предложение показать доступный период': { leavesStale: false },
        'магазина нет в данных': { leavesStale: true },
    };

    for (const [kind, props] of Object.entries(kinds)) {
        const action = panelAfterAnswer(answer(props));

        assert.notEqual(action, 'show', kind);
        assert.notEqual(action, 'keep', `${kind}: скелет не должен остаться`);
        assert.ok(['drop-skeleton', 'clear-stale'].includes(action), kind);
    }
});

test('an answer that does not concern the panel leaves the previous widgets alone', () => {
    // Колонка занята показателями прежнего ответа (скелета нет), а новый ответ — уточнение: прежнее остаётся как есть.
    assert.equal(panelAfterAnswer(answer({ skeletonShown: false })), 'keep');
});

test('a data answer without widgets clears the column of a previous answer', () => {
    assert.equal(panelAfterAnswer(answer({ leavesStale: true, skeletonShown: false })), 'clear-stale');
});

test('a command that removed the widgets empties the column', () => {
    assert.equal(panelAfterAnswer(answer({ widgetsReplaced: true, skeletonShown: false })), 'clear-replaced');
});

test('a column that is not on the screen is never touched', () => {
    for (const props of [{}, { hasWidgets: true }, { leavesStale: true }, { widgetsReplaced: true }]) {
        assert.equal(panelAfterAnswer(answer({ ...props, visible: false })), 'keep');
    }
});

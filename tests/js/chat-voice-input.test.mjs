import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createVoiceInput, joinDictation, transcriptOf } from '../../resources/js/chat-voice-input.js';

/** Поле и кнопка без браузера: ровно то, чем пользуется модуль. */
function fakeElements(value = '') {
    const listeners = {};
    const input = {
        value,
        maxLength: 4000,
        placeholder: 'Спросите о данных компании…',
        focusCalls: 0,
        inputEvents: 0,
        addEventListener: (name, handler) => { (listeners[`input:${name}`] ??= []).push(handler); },
        dispatchEvent: (event) => { input.inputEvents += 1; (listeners[`input:${event.type}`] ?? []).forEach((handler) => handler(event)); },
        focus: () => { input.focusCalls += 1; },
        setSelectionRange: () => {},
        press: (key) => {
            const event = { key, prevented: false, preventDefault() { this.prevented = true; } };
            (listeners['input:keydown'] ?? []).forEach((handler) => handler(event));

            return event;
        },
        type: (text) => { input.value = text; input.dispatchEvent(new Event('input')); },
    };
    const attributes = {};
    const classes = new Set();
    const button = {
        hidden: true,
        disabled: false,
        title: '',
        classList: { toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)), contains: (name) => classes.has(name) },
        setAttribute: (name, value) => { attributes[name] = value; },
        attributes,
        addEventListener: (name, handler) => { (listeners[`button:${name}`] ??= []).push(handler); },
        click: () => (listeners['button:click'] ?? []).forEach((handler) => handler()),
    };

    return { input, button };
}

/** Распознавание, которым управляет тест: говорит и заканчивает по команде. */
function fakeRecognition() {
    const made = [];

    class Recognition {
        constructor() { made.push(this); this.started = false; this.aborted = false; }
        start() { this.started = true; }
        stop() { this.stopped = true; this.onend?.(); }
        abort() { this.aborted = true; this.onend?.(); }
        say(parts) { this.onresult({ results: parts.map((transcript) => [{ transcript }]) }); }
        // Браузер сообщает об ошибке и сразу заканчивает распознавание.
        fail(error) { this.onerror({ error }); this.onend(); }
    }

    return { Recognition, made };
}

const make = (overrides = {}, value = '') => {
    const { input, button } = fakeElements(value);
    const { Recognition, made } = fakeRecognition();
    const errors = [];
    const voice = createVoiceInput({ input, button, recognitionClass: Recognition, onError: (message) => errors.push(message), ...overrides });

    return { input, button, voice, made, errors };
};

test('the button is hidden where the browser cannot recognise speech', () => {
    const { input, button } = fakeElements();
    const voice = createVoiceInput({ input, button, recognitionClass: null });

    assert.equal(voice.supported, false);
    assert.equal(button.hidden, true);
});

test('the button is shown where speech recognition exists', () => {
    const { button, voice } = make();

    assert.equal(voice.supported, true);
    assert.equal(button.hidden, false);
});

test('dictation writes into the field as the user speaks and keeps the text after stopping', () => {
    const { input, button, made } = make();

    button.click();
    assert.equal(made[0].started, true);
    assert.equal(made[0].lang, 'ru-RU');
    assert.equal(button.classList.contains('is-listening'), true);
    assert.equal(button.attributes['aria-pressed'], 'true');
    assert.equal(input.placeholder, 'Слушаю… говорите');

    made[0].say(['магазин 11']);
    assert.equal(input.value, 'Магазин 11');
    made[0].say(['магазин 11', ' на какую сумму товары']);
    assert.equal(input.value, 'Магазин 11 на какую сумму товары');

    button.click();
    assert.equal(button.classList.contains('is-listening'), false);
    assert.equal(button.attributes['aria-pressed'], 'false');
    assert.equal(input.placeholder, 'Спросите о данных компании…');
    assert.equal(input.value, 'Магазин 11 на какую сумму товары');
    assert.equal(input.focusCalls, 1);
});

test('what is already in the field stays in front of the dictated text', () => {
    const { input, button, made } = make({}, 'выручка за ноябрь');

    button.click();
    made[0].say(['по магазину 11']);

    assert.equal(input.value, 'выручка за ноябрь по магазину 11');
});

test('every change reaches the page as an input event so the field resizes', () => {
    const { input, button, made } = make();

    button.click();
    made[0].say(['привет']);

    assert.equal(input.inputEvents, 1);
});

test('typing by hand during dictation ends the dictation instead of being overwritten', () => {
    const { input, button, made, voice } = make();

    button.click();
    made[0].say(['привет']);
    input.type('Привет, как дела');

    assert.equal(made[0].stopped, true);
    assert.equal(voice.listening(), false);
    assert.equal(input.value, 'Привет, как дела');
});

test('Esc stops the dictation and keeps the text', () => {
    const { input, button, made, voice } = make();

    button.click();
    made[0].say(['тест']);
    const event = input.press('Escape');

    assert.equal(event.prevented, true);
    assert.equal(voice.listening(), false);
    assert.equal(input.value, 'Тест');
});

test('cancelling forgets a late result instead of writing it into a cleared field', () => {
    const { input, button, made, voice } = make();

    button.click();
    made[0].say(['сколько продали']);
    input.value = '';
    voice.cancel();
    made[0].say(['сколько продали', 'за ноябрь']);

    assert.equal(made[0].aborted, true);
    assert.equal(input.value, '');
    assert.equal(voice.listening(), false);
});

test('a disabled button cancels the dictation and cannot start a new one', () => {
    const { button, made, voice } = make();

    button.click();
    voice.setDisabled(true);
    assert.equal(voice.listening(), false);

    button.click();
    assert.equal(made.length, 1);

    voice.setDisabled(false);
    button.click();
    assert.equal(made.length, 2);
});

test('the text never grows past the limit of the field', () => {
    const { input, button, made } = make();
    input.maxLength = 10;

    button.click();
    made[0].say(['очень длинная фраза для поля']);

    assert.equal(input.value.length, 10);
});

test('a recognition error is explained in words and an own abort is not an error', () => {
    const { button, made, errors } = make();

    button.click();
    made[0].fail('not-allowed');
    assert.match(errors[0], /Доступ к микрофону запрещён/);

    button.click();
    made[1].fail('no-speech');
    assert.match(errors[1], /Речи не слышно/);

    button.click();
    made[2].fail('something-new');
    assert.match(errors[2], /Не удалось распознать речь/);

    button.click();
    made[3].fail('aborted');
    assert.equal(errors.length, 3);
});

test('the browser ending the recognition on its own returns the button to rest', () => {
    const { button, made, voice } = make();

    button.click();
    made[0].onend();

    assert.equal(voice.listening(), false);
    assert.equal(button.classList.contains('is-listening'), false);
});

test('without a secure connection the dictation does not start and says why', () => {
    const { button, made, errors } = make({ isSecureContext: false });

    button.click();

    assert.equal(made.length, 0);
    assert.match(errors[0], /https/);
});

test('a start failure is reported and leaves the button at rest', () => {
    class Broken { start() { throw new Error('already started'); } }
    const { input, button } = fakeElements();
    const errors = [];
    const voice = createVoiceInput({ input, button, recognitionClass: Broken, onError: (message) => errors.push(message) });

    button.click();

    assert.equal(voice.listening(), false);
    assert.match(errors[0], /Не удалось распознать речь/);
});

test('dictated words join the existing text with one space and a capital at the start of a sentence', () => {
    assert.equal(joinDictation('', ' привет  мир '), 'Привет мир');
    assert.equal(joinDictation('Выручка', 'за ноябрь'), 'Выручка за ноябрь');
    assert.equal(joinDictation('Выручка ', 'за ноябрь'), 'Выручка за ноябрь');
    assert.equal(joinDictation('Сколько продали? ', 'а за июнь'), 'Сколько продали? А за июнь');
    assert.equal(joinDictation('Выручка', '   '), 'Выручка');
});

test('final and interim pieces of the recognition make one text', () => {
    assert.equal(transcriptOf([[{ transcript: 'магазин' }], [{ transcript: 'одиннадцать' }]]), 'магазин одиннадцать');
    assert.equal(transcriptOf([[]]), '');
});

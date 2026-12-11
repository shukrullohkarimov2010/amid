/**
 * Голосовой ввод в поле чата: кнопка-микрофон, как в привычных чатах.
 *
 * Нажатие начинает диктовку: сказанное появляется в поле по ходу речи, повторное нажатие (или Esc) останавливает её,
 * и текст остаётся в поле — его можно поправить и отправить обычным путём. Распознаёт сам браузер (Web Speech API),
 * поэтому там, где его нет, кнопка не показывается вовсе, а не торчит нерабочей.
 *
 * Модуль не знает страницы чата: поле, кнопка и показ ошибки передаются ему снаружи — так он проверяется без браузера.
 */
const ERROR_MESSAGES = {
    'not-allowed': 'Доступ к микрофону запрещён. Разрешите его для этого сайта в настройках браузера.',
    'service-not-allowed': 'Доступ к микрофону запрещён. Разрешите его для этого сайта в настройках браузера.',
    'audio-capture': 'Микрофон не найден. Подключите его и попробуйте ещё раз.',
    'no-speech': 'Речи не слышно. Проверьте микрофон и скажите ещё раз.',
    network: 'Распознавание речи недоступно: браузер не достучался до своего сервиса распознавания.',
    'language-not-supported': 'Русский язык для голосового ввода в этом браузере недоступен.',
};
const GENERIC_ERROR = 'Не удалось распознать речь. Попробуйте ещё раз или наберите вопрос текстом.';
const INSECURE_CONTEXT_ERROR = 'Голосовой ввод работает только на защищённом соединении (https).';
const LISTENING_PLACEHOLDER = 'Слушаю… говорите';

/**
 * Класс распознавания речи, если браузер его даёт.
 */
export function speechRecognitionOf(scope = globalThis) {
    return scope.SpeechRecognition || scope.webkitSpeechRecognition || null;
}

/**
 * Сказанное присоединяется к тексту в поле через пробел; с начала фразы оно пишется с заглавной.
 */
export function joinDictation(base, spoken) {
    const words = spoken.replace(/\s+/g, ' ').trim();

    if (words === '') {
        return base;
    }

    const startsSentence = base.trim() === '' || /[.!?…]\s*$/.test(base);
    const text = startsSentence ? words.charAt(0).toUpperCase() + words.slice(1) : words;

    return base === '' || /\s$/.test(base) ? base + text : `${base} ${text}`;
}

/**
 * Окончательные и промежуточные куски распознавания одним текстом: то, что браузер ещё может исправить, тоже видно сразу.
 */
export function transcriptOf(results) {
    const parts = [];

    for (let index = 0; index < results.length; index += 1) {
        const alternative = results[index][0];

        if (alternative && alternative.transcript) {
            parts.push(alternative.transcript);
        }
    }

    return parts.join(' ');
}

export function createVoiceInput({
    input,
    button,
    onError = () => {},
    onStart = () => {},
    language = 'ru-RU',
    recognitionClass = speechRecognitionOf(),
    isSecureContext = globalThis.isSecureContext !== false,
}) {
    if (!recognitionClass) {
        button.hidden = true;

        return { supported: false, listening: () => false, toggle() {}, start() {}, stop() {}, cancel() {}, setDisabled() {} };
    }

    button.hidden = false;

    const idlePlaceholder = input.placeholder;
    let active = null;
    let base = '';
    let writing = false;

    const render = () => {
        const listening = active !== null;

        button.classList.toggle('is-listening', listening);
        button.setAttribute('aria-pressed', listening ? 'true' : 'false');
        button.setAttribute('aria-label', listening ? 'Остановить голосовой ввод' : 'Голосовой ввод');
        button.title = listening ? 'Остановить запись (Esc)' : 'Голосовой ввод';
        input.placeholder = listening ? LISTENING_PLACEHOLDER : idlePlaceholder;
    };

    const write = (text) => {
        const limit = input.maxLength > 0 ? input.maxLength : Infinity;

        writing = true;
        input.value = text.slice(0, limit);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        writing = false;
    };

    const finish = (recognition) => {
        if (active !== recognition) {
            return;
        }

        active = null;
        render();
        input.focus?.();
        input.setSelectionRange?.(input.value.length, input.value.length);
    };

    const start = () => {
        if (active !== null || button.disabled) {
            return;
        }

        if (!isSecureContext) {
            onError(INSECURE_CONTEXT_ERROR);

            return;
        }

        const recognition = new recognitionClass();
        recognition.lang = language;
        recognition.continuous = true;
        recognition.interimResults = true;
        recognition.maxAlternatives = 1;

        recognition.onresult = (event) => {
            if (active === recognition) {
                write(joinDictation(base, transcriptOf(event.results)));
            }
        };
        recognition.onerror = (event) => {
            // «aborted» — это наша же отмена, а не сбой.
            if (active === recognition && event.error !== 'aborted') {
                onError(ERROR_MESSAGES[event.error] ?? GENERIC_ERROR);
            }
        };
        recognition.onend = () => finish(recognition);

        base = input.value;
        active = recognition;
        onStart();

        try {
            recognition.start();
        } catch {
            active = null;
            onError(GENERIC_ERROR);
        }

        render();
    };

    // Останов дорабатывает уже услышанное; отмена забывает его: после отправки вопроса поле очищено, и запоздавший
    // результат не должен вписать старую фразу заново.
    const stop = () => active?.stop();
    const cancel = () => {
        const recognition = active;

        active = null;
        render();
        recognition?.abort?.();
    };

    const toggle = () => (active === null ? start() : stop());

    button.addEventListener('click', toggle);

    // Набор руками во время диктовки — это уже не диктовка: иначе следующий кусок распознавания затёр бы правку.
    input.addEventListener('input', () => {
        if (!writing && active !== null) {
            stop();
        }
    });
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && active !== null) {
            event.preventDefault();
            stop();
        }
    });

    render();

    return {
        supported: true,
        listening: () => active !== null,
        toggle,
        start,
        stop,
        cancel,
        setDisabled(disabled) {
            button.disabled = disabled;

            if (disabled) {
                cancel();
            }
        },
    };
}

// Страница чата берёт функцию отсюда: её скрипт написан прямо в разметке и модулем не подключается.
if (typeof window !== 'undefined') {
    window.createChatVoiceInput = createVoiceInput;
}

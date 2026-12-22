/**
 * Открыта ли экранная клавиатура: окно стало заметно ниже, пока фокус в поле ввода.
 * На это время нижнее меню телефона прячется (app.css, [data-keyboard]), уступая место переписке.
 * Одного фокуса мало: «Новый чат» ставит курсор в поле и без клавиатуры.
 */
const root = document.documentElement;
let width = window.innerWidth;
let tallest = window.innerHeight;

function update() {
    if (window.innerWidth !== width) {
        // Поворот экрана: прежняя высота больше не мерка.
        width = window.innerWidth;
        tallest = window.innerHeight;
    }
    tallest = Math.max(tallest, window.innerHeight);

    const typing = document.activeElement?.matches('textarea, input:not([type="checkbox"]):not([type="radio"])') ?? false;
    root.toggleAttribute('data-keyboard', typing && tallest - window.innerHeight > 150);
}

window.addEventListener('resize', update);
document.addEventListener('focusin', update);
document.addEventListener('focusout', () => root.removeAttribute('data-keyboard'));

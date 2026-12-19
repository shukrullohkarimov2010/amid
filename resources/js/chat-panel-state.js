/**
 * Колонка показателей рядом с чатом: что с ней делать, когда ответ получен.
 *
 * Пока идёт ответ, пустая колонка занята заготовкой-скелетоном («сейчас появятся показатели»). Скелет честен только пока
 * ответ в пути и мог бы принести виджеты: у ответа без них (уточнение, отказ, «данных нет», прогноз, предложение показать
 * доступный период) его обязаны снять в тот же момент, когда показан текст, а не позже — иначе серые карточки остаются на
 * экране рядом с готовым ответом, пока не закончится всё, что идёт за ним (обновление списка бесед и прочее).
 *
 * Решение — чистая функция от свойств ответа, без обращения к странице: так его можно проверить без браузера.
 */

/**
 * @param {{hasWidgets: boolean, widgetsReplaced: boolean, leavesStale: boolean, visible: boolean, skeletonShown: boolean}} answer
 * @returns {'show'|'clear-replaced'|'clear-stale'|'drop-skeleton'|'keep'}
 *   show — в колонку встают виджеты ответа (они заменяют и скелет);
 *   clear-replaced — команда «убери…» оставила колонку пустой;
 *   clear-stale — ответ по данным без показателей: прежние виджеты относились бы к другому вопросу;
 *   drop-skeleton — виджетов нет, а в колонке стоит скелет: она возвращается в пустое состояние;
 *   keep — колонку не трогать (её не видно, либо в ней прежний ответ, которому этот не мешает).
 */
export function panelAfterAnswer({ hasWidgets, widgetsReplaced, leavesStale, visible, skeletonShown }) {
    if (!visible) return 'keep';
    if (hasWidgets) return 'show';
    if (widgetsReplaced) return 'clear-replaced';
    if (leavesStale) return 'clear-stale';

    return skeletonShown ? 'drop-skeleton' : 'keep';
}

// Страница чата берёт функцию отсюда: её скрипт написан прямо в разметке и модулем не подключается.
if (typeof window !== 'undefined') {
    window.chatPanelAfterAnswer = panelAfterAnswer;
}

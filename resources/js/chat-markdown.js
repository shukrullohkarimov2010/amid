/**
 * Разметка сообщений чата.
 *
 * Живёт отдельным файлом, потому что рисует её теперь не одна страница,
 * а две: сам чат и переданный другому пользователю диалог. Пока правило
 * было записано внутри чата, у второй страницы завелась бы своя копия —
 * и разошлась бы с первой при первой же правке. Ровно так в этом проекте
 * уже расходились обычный и потоковый пути ответа.
 */
// Метки спрятанных блоков — символы из области частного использования: набрать их
// в сообщении нельзя (они вычищаются ниже), поэтому текст вроде «@@BLOCK_0@@» или
// сама метка не подменяются чужим куском разметки.
const MARK_OPEN = '\uE000';
const MARK_CLOSE = '\uE001';

const escapeHtml = (value) => String(value)
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');

/**
 * Строчная разметка — общая для абзацев и для ячеек таблицы.
 *
 * Курсив разбирается после полужирного: одиночная звёздочка иначе
 * съела бы половину `**жирного**`. Подпись источника приложение
 * ставит именно курсивом, и без этого правила пользователь видел
 * в ответе голые звёздочки.
 */
const inlineMarkdown = (value) => value
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/\*(?!\s)([^*\n]+?)(?<!\s)\*/g, '<em>$1</em>')
    .replace(/`([^`]+)`/g, '<code>$1</code>')
    // Ссылка допускается только на свой дашборд (/dashboards/<число>): адрес из такого шаблона нельзя превратить в чужой.
    .replace(/\[([^\]\n]+)\]\((\/dashboards\/\d+)\)/g, '<a class="chat-link" href="$2" target="_blank" rel="noopener">$1</a>');

/** Строка таблицы: начинается с вертикальной черты и что-то в себе несёт. */
const isTableRow = (line) => typeof line === 'string' && /^\s*\|.*\S/.test(line);

/** Разделитель шапки: |---|:--:|, только чёрточки, двоеточия и черты. */
const isTableDivider = (line) => typeof line === 'string'
    && /^[\s|:-]+$/.test(line)
    && line.includes('-')
    && line.includes('|');

const tableCells = (line) => line.trim().replace(/^\|/, '').replace(/\|$/, '').split('|')
    .map((cell) => cell.trim());

/**
 * Таблицы Markdown.
 *
 * Ответы агента почти всегда табличные — правила модели прямо
 * требуют таблицу с шапкой, — а рендерер про них не знал, и
 * пользователь видел сырые пайпы вместо данных.
 */
function renderTables(text, stash) {
    const lines = text.split('\n');
    const result = [];

    for (let i = 0; i < lines.length; i++) {
        if (! isTableRow(lines[i]) || ! isTableDivider(lines[i + 1])) {
            result.push(lines[i]);
            continue;
        }

        const header = tableCells(lines[i]);
        const align = tableCells(lines[i + 1]).map((cell) => {
            if (cell.startsWith(':') && cell.endsWith(':')) return ' style="text-align:center"';

            return cell.endsWith(':') ? ' style="text-align:right"' : '';
        });

        const cell = (tag, value, index) => `<${tag}${align[index] ?? ''}>${inlineMarkdown(value)}</${tag}>`;

        const body = [];
        let j = i + 2;
        while (j < lines.length && isTableRow(lines[j])) {
            body.push(tableCells(lines[j]));
            j++;
        }

        const head = `<thead><tr>${header.map((value, index) => cell('th', value, index)).join('')}</tr></thead>`;
        const rows = body
            .map((row) => `<tr>${row.map((value, index) => cell('td', value, index)).join('')}</tr>`)
            .join('');

        // Таблица шире колонки чата прокручивается внутри себя:
        // иначе горизонтальную полосу получает вся страница.
        result.push(stash(`<div class="chat-table"><table>${head}<tbody>${rows}</tbody></table></div>`));
        i = j - 1;
    }

    return result.join('\n');
}

function renderMarkdown(value) {
    // Готовые куски HTML прячутся за метку и возвращаются в самом
    // конце: разбиение на абзацы и переносы строк иначе рвёт их
    // изнутри.
    const blocks = [];
    const stash = (block) => `${MARK_OPEN}${blocks.push(block) - 1}${MARK_CLOSE}`;

    let html = escapeHtml(String(value).replace(/[\uE000\uE001]/g, ''))
        .replace(/```([a-z0-9_-]+)?\n?([\s\S]*?)```/gi, (_, language, code) => (
            // Блок «receipt» — кассовая лента: пробелы в начале строк (выравнивание по ширине) остаются,
            // обычный код обрезается как прежде.
            language === 'sqlquery'
                ? stash(`<details class="chat-query"><summary>Показать SQL-запрос</summary><pre><code>${code.trim()}</code></pre></details>`)
                : language === 'receipt'
                ? stash(`<pre class="chat-receipt"><code>${code.replace(/^\n+|\s+$/g, '')}</code></pre>`)
                : stash(`<pre><code>${code.trim()}</code></pre>`)
        ));

    html = renderTables(html, stash)
        .replace(/^[ \t]*(?:-{3,}|\*{3,}|_{3,})[ \t]*$/gm, () => stash('<hr>'))
        // Блок всегда стоит отдельным абзацем: иначе таблица или
        // разделитель оказываются внутри <p>, браузер закрывает
        // абзац сам и вёрстка вокруг рассыпается.
        .replace(/[ \t]*(\uE000\d+\uE001)[ \t]*/g, '\n\n$1\n\n');

    html = inlineMarkdown(html)
        .replace(/^### (.+)$/gm, '<h3>$1</h3>')
        .replace(/^## (.+)$/gm, '<h2>$1</h2>')
        .replace(/^# (.+)$/gm, '<h1>$1</h1>')
        .replace(/^> (.+)$/gm, '<blockquote>$1</blockquote>')
        .replace(/^[-*] (.+)$/gm, '<li>$1</li>')
        .replace(/^(\d+)\. (.+)$/gm, '<li>$2</li>')
        .replace(/\n{2,}/g, '</p><p>')
        .replace(/\n/g, '<br>');

    html = html.replace(/(<li>.*?<\/li>)(?:<br>)?/gs, '$1');
    html = html.replace(/((?:<li>.*?<\/li>)+)/gs, '<ul>$1</ul>');
    html = `<p>${html}</p>`
        .replace(/<p>(<h[1-3]>)/g, '$1')
        .replace(/(<\/h[1-3]>)<\/p>/g, '$1')
        .replace(/<p>(<blockquote>)/g, '$1')
        .replace(/(<\/blockquote>)<\/p>/g, '$1')
        .replace(/<p>(<ul>)/g, '$1')
        .replace(/(<\/ul>)<\/p>/g, '$1');

    // Блочная разметка внутри абзаца — невалидный HTML: браузер
    // закрывает <p> сам и ломает вёрстку вокруг таблицы.
    html = html
        .replace(/<p>\s*(\uE000\d+\uE001)\s*<\/p>/g, '$1')
        .replace(/<br>\s*(\uE000\d+\uE001)/g, '$1')
        .replace(/(\uE000\d+\uE001)\s*<br>/g, '$1')
        .replace(/<p>\s*<\/p>/g, '');

    return html.replace(/\uE000(\d+)\uE001/g, (_, index) => blocks[Number(index)]);
}


// Точки входа для страниц. Экранирование отдаётся тоже: им пользуются
// и заголовки списка диалогов, и текст вопроса пользователя, который
// разметкой не рисуется вовсе.
window.renderChatMarkdown = renderMarkdown;
window.escapeChatHtml = escapeHtml;

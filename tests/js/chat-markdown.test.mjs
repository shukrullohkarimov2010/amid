import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFile } from 'node:fs/promises';

globalThis.window = {};
await import('../../resources/js/chat-markdown.js');

test('SQL stays collapsed and escaped in the chat and in shared conversations', () => {
    const html = window.renderChatMarkdown("Итог\n\n```sqlquery\nSELECT '<script>' FROM sales\n```");
    assert.match(html, /<details class="chat-query"><summary>Показать SQL-запрос<\/summary>/);
    assert.match(html, /&lt;script&gt;/);
    assert.doesNotMatch(html, /<script>|<p><details/);
    assert.equal(window.renderChatMarkdown('```php\nreturn 1;\n```'), '<pre><code>return 1;</code></pre>');
});

test('an older history response cannot replace the newer chat or keep its loading panel open', async () => {
    const view = await readFile(new URL('../../resources/views/chat.blade.php', import.meta.url), 'utf8');
    const source = view.slice(view.indexOf('let historyRequest ='), view.indexOf('const HISTORY_SECTIONS'));
    const history = new Function('apiFetch', 'renderHistoryList', 'setError', `
        let conversations = [];
        const conversationsEndpoint = '/chat/conversations';
        ${source}
        return { fetchConversations, current: () => conversations };
    `);
    const pending = [];
    const api = history(() => new Promise(resolve => pending.push(resolve)), () => {}, assert.fail);
    const older = api.fetchConversations();
    const newer = api.fetchConversations();
    pending[1]({ ok: true, data: { conversations: ['new'] } });
    await newer;
    pending[0]({ ok: true, data: { conversations: ['old'] } });
    await older;
    assert.deepEqual(api.current(), ['new']);
    const stream = view.slice(view.indexOf('async function sendStream('), view.indexOf('elements.form.addEventListener(\'submit\''));
    assert.doesNotMatch(stream, /await fetchConversations/);
    assert.match(stream, /finally\s*\{[^}]*setLoading\(false\)/);
});

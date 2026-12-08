// Браузерные сценарии чата (Chrome через CDP, без зависимостей: нужен Node 22+ и установленный Chrome).
// Сервер: php artisan serve на ТЕСТОВОЙ БД (sqlite/amid_ai_qa), НЕ на amid-ai. Переменные: QA_BASE, QA_EMAIL, QA_PASSWORD, CHROME_PATH.
// Порядок: php widget_fixtures.php -> php seed_conversations.php (под тем же окружением БД) -> node ux_tests.mjs 1366|375.
import fs from 'node:fs';
import { launch, newPage, login } from './cdp.mjs';

const B = process.env.QA_BASE ?? 'http://127.0.0.1:8077';
const W = +process.argv[2] || 1366;
const fx = JSON.parse(fs.readFileSync('fixtures.json', 'utf8'));
const r03 = fx.find((x) => x.id === 'R03').widgets;
const ids = JSON.parse(fs.readFileSync('conv_ids.json', 'utf8'));

const mockSrc = `
(() => {
  const realFetch = window.fetch.bind(window);
  const enc = new TextEncoder();
  window.__mode = null; window.__calls = [];
  const sse = (ev, obj) => enc.encode('event: ' + ev + '\\ndata: ' + JSON.stringify(obj) + '\\n\\n');
  const mk = (body, status = 200, headers = { 'Content-Type': 'text/event-stream' }) => new Response(body, { status, headers });
  const stream = (fn, signal) => new ReadableStream({ async start(c) {
      if (signal) signal.addEventListener('abort', () => { try { c.error(new DOMException('Aborted', 'AbortError')); } catch (e) {} });
      try { await fn(c); } catch (e) { try { c.error(e); } catch (_) {} }
  } });
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const done = (extra = {}) => ({ execution_time_ms: 321, source: 'llm', suggestions: ['Покажи по магазинам', 'Қиматҳо барои ҳафта?'], ...extra });
  window.fetch = (url, opts = {}) => {
    if (String(url) !== '/chat/stream' || !window.__mode) return realFetch(url, opts);
    window.__calls.push({ body: opts.body, headers: opts.headers });
    const m = window.__mode; const sig = opts.signal;
    if (m === 'http500html') return Promise.resolve(mk('<html><body>Server Error</body></html>', 500, { 'Content-Type': 'text/html' }));
    if (m === 'http419') return Promise.resolve(mk(JSON.stringify({ message: 'CSRF token mismatch.' }), 419, { 'Content-Type': 'application/json' }));
    if (m === 'http429json') return Promise.resolve(mk(JSON.stringify({ code: 'chat_busy', error: 'Предыдущий вопрос ещё обрабатывается. Дождитесь ответа и задайте следующий.' }), 429, { 'Content-Type': 'application/json' }));
    if (m === 'http422sse') return Promise.resolve(mk('event: error\\ndata: ' + JSON.stringify({ error: 'Ошибка валидации', details: {} }) + '\\n\\n', 422));
    if (m === 'netfail') return Promise.reject(new TypeError('Failed to fetch'));
    if (m === 'login') { const r = mk('<html>login</html>', 200, { 'Content-Type': 'text/html' }); Object.defineProperty(r, 'redirected', { value: true }); Object.defineProperty(r, 'url', { value: location.origin + '/login' }); return Promise.resolve(r); }
    const body = stream(async (c) => {
      c.enqueue(sse('conversation', { conversation_id: 99001, title: 'mock' }));
      if (m === 'empty') { await sleep(100); c.close(); return; }
      if (m === 'ok' || m === 'widgets' || m === 'xss' || m === 'tajik' || m === 'partial' || m === 'netdrop' || m === 'hang' || m === 'slow' || m === 'errorevent' || m === 'replace') {
        c.enqueue(sse('stage', { id: 'plan', title: 'Планирую запрос', status: 'running' })); await sleep(150);
        c.enqueue(sse('stage', { id: 'plan', title: 'Планирую запрос', status: 'done' })); await sleep(100);
        const text = m === 'xss' ? ['<img src=x onerror="window.__xss=1">', ' <script>window.__xss=2<', '/script> **жирный** <b>']
          : m === 'tajik' ? ['Ҳисобот: ', 'қимати ӯ ', 'ғизо ҷустуҷӯ ӣ']
          : ['Выручка ', 'за **неделю**:\\n\\n', '| A | B |\\n|---|---:|\\n| x | 1 |\\n\\n', 'готово.'];
        for (const t of text) { c.enqueue(sse('token', { token: t })); await sleep(m === 'slow' ? 700 : 80); }
        if (m === 'replace') { c.enqueue(sse('replace', { replace: 'Заменённый целиком текст.' })); await sleep(50); }
        if (m === 'errorevent') { c.enqueue(sse('verification_failed', { error: 'Источник данных временно недоступен. Повторите попытку позже.', incident_id: 'x' })); await sleep(50); c.close(); return; }
        if (m === 'partial') { c.close(); return; }
        if (m === 'netdrop') { throw new TypeError('network error'); }
        if (m === 'hang') { await new Promise(() => {}); }
        const extra = m === 'widgets' ? { widgets: ${JSON.stringify(r03)} } : (m === 'xss' ? { source: '<img src=x onerror="window.__xss=3">' } : {});
        c.enqueue(sse('done', done(extra)));
        c.close();
      }
    }, sig);
    return Promise.resolve(mk(body));
  };
})();`;

const results = [];
const log = (id, title, expect, actual, pass, note = '') => { results.push({ id, title, expect, actual, pass, note }); console.log(pass ? 'PASS' : 'FAIL', id, title, '=>', JSON.stringify(actual), note); };

const b = await launch(9335);
const p = await newPage(9335, { width: W, height: 900, mobile: W < 600 });
await p.inject(mockSrc);
await login(p, B, process.env.QA_EMAIL ?? 'qa-b@example.test', process.env.QA_PASSWORD);
await p.goto(B + '/chat', 2500);
await p.waitFor(`document.querySelectorAll('.chat-history-card').length > 20`, 20000);

const send = async (text, mode) => {
    await p.eval(`window.__mode = ${JSON.stringify(mode)}; window.__calls.length = 0;`);
    await p.eval(`(() => { const i = document.getElementById('query-input'); i.disabled = false; i.value = ${JSON.stringify(text)}; i.dispatchEvent(new Event('input')); document.getElementById('chat-form').requestSubmit(); })()`);
};
const state = () => p.eval(`(() => ({
  sending: document.getElementById('send-button').classList.contains('sending'),
  inputDisabled: document.getElementById('query-input').disabled,
  inputValue: document.getElementById('query-input').value,
  err: document.getElementById('chat-error').textContent,
  errHidden: document.getElementById('chat-error').classList.contains('hidden'),
  streamRow: !!document.getElementById('streaming-message'),
  msgs: [...document.querySelectorAll('#chat-messages .chat-message')].map(m => ({ cls: m.className.replace(/message-enter\\S*/g,'').trim(), text: m.querySelector('.chat-text')?.textContent.trim().slice(0, 120) })),
  sendLabel: document.getElementById('send-button').getAttribute('aria-label'),
  xss: window.__xss ?? null,
  table: !!document.querySelector('#chat-messages .chat-table table'),
}))()`);
const newChat = async () => { await p.eval(`document.getElementById('new-chat').click()`); await p.sleep(300); };
const settle = async (ms = 4000) => { await p.waitFor(`!document.getElementById('send-button').classList.contains('sending')`, ms); await p.sleep(400); };

// U01 нормальный ответ
await newChat(); await send('Выручка за неделю?', 'ok'); await p.sleep(250);
let s = await state();
log('U01a', 'во время ответа: кнопка = «Остановить», поле заблокировано, этапы видны', { sending: true, label: 'Остановить ответ', stage: true }, { sending: s.sending, label: s.sendLabel, stage: await p.eval(`!!document.querySelector('.agent-stages li')`) }, s.sending && s.sendLabel === 'Остановить ответ' && s.inputDisabled);
await settle(); s = await state();
const last = s.msgs[s.msgs.length - 1];
log('U01b', 'ответ отрисован Markdown-таблицей, подсказки, поле разблокировано', { table: true, suggestions: 2, sending: false }, { table: s.table, suggestions: await p.eval(`document.querySelectorAll('.chat-followup').length`), sending: s.sending, last }, s.table && !s.sending && !s.inputDisabled);
log('U01c', 'кнопка «Копировать» у ответа', 1, await p.eval(`document.querySelectorAll('#chat-messages .chat-copy').length`), (await p.eval(`document.querySelectorAll('#chat-messages .chat-copy').length`)) === 1);
const hdrs = await p.eval(`JSON.stringify(window.__calls[0]?.headers || {})`);
log('U01d', 'fetch /chat/stream шлёт X-CSRF-TOKEN', true, /X-CSRF-TOKEN/i.test(hdrs), /X-CSRF-TOKEN/i.test(hdrs));

// U02.. ошибки HTTP
for (const [mode, id, want] of [['http500html', 'U02', /Сервер временно недоступен/], ['http419', 'U03', /Сессия устарела/], ['http429json', 'U04', /Предыдущий вопрос ещё обрабатывается/], ['http422sse', 'U05', /Ошибка валидации/], ['netfail', 'U06', /Нет связи с сервером/], ['login', 'U07', /Сессия истекла/], ['errorevent', 'U08', /Источник данных временно недоступен/], ['empty', 'U09', /не дав ответа/], ['partial', 'U10', /неполным/]]) {
    await newChat(); await send('Тест ' + mode, mode); await settle(); s = await state();
    const hasErrMsg = s.msgs.some((m) => /error/.test(m.cls) && want.test(m.text || '')) || want.test(s.err);
    const backInInput = s.inputValue === 'Тест ' + mode;
    log(id, `${mode}: понятная ошибка, поле ввода разблокировано, вопрос возвращён`, { msg: String(want), unlocked: true, restored: mode === 'partial' ? 'n/a' : true }, { err: s.err.slice(0, 90), unlocked: !s.inputDisabled && !s.sending, restored: backInInput, streamRow: s.streamRow, msgs: s.msgs.length }, hasErrMsg && !s.inputDisabled && !s.sending && !s.streamRow && (mode === 'partial' || backInInput));
}

// U11 обрыв сети посреди потока
await newChat(); await send('Тест netdrop', 'netdrop'); await settle(); s = await state();
log('U11', 'обрыв сети посреди потока', 'ошибка + разблокировка, без «вечного» пузыря', { err: s.err, sending: s.sending, streamRow: s.streamRow }, /Нет связи/.test(s.err) && !s.sending && !s.streamRow);

// U12 стоп
await newChat(); await send('Тест hang', 'hang'); await p.sleep(900);
s = await state();
await p.eval(`document.getElementById('send-button').click()`); await settle(3000); const s2 = await state();
log('U12', 'кнопка «Стоп» прерывает зависший ответ', { stopped: true, unlocked: true }, { before: s.sending, after: s2.sending, err: s2.err, inputDisabled: s2.inputDisabled, restored: s2.inputValue }, s.sending && !s2.sending && !s2.inputDisabled && /остановлен/i.test(s2.err));

// U13 пустое и пробельное сообщение
await newChat(); await p.eval(`(() => { window.__mode='ok'; window.__calls.length=0; const i=document.getElementById('query-input'); i.value='   \\n  '; i.dispatchEvent(new Event('input')); document.getElementById('chat-form').requestSubmit(); })()`); await p.sleep(400);
log('U13', 'пустое/пробельное сообщение не отправляется', 0, await p.eval(`window.__calls.length`), (await p.eval(`window.__calls.length`)) === 0);

// U14 очень длинное сообщение: настоящая вставка через CDP Input.insertText уважает maxlength
await newChat();
await p.eval(`document.getElementById('query-input').focus()`);
await p.send('Input.insertText', { text: 'Я'.repeat(5000) });
const lenInTa = await p.eval(`document.getElementById('query-input').value.length`);
const counter = await p.eval(`document.getElementById('character-count').textContent + '|' + document.getElementById('character-count').dataset.state`);
log('U14', 'вставка 5000 символов: поле ограничивает 4000, счётчик виден', '4000', { len: lenInTa, counter }, lenInTa === 4000 && /near/.test(counter));
await p.eval(`(() => { const i = document.getElementById('query-input'); i.value=''; i.dispatchEvent(new Event('input')); })()`);

// U15 спецсимволы + таджикский
await newChat(); const special = `Ҳисобот: қимат ӯ ғиз ҷ ӣ — <b>x</b> & "q" 'a' \\ \${x} {{y}} @@BLOCK_0@@ 😀`;
await send(special, 'tajik'); await settle(); s = await state();
const userMsg = await p.eval(`document.querySelector('#chat-messages .chat-message.user .chat-text')?.textContent`);
const sent = await p.eval(`JSON.parse(window.__calls[0]?.body || '{}').query`);
log('U15', 'спецсимволы и таджикские буквы: сообщение показано и отправлено дословно, без разметки', special, { shown: userMsg, sent }, userMsg === special && sent === special && s.xss === null);
const aiTxt = await p.eval(`[...document.querySelectorAll('#chat-messages .chat-message.ai .chat-text')].map(n=>n.textContent).join('|')`);
log('U15b', 'таджикский ответ модели отображается без искажений', 'Ҳисобот: қимати ӯ ғизо ҷустуҷӯ ӣ', aiTxt, aiTxt.includes('Ҳисобот: қимати ӯ ғизо ҷустуҷӯ ӣ'));

// U16 XSS в потоке и в метаданных
await newChat(); await send('xss', 'xss'); await settle(); s = await state();
const dangerous = await p.eval(`document.querySelectorAll('#chat-messages img, #chat-messages script, #chat-messages [onerror], #chat-messages [onload]').length`);
log('U16', 'XSS в токенах ответа и в meta.source не исполняется и не попадает в DOM как разметка', { xss: null, dangerousNodes: 0 }, { xss: s.xss, dangerous }, s.xss === null && dangerous === 0);

// U17 replace
await newChat(); await send('replace', 'replace'); await settle(); s = await state();
log('U17', 'событие replace заменяет текст целиком', 'Заменённый целиком текст.', s.msgs.filter((m) => /ai/.test(m.cls)).pop()?.text, /Заменённый целиком текст\./.test(s.msgs.filter((m) => /ai/.test(m.cls)).pop()?.text || '') && !/Выручка/.test(s.msgs.filter((m) => /ai/.test(m.cls)).pop()?.text || ''));

// U18 переключение беседы во время ответа
await newChat(); await send('slow answer', 'slow'); await p.sleep(900);
await p.eval(`document.querySelector('[data-chat-id="${ids.R01}"]').click()`); await p.sleep(1200);
await settle(8000); s = await state();
const stray = s.msgs.some((m) => /Выручка за неделю/.test(m.text || ''));
log('U18', 'ответ на вопрос, заданный в другой беседе, не появляется в открытой', { strayAnswer: false, activeChat: ids.R01 }, { strayAnswer: stray, msgs: s.msgs.map((m) => m.text) }, !stray);

// U19 утечка Chart.js при повторных ответах с виджетами
await newChat();
const base = await p.eval(`window.countLiveCharts()`);
for (let i = 0; i < 4; i++) { await send('widgets ' + i, 'widgets'); await settle(6000); }
const after = await p.eval(`window.countLiveCharts()`);
const inDom = await p.eval(`document.querySelectorAll('canvas').length`);
await newChat();
const afterNew = await p.eval(`window.countLiveCharts()`);
log('U19', 'живых Chart.js столько же, сколько холстов в DOM (старые панели уничтожаются), а «Новый чат» обнуляет', { live: inDom, afterNewChat: 0 }, { base, after, inDom, afterNew }, after === inDom && afterNew === 0, '1366: колонка показателей заменяется; 375: панели остаются в сообщениях');

// U20 копирование
await newChat(); await send('Выручка за неделю?', 'ok'); await settle();
const copied = await p.eval(`(async () => { const btn = document.querySelector('#chat-messages .chat-copy'); btn.click(); await new Promise(r=>setTimeout(r,300)); return btn.textContent; })()`);
log('U20', 'кнопка «Копировать» даёт обратную связь', 'Скопировано', copied, copied === 'Скопировано' || /Не удалось/.test(copied), 'в headless без разрешения буфера возможен «Не удалось скопировать»');

const errs = p.logs.filter((l) => /error|exception/.test(l.type) && !/Boost|browser logger/i.test(l.text));
console.log('CONSOLE errors:', JSON.stringify(errs.slice(0, 10)));
const bad = p.net.filter((n) => n.status >= 400 || n.failed);
console.log('NET >=400:', JSON.stringify(bad.slice(0, 10)));
fs.writeFileSync(`ux_${W}.json`, JSON.stringify({ results, errs, bad }, null, 1));
await p.shot(`ux_${W}_final.png`);
b.close(); process.exit(0);

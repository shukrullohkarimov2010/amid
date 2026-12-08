// Агент I: реальный чат в браузере (Chrome через CDP) -> протокол по каждому вопросу + скриншоты.
// Запуск: QA_PASSWORD=*** QA_BASE=http://127.0.0.1:8051 QA_OUT=<папка> node widgets_live.mjs <вопросы.json> [ширина]
// вопросы.json: [{ "id": "W01", "q": "текст", "newChat": true }]  (newChat по умолчанию true)
// Протокол: <QA_OUT>/<id>_<ширина>.json, скриншоты <id>_<ширина>_view.png и _panel.png.
import fs from 'node:fs';
import path from 'node:path';
import { launch, newPage } from './cdp.mjs';

const B = process.env.QA_BASE ?? 'http://127.0.0.1:8051';
const out = process.env.QA_OUT ?? path.resolve('shots_i');
fs.mkdirSync(out, { recursive: true });
const list = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const W = Number(process.argv[3] ?? 1440);
const port = 9800 + Math.floor(Math.random() * 90);
const b = await launch(port);
const p = await newPage(port, { width: W, height: W < 600 ? 800 : 900, mobile: W < 600 });
await p.send('Network.setBlockedURLs', { urls: ['*fonts.bunny.net*'] });
await p.inject(`window.__xss = null;`);

const shot = async (name, full = false) => {
    if (full) {
        await p.viewport(W, 3200, W < 600);
        await p.sleep(900);
    }
    const r = await p.send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(out, name), Buffer.from(r.data, 'base64'));
    if (full) {
        await p.viewport(W, W < 600 ? 800 : 900, W < 600);
        await p.sleep(400);
    }
};

await p.goto(B + '/login', 800);
await p.waitFor("!!document.querySelector('input[name=email]')", 20000);
await p.eval(`(() => { document.querySelector('input[name=email]').value=${JSON.stringify(process.env.QA_EMAIL ?? 'qa-admin@example.test')}; document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
await p.sleep(2500);
await p.goto(B + '/chat', 2500);
console.log('chat path', await p.eval('location.pathname'));

for (const item of list) {
    const t0 = Date.now();
    const errBefore = p.logs.length;
    if (item.newChat !== false) {
        await p.eval(`document.getElementById('new-chat').click()`);
        await p.sleep(500);
    }
    await p.eval(`(() => { const i = document.getElementById('query-input'); i.value = ${JSON.stringify(item.q)}; i.dispatchEvent(new Event('input')); document.getElementById('chat-form').requestSubmit(); })()`);
    await p.sleep(1200);
    let finished = false;
    let sawStop = false;
    for (let i = 0; i < 400; i++) {
        const st = await p.eval(`document.getElementById('send-button').classList.contains('sending')`);
        if (st) { sawStop = true; }
        if (!st && sawStop) { finished = true; break; }
        if (!st && i > 6) { finished = true; break; }
        await p.sleep(500);
    }
    const secs = Number(((Date.now() - t0) / 1000).toFixed(1));
    await p.sleep(1500);
    const res = await p.eval(`(async () => {
        const list = await (await fetch('/chat/conversations', { headers: { Accept: 'application/json' } })).json();
        const cid = list.conversations[0].id;
        const conv = await (await fetch('/chat/conversations/' + cid, { headers: { Accept: 'application/json' } })).json();
        const last = conv.messages[conv.messages.length - 1];
        const meta = last.meta || {};
        const root = document.documentElement;
        const panel = document.getElementById('dashboard-body');
        const widgetNodes = [...document.querySelectorAll('.ai-widget')];
        return { cid, role: last.role, content: last.content, source: meta.source,
          tools: (meta.tool_calls || []).map(t => ({ name: t.name, args: t.arguments, ok: t.result && t.result.success, rows: Array.isArray(t.result?.data) ? t.result.data.length : (t.result?.row_count ?? null), summary: String(t.result?.summary ?? t.result?.message ?? '').slice(0, 300), sql: t.result?.sql ?? t.result?.query ?? null, sample: JSON.stringify(t.result?.data ?? t.result?.rows ?? null).slice(0, 1500) })),
          widgets: meta.widgets || [], hasChart: !!meta.chart, suggestions: meta.suggestions || [],
          dom: { widgetsInDom: widgetNodes.length, widgetTexts: widgetNodes.map(n => n.innerText.replace(/\\s+/g, ' ').slice(0, 220)), canvases: document.querySelectorAll('canvas').length, liveCharts: window.countLiveCharts ? window.countLiveCharts() : null,
            hOverflow: root.scrollWidth > root.clientWidth + 1, scrollW: root.scrollWidth, innerW: root.clientWidth, panelOverflow: panel ? panel.scrollWidth > panel.clientWidth + 1 : null,
            chatErrorBanner: document.getElementById('chat-error').textContent.trim(), errorMsgs: [...document.querySelectorAll('.chat-message.error .chat-text')].map(e => e.textContent), xss: window.__xss,
            copyBtn: document.querySelectorAll('.chat-message.ai .chat-copy, .chat-message.ai [data-copy], .chat-message.ai button[title*="Копир"], .chat-message.ai button[aria-label*="Копир"]').length } };
    })()`);
    const errs = p.logs.slice(errBefore).filter((l) => /error|exception/.test(l.type) && !/Boost|fonts\.bunny/.test(l.text) && !/ERR_BLOCKED_BY_CLIENT/.test(l.text)).map((l) => l.text.slice(0, 300));
    const rec = { id: item.id, q: item.q, width: W, secs, finished, consoleErrors: errs, ...res };
    fs.writeFileSync(path.join(out, `${item.id}_${W}.json`), JSON.stringify(rec, null, 1));
    await shot(`${item.id}_${W}_view.png`);
    if (res.widgets.length) { await shot(`${item.id}_${W}_full.png`, true); }
    console.log(`${item.id} [${secs}s] tools=${res.tools.map((t) => t.name + (t.ok ? '' : '!')).join(',')} widgets=${res.widgets.length}(dom ${res.dom.widgetsInDom}) types=${res.widgets.map((w) => w.type).join(',')} hOverflow=${res.dom.hOverflow} errs=${errs.length}\n   A: ${String(res.content).slice(0, 300).replace(/\n/g, ' ')}`);
}
const nets = p.net.filter((x) => x.status >= 400 || x.failed);
console.log('net>=400:', JSON.stringify(nets.slice(0, 10)));
b.close();
process.exit(0);

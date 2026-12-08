// Агент I: открыть сохранённые беседы с виджетами при заданной ширине, измерить горизонтальную прокрутку,
// ошибки консоли, число виджетов; снять скриншоты. Без обращений к LLM.
// Запуск: QA_PASSWORD=*** QA_BASE=... QA_OUT=<папка> node mobile_check.mjs [ширина] [сколько бесед]
import fs from 'node:fs';
import path from 'node:path';
import { launch, newPage } from './cdp.mjs';

const B = process.env.QA_BASE ?? 'http://127.0.0.1:8051';
const out = process.env.QA_OUT ?? path.resolve('shots_i');
fs.mkdirSync(out, { recursive: true });
const W = Number(process.argv[2] ?? 375);
const N = Number(process.argv[3] ?? 24);
const port = 9700 + Math.floor(Math.random() * 90);
const b = await launch(port);
const p = await newPage(port, { width: W, height: W < 600 ? 800 : 900, mobile: W < 600 });
await p.send('Network.setBlockedURLs', { urls: ['*fonts.bunny.net*'] });
await p.goto(B + '/login', 800);
await p.waitFor("!!document.querySelector('input[name=email]')", 20000);
await p.eval(`(() => { document.querySelector('input[name=email]').value='qa-admin@example.test'; document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
await p.sleep(2500);
await p.goto(B + '/chat', 2500);
const list = await p.eval(`(async () => (await (await fetch('/chat/conversations', { headers: { Accept: 'application/json' } })).json()).conversations.slice(0, ${N}).map(c => ({ id: c.id, title: c.title })))()`);
const rows = [];
for (const c of list) {
    const errBefore = p.logs.length;
    const result = await p.eval(`(async () => {
        const conv = await (await fetch('/chat/conversations/${c.id}', { headers: { Accept: 'application/json' } })).json();
        const last = [...conv.messages].reverse().find((m) => m.role === 'assistant');
        return { widgets: ((last && last.meta && last.meta.widgets) || []).map((w) => w.type) };
    })()`);
    if (!result.widgets.length) { continue; }
    // открыть беседу так же, как это делает пользователь: через карточку истории
    await p.eval(`(() => { const l = document.querySelector('.chat-layout'); if (l && l.classList.contains('sidebar-collapsed')) document.getElementById('expand-sidebar')?.click(); })()`);
    await p.sleep(300);
    const clicked = await p.eval(`(() => { const card = document.querySelector('[data-chat-id="${c.id}"] .chat-history-open'); if (!card) return false; card.click(); return true; })()`);
    await p.sleep(2200);
    const m = await p.eval(`(() => {
        const root = document.documentElement; const panelOpen = !!document.querySelector('#dashboard-panel')?.offsetParent;
        const wide = [...document.querySelectorAll('.ai-widget, .chat-message')].filter((n) => n.getBoundingClientRect().right > root.clientWidth + 1).map((n) => n.className.toString().slice(0, 60));
        return { widgetsInDom: document.querySelectorAll('.ai-widget').length, canvases: document.querySelectorAll('canvas').length, scrollW: root.scrollWidth, clientW: root.clientWidth, hOverflow: root.scrollWidth > root.clientWidth + 1, bodyOverflow: document.body.scrollWidth > root.clientWidth + 1, panelOpen, wide: wide.slice(0, 4) };
    })()`);
    const errs = p.logs.slice(errBefore).filter((l) => /error|exception/.test(l.type) && !/Boost|fonts\.bunny|BLOCKED/.test(l.text)).map((l) => l.text.slice(0, 200));
    const file = `m${W}_${c.id}.png`;
    const r = await p.send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(out, file), Buffer.from(r.data, 'base64'));
    rows.push({ id: c.id, title: c.title, clicked, expected: result.widgets.length, ...m, errs, file });
    console.log(`${W}px #${c.id} «${String(c.title).slice(0, 38)}» exp=${result.widgets.length} dom=${m.widgetsInDom} canv=${m.canvases} hOverflow=${m.hOverflow} wide=${JSON.stringify(m.wide)} errs=${errs.length}`);
}
fs.writeFileSync(path.join(out, `mobile_${W}.json`), JSON.stringify(rows, null, 1));
console.log('consoleErrors total', p.logs.filter((l) => /error|exception/.test(l.type) && !/Boost|fonts\.bunny|BLOCKED/.test(l.text)).length, 'net>=400', JSON.stringify(p.net.filter((x) => x.status >= 400)));
b.close();
process.exit(0);

import fs from 'node:fs';
import { launch, newPage, login } from './cdp.mjs';

const B = process.env.QA_BASE ?? 'http://127.0.0.1:8078';
const questions = process.argv.slice(3);
const W = +process.argv[2] || 1366;
const b = await launch(9350 + (W % 7));
const p = await newPage(9350 + (W % 7), { width: W, height: 900, mobile: W < 600 });
await login(p, B, process.env.QA_EMAIL ?? 'qa-admin@example.test', process.env.QA_PASSWORD);
console.log('after login', await p.eval('location.pathname'));
await p.goto(B + '/chat', 3000);
await p.eval(`document.getElementById('new-chat').click()`);
const out = [];
let n = 0;
for (const q of questions) {
    n++;
    const t0 = Date.now();
    await p.eval(`(() => { const i = document.getElementById('query-input'); i.value = ${JSON.stringify(q)}; i.dispatchEvent(new Event('input')); document.getElementById('chat-form').requestSubmit(); })()`);
    await p.sleep(1500);
    const stagesSeen = new Set();
    let ok = false;
    for (let i = 0; i < 480; i++) {
        const st = await p.eval(`JSON.stringify({ sending: document.getElementById('send-button').classList.contains('sending'), stages: [...document.querySelectorAll('.agent-stages li')].map(l => l.textContent) })`);
        const o = JSON.parse(st); o.stages.forEach((s) => stagesSeen.add(s));
        if (!o.sending) { ok = true; break; }
        await p.sleep(500);
    }
    const secs = ((Date.now() - t0) / 1000).toFixed(1);
    await p.sleep(800);
    const res = await p.eval(`(async () => {
        const id = (location.pathname, null);
        const list = await (await fetch('/chat/conversations', { headers: { Accept: 'application/json' } })).json();
        const cid = list.conversations[0].id;
        const conv = await (await fetch('/chat/conversations/' + cid, { headers: { Accept: 'application/json' } })).json();
        const last = conv.messages[conv.messages.length - 1];
        const meta = last.meta || {};
        return { cid, role: last.role, content: last.content, source: meta.source, tools: (meta.tool_calls || []).map(t => t.name + ' ok=' + (t.result && t.result.success)), widgetTypes: (meta.widgets || []).map(w => w.type), widgets: meta.widgets || [], hasChart: !!meta.chart, metaKeys: Object.keys(meta),
          dom: { widgetsInDom: document.querySelectorAll('.ai-widget').length, canvases: document.querySelectorAll('canvas').length, errorMsgs: [...document.querySelectorAll('.chat-message.error .chat-text')].map(e => e.textContent), banner: document.getElementById('chat-error').textContent } };
    })()`);
    out.push({ q, secs, finished: ok, stages: [...stagesSeen], ...res });
    console.log(`#${n} [${secs}s] finished=${ok} tools=${JSON.stringify(res.tools)} widgets=${JSON.stringify(res.widgetTypes)} dom=${JSON.stringify(res.dom)}\n   A: ${String(res.content).slice(0, 400).replace(/\n/g, ' ')}`);
    await p.shot(`e2e_${W}_${n}.png`);
}
fs.writeFileSync(`e2e_${W}.json`, JSON.stringify(out, null, 1));
console.log('console errors:', JSON.stringify(p.logs.filter((l) => /error|exception/.test(l.type) && !/Boost/.test(l.text)).map((l) => l.text.slice(0, 200))));
console.log('net >=400:', JSON.stringify(p.net.filter((x) => x.status >= 400 || x.failed)));
b.close(); process.exit(0);

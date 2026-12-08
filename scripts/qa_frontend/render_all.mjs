import fs from 'node:fs';
import { launch, newPage, login } from './cdp.mjs';
const B = process.env.QA_BASE ?? 'http://127.0.0.1:8077';
const ids = JSON.parse(fs.readFileSync('conv_ids.json', 'utf8'));
const fx = JSON.parse(fs.readFileSync('fixtures.json', 'utf8'));
const b = await launch(9334);
const p = await newPage(9334, { width: +process.argv[2] || 1366, height: 900, mobile: (+process.argv[2] || 1366) < 600 });
await login(p, B, process.env.QA_EMAIL ?? 'qa-b@example.test', process.env.QA_PASSWORD);
await p.goto(B + '/chat', 2500);
await p.waitFor(`document.querySelectorAll('.chat-history-card').length > 20`, 20000);
const res = [];
for (const o of fx) {
    const before = p.logs.length;
    await p.eval(`document.querySelector('[data-chat-id="${ids[o.id]}"]').click()`);
    await p.waitFor(`document.querySelectorAll('#chat-messages .chat-message').length >= 2`, 8000);
    await p.sleep(900);
    const info = await p.eval(`(() => {
        const q = (s) => document.querySelectorAll(s).length;
        const inDash = document.getElementById('dashboard-body');
        const root = (inDash && inDash.offsetParent !== null && inDash.querySelector('.ai-widget')) ? inDash : document.getElementById('chat-messages');
        return { widgets: root.querySelectorAll('.ai-widget').length, canvases: root.querySelectorAll('canvas').length,
          overflowX: document.documentElement.scrollWidth > window.innerWidth + 1, scrollW: document.documentElement.scrollWidth, inner: window.innerWidth,
          xss: window.__xss ?? null, empty: !!root.querySelector('.ai-widget-empty'),
          texts: [...root.querySelectorAll('.ai-widget-title, .ai-widget h3, .ai-widget-head')].slice(0,40).map(n=>n.textContent.trim()).filter(Boolean) };
    })()`);
    const errs = p.logs.slice(before).filter((l) => /error|exception|warn/.test(l.type) && !/Boost|browser logger/i.test(l.text));
    res.push({ id: o.id, spec: o.widgets.length, ...info, errs });
    if (['R01', 'R03', 'R09', 'R12', 'R15', 'R16', 'R13', 'R17', 'R11', 'R14'].includes(o.id)) await p.shot(`shot_${process.argv[2] || 1366}_${o.id}.png`);
}
fs.writeFileSync(`render_${process.argv[2] || 1366}.json`, JSON.stringify(res, null, 1));
for (const r of res) console.log(r.id, 'spec', r.spec, 'dom', r.widgets, 'canv', r.canvases, 'ovfX', r.overflowX, r.scrollW + '/' + r.inner, 'xss', r.xss, 'errs', r.errs.length, r.errs.slice(0, 2).map((e) => e.text.slice(0, 160)).join(' | '));
b.close(); process.exit(0);

// Агент I: вёрстка /chat на разных ширинах. node layout_check.mjs <id беседы> ; скриншоты layout_<ширина>.png в QA_OUT
import fs from 'node:fs'; import path from 'node:path';
import { launch, newPage } from './cdp.mjs';
const B = process.env.QA_BASE; const id = process.argv[2]; const out = process.env.QA_OUT;
const port = 9500 + Math.floor(Math.random() * 40);
const b = await launch(port);
const p = await newPage(port, { width: 1920, height: 1000 });
await p.send('Network.setBlockedURLs', { urls: ['*fonts.bunny.net*'] });
await p.goto(B + '/login', 800); await p.waitFor("!!document.querySelector('input[name=email]')", 20000);
await p.eval(`(() => { document.querySelector('input[name=email]').value='qa-admin@example.test'; document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
await p.sleep(2500);
for (const W of [1920, 1527, 1366, 1280, 1024, 768, 375]) {
    const H = W < 600 ? 800 : (W < 1100 ? 900 : 1000);
    await p.viewport(W, H, W < 600);
    await p.goto(B + '/chat', 2500);
    await p.eval(`(() => { const l = document.querySelector('.chat-layout'); })()`);
    await p.eval(`(() => { const c = document.querySelector('[data-chat-id="${id}"] .chat-history-open'); if (c) c.click(); })()`);
    await p.sleep(2200);
    const m = await p.eval(`(() => {
      const R = (s) => { const e = document.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(); return { l: Math.round(r.left), r: Math.round(r.right), t: Math.round(r.top), b: Math.round(r.bottom), w: Math.round(r.width), vis: e.offsetParent !== null }; };
      const root = document.documentElement;
      const clipped = [...document.querySelectorAll('.chat-layout *')].filter((n) => { const r = n.getBoundingClientRect(); return r.width > 0 && n.offsetParent !== null && (r.left < -1 || r.right > root.clientWidth + 1); }).slice(0, 5).map((n) => n.tagName + '.' + String(n.className).slice(0, 40));
      const banner = document.getElementById('source-banner');
      return { vw: root.clientWidth, scrollW: root.scrollWidth, hOverflow: root.scrollWidth > root.clientWidth + 1, layout: R('.chat-layout'), cols: getComputedStyle(document.querySelector('.chat-layout')).gridTemplateColumns, sidebar: R('.chat-sidebar'), dash: R('#dashboard-panel'), chat: R('.chat-container') || R('#chat-messages'), composer: R('#chat-form'), banner: banner ? { h: Math.round(banner.getBoundingClientRect().height), vis: banner.offsetParent !== null, text: banner.innerText.slice(0, 60) } : null, clipped, pageH: root.scrollHeight, widgets: document.querySelectorAll('.ai-widget').length };
    })()`);
    // меню «⋯»
    const menu = await p.eval(`(() => { const t = document.querySelector('.chat-history-card .chat-history-menu-toggle'); if (!t || t.offsetParent === null) return 'нет карточки в видимой области'; t.click(); const m = document.querySelector('.chat-history-card [data-menu]'); const r = m.getBoundingClientRect(); const ok = r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight && r.top >= 0; document.body.click(); return { ok, rect: [Math.round(r.left), Math.round(r.top), Math.round(r.right), Math.round(r.bottom)] }; })()`);
    const r = await p.send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(out, `layout_${W}.png`), Buffer.from(r.data, 'base64'));
    console.log(W, JSON.stringify({ ...m, menu }));
}
b.close(); process.exit(0);

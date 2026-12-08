// Страницы без входа (welcome, login, register, forgot-password): снимки и проверка прокрутки.
import fs from 'node:fs';
import path from 'node:path';
import { launch, newPage } from './cdp.mjs';

const B = process.env.QA_BASE ?? 'http://127.0.0.1:8091';
const out = process.env.QA_OUT ?? path.resolve('shots_c');
const pages = (process.argv[2] ?? '/,/login,/register,/forgot-password').split(',');
const widths = (process.env.QA_WIDTHS ?? '1440,1024,768,375').split(',').map(Number);
fs.mkdirSync(out, { recursive: true });
const port = 9500 + Math.floor(Math.random() * 90);
const b = await launch(port);
const p = await newPage(port, { width: widths[0], height: 900 });
await p.send('Network.setBlockedURLs', { urls: ['*fonts.bunny.net*'] });
for (const w of widths) {
    await p.viewport(w, w < 600 ? 800 : 900, w < 600);
    for (const url of pages) {
        const before = p.logs.length;
        await p.goto(B + url, 500);
        await p.waitFor('!!document.body && document.readyState === "complete"', 20000);
        await p.sleep(900);
        const o = await p.eval('({ x: document.documentElement.scrollWidth > innerWidth + 1, sw: document.documentElement.scrollWidth })');
        const errs = p.logs.slice(before).filter((l) => /error|exception/.test(l.type) && !/fonts\.bunny|ERR_BLOCKED/i.test(l.text));
        const r = await p.send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(out, `guest_${url.replace(/\W+/g, '_')}_${w}.png`), Buffer.from(r.data, 'base64'));
        console.log(w, url, 'ovfX', o.x, o.sw, 'errs', errs.length);
    }
}
b.close(); process.exit(0);

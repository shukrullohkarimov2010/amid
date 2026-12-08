// Редизайн: снимки страниц и проверка адаптива (1440/1024/768/375), консоли и горизонтальной прокрутки.
// Запуск: QA_PASSWORD=... QA_BASE=http://127.0.0.1:8091 QA_OUT=<папка> node design_shots.mjs [роль] [страницы через запятую]
// Шрифты с fonts.bunny.net блокируются: без интернета внешняя таблица стилей задерживает отрисовку.
import fs from 'node:fs';
import path from 'node:path';
import { launch, newPage } from './cdp.mjs';

const B = process.env.QA_BASE ?? 'http://127.0.0.1:8091';
const role = process.argv[2] ?? 'admin';
const pages = (process.argv[3] ?? '/dashboard,/chat,/profile').split(',');
const widths = (process.env.QA_WIDTHS ?? '1440,1024,768,375').split(',').map(Number);
const out = process.env.QA_OUT ?? path.resolve('shots_c');
fs.mkdirSync(out, { recursive: true });

const port = 9400 + Math.floor(Math.random() * 90);
const b = await launch(port);
const p = await newPage(port, { width: widths[0], height: 900 });
await p.send('Network.setBlockedURLs', { urls: ['*fonts.bunny.net*'] });

const ready = () => p.waitFor('!!document.body && document.readyState === "complete"', 20000);
const shot = async (file) => {
    const r = await p.send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(out, file), Buffer.from(r.data, 'base64'));
};

await p.goto(B + '/login', 500);
await ready();
await p.eval(`(() => { document.querySelector('input[name=email]').value=${JSON.stringify(`qa-${role}@example.test`)}; document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
await p.sleep(3000);

const report = [];
for (const w of widths) {
    await p.viewport(w, w < 600 ? 800 : 900, w < 600);
    for (const url of pages) {
        const before = p.logs.length;
        await p.goto(B + url, 500);
        await ready();
        await p.sleep(1200);
        const info = await p.eval(`(() => ({
            path: location.pathname,
            overflowX: document.documentElement.scrollWidth > window.innerWidth + 1,
            scrollW: document.documentElement.scrollWidth, inner: window.innerWidth,
            sidebar: document.documentElement.dataset.sidebar ?? 'expanded',
        }))()`);
        const errs = p.logs.slice(before).filter((l) => /error|exception/.test(l.type) && !/Boost|browser logger|fonts\.bunny|ERR_BLOCKED/i.test(l.text));
        await shot(`${role}_${url.replace(/\W+/g, '_')}_${w}.png`);
        report.push({ w, url, ...info, errs: errs.map((e) => e.text.slice(0, 140)) });
    }
}
for (const r of report) console.log(r.w, r.url, r.path, 'ovfX', r.overflowX, `${r.scrollW}/${r.inner}`, r.sidebar, 'errs', r.errs.length, r.errs.join(' | '));
b.close();
process.exit(0);

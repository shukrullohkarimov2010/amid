// Обход страниц по ролям: вход, 4 ширины, скриншоты, консоль, горизонтальная прокрутка, закрытые чужие страницы.
// Запуск: QA_BASE=http://127.0.0.1:8002 QA_PASSWORD=... QA_OUT=<каталог> node role_pages.mjs [роль,роль] [ширина,ширина]
// Пароль берётся только из окружения и нигде не печатается.
import fs from 'node:fs';
import path from 'node:path';
import { launch, newPage } from './cdp.mjs';

const BASE = process.env.QA_BASE ?? 'http://127.0.0.1:8002';
const PASSWORD = process.env.QA_PASSWORD;
const OUT = process.env.QA_OUT ?? path.resolve('qa_out');
const PORT = +(process.env.QA_PORT ?? 9341);
fs.mkdirSync(OUT, { recursive: true });

const ROLES = {
    admin: {
        email: 'qa-admin@example.test',
        open: ['/dashboard', '/admin', '/admin/users', '/admin/users/create', '/admin/users/:uid', '/admin/users/:uid/edit', '/one-c', '/analytics', '/shared', '/workspace/category-manager', '/workspace/client', '/workspace/marketer', '/workspace/financial-analyst', '/profile'],
        closed: [],
    },
    'category-manager': {
        email: 'qa-category@example.test',
        open: ['/workspace/category-manager', '/shared'],
        closed: ['/analytics', '/one-c', '/admin', '/admin/users', '/workspace/client', '/workspace/marketer', '/workspace/financial-analyst'],
    },
    client: {
        email: 'qa-client@example.test',
        open: ['/workspace/client', '/shared'],
        closed: ['/analytics', '/one-c', '/admin', '/admin/users', '/workspace/category-manager', '/workspace/marketer', '/workspace/financial-analyst'],
    },
    marketer: {
        email: 'qa-marketer@example.test',
        open: ['/workspace/marketer', '/analytics', '/shared'],
        closed: ['/one-c', '/admin', '/admin/users', '/workspace/client', '/workspace/category-manager', '/workspace/financial-analyst'],
    },
    'financial-analyst': {
        email: 'qa-finance@example.test',
        open: ['/workspace/financial-analyst', '/analytics', '/shared'],
        closed: ['/one-c', '/admin', '/admin/users', '/workspace/client', '/workspace/category-manager', '/workspace/marketer'],
    },
};

const WIDTHS = (process.argv[3] ?? '1440,1024,768,375').split(',').map(Number);
const only = (process.argv[2] ?? Object.keys(ROLES).join(',')).split(',');

if (!PASSWORD) { console.error('QA_PASSWORD не задан'); process.exit(2); }

const b = await launch(PORT);
const report = [];
const slug = (u) => u.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'root';

try {
    for (const role of only) {
        const cfg = ROLES[role];
        // отдельный профиль на роль: выходим из предыдущей сессии
        const p = await newPage(PORT, { width: 1440, height: 900 });
        await p.send('Network.clearBrowserCookies');
        await p.goto(BASE + '/login', 800); await p.waitFor("!!document.querySelector('input[name=email]')", 15000);
        await p.eval(`(() => { document.querySelector('input[name=email]').value=${JSON.stringify(cfg.email)}; document.querySelector('input[name=password]').value=${JSON.stringify(PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
        await p.sleep(2500);
        const landed = await p.eval('location.pathname');
        console.log(`[${role}] после входа: ${landed}`);

        // id пользователя для страниц show/edit — первый пользователь из списка (только админ)
        let uid = null;
        if (role === 'admin') {
            await p.goto(BASE + '/admin/users', 800);
            uid = await p.eval(`(document.querySelector('a[href*="/admin/users/"][href$="/edit"]')?.getAttribute('href') || '').match(/users\\/(\\d+)/)?.[1] ?? null`);
        }

        for (const w of WIDTHS) {
            await p.viewport(w, w <= 480 ? 800 : 900, w <= 480);
            for (const raw of (process.env.QA_OPEN ? process.env.QA_OPEN.split(",").map((s) => "/" + s) : cfg.open)) {
                const url = raw.replace(':uid', uid ?? '1');
                const before = p.logs.length;
                const netBefore = p.net.length;
                await p.goto(BASE + url, 1400);
                const info = await p.eval(`(() => ({
                    path: location.pathname,
                    title: document.title,
                    sw: document.documentElement.scrollWidth,
                    iw: window.innerWidth,
                    h1: (document.querySelector('h1')?.textContent || '').trim().slice(0, 80),
                    broken: [...document.images].filter(i => i.complete && i.naturalWidth === 0).length,
                    wide: [...document.querySelectorAll('body *')].filter(e => { const r = e.getBoundingClientRect(); return r.width > 0 && r.right > window.innerWidth + 1 && !e.closest('.overflow-x-auto, .table-scroll, .scroll-slim, [data-allow-x]') && getComputedStyle(e).position !== 'fixed'; }).slice(0, 4).map(e => e.tagName + '.' + String(e.className).slice(0, 60)),
                }))()`);
                const errs = p.logs.slice(before).filter((l) => /error|exception/.test(l.type) && !/Boost|browser logger/i.test(l.text));
                const bad = p.net.slice(netBefore).filter((n) => n.failed || (n.status >= 400 && !/favicon/.test(n.url)));
                const file = `${role}__${slug(url)}__${w}.png`;
                const fullH = Math.min(4200, await p.eval('Math.max(document.documentElement.scrollHeight, 600)')); await p.viewport(w, fullH, w <= 480); await p.sleep(250);
                const shot = await p.send('Page.captureScreenshot', { format: 'png' }); await p.viewport(w, w <= 480 ? 800 : 900, w <= 480);
                fs.writeFileSync(path.join(OUT, file), Buffer.from(shot.data, 'base64'));
                report.push({ role, url, w, ...info, overflowX: info.sw > info.iw + 1, errs: errs.map((e) => e.text.slice(0, 160)), bad: bad.map((n) => `${n.status ?? n.failed} ${String(n.url).slice(0, 80)}`), file });
                console.log(`${role} ${w} ${url} -> ${info.path} ovfX=${info.sw > info.iw + 1} ${info.sw}/${info.iw} errs=${errs.length} bad=${bad.length}${info.wide.length ? ' wide=' + info.wide.join(',') : ''}`);
            }
        }

        // закрытые страницы: только на одной ширине
        await p.viewport(1440, 900);
        for (const url of (process.env.QA_OPEN ? [] : cfg.closed)) {
            const resp = await p.eval(`fetch(${JSON.stringify(BASE + url)}, { redirect: 'manual', credentials: 'same-origin' }).then(r => r.status + ':' + r.type)`);
            report.push({ role, url, closed: resp });
            console.log(`${role} ЗАКРЫТО ${url} -> ${resp}`);
        }
        p.close();
    }
} finally {
    fs.writeFileSync(path.join(OUT, `report_${Date.now()}.json`), JSON.stringify(report, null, 1));
    b.close();
}
process.exit(0);

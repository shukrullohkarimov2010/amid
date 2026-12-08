// Меню диалога «···», баннер в панели «Показатели», очистка/передача/удаление — QA-схема.
// Запуск: QA_PASSWORD=... QA_OUT=<папка> node chat_menu_check.mjs [ширина]
import fs from 'node:fs';
import path from 'node:path';
import { launch, newPage } from './cdp.mjs';

const B = process.env.QA_BASE ?? 'http://127.0.0.1:8091';
const out = process.env.QA_OUT ?? path.resolve('shots_c');
const w = Number(process.argv[2] ?? 1440);
const port = 9700 + Math.floor(Math.random() * 90);
const b = await launch(port);
const p = await newPage(port, { width: w, height: w < 600 ? 800 : 900, mobile: w < 600 });
await p.send('Network.setBlockedURLs', { urls: ['*fonts.bunny.net*'] });
const ready = () => p.waitFor('!!document.body && document.readyState === "complete"', 20000);
const shot = async (name) => {
    const r = await p.send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(out, `${name}_${w}.png`), Buffer.from(r.data, 'base64'));
};
const log = (...a) => console.log(w, ...a);

await p.goto(B + '/login', 500); await ready();
await p.eval(`(() => { document.querySelector('input[name=email]').value='qa-admin@example.test'; document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
await p.sleep(3000);
await p.goto(B + '/chat', 500); await ready();
await p.waitFor(`document.querySelectorAll('.chat-history-card').length > 0`, 15000);
// На узком экране панель чатов может быть свёрнута: раскрыть.
await p.eval(`(() => { const l = document.querySelector('.chat-layout'); if (l && l.classList.contains('sidebar-collapsed')) document.getElementById('expand-sidebar')?.click(); })()`);
await p.sleep(800);

// Журнал запросов и подтверждений: confirm всегда «да»; share-запрос перехватывается и не уходит на сервер.
await p.eval(`(() => {
  window.__confirms = []; window.confirm = (m) => { window.__confirms.push(m); return true; };
  window.__shareCalls = []; const orig = window.fetch.bind(window);
  window.fetch = (url, opts) => {
    if (String(url).includes('/share')) { window.__shareCalls.push(String(url)); return Promise.resolve(new Response('{}', { status: 422, headers: { 'Content-Type': 'application/json' } })); }
    return orig(url, opts);
  };
})()`);

// баннер
const banner = await p.eval(`(() => { const b = document.getElementById('source-banner'); return { inPanel: !!b?.closest('#dashboard-panel'), hidden: b?.classList.contains('hidden'), text: b?.innerText.slice(0, 80), visible: b?.offsetParent !== null }; })()`);
log('баннер', JSON.stringify(banner));
await shot('menu_0_banner');

// первая карточка: меню
const firstId = await p.eval(`document.querySelector('.chat-history-card').dataset.chatId`);
const countBefore = await p.eval(`document.querySelectorAll('.chat-history-card').length`);
await p.eval(`document.querySelector('.chat-history-card .chat-history-menu-toggle').click()`);
await p.sleep(400);
const menu = await p.eval(`(() => { const m = document.querySelector('.chat-history-card [data-menu]'); const r = m.getBoundingClientRect(); return { open: !m.classList.contains('hidden'), items: [...m.querySelectorAll('[role=menuitem]')].map(x => x.textContent.trim()), sep: !!m.querySelector('[role=separator]'), inViewport: r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight, rect: [Math.round(r.left), Math.round(r.top), Math.round(r.right), Math.round(r.bottom)] }; })()`);
log('меню', JSON.stringify(menu));
await shot('menu_1_open');

// Передать
await p.eval(`document.querySelector('.chat-history-card [data-action=share]').click()`);
await p.sleep(700);
const share = await p.eval(`({ open: !document.getElementById('share-modal').classList.contains('hidden') })`);
await shot('menu_2_share');
await p.eval(`(() => { const i = document.getElementById('share-search'); i.value = 'qa'; i.dispatchEvent(new Event('input', { bubbles: true })); })()`);
await p.sleep(1500);
await p.eval(`(() => { const rows = document.querySelectorAll('#share-results button'); if (rows[0]) rows[0].click(); })()`);
await p.sleep(600);
const shareCalls = await p.eval(`window.__shareCalls`);
log('передать', JSON.stringify(share), 'запрос на', JSON.stringify(shareCalls), 'ожидался id', firstId);
await p.eval(`document.getElementById('share-cancel').click()`);

// Очистить диалог: открыть диалог, очистить
await p.eval(`document.querySelector('.chat-history-card .chat-history-open').click()`);
await p.waitFor(`document.querySelectorAll('#chat-messages .chat-message').length >= 1`, 8000);
await p.sleep(800);
const msgsBefore = await p.eval(`document.querySelectorAll('#chat-messages .chat-message').length`);
await p.eval(`document.querySelector('.chat-history-card .chat-history-menu-toggle').click()`);
await p.sleep(200);
await p.eval(`document.querySelector('.chat-history-card [data-action=clear]').click()`);
await p.sleep(1500);
const afterClear = await p.eval(`({ msgs: document.querySelectorAll('#chat-messages .chat-message').length, cards: document.querySelectorAll('.chat-history-card').length, still: !!document.querySelector('[data-chat-id="${firstId}"]'), title: document.querySelector('[data-chat-id="${firstId}"] .font-semibold')?.textContent, confirm: window.__confirms.at(-1) })`);
log('очистить: сообщений было', msgsBefore, '->', JSON.stringify(afterClear), 'карточек было', countBefore);
await shot('menu_3_cleared');

// Удалить (тот же диалог)
await p.eval(`document.querySelector('[data-chat-id="${firstId}"] .chat-history-menu-toggle').click()`);
await p.sleep(200);
await p.eval(`document.querySelector('[data-chat-id="${firstId}"] [data-action=delete]').click()`);
await p.sleep(1500);
const afterDelete = await p.eval(`({ gone: !document.querySelector('[data-chat-id="${firstId}"]'), cards: document.querySelectorAll('.chat-history-card').length })`);
log('удалить', JSON.stringify(afterDelete));
await shot('menu_4_deleted');

const errs = p.logs.filter((l) => /error|exception/.test(l.type) && !/fonts\.bunny|ERR_BLOCKED|422/i.test(l.text)).map((l) => l.text.slice(0, 140));
log('ошибки консоли', JSON.stringify(errs));
b.close();
process.exit(0);

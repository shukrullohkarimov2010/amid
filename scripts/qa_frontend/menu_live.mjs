// Агент I: меню диалога «⋯» на настоящем ответе: Открыть / Переименовать / Передать / Очистить диалог / Удалить.
// node menu_live.mjs <id беседы> [ширина]
import { launch, newPage } from './cdp.mjs';
const B = process.env.QA_BASE; const id = process.argv[2]; const W = Number(process.argv[3] ?? 1440);
const port = 9600 + Math.floor(Math.random() * 40);
const b = await launch(port); const p = await newPage(port, { width: W, height: 900, mobile: W < 600 });
await p.send('Network.setBlockedURLs', { urls: ['*fonts.bunny.net*'] });
await p.goto(B + '/login', 800); await p.waitFor("!!document.querySelector('input[name=email]')", 20000);
await p.eval(`(() => { document.querySelector('input[name=email]').value='qa-admin@example.test'; document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
await p.sleep(2500); await p.goto(B + '/chat', 2500);
await p.eval(`(() => { const l = document.querySelector('.chat-layout'); if (l && l.classList.contains('sidebar-collapsed')) document.getElementById('expand-sidebar')?.click(); window.confirm = () => true; window.prompt = () => 'Переименовано QA «<b>x</b>»'; })()`);
await p.sleep(500);
const sel = `[data-chat-id="${id}"]`;
const menu = async (action) => { await p.eval(`document.querySelector('${sel} .chat-history-menu-toggle').click()`); await p.sleep(250); await p.eval(`document.querySelector('${sel} [data-action=${action}]').click()`); await p.sleep(1200); };
const state = () => p.eval(`(async () => { const c = await (await fetch('/chat/conversations/${id}', { headers: { Accept: 'application/json' } })).json().catch(() => null); return { apiTitle: c?.title ?? c?.conversation?.title, apiMessages: c?.messages?.length ?? null, domTitle: document.querySelector('${sel} .font-semibold')?.textContent, dom: document.querySelectorAll('#chat-messages .chat-message').length, widgets: document.querySelectorAll('.ai-widget').length, cards: document.querySelectorAll('.chat-history-card').length, exists: !!document.querySelector('${sel}') }; })()`);
console.log('start', JSON.stringify(await state()));
const items = await (async () => { await p.eval(`document.querySelector('${sel} .chat-history-menu-toggle').click()`); await p.sleep(250); const r = await p.eval(`[...document.querySelectorAll('${sel} [role=menuitem]')].map(x => x.textContent.trim())`); await p.eval(`document.body.click()`); return r; })();
console.log('menu items', JSON.stringify(items));
await menu('open'); console.log('open', JSON.stringify(await state()));
await menu('rename'); console.log('rename', JSON.stringify(await state()));
await menu('share'); console.log('share modal', JSON.stringify(await p.eval(`({ open: !document.getElementById('share-modal').classList.contains('hidden') })`))); await p.shot('menu_share.png');
await p.eval(`document.getElementById('share-cancel').click()`); await p.sleep(300);
await menu('clear'); console.log('clear', JSON.stringify(await state())); await p.shot('menu_clear.png');
await menu('delete'); console.log('delete', JSON.stringify(await state()));
console.log('errors', JSON.stringify(p.logs.filter((l) => /error|exception/.test(l.type) && !/Boost|bunny|BLOCKED/.test(l.text)).map((l) => l.text.slice(0, 150))), 'net>=400', JSON.stringify(p.net.filter((x) => x.status >= 400)));
b.close(); process.exit(0);

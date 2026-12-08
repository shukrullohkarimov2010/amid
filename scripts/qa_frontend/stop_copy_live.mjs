// Агент I: «Остановить» и «Копировать» на настоящем ответе (1 вопрос к LLM).
import { launch, newPage } from './cdp.mjs';
const B = process.env.QA_BASE; const port = 9560 + Math.floor(Math.random() * 40);
const b = await launch(port); const p = await newPage(port, { width: 1440, height: 900 });
await p.send('Network.setBlockedURLs', { urls: ['*fonts.bunny.net*'] });
await p.goto(B + '/login', 800); await p.waitFor("!!document.querySelector('input[name=email]')", 20000);
await p.eval(`(() => { document.querySelector('input[name=email]').value='qa-admin@example.test'; document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
await p.sleep(2500); await p.goto(B + '/chat', 2500);
await p.eval(`document.getElementById('new-chat').click()`); await p.sleep(400);
const ask = (q) => p.eval(`(() => { const i = document.getElementById('query-input'); i.value = ${JSON.stringify(q)}; i.dispatchEvent(new Event('input')); document.getElementById('chat-form').requestSubmit(); })()`);
// 1. Стоп
await ask('Покажи выручку по категориям за октябрь 2026 диаграммой'); await p.sleep(1500);
const during = await p.eval(`({ sending: document.getElementById('send-button').classList.contains('sending'), label: document.getElementById('send-button').getAttribute('aria-label'), disabled: document.getElementById('query-input').disabled, stages: [...document.querySelectorAll('.agent-stages li')].map(l => l.textContent.trim()) })`);
await p.shot('stop_during.png');
await p.eval(`document.getElementById('send-button').click()`); const tStop = Date.now(); let released = null; for (let i = 0; i < 120; i++) { await p.sleep(250); if (!(await p.eval(`document.getElementById('send-button').classList.contains('sending')`))) { released = Date.now() - tStop; break; } } console.log('released after ms', released);
const after = await p.eval(`({ sending: document.getElementById('send-button').classList.contains('sending'), disabled: document.getElementById('query-input').disabled, value: document.getElementById('query-input').value, banner: document.getElementById('chat-error').textContent.trim(), msgs: [...document.querySelectorAll('.chat-message')].map(m => m.className.replace('message-enter-active','').trim() + ': ' + m.innerText.slice(0, 80).replace(/\s+/g, ' ')) })`);
console.log('STOP during', JSON.stringify(during)); console.log('STOP after', JSON.stringify(after)); await p.shot('stop_after.png');
// 2. Повторить вопрос до конца и скопировать
await p.eval(`document.getElementById('new-chat').click()`); await p.sleep(400);
await ask('Привет');
for (let i = 0; i < 80; i++) { await p.sleep(500); if (!(await p.eval(`document.getElementById('send-button').classList.contains('sending')`)) && i > 4) break; }
await p.sleep(1200);
await p.eval(`(() => { window.__copied = null; const orig = navigator.clipboard && navigator.clipboard.writeText; try { Object.defineProperty(navigator, 'clipboard', { value: { writeText: (t) => { window.__copied = t; return Promise.resolve(); } }, configurable: true }); } catch (e) {} })()`);
const copyBtn = await p.eval(`(() => { const b = [...document.querySelectorAll('.chat-message.ai button')].find(x => /Копировать/.test(x.textContent)); if (!b) return null; b.click(); return b.textContent.trim(); })()`);
await p.sleep(600);
console.log('COPY', JSON.stringify(await p.eval(`({ text: window.__copied, btn: [...document.querySelectorAll('.chat-message.ai button')].map(x => x.textContent.trim()).filter(Boolean), answer: [...document.querySelectorAll('.chat-message.ai .chat-text')].pop()?.innerText.slice(0, 200) })`)), 'clicked:', copyBtn);
await p.shot('copy_after.png');
console.log('errors', JSON.stringify(p.logs.filter((l) => /error|exception/.test(l.type) && !/Boost|bunny|BLOCKED/.test(l.text)).map((l) => l.text.slice(0, 150))));
b.close(); process.exit(0);

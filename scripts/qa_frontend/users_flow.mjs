// Сквозная проверка управления пользователями в QA-схеме: создание -> правка -> удаление через модальное окно.
import fs from 'node:fs';
import { launch, newPage } from './cdp.mjs';
const B = process.env.QA_BASE ?? 'http://127.0.0.1:8002';
const OUT = process.env.QA_OUT ?? '.';
const b = await launch(9370); const p = await newPage(9370, { width: 1440, height: 900 });
await p.goto(B + '/login', 500); await p.waitFor("!!document.querySelector('input[name=email]')", 20000);
await p.eval(`(()=>{document.querySelector('input[name=email]').value='qa-admin@example.test';document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)};document.querySelector('form[action$="/login"]').submit();})()`);
await p.sleep(3000);
const ok = (name, v) => console.log((v ? 'OK   ' : 'FAIL ') + name);
// 1. ошибка валидации при создании
await p.goto(B + '/admin/users/create', 1500);
await p.eval(`(()=>{document.querySelector('#name').value='UI Flow';document.querySelector('#email').value='ui-flow@example.test';document.querySelector('#role').value='client';document.querySelector('#password').value='short';document.querySelector('#password_confirmation').value='other';document.querySelector('form[action$="/admin/users"]').submit();})()`);
await p.sleep(2500);
ok('ошибка пароля показана', await p.eval(`!!document.querySelector('#password') && document.querySelector('.field-error') !== null`));
ok('old(name) сохранён', await p.eval(`document.querySelector('#name').value === 'UI Flow'`));
// 2. успешное создание
await p.eval(`(()=>{document.querySelector('#password').value='UiFlowPass!2026x';document.querySelector('#password_confirmation').value='UiFlowPass!2026x';document.querySelector('form[action$="/admin/users"]').submit();})()`);
await p.sleep(3000);
ok('после создания редирект на список', (await p.eval('location.pathname')) === '/admin/users');
ok('статус показан', await p.eval(`document.body.innerText.includes('Пользователь успешно создан')`));
// 3. модальное окно удаления
const id = await p.eval(`[...document.querySelectorAll('tr')].find(r => r.innerText.includes('ui-flow@example.test'))?.querySelector('form[id^=delete-user-]')?.id`);
ok('строка нового пользователя найдена', !!id);
await p.eval(`document.getElementById(${JSON.stringify(id)}).querySelector('button').click()`);
await p.sleep(700);
ok('модальное окно открылось', await p.eval(`[...document.querySelectorAll('[role=dialog]')].some(d => d.offsetParent !== null && d.innerText.includes('UI Flow'))`));
const s = await p.send('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(OUT + '/users_modal.png', Buffer.from(s.data, 'base64'));
await p.eval(`[...document.querySelectorAll('[role=dialog] button')].find(x => x.innerText.trim() === 'Отмена').click()`);
await p.sleep(500);
ok('отмена закрывает окно', await p.eval(`![...document.querySelectorAll('[role=dialog]')].some(d => d.offsetParent !== null)`));
await p.eval(`document.getElementById(${JSON.stringify(id)}).querySelector('button').click()`);
await p.sleep(600);
await p.eval(`[...document.querySelectorAll('[role=dialog] button')].find(x => x.innerText.trim() === 'Удалить').click()`);
await p.sleep(3000);
ok('пользователь удалён', await p.eval(`document.body.innerText.includes('Пользователь удалён') && !document.body.innerText.includes('ui-flow@example.test')`));
// 4. мобильный список
await p.viewport(375, 800, true); await p.goto(B + '/admin/users', 1500);
const fullH = await p.eval('document.documentElement.scrollHeight'); await p.viewport(375, fullH, true); await p.sleep(300);
const s2 = await p.send('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(OUT + '/users_375.png', Buffer.from(s2.data, 'base64'));
ok('375: нет горизонтальной прокрутки', await p.eval('document.documentElement.scrollWidth <= window.innerWidth + 1'));
console.log('console errors:', JSON.stringify(p.logs.filter(l => /error|exception/.test(l.type)).map(l => l.text.slice(0, 120))));
b.close(); process.exit(0);

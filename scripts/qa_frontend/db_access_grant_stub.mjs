import { launch, newPage } from 'file:///C:/OSPanel/home/Amid-AI-peredprodacshen/scripts/qa_frontend/cdp.mjs';
import fs from 'node:fs';
const OUT = (process.env.OUT ?? 'qa_out'); fs.mkdirSync(OUT, { recursive: true });
const B = 'http://127.0.0.1:8013';
const b = await launch(9357);
const p = await newPage(9357, { width: 1440, height: 900 });
let vp = { w: 1440, h: 900, m: false };
const shot = async (n) => {
    await p.sleep(1500);
    const h = await p.eval('Math.min(document.documentElement.scrollHeight, 4000)');
    await p.send('Emulation.setDeviceMetricsOverride', { width: vp.w, height: Math.max(h, vp.h), deviceScaleFactor: 1, mobile: vp.m });
    await p.sleep(300);
    const r = await p.send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(`${OUT}/${n}.png`, Buffer.from(r.data, 'base64'));
    await p.send('Emulation.setDeviceMetricsOverride', { width: vp.w, height: vp.h, deviceScaleFactor: 1, mobile: vp.m });
};
const results = [];
const check = (n, ok, x = '') => { results.push(!!ok); console.log(ok ? 'OK  ' : 'FAIL', n, x); };
const setVal = (sel, v) => p.eval(`(() => { const e = document.querySelector(${JSON.stringify(sel)}); e.value = ${JSON.stringify(v)}; e.dispatchEvent(new Event('input', {bubbles:true})); e.dispatchEvent(new Event('change', {bubbles:true})); })()`);

await p.send('Network.clearBrowserCookies');
await p.goto(B + '/login', 800);
await p.waitFor("!!document.querySelector('input[name=email]')", 20000);
await p.eval(`(() => { document.querySelector('input[name=email]').value='qa-admin@example.test'; document.querySelector('input[name=password]').value=${JSON.stringify(process.env.QA_PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
await p.sleep(3500);

const STUB = String.raw`(() => {
  window.__calls = [];
  let tests = 0;
  const grant = { driver: window.__driver || 'mysql', database: 'distributor_warehouse_test', username: 'qa_noperm', account_host: '%', sql: "GRANT SELECT ON \x60distributor_warehouse_test\x60.* TO 'qa_noperm'@'%';\nFLUSH PRIVILEGES;" };
  const json = (o, s = 200) => new Response(JSON.stringify(o), { status: s, headers: { 'Content-Type': 'application/json' } });
  window.fetch = async (url, opts) => {
    const body = opts && opts.body ? JSON.parse(opts.body) : null;
    window.__calls.push({ url: String(url).replace(location.origin, ''), keys: body ? Object.keys(body) : [] });
    if (/\/test$|mysql-test$/.test(url)) {
      tests++;
      return tests === 1
        ? json({ ok: false, success: false, message: 'Доступ к базе запрещён: у учётной записи нет прав на эту базу.', warnings: [], hasWritePrivileges: false, tables: null, needs_grant: true, grant: Object.assign({}, grant, { driver: window.__driver || 'mysql' }) })
        : json({ ok: true, success: true, message: 'Соединение установлено. Таблиц в базе: 5.', warnings: [], hasWritePrivileges: false, tables: 5 });
    }
    if (/\/grant$/.test(url)) {
      return window.__grantFail
        ? json({ ok: false, message: 'Учётной записи qa_noperm не существует: создайте её командой из блока выше.' }, 422)
        : json({ ok: true, message: 'Права выданы.', executed_sql: "GRANT SELECT ON \x60distributor_warehouse_test\x60.* TO 'qa_noperm'@'%'", probe: { ok: true, message: 'Соединение установлено. Таблиц в базе: 5.' } });
    }
    return json({}, 404);
  };
})()`;

const page = process.env.PAGE ?? 'show';
for (const [w, m] of [[1440, false], [375, true]]) {
    vp = { w, h: 900, m };
    await p.viewport(w, 900, m);
    await p.goto(B + (page === 'show' ? '/db-access/12' : '/one-c'), 2000);
    await p.eval(STUB);
    if (process.env.FORCE_URL) { await p.eval("(() => { const d = Alpine.$data(document.querySelector('.dba-grant')); d.grantUrl = d.grantUrl || (location.pathname + '/grant'); })()"); }
    const testBtn = page === 'show' ? '#dba-approve-form button[type=button].btn-secondary' : '#test-mysql';
    if (page === 'show') { await setVal('#dba-username', 'qa_noperm'); await setVal('#dba-password', 'stub-pass'); }
    await p.eval(`document.querySelector(${JSON.stringify(testBtn)}).click()`);
    await p.waitFor("!!document.querySelector('.dba-grant-card')", 8000);
    check(`${page}@${w}: блок «Нет прав на базу» появился`, await p.eval("!!document.querySelector('.dba-grant-card')"));
    check(`${page}@${w}: без горизонтальной прокрутки`, (await p.eval('document.documentElement.scrollWidth - document.documentElement.clientWidth')) <= 0);
    await shot(`${page}_${w}_1_block`);
    await p.eval(`[...document.querySelectorAll('.dba-grant-card button')].find(b => /Показать SQL/.test(b.textContent)).click()`);
    await p.sleep(300);
    check(`${page}@${w}: SQL виден`, (await p.eval("document.querySelector('#dba-grant-sql pre')?.innerText ?? ''")).includes('GRANT SELECT'));
    await shot(`${page}_${w}_2_sql`);
    const canExec = await p.eval(`[...document.querySelectorAll('.dba-grant-card button')].some(b => /Выдать права здесь/.test(b.textContent) && b.offsetParent !== null)`);
    console.log('кнопка «Выдать права здесь» видна:', canExec);
    if (!canExec) { continue; }
    await p.eval(`[...document.querySelectorAll('.dba-grant-card button')].find(b => /Выдать права здесь/.test(b.textContent)).click()`);
    await p.sleep(700);
    check(`${page}@${w}: модалка открыта, команда показана`, (await p.eval("document.getElementById('dba-grant-admin-username').closest('[role=dialog]').querySelector('pre')?.innerText ?? ''")).includes("'qa_noperm'@'%'"));
    check(`${page}@${w}: модалка вынесена в body (вне формы)`, await p.eval("(() => { const d = document.getElementById('dba-grant-admin-username').closest('[role=dialog]'); return !!d && !d.closest('form#dba-approve-form') && !d.closest('form#one-c-form'); })()"));
    check(`${page}@${w}: фокус внутри модалки`, await p.eval("!!document.activeElement?.closest('[role=dialog]')"), await p.eval("document.activeElement?.id || document.activeElement?.tagName"));
    await shot(`${page}_${w}_3_modal`);
    await setVal('#dba-grant-admin-username', 'root_admin');
    await p.eval(`document.getElementById('dba-grant-admin-password').value = 'S3cret-Admin'`);
    await p.eval(`document.getElementById('dba-grant-admin-username').closest('[role=dialog]').querySelector('form').requestSubmit()`);
    await p.sleep(300);
    check(`${page}@${w}: без галочки подтверждения запрос не уходит`, !(await p.eval(`window.__calls.some(c => /grant$/.test(c.url))`)));
    await p.eval(`window.__grantFail = true; document.getElementById('dba-grant-confirm').click()`);
    await p.eval(`document.getElementById('dba-grant-admin-username').closest('[role=dialog]').querySelector('form').requestSubmit()`);
    await p.sleep(700);
    check(`${page}@${w}: ошибка показана как есть, пароль очищен`, (await p.eval("document.getElementById('dba-grant-admin-username').closest('[role=dialog]').querySelector('[role=alert]')?.innerText ?? ''")).includes('не существует') && (await p.eval(`document.getElementById('dba-grant-admin-password').value`)) === '');
    await shot(`${page}_${w}_4_modal_error`);
    await p.eval(`window.__grantFail = false; document.getElementById('dba-grant-admin-password').value = 'S3cret-Admin'`);
    await p.eval(`document.getElementById('dba-grant-admin-username').closest('[role=dialog]').querySelector('form').requestSubmit()`);
    await p.sleep(1800);
    const calls = JSON.parse(await p.eval('JSON.stringify(window.__calls)'));
    const grantCall = calls.filter((c) => /grant$/.test(c.url)).pop();
    check(`${page}@${w}: в запрос ушли нужные поля`, grantCall && ['admin_username', 'admin_password', 'target_username', 'account_host', 'confirm'].every((k) => grantCall.keys.includes(k)), grantCall?.url);
    check(`${page}@${w}: после выдачи подключение перепроверено`, calls.filter((c) => /test$/.test(c.url)).length >= 2);
    const txt = await p.eval('document.body.innerText');
    check(`${page}@${w}: зелёный результат «Права выданы» с выполненной командой`, txt.includes('Права выданы') && txt.includes('Выполнено'));
    check(`${page}@${w}: пароль администратора не в странице и не в хранилище`, !(await p.eval(`document.documentElement.outerHTML.includes('S3cret-Admin') || JSON.stringify(localStorage).includes('S3cret') || JSON.stringify(sessionStorage).includes('S3cret')`)) && (await p.eval(`document.getElementById('dba-grant-admin-password').value`)) === '');
    check(`${page}@${w}: без горизонтальной прокрутки в конце`, (await p.eval('document.documentElement.scrollWidth - document.documentElement.clientWidth')) <= 0);
    if ((await p.eval('document.documentElement.scrollWidth - document.documentElement.clientWidth')) > 0) { console.log(await p.eval(`JSON.stringify((() => { const base = document.documentElement.scrollWidth; const out=[]; document.querySelectorAll('body *').forEach(e => { const d=e.style.display; e.style.display='none'; const sw=document.documentElement.scrollWidth; e.style.display=d; if (sw < base) out.push(e.tagName+'.'+String(e.className).slice(0,50)+'->'+sw); }); return out.slice(-6); })())`)); }
    await shot(`${page}_${w}_5_done`);
}
console.log('Итог:', results.filter(Boolean).length, 'из', results.length);
p.close(); b.close(); process.exit(0);

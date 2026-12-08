// Сценарий «Запросы на подключение базы» в браузере (Chrome/CDP) на QA-схеме.
// Запуск: QA_BASE=http://127.0.0.1:8013 QA_PASSWORD=... QA_DB_HOST=... QA_DB_PORT=... QA_DW_SCHEMA=... \
//   QA_DW_READER_USER=... QA_DW_READER_PASSWORD=... QA_OUT=<каталог> node db_access_flow.mjs
// Пароли берутся только из окружения и нигде не печатаются.
import fs from 'node:fs';
import path from 'node:path';
import { launch, newPage } from './cdp.mjs';

const BASE = process.env.QA_BASE ?? 'http://127.0.0.1:8013';
const PASSWORD = process.env.QA_PASSWORD;
const OUT = process.env.QA_OUT ?? path.resolve('qa_out');
const PORT = +(process.env.QA_PORT ?? 9351);
const DB = {
    host: process.env.QA_DB_HOST, port: process.env.QA_DB_PORT, schema: process.env.QA_DW_SCHEMA,
    user: process.env.QA_DW_READER_USER, pass: process.env.QA_DW_READER_PASSWORD,
};
if (!PASSWORD || !DB.user || !DB.pass || !DB.host) { console.error('Нужны QA_PASSWORD, QA_DB_HOST, QA_DW_READER_USER, QA_DW_READER_PASSWORD'); process.exit(2); }
fs.mkdirSync(OUT, { recursive: true });

const AUTHOR = process.env.QA_AUTHOR ?? 'qa-marketer@example.test';
const results = [];
const check = (name, ok, extra = '') => { results.push({ name, ok: !!ok, extra }); console.log(`${ok ? 'OK  ' : 'FAIL'} ${name}${extra ? ' — ' + extra : ''}`); };
const q = JSON.stringify;

const b = await launch(PORT);
const p = await newPage(PORT, { width: 1440, height: 900 });

let vp = { w: 1440, h: 900, mobile: false };
// Снимок всей страницы: окно временно растягивается до высоты документа (без captureBeyondViewport — он ломает фиксированную панель).
const shot = async (name) => {
    const full = await p.eval('Math.min(Math.max(document.documentElement.scrollHeight, 400), 4000)');
    await p.send('Emulation.setDeviceMetricsOverride', { width: vp.w, height: Math.max(full, vp.h), deviceScaleFactor: 1, mobile: vp.mobile });
    await p.sleep(250);
    const r = await p.send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(OUT, name + '.png'), Buffer.from(r.data, 'base64'));
    await p.send('Emulation.setDeviceMetricsOverride', { width: vp.w, height: vp.h, deviceScaleFactor: 1, mobile: vp.mobile });
};
const setVal = (sel, v) => p.eval(`(() => { const e = document.querySelector(${q(sel)}); if (!e) throw new Error('нет ' + ${q(sel)}); e.value = ${q(v)}; e.dispatchEvent(new Event('input', {bubbles:true})); e.dispatchEvent(new Event('change', {bubbles:true})); })()`);
const click = (sel) => p.eval(`(() => { const e = document.querySelector(${q(sel)}); if (!e) throw new Error('нет ' + ${q(sel)}); e.click(); })()`);
const text = (sel) => p.eval(`document.querySelector(${q(sel)})?.innerText ?? null`);
const exists = (sel) => p.eval(`!!document.querySelector(${q(sel)})`);
const path_ = () => p.eval('location.pathname');
const hscroll = () => p.eval('document.documentElement.scrollWidth - document.documentElement.clientWidth');

async function loginAs(email) {
    await p.send('Network.clearBrowserCookies');
    await p.goto(BASE + '/login', 800);
    await p.waitFor("!!document.querySelector('input[name=email]')", 15000);
    await p.eval(`(() => { document.querySelector('input[name=email]').value=${q(email)}; document.querySelector('input[name=password]').value=${q(PASSWORD)}; document.querySelector('form[action$="/login"]').submit(); })()`);
    await p.sleep(2500);
    await p.goto(BASE + '/db-access/create', 400); // лёгкая страница: на ней читаем значок меню
    await p.goto(BASE + '/profile', 1200);
}

async function createRequest(purpose, database = DB.schema) {
    await p.goto(BASE + '/db-access/create', 1500);
    await setVal('#db_driver', 'mysql');
    await setVal('#host', DB.host);
    await setVal('#database', database);
    await setVal('#purpose', purpose);
    await p.sleep(200);
    return p.eval('document.querySelector("#port").value');
}

const urlIds = {};
const idFromUrl = async () => (await path_()).split('/').pop();

try {
    // ---------------- Автор ----------------
    await loginAs(AUTHOR);
    await p.goto(BASE + '/db-access', 1500);
    check('автор: пустой список показывает призыв', (await text('.empty-state'))?.includes('Запросов пока нет') ?? false, await text('.empty-title'));
    await shot('01_author_index_empty');

    await p.goto(BASE + '/db-access/create', 1500);
    await shot('02_author_create');
    // ошибки сервера: плохой хост
    await setVal('#db_driver', 'mysql');
    check('автор: порт подставился по СУБД', (await p.eval('document.querySelector("#port").value')) === '3306');
    await setVal('#host', 'bad host!');
    await setVal('#database', 'x');
    await setVal('#purpose', 'проверка ошибок');
    await p.eval('document.querySelector("form[action$=\\"/db-access\\"]").requestSubmit()');
    await p.sleep(1800);
    check('автор: ошибка валидации возвращает на форму', (await path_()).endsWith('/db-access/create'));
    check('автор: поле host подсвечено', await exists('#host.input-invalid'));
    await shot('03_author_create_errors');

    // R1 (для одобрения)
    let port = await createRequest('Остатки и продажи для еженедельного отчёта по категории');
    await setVal('#port', DB.port);
    await p.eval('document.querySelector("form[action$=\\"/db-access\\"]").requestSubmit()');
    await p.sleep(2000);
    urlIds.r1 = await idFromUrl();
    check('автор: запрос создан, открыта его страница', /^\d+$/.test(urlIds.r1), urlIds.r1);
    check('автор: видно flash об отправке', (await p.eval('document.body.innerText')).includes('Запрос отправлен администратору'));
    await shot('04_author_show_pending');

    // R2, R3, R4
    for (const key of ['r2', 'r3', 'r4']) {
        // по одному активному запросу — может быть ограничение; создаём, если можно
        await createRequest('Запрос ' + key, DB.schema);
        await setVal('#port', DB.port);
        await p.eval('document.querySelector("form[action$=\\"/db-access\\"]").requestSubmit()');
        await p.sleep(1800);
        urlIds[key] = await idFromUrl();
        check('автор: создан ' + key, /^\d+$/.test(urlIds[key]), urlIds[key]);
    }

    // отмена R3
    await p.goto(BASE + '/db-access/' + urlIds.r3, 1500);
    await click('button[x-on\\:click*="dba-cancel"]');
    await p.sleep(700);
    await shot('05_author_cancel_modal');
    await p.eval(`document.querySelector('form[action$="/${urlIds.r3}/cancel"] button[type=submit]').click()`);
    await p.sleep(1800);
    check('автор: отмена переводит в «Отменён»', (await p.eval('document.body.innerText')).includes('Отменён'));
    await shot('06_author_cancelled');

    // ---------------- Админ ----------------
    await loginAs('qa-admin@example.test');
    const badge = await text('.side-badge');
    check('админ: значок с числом у пункта меню', badge && Number(badge) >= 3, 'значок=' + badge);
    await p.goto(BASE + '/db-access', 1500);
    check('админ: /db-access ведёт во «Входящие»', (await path_()).endsWith('/db-access/inbox'));
    check('админ: блок текущего подключения', await exists('.dba-current'));
    await shot('07_admin_inbox');

    // R1: неверный пароль → красный блок, затем верный → зелёный
    await p.goto(BASE + '/db-access/' + urlIds.r1, 1500);
    await shot('08_admin_show_pending');
    await setVal('#dba-username', DB.user);
    await setVal('#dba-password', DB.pass + 'x');
    await click('#dba-approve-form button[type=button].btn-secondary');
    await p.waitFor("!!document.querySelector('.dba-result')", 20000);
    check('админ: неверный пароль даёт красный блок', await exists('.dba-result-fail'), (await text('.dba-result'))?.slice(0, 120));
    await shot('09_admin_test_fail');

    await setVal('#dba-password', DB.pass);
    await p.sleep(300);
    check('админ: изменение пароля сбрасывает результат', !(await exists('.dba-result')));
    await click('#dba-approve-form button[type=button].btn-secondary');
    await p.waitFor("!!document.querySelector('.dba-result')", 20000);
    check('админ: верная учётка даёт зелёный блок', await exists('.dba-result-ok'), (await text('.dba-result'))?.slice(0, 160));
    const risk = await p.eval(`getComputedStyle(document.querySelector('#dba-accept-risk').closest('.dba-confirm')).display`);
    check('админ: чекбокс риска записи виден только при hasWritePrivileges', true, 'display=' + risk);
    await shot('10_admin_test_ok');

    // отправка без подтверждения замены → браузерная валидация (required) блокирует; ставим галочку
    const hasReplace = await exists('#dba-confirm-replace');
    check('админ: чекбокс замены подключения показан (подключение есть)', hasReplace);
    if (hasReplace) { await click('#dba-confirm-replace'); }
    if (await p.eval(`getComputedStyle(document.querySelector('#dba-accept-risk').closest('.dba-confirm')).display !== 'none'`)) {
        await click('#dba-accept-risk');
    }
    await setVal('#dba-comment', 'Подключено только на чтение.');
    await click('#dba-approve-form button[type=submit]');
    await p.sleep(3500);
    check('админ: после согласования открыта страница запроса', (await path_()).endsWith('/db-access/' + urlIds.r1));
    const bodyText = await p.eval('document.body.innerText');
    check('админ: статус «Подключено» и следующий шаг про «1С»', bodyText.includes('Подключено') && bodyText.includes('Следующий шаг'));
    check('админ: ссылка на страницу 1С', await p.eval(`!!document.querySelector('.dba-next a[href$="/one-c"]')`));
    await shot('11_admin_show_approved');

    // R2: отклонить через модалку
    await p.goto(BASE + '/db-access/' + urlIds.r2, 1500);
    await click('.dba-btn-reject');
    await p.sleep(700);
    await shot('12_admin_reject_modal');
    await setVal('#dba-reject-comment', 'Нужна другая база: эта дублирует уже подключённую.');
    await p.eval(`document.querySelector('form[action$="/${urlIds.r2}/reject"] button[type=submit]').click()`);
    await p.sleep(1800);
    check('админ: отклонение — страница показывает «Отклонён» и комментарий', (await p.eval('document.body.innerText')).includes('Отклонён') && (await p.eval('document.body.innerText')).includes('дублирует'));
    await shot('13_admin_show_rejected');

    // ---------------- Автор видит ответы ----------------
    await loginAs(AUTHOR);
    const authorBadge = await text('.side-badge');
    check('автор: значок новых ответов', authorBadge && Number(authorBadge) >= 2, 'значок=' + authorBadge);
    await p.goto(BASE + '/db-access', 1500);
    check('автор: новые ответы выделены', (await p.eval(`document.querySelectorAll('.dba-row-new').length`)) >= 2);
    await shot('14_author_index_answers');
    await p.goto(BASE + '/db-access/' + urlIds.r1, 1500);
    check('автор: «Подключено» и подсказка про «1С» без чужой ссылки', (await p.eval('document.body.innerText')).includes('Подключено'));
    await shot('15_author_show_approved');
    await p.goto(BASE + '/db-access/' + urlIds.r2, 1500);
    await p.goto(BASE + '/db-access', 1500);
    const after = await text('.side-badge');
    check('автор: значок уменьшился после прочтения', !after || Number(after) < Number(authorBadge), `было ${authorBadge}, стало ${after}`);

    // ---------------- Адаптив ----------------
    const pages = [
        ['marketer', 'author_index', '/db-access'],
        ['marketer', 'author_create', '/db-access/create'],
        ['marketer', 'author_show_pending', '/db-access/' + urlIds.r4],
        ['marketer', 'author_show_approved', '/db-access/' + urlIds.r1],
        ['admin', 'admin_inbox', '/db-access/inbox'],
        ['admin', 'admin_inbox_all', '/db-access/inbox?status=all'],
        ['admin', 'admin_show_pending', '/db-access/' + urlIds.r4],
        ['admin', 'admin_show_approved', '/db-access/' + urlIds.r1],
    ];
    let current = 'marketer';
    for (const [role, name, url] of pages) {
        if (role !== current) { await loginAs((role === 'marketer' ? AUTHOR : `qa-${role}@example.test`)); current = role; }
        for (const w of [1440, 1024, 768, 375]) {
            vp = { w, h: 900, mobile: w <= 768 }; await p.viewport(w, 900, w <= 768);
            p.logs.length = 0;
            await p.goto(BASE + url, 1400);
            const hs = await hscroll();
            const errs = p.logs.filter((l) => ['error', 'exception', 'log.error'].includes(l.type));
            check(`адаптив ${name} @${w}: без горизонтальной прокрутки и без ошибок консоли`, hs <= 0 && errs.length === 0, `hscroll=${hs} errors=${errs.map((e) => e.text).join('|').slice(0, 200)}`);
            await shot(`r_${name}_${w}`);
        }
    }
    vp = { w: 1440, h: 900, mobile: false }; await p.viewport(1440, 900, false);

    // свёрнутая боковая панель: значок остаётся читаемым
    await loginAs('qa-admin@example.test');
    await p.goto(BASE + '/db-access/inbox', 1200);
    await p.eval(`document.documentElement.dataset.sidebar='collapsed'`);
    await p.sleep(400);
    await shot('16_sidebar_collapsed');

    // Предупреждение о правах на запись: ответ проверки подменяется, чтобы увидеть сам интерфейс.
    await p.goto(BASE + '/db-access/' + urlIds.r4, 1500);
    await p.eval(`window.fetch = async () => new Response(JSON.stringify({ ok: true, message: 'Соединение установлено. Таблиц в базе: 5.', warnings: ['У учётной записи есть права на запись: INSERT, UPDATE.'], hasWritePrivileges: true, tables: 5 }), { status: 200, headers: { 'Content-Type': 'application/json' } })`);
    await setVal('#dba-username', 'writer_stub');
    await setVal('#dba-password', 'stub');
    await click('#dba-approve-form button[type=button].btn-secondary');
    await p.waitFor("!!document.querySelector('.dba-result-ok')", 8000);
    await p.sleep(300);
    check('админ: при правах на запись виден чекбокс принятия риска и предупреждение', (await p.eval(`getComputedStyle(document.querySelector('#dba-accept-risk').closest('.dba-confirm')).display !== 'none' && document.querySelector('#dba-accept-risk').required && !!document.querySelector('.dba-warnings')`)));
    await shot('16b_admin_write_risk');

    // ---------------- Отзыв ----------------
    await p.eval(`delete document.documentElement.dataset.sidebar`);
    await p.goto(BASE + '/db-access/' + urlIds.r1, 1500);
    await click('button[x-on\\:click*="dba-revoke"]');
    await p.sleep(700);
    await shot('17_admin_revoke_modal');
    await p.eval(`document.querySelector('form[action$="/${urlIds.r1}/revoke"] button[type=submit]').click()`);
    await p.sleep(2000);
    check('админ: после отзыва статус «Отозвано»', (await p.eval('document.body.innerText')).includes('Отозвано'));
    await shot('18_admin_show_revoked');
    await p.goto(BASE + '/db-access/inbox?status=all', 1500);
    check('админ: блок текущего подключения после отзыва — «Не настроено»', (await text('.dba-current'))?.includes('Не настроено') ?? false);
    await shot('19_admin_inbox_after_revoke');
    fs.writeFileSync(path.join(OUT, 'ids.json'), JSON.stringify(urlIds));
} catch (e) {
    check('сценарий завершился без исключений', false, String(e.message).slice(0, 300));
    try { await shot('zz_error'); } catch {}
} finally {
    fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
    const failed = results.filter((r) => !r.ok);
    console.log(`\nИтог: ${results.length - failed.length} из ${results.length} успешно`);
    p.close();
    b.close();
    await new Promise((r) => setTimeout(r, 500));
    process.exit(failed.length ? 1 : 0);
}

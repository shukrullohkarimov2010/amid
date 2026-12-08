// Агент I: сверка виджетов ответа чата (протокол <id>_<ширина>.json из widgets_live.mjs) с независимым SQL к ClickHouse.
// Запуск: QA_OUT=<папка с протоколами> node verify_widgets.mjs <checks.json> [id ...] [--width=1440]
// checks.json: { "W01": { "sql": "SELECT category AS label, sum(revenue) AS revenue ... FORMAT JSON-совместимый, без FORMAT",
//                         "scalars": "SELECT sum(revenue) AS total, count() AS n ..." } }
// sql: первая колонка label (строка/дата), остальные — числа. scalars: одна строка чисел для KPI/сводок.
// Для каждого виджета: подпись должна быть в эталоне, число — совпасть с одной из колонок эталона для той же подписи.
import fs from 'node:fs';
import path from 'node:path';

const out = process.env.QA_OUT ?? path.resolve('shots_i');
const args = process.argv.slice(2);
const checks = JSON.parse(fs.readFileSync(args[0], 'utf8'));
const width = (args.find((a) => a.startsWith('--width=')) ?? '--width=1440').split('=')[1];
const ids = args.slice(1).filter((a) => !a.startsWith('--'));
const CH = process.env.CH_URL ?? 'http://localhost:8123/?database=analytics';

async function query(sql) {
    const r = await fetch(CH, { method: 'POST', body: sql.replace(/;\s*$/, '') + ' FORMAT JSON' });
    const t = await r.text();
    if (!r.ok) { throw new Error(t.slice(0, 300)); }
    return JSON.parse(t).data;
}
const near = (a, b) => Math.abs(a - b) <= Math.max(0.011, Math.abs(b) * 1e-4);
const norm = (s) => String(s ?? '').trim().toLowerCase();
const num = (x) => (typeof x === 'number' ? x : Number(x));

for (const id of (ids.length ? ids : Object.keys(checks))) {
    const rec = JSON.parse(fs.readFileSync(path.join(out, `${id}_${width}.json`), 'utf8'));
    const chk = checks[id];
    const rows = chk.sql ? await query(chk.sql) : [];
    const keys = rows.length ? Object.keys(rows[0]) : [];
    const labelKey = keys[0];
    const byLabel = new Map(rows.map((r) => [norm(r[labelKey]), keys.slice(1).map((k) => num(r[k]))]));
    const allNums = rows.flatMap((r) => keys.slice(1).map((k) => num(r[k])));
    const scal = chk.scalars ? (await query(chk.scalars))[0] ?? {} : {};
    const scalNums = Object.values(scal).map(num);
    const report = [];
    const pool = [...allNums, ...scalNums];

    const checkPair = (w, label, value, bad) => {
        if (/^прочее/i.test(String(label))) { return; }
        const key = norm(label);
        if (!byLabel.has(key)) { bad.push(`подпись «${label}» нет в эталоне`); return; }
        if (value === null || value === undefined) { return; }
        if (!byLabel.get(key).some((v) => near(num(value), v))) { bad.push(`«${label}»: ${value} не совпало с ${JSON.stringify(byLabel.get(key))}`); }
    };

    for (const w of rec.widgets) {
        const bad = [];
        let checked = 0;
        if (Array.isArray(w.labels) && Array.isArray(w.datasets)) {
            w.datasets.forEach((d) => (d.data ?? []).forEach((v, i) => { checked++; checkPair(w, w.labels[i], v, bad); }));
        } else if (Array.isArray(w.items)) {
            w.items.forEach((it) => { if (it.value !== undefined) { checked++; checkPair(w, it.label, it.value, bad); } });
        } else if (Array.isArray(w.rows)) {
            w.rows.forEach((r) => {
                const k = Object.keys(r);
                const lk = k.find((x) => typeof r[x] === 'string') ?? k[0];
                k.filter((x) => x !== lk && typeof r[x] === 'number' && !/share|percent|cumulative/.test(x)).forEach((x) => { checked++; checkPair(w, r[lk], r[x], bad); });
            });
        } else if (w.type === 'kpi' || w.type === 'kpi-sparkline') {
            checked++;
            if (w.value !== undefined && !pool.some((v) => near(num(w.value), v))) { bad.push(`KPI ${w.title ?? ''} = ${w.value}: нет среди эталонных чисел`); }
        } else if (w.type === 'stat-summary') {
            ['sum', 'mean', 'min', 'max', 'count', 'median'].forEach((k) => { if (w[k] !== undefined) { checked++; if (!pool.some((v) => near(num(w[k]), v))) { bad.push(`${k}=${w[k]} нет среди эталонных чисел`); } } });
        }
        report.push({ type: w.type, title: w.title ?? '', checked, bad });
    }
    const total = report.reduce((s, r) => s + r.checked, 0);
    const mism = report.flatMap((r) => r.bad.map((b) => `${r.type}: ${b}`));
    console.log(`${id}: эталон строк ${rows.length}; виджетов ${rec.widgets.length}; сверено значений ${total}; расхождений ${mism.length}; не сверялись (производные): ${report.filter((r) => r.checked === 0).map((r) => r.type).join(',') || '-'}`);
    mism.slice(0, 8).forEach((m) => console.log('   ! ' + m));
}

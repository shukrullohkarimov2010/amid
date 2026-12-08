// Агент I: нагрузка на аналитические инструменты (без LLM) на реальной витрине ClickHouse.
// node load_tools.mjs <N пользователей> <раундов> [-- тест QA-окружения должен быть загружен: . scripts/qa_env.sh]
import { spawn, execSync } from 'node:child_process';
const N = Number(process.argv[2] ?? 1); const rounds = Number(process.argv[3] ?? 3);
const ROOT = 'C:/OSPanel/home/Amid-AI-peredprodacshen';
const CH = 'http://localhost:8123/?database=analytics';
const chq = async (sql) => { const r = await fetch(CH, { method: 'POST', body: sql + ' FORMAT JSON' }); return (await r.json()).data; };
const wslFree = () => { try { return execSync('wsl -d Ubuntu-AMID -u root -- free -m', { env: { ...process.env, MSYS_NO_PATHCONV: '1' }, timeout: 8000 }).toString().split('\n')[1].trim().split(/\s+/).slice(1, 7).map(Number); } catch { return null; } };
const pct = (a, q) => { const s = [...a].sort((x, y) => x - y); return s.length ? s[Math.min(s.length - 1, Math.floor(q * s.length))] : null; };

const t0 = new Date(Date.now() - 2000);
const startCh = (await chq(`SELECT toString(now()) AS n`))[0].n;
const sampler = spawn('php', ['scripts/qa_load_sampler.php'], { cwd: ROOT, env: process.env });
const conns = []; let buf = '';
sampler.stdout.on('data', (d) => { buf += d; let i; while ((i = buf.indexOf('\n')) >= 0) { try { conns.push(JSON.parse(buf.slice(0, i))); } catch {} buf = buf.slice(i + 1); } });
let chMem = 0, chQueries = 0, wslMin = 99999; const memBefore = wslFree();
const poll = setInterval(async () => { try { const m = await chq(`SELECT metric, value FROM system.metrics WHERE metric IN ('MemoryTracking','Query')`); for (const r of m) { if (r.metric === 'MemoryTracking') chMem = Math.max(chMem, Number(r.value)); if (r.metric === 'Query') chQueries = Math.max(chQueries, Number(r.value)); } } catch {} }, 700);
const wslPoll = setInterval(() => { const f = wslFree(); if (f) wslMin = Math.min(wslMin, f[5]); }, 4000);

await new Promise((r) => setTimeout(r, 2500));
const baseline = conns.length ? Math.min(...conns.map((c) => c.conn)) : null;
const wall0 = Date.now();
const results = []; const stderrs = [];
await Promise.all(Array.from({ length: N }, (_, u) => new Promise((resolve) => {
    const p = spawn('php', ['scripts/qa_load_worker.php', String(rounds)], { cwd: ROOT, env: { ...process.env, CACHE_STORE: 'array' } });
    let b = ''; p.stdout.on('data', (d) => { b += d; let i; while ((i = b.indexOf('\n')) >= 0) { try { results.push({ u, ...JSON.parse(b.slice(0, i)) }); } catch {} b = b.slice(i + 1); } });
    p.stderr.on('data', (d) => stderrs.push(String(d).slice(0, 200)));
    p.on('close', resolve);
})));
const wall = (Date.now() - wall0) / 1000;
await new Promise((r) => setTimeout(r, 1500));
clearInterval(poll); clearInterval(wslPoll); sampler.kill();
const ms = results.map((r) => r.ms); const errors = results.filter((r) => !r.ok);
const byTool = {}; results.forEach((r) => (byTool[r.tool] ??= []).push(r.ms));
let ql = null;
try { await fetch(CH, { method: 'POST', body: 'SYSTEM FLUSH LOGS' }); ql = (await chq(`SELECT count() AS n, round(quantile(0.5)(query_duration_ms)) AS p50, round(quantile(0.95)(query_duration_ms)) AS p95, max(query_duration_ms) AS mx, round(max(memory_usage)/1048576) AS max_mem_mb FROM system.query_log WHERE type='QueryFinish' AND event_time >= toDateTime('${startCh}') AND query ILIKE '%analytics.%' AND query NOT ILIKE '%system.%'`))[0]; } catch (e) { ql = String(e).slice(0, 100); }
const connVals = conns.map((c) => c.conn);
console.log(JSON.stringify({ users: N, rounds, calls: results.length, wall_s: wall, throughput_per_s: +(results.length / wall).toFixed(2), tool_ms: { p50: pct(ms, 0.5), p95: pct(ms, 0.95), max: Math.max(...ms) }, errors: errors.length, error_samples: errors.slice(0, 3).map((e) => e.error), stderr: stderrs.slice(0, 2), mysql_conn: { base: baseline, max: Math.max(...connVals), samples: connVals.length }, ch_mem_max_mb: Math.round(chMem / 1048576), ch_concurrent_queries_max: chQueries, ch_query_log: ql, wsl_free_mb_before_min_after: [memBefore?.[5], wslMin === 99999 ? null : wslMin, wslFree()?.[5]], by_tool_p50: Object.fromEntries(Object.entries(byTool).map(([k, v]) => [k, pct(v, 0.5)])) }));
process.exit(0);

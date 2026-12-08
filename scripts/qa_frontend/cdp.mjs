// Minimal CDP driver (Node 24 global WebSocket / fetch). No dependencies.
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const CHROME = process.env.CHROME_PATH ?? 'C:/Program Files/Google/Chrome/Application/chrome.exe';
export const SP = path.dirname(new URL(import.meta.url).pathname.replace(/^\//, ''));

export async function launch(port = 9333) {
    const profile = path.join(SP, 'chrome-profile-' + port);
    fs.rmSync(profile, { recursive: true, force: true });
    const proc = spawn(CHROME, [
        '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`,
        '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--hide-scrollbars',
        'about:blank',
    ], { stdio: 'ignore' });
    for (let i = 0; i < 60; i++) {
        try { const r = await fetch(`http://127.0.0.1:${port}/json/version`); if (r.ok) break; } catch {}
        await new Promise((r) => setTimeout(r, 250));
    }
    return { proc, port, close: () => { try { proc.kill(); } catch {} } };
}

export async function newPage(port, { width = 1366, height = 900, mobile = false } = {}) {
    const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    let t = targets.find((x) => x.type === 'page');
    if (!t) t = await (await fetch(`http://127.0.0.1:${port}/json/new`, { method: 'PUT' })).json();
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
    let id = 0; const pending = new Map(); const listeners = [];
    const logs = []; const net = [];
    ws.onmessage = (m) => {
        const d = JSON.parse(m.data);
        if (d.id && pending.has(d.id)) { const p = pending.get(d.id); pending.delete(d.id); d.error ? p.rej(new Error(JSON.stringify(d.error))) : p.res(d.result); }
        else if (d.method) {
            if (d.method === 'Runtime.consoleAPICalled') logs.push({ type: d.params.type, text: d.params.args.map((a) => a.value ?? a.description ?? '').join(' ') });
            if (d.method === 'Runtime.exceptionThrown') logs.push({ type: 'exception', text: d.params.exceptionDetails.exception?.description || d.params.exceptionDetails.text });
            if (d.method === 'Log.entryAdded') logs.push({ type: 'log.' + d.params.entry.level, text: d.params.entry.text + ' ' + (d.params.entry.url || '') });
            if (d.method === 'Network.responseReceived') net.push({ url: d.params.response.url, status: d.params.response.status, type: d.params.type });
            if (d.method === 'Network.loadingFailed') net.push({ url: d.params.requestId, failed: d.params.errorText });
            listeners.forEach((l) => l(d));
        }
    };
    const send = (method, params = {}) => new Promise((res, rej) => { const i = ++id; pending.set(i, { res, rej }); ws.send(JSON.stringify({ id: i, method, params })); });
    await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable'); await send('Log.enable');
    await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile });
    const page = {
        send, logs, net,
        on: (fn) => listeners.push(fn),
        async goto(url, wait = 1500) { await send('Page.navigate', { url }); await new Promise((r) => setTimeout(r, wait)); },
        async eval(expr) {
            const r = await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true });
            if (r.exceptionDetails) throw new Error('eval: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text));
            return r.result.value;
        },
        async shot(file) { const r = await send('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SP, file), Buffer.from(r.data, 'base64')); return file; },
        async inject(src) { await send('Page.addScriptToEvaluateOnNewDocument', { source: src }); },
        async viewport(width, height, mobile = false) { await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile }); },
        sleep: (ms) => new Promise((r) => setTimeout(r, ms)),
        async waitFor(expr, ms = 15000) { const t0 = Date.now(); while (Date.now() - t0 < ms) { try { if (await page.eval(expr)) return true; } catch {} await page.sleep(150); } return false; },
        close: () => ws.close(),
    };
    return page;
}

export async function login(page, base, email, password) {
    await page.goto(base + '/login', 1200);
    await page.eval(`(() => { document.querySelector('input[name=email]').value=${JSON.stringify(email)}; document.querySelector('input[name=password]').value=${JSON.stringify(password)}; document.querySelector('form[action$="/login"]').submit(); })()`);
    await page.sleep(2500);
}

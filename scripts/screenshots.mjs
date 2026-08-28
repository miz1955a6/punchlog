/**
 * README とランディングページのスクリーンショットを撮り直す。
 *
 *   php artisan serve --port=8321        # 別ターミナル (ビルド済みアセットが要る)
 *   node scripts/screenshots.mjs --account=admin@punchlog.test \
 *        alerts:/alerts members:/members users:/admin/users
 *
 * 画面を直すたびに手で撮り直すと、古い画面がドキュメントに残る。
 * ヘッドレス Chrome を CDP で直接叩き、同じ寸法・同じ配色で再現できるようにする。
 */
import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const CHROME = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const PORT = 9333;

const args = process.argv.slice(2);
const opt = (name, fallback) =>
    args
        .find((a) => a.startsWith(`--${name}=`))
        ?.split('=')
        .slice(1)
        .join('=') ?? fallback;

const base = opt('base', 'http://127.0.0.1:8321');
const account = opt('account', 'admin@punchlog.test');
const password = opt('password', 'password');
const width = Number(opt('width', 1467));
const height = Number(opt('height', 838));
const outDir = opt('out', 'public/screenshots');
const shots = args
    .filter((a) => !a.startsWith('--'))
    .map((a) => {
        const [name, ...rest] = a.split(':');

        return { name, path: rest.join(':') };
    });

if (shots.length === 0) {
    console.error(
        'usage: node scripts/screenshots.mjs [--account=] [--width=] [--height=] name:/path ...',
    );
    process.exit(1);
}

const profile = mkdtempSync(join(tmpdir(), 'punchlog-shots-'));
const chrome = spawn(
    CHROME,
    [
        '--headless=new',
        `--remote-debugging-port=${PORT}`,
        `--user-data-dir=${profile}`,
        '--no-first-run',
        '--hide-scrollbars',
        '--force-device-scale-factor=1',
        'about:blank',
    ],
    { stdio: 'ignore' },
);

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function endpoint() {
    for (let i = 0; i < 50; i++) {
        try {
            const res = await fetch(`http://127.0.0.1:${PORT}/json/version`);

            return (await res.json()).webSocketDebuggerUrl;
        } catch {
            await sleep(200);
        }
    }

    throw new Error('Chrome の CDP に接続できませんでした');
}

/** CDP の最小クライアント。flatten セッションでページ側のドメインを叩く */
class Cdp {
    constructor(ws) {
        this.ws = ws;
        this.id = 0;
        this.pending = new Map();
        this.listeners = [];
        ws.addEventListener('message', (event) => {
            const msg = JSON.parse(event.data);

            if (msg.id !== undefined) {
                const entry = this.pending.get(msg.id);
                this.pending.delete(msg.id);

                if (msg.error) {
                    entry.reject(new Error(JSON.stringify(msg.error)));
                } else {
                    entry.resolve(msg.result);
                }
            } else {
                this.listeners.forEach((fn) => fn(msg));
            }
        });
    }

    send(method, params = {}, sessionId) {
        const id = ++this.id;
        this.ws.send(JSON.stringify({ id, method, params, sessionId }));

        return new Promise((resolve, reject) =>
            this.pending.set(id, { resolve, reject }),
        );
    }

    once(method, sessionId) {
        return new Promise((resolve) => {
            const fn = (msg) => {
                if (
                    msg.method === method &&
                    (!sessionId || msg.sessionId === sessionId)
                ) {
                    this.listeners = this.listeners.filter((l) => l !== fn);
                    resolve(msg.params);
                }
            };
            this.listeners.push(fn);
        });
    }
}

const evaluate = (cdp, session, expression) =>
    cdp.send(
        'Runtime.evaluate',
        { expression, awaitPromise: true, returnByValue: true },
        session,
    );

async function goto(cdp, session, url) {
    const loaded = cdp.once('Page.loadEventFired', session);
    await cdp.send('Page.navigate', { url }, session);
    await loaded;
    // Inertia の初期描画とフォント適用を待つ
    await evaluate(cdp, session, 'document.fonts.ready.then(() => true)');
    await sleep(700);
}

const ws = new WebSocket(await endpoint());
await new Promise((resolve) => ws.addEventListener('open', resolve));
const cdp = new Cdp(ws);

const { targetId } = await cdp.send('Target.createTarget', {
    url: 'about:blank',
});
const { sessionId } = await cdp.send('Target.attachToTarget', {
    targetId,
    flatten: true,
});

await cdp.send('Page.enable', {}, sessionId);
await cdp.send('Runtime.enable', {}, sessionId);
await cdp.send(
    'Emulation.setDeviceMetricsOverride',
    {
        width,
        height,
        deviceScaleFactor: 1,
        mobile: false,
    },
    sessionId,
);
// ダークを既定にする (アプリは system 設定に従うため)
await cdp.send(
    'Emulation.setEmulatedMedia',
    {
        features: [{ name: 'prefers-color-scheme', value: 'dark' }],
    },
    sessionId,
);

await goto(cdp, sessionId, `${base}/login`);
await evaluate(
    cdp,
    sessionId,
    `(() => {
    const set = (el, value) => {
        const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el), 'value').set;
        setter.call(el, value);
        el.dispatchEvent(new Event('input', { bubbles: true }));
    };
    set(document.querySelector('input[type="email"]'), ${JSON.stringify(account)});
    set(document.querySelector('input[type="password"]'), ${JSON.stringify(password)});
    document.querySelector('form').requestSubmit();
    return true;
})()`,
);
await sleep(1500);

const landed = await evaluate(cdp, sessionId, 'location.pathname');

if (landed.result.value === '/login') {
    throw new Error(`ログインできませんでした (${account})`);
}

for (const shot of shots) {
    await goto(cdp, sessionId, `${base}${shot.path}`);
    const { data } = await cdp.send(
        'Page.captureScreenshot',
        { format: 'jpeg', quality: 88 },
        sessionId,
    );
    const file = join(outDir, `${shot.name}.jpg`);
    writeFileSync(file, Buffer.from(data, 'base64'));
    console.log(`${file} (${width}x${height})`);
}

ws.close();
chrome.kill();
// 終了を待たずに消すとプロファイルの書き込みと競合する
await new Promise((resolve) => chrome.once('exit', resolve));
rmSync(profile, {
    recursive: true,
    force: true,
    maxRetries: 10,
    retryDelay: 200,
});

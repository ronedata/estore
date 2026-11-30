/**
 * tools/shot_admin.js — অ্যাডমিন পেজের মোবাইল স্ক্রিনশট
 * node tools/shot_admin.js <page> [width] [outName] [scrollY] [height]
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const BASE = 'http://estore.test';
const PAGE = process.argv[2] || 'index.php';
const WIDTH = Number(process.argv[3] || 390);
const OUT = process.argv[4] || 'shot';
const SCROLL = Number(process.argv[5] || 0);
const HEIGHT = Number(process.argv[6] || 844);
const PORT = Number(process.env.SHOT_PORT || 9575);
const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const ROOT = path.join(__dirname, '..');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function send(ws, id, method, params = {}) {
  return new Promise((resolve, reject) => {
    const onMsg = (ev) => {
      let m; try { m = JSON.parse(ev.data); } catch { return; }
      if (m.id === id) { ws.removeEventListener('message', onMsg); m.error ? reject(new Error(JSON.stringify(m.error))) : resolve(m.result); }
    };
    ws.addEventListener('message', onMsg);
    ws.send(JSON.stringify({ id, method, params }));
  });
}

(async () => {
  const sid = execFileSync('php', ['tools/make_admin_session.php', 'create'], { cwd: ROOT, encoding: 'utf8' }).split('=').pop().trim();
  let chrome;
  try {
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--force-device-scale-factor=2', '--user-data-dir=' + os.tmpdir() + '\\sh_' + Date.now(), 'about:blank'], { stdio: 'ignore' });
    let ready = false;
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); ready = true; break; } catch { await sleep(250); } }
    if (!ready) throw new Error('DevTools নেই');
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1;
    const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    await call('Network.setCookie', { name: 'PHPSESSID', value: sid, domain: new URL(BASE).hostname, path: '/' });
    await call('Emulation.setDeviceMetricsOverride', { width: WIDTH, height: HEIGHT, deviceScaleFactor: 2, mobile: WIDTH < 800 });
    await call('Page.navigate', { url: BASE + '/admin/' + PAGE });
    await sleep(1500);
    if (SCROLL) {
      await call('Runtime.evaluate', { expression: `window.scrollTo(0, ${SCROLL})` });
      await sleep(500);
    }
    const shot = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false, fromSurface: true });
    const outPath = path.join(os.tmpdir(), OUT + '.png');
    fs.writeFileSync(outPath, Buffer.from(shot.data, 'base64'));
    console.log('saved: ' + outPath);
    ws.close();
  } catch (e) { console.error('ERROR: ' + e.message); }
  finally {
    try { chrome && chrome.kill(); } catch {}
    try { execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT }); } catch {}
  }
})();

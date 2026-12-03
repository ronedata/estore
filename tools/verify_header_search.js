/**
 * tools/verify_header_search.js — মোবাইলে সার্চে চাপলে লোগো লুকিয়ে ইনপুট বড় হয়; বাইরে চাপলে ফেরে
 * node tools/verify_header_search.js [url]
 */
const { spawn } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_HS || 9516);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };

function send(ws, id, method, params = {}) {
  return new Promise((resolve, reject) => {
    const to = setTimeout(() => reject(new Error('timeout: ' + method)), 30000);
    const onMsg = (ev) => { const m = JSON.parse(ev.data); if (m.id === id) { clearTimeout(to); ws.removeEventListener('message', onMsg); m.error ? reject(new Error(JSON.stringify(m.error))) : resolve(m.result); } };
    ws.addEventListener('message', onMsg);
    ws.send(JSON.stringify({ id, method, params }));
  });
}

(async () => {
  let chrome;
  try {
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'hs_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable'); await call('Network.setCacheDisabled', { cacheDisabled: true });
    await call('Emulation.setFocusEmulationEnabled', { enabled: true });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    const click = async (x, y) => { for (const type of ['mousePressed', 'mouseReleased']) await call('Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 }); };
    const center = (sel) => ev(`(()=>{const r=document.querySelector('${sel}').getBoundingClientRect();return {x:r.left+r.width/2,y:r.top+r.height/2}})()`);
    const state = () => ev("(()=>{const l=document.querySelector('.main-header .brand-area > a'),i=document.getElementById('liveSearchInput'),m=document.getElementById('menuToggle'),c=document.querySelector('.header-actions .icon-btn');const r=c.getBoundingClientRect();return {logo:l.getClientRects().length>0,w:Math.round(i.getBoundingClientRect().width),menu:m.getClientRects().length>0,cart:r.right<=innerWidth,page:document.documentElement.scrollWidth,open:document.getElementById('suggestBox').classList.contains('is-open')}})()");
    const open = async (w) => { await call('Emulation.setDeviceMetricsOverride', { width: w, height: 800, deviceScaleFactor: 1, mobile: false }); await call('Page.navigate', { url: BASE + '/index.php' }); await sleep(2200); };
    const shot = async (n) => { const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, n + '.png'), Buffer.from(s.data, 'base64')); };

    for (const w of [320, 360, 430]) {
      await open(w);
      const a = await state();
      if (w === 360) await shot('search_idle');
      const p = await center('#liveSearchInput'); await click(p.x, p.y); await sleep(600);
      const b = await state();
      check(a.logo && !b.logo && b.w >= a.w + 70 && b.menu && b.cart && b.page <= w + 1, `${w}px: সার্চে চাপলে লোগো লুকায়, ইনপুট ${a.w}px → ${b.w}px; মেনু ও কার্ট থাকে`);
      await call('Input.insertText', { text: await ev("document.querySelector('.fruit-card h3').textContent.trim().slice(0,3)") }); await sleep(1500);
      const c = await state();
      check(c.open && await ev("(()=>{const r=document.getElementById('suggestBox').getBoundingClientRect();return r.left>=0&&r.right<=innerWidth+1})()"), `${w}px: সাজেশন খোলে ও স্ক্রিনের ভেতরে থাকে`);
      if (w === 360) await shot('search_focus');
      await ev("document.getElementById('liveSearchInput').blur()"); await sleep(300);
      check(!(await state()).logo, `${w}px: কিবোর্ড বন্ধ হলেও সাজেশন খোলা থাকা পর্যন্ত ইনপুট বড়`);
      const s = await center('#suggestBox .suggest-item'); await click(s.x, s.y); await sleep(1800);
      check((await ev('location.pathname')).includes('product_details.php'), `${w}px: সাজেশনে চাপলে পণ্য পেজে যায়`);
      await open(w);
      const q = await center('#liveSearchInput'); await click(q.x, q.y); await sleep(400);
      await click(w / 2, 700 - 200); await ev("document.activeElement.blur()"); await sleep(500);
      if (!(await ev('location.pathname')).includes('index.php')) await open(w);
      const d = await state();
      check(d.logo && d.w === a.w, `${w}px: বাইরে গেলে লোগো ফেরে, ইনপুট আগের মাপে`);
    }
    await open(1326);
    const a = await state();
    const p = await center('#liveSearchInput'); await click(p.x, p.y); await sleep(500);
    const b = await state();
    check(a.logo && b.logo && a.w === b.w, `ডেস্কটপে কিছু বদলায় না (ইনপুট ${b.w}px, লোগো থাকে)`);
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} }
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

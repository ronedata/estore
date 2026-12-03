/**
 * tools/verify_home_categories.js — হোম পেজ: মোবাইলে প্রতি লাইনে ৪টি ক্যাটেগরি
 * node tools/verify_home_categories.js [url]
 * ডাটাবেস বদলায় না; ৪টির বেশি/কম ক্যাটেগরির বিন্যাস ব্রাউজারে নকল করে মাপে।
 */
const { spawn } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_HC || 9514);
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

const measure = (n) => `(()=>{
  const sec=document.querySelector('.categories-section'); const first=sec.querySelector('.category-item');
  const items=[...sec.querySelectorAll('.category-item')]; items.slice(1).forEach(e=>e.remove());
  for(let i=1;i<${n};i++){const c=first.cloneNode(true); if(i===1)c.querySelector('span').textContent='অনেক লম্বা ক্যাটেগরির নাম'; sec.appendChild(c);}
  sec.classList.remove('reveal');
  const all=[...sec.querySelectorAll('.category-item')];
  const rows={}; all.forEach(e=>{const t=Math.round(e.offsetTop); rows[t]=(rows[t]||0)+1;});
  const box=[...sec.querySelectorAll('.category-icon-box')].map(b=>b.getBoundingClientRect());
  return {rows:Object.values(rows), square:box.every(r=>Math.abs(r.width-r.height)<=1), w:Math.round(box[0].width),
    inside:all.every(e=>{const r=e.getBoundingClientRect();return r.left>=0&&r.right<=innerWidth+1}), page:document.documentElement.scrollWidth};
})()`;

(async () => {
  let chrome;
  try {
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'hc_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable'); await call('Network.setCacheDisabled', { cacheDisabled: true });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    for (const w of [320, 360, 390, 430, 600]) {
      await call('Emulation.setDeviceMetricsOverride', { width: w, height: 800, deviceScaleFactor: 1, mobile: true });
      await call('Page.navigate', { url: BASE + '/index.php' }); await sleep(2200);
      const m = await ev(measure(6));
      check(m.rows.join() === '4,2', `${w}px: ৬টি ক্যাটেগরি → ৪ + ২ (${m.rows.join(' + ')})`);
      check(m.square && m.inside && m.page <= w + 1, `${w}px: আইকন বর্গাকার (${m.w}px), স্ক্রিনের ভেতরে, overflow নেই`);
      if (w === 360) { await ev("document.querySelector('.categories-section').scrollIntoView({block:'center',behavior:'instant'})"); await sleep(1200); const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, 'home_cats.png'), Buffer.from(s.data, 'base64')); }
    }
    await call('Emulation.setDeviceMetricsOverride', { width: 1326, height: 800, deviceScaleFactor: 1, mobile: false });
    await call('Page.navigate', { url: BASE + '/index.php' }); await sleep(2200);
    const d = await ev(measure(6));
    check(d.rows.join() === '6' && d.w === 80, 'ডেস্কটপ আগের মতো (এক লাইনে ৬টি, আইকন 80px)');
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} }
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

/**
 * tools/verify_hero_button.js — স্লাইডারের বাটনে ক্লিক কাজ করে (ডট-সারি আটকায় না), ডটও কাজ করে
 * node tools/verify_hero_button.js [url]
 * ডাটাবেস বদলায় না। ডট পরীক্ষার জন্য অন্তত ২টি মূল স্লাইড লাগে।
 */
const { spawn } = require('child_process');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_HB || 9515);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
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
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'hb_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable'); await call('Network.setCacheDisabled', { cacheDisabled: true });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })).result.value;
    const click = async (x, y) => { for (const type of ['mousePressed', 'mouseReleased']) await call('Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 }); };
    const open = async (w) => {
      await call('Emulation.setDeviceMetricsOverride', { width: w, height: 800, deviceScaleFactor: 1, mobile: false });
      await call('Page.navigate', { url: BASE + '/index.php' }); await sleep(3000);
      await ev("(()=>{const s=document.querySelector('.hero-swiper');if(s&&s.swiper&&s.swiper.autoplay)s.swiper.autoplay.stop();window.scrollTo(0,0)})()"); await sleep(900);
    };
    const active = "(document.querySelector('.hero-swiper .swiper-slide-active')||document.querySelector('.hero-main-slider'))";
    for (const w of [360, 390, 929, 1326]) {
      await open(w);
      const m = await ev(`(()=>{const b=${active}.querySelector('a.btn-hero-shop');if(!b)return null;const r=b.getBoundingClientRect();let ok=0,n=0;
        for(const x of [.08,.3,.5,.7,.92])for(const y of [.2,.5,.8]){n++;const e=document.elementFromPoint(r.left+r.width*x,r.top+r.height*y);if(e&&(e===b||b.contains(e)))ok++;}
        return {ok,n,x:r.left+r.width*.15,y:r.top+r.height/2,href:b.href}})()`);
      if (!m) { check(false, `${w}px: স্লাইডারে বাটন পাওয়া যায়নি`); continue; }
      check(m.ok === m.n, `${w}px: বাটনের সব জায়গায় ক্লিক বাটনেই পড়ে (${m.ok}/${m.n})`);
      const dots = await ev("document.querySelectorAll('.hero-swiper .swiper-pagination-bullet').length");
      if (dots > 1) {
        const d = await ev("(()=>{const s=document.querySelector('.hero-swiper').swiper;const b=document.querySelectorAll('.hero-swiper .swiper-pagination-bullet')[(s.realIndex+1)%s.slides.length];const r=b.getBoundingClientRect();return {x:r.left+r.width/2,y:r.top+r.height/2,was:s.realIndex}})()");
        await click(d.x, d.y); await sleep(1200);
        check(await ev("document.querySelector('.hero-swiper').swiper.realIndex") !== d.was, `${w}px: ডটে ক্লিক করলে স্লাইড বদলায়`);
        await open(w);
      }
      const p = await ev(`(()=>{const b=${active}.querySelector('a.btn-hero-shop');const r=b.getBoundingClientRect();return {x:r.left+r.width*.15,y:r.top+r.height/2,href:b.href}})()`);
      await click(p.x, p.y); await sleep(2000);
      check(await ev('location.href') === p.href, `${w}px: আসল ক্লিকে বাটনের লিংকে যায়`);
    }
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} }
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

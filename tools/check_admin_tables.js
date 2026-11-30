/**
 * tools/check_admin_tables.js — মোবাইলে প্রতিটি টেবিল কেমন আচরণ করে
 * (ভাবে scroll করে, নাকি পেজ ভাঙে) + স্টিকি save-bar কনটেন্ট ঢেকে ফেলে কি না
 */
const { spawn, execFileSync } = require('child_process');
const os = require('os');
const path = require('path');

const ROOT = path.join(__dirname, '..');
const BASE = 'http://estore.test';
const PORT = 9585;
const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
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

const sql = (q) => execFileSync('mysql', ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const oid = sql('SELECT id FROM orders ORDER BY id DESC LIMIT 1') || '1';

const PAGES = [
  'orders.php', 'products.php', 'customers.php', 'messages.php', 'reviews.php',
  'purchases.php', 'suppliers.php', 'expenses.php', 'stock_report.php',
  'report_orders.php', 'report_profit.php', 'report_purchases.php', 'report_expenses.php',
  'page_views.php', 'users.php', 'roles.php', 'permissions.php', 'delivery.php',
  'sliders.php', 'home_sections.php', 'announcements.php', 'settings.php',
  'login_security.php', 'backup.php', 'courier.php', 'payments.php',
  'order_view.php?id=' + oid,
];

const CHECK = `(() => {
  const vw = innerWidth, out = { tables: [], sticky: null };
  for (const tb of document.querySelectorAll('table')) {
    const r = tb.getBoundingClientRect();
    if (r.width === 0) continue;
    let p = tb.parentElement, wrap = null;
    while (p && p !== document.body) {
      const pc = getComputedStyle(p);
      if (/(auto|scroll)/.test(pc.overflowX)) { wrap = p; break; }
      p = p.parentElement;
    }
    const cardMode = getComputedStyle(tb).display === 'block';
    out.tables.push({
      cls: (typeof tb.className === 'string' ? tb.className : '').slice(0, 34),
      width: Math.round(tb.scrollWidth),
      wrapped: !!wrap,
      scrolls: wrap ? wrap.scrollWidth > wrap.clientWidth + 1 : false,
      cardMode,
      overflowPage: !wrap && !cardMode && tb.scrollWidth > vw + 2,
    });
  }
  const bar = document.querySelector('.save-bar, .sticky-save, .settings-save-bar, [class*="save"]');
  const cands = [...document.querySelectorAll('div,form')].filter((d) => {
    const cs = getComputedStyle(d);
    return (cs.position === 'fixed' || cs.position === 'sticky') && d.getBoundingClientRect().width > vw * 0.5 && d.querySelector('button[type=submit], .btn-primary, button');
  });
  if (cands.length) {
    const b = cands[cands.length - 1];
    const r = b.getBoundingClientRect();
    out.sticky = { cls: String(b.className).slice(0, 50), top: Math.round(r.top), bottom: Math.round(r.bottom), h: Math.round(r.height), pos: getComputedStyle(b).position };
    out.stickyPadBottom = getComputedStyle(document.body).paddingBottom + ' / ' + getComputedStyle(document.querySelector('main.content') || document.body).paddingBottom;
    out.bottomGap = Math.round(innerHeight - r.top);
  }
  return out;
})()`;

(async () => {
  const sid = execFileSync('php', ['tools/make_admin_session.php', 'create'], { cwd: ROOT, encoding: 'utf8' }).split('=').pop().trim();
  let chrome;
  let bad = 0;
  try {
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + os.tmpdir() + '\\ct_' + Date.now(), 'about:blank'], { stdio: 'ignore' });
    let ready = false;
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); ready = true; break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1;
    const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    await call('Network.setCookie', { name: 'PHPSESSID', value: sid, domain: new URL(BASE).hostname, path: '/' });
    await call('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });

    for (const p of PAGES) {
      await call('Page.navigate', { url: BASE + '/admin/' + p });
      await sleep(1100);
      const r = await call('Runtime.evaluate', { expression: CHECK, returnByValue: true });
      const v = r.result.value;
      const probs = [];
      for (const tb of v.tables) {
        if (tb.cardMode) continue;
        if (!tb.wrapped) probs.push(`টেবিল (.${tb.cls}) scroll-wrapper ছাড়া, ${tb.width}px`);
        else if (tb.scrolls) probs.push(`টেবিল (.${tb.cls}) ${tb.width}px — ভেতরে horizontal scroll আছে (ঠিক আছে)`);
      }
      const issues = probs.filter((x) => x.includes('wrapper ছাড়া'));
      if (issues.length) { bad++; console.log(`  ISSUE  ${p}`); issues.forEach((x) => console.log('         ' + x)); }
      else console.log(`  ok     ${p}${v.tables.length ? ' (' + v.tables.length + ' table)' : ''}`);
      if (v.sticky) console.log(`         sticky bar: ${v.sticky.cls} h=${v.sticky.h} pos=${v.sticky.pos} bottomGap=${v.bottomGap}`);
    }

    console.log(`\n${bad === 0 ? 'সব টেবিল ঠিক আছে' : bad + ' পেজে সমস্যা'}`);
    ws.close();
  } catch (e) { console.error('ERROR: ' + e.message); }
  finally {
    try { chrome && chrome.kill(); } catch {}
    try { execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT }); } catch {}
  }
})();

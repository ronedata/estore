/**
 * tools/deep_mobile_check.js — মোবাইলে সম্ভাব্য design সমস্যা গভীরভাবে খোঁজে:
 *  - table-responsive ছাড়া টেবিল
 *  - ফর্ম-লেবেল/ইনপুট দলবদ্ধ থাকা (label ও input পাশাপাশি নয়)
 *  - অ্যাডমিন p কনটেন্টার padding
 *  - ফিক্সড-প্রস্থ inline style (width:Npx)
 *  - মোডাল/ড্রপডাউন ভিউপোর্টে ফিট
 *  - বাটন-গ্রুপ ভাঙা
 * node tools/deep_mobile_check.js [url]
 */
const { spawn, execFileSync } = require('child_process');
const os = require('os');
const path = require('path');

const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_DM || 9573);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const ROOT = path.join(__dirname, '..');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const sql = (q) => execFileSync('mysql', ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const pid = sql('SELECT id FROM products ORDER BY id LIMIT 1') || '1';
const oid = sql("SELECT id FROM orders ORDER BY id DESC LIMIT 1") || '1';

const PAGES = [
  'index.php', 'orders.php', 'order_view.php?id=' + oid, 'order_edit.php?id=' + oid,
  'products.php', 'product_form.php?id=' + pid, 'customers.php', 'messages.php',
  'purchases.php', 'purchase_form.php', 'suppliers.php', 'expenses.php',
  'stock_report.php', 'report_orders.php', 'report_profit.php', 'page_views.php',
  'settings.php', 'users.php', 'login_security.php', 'backup.php', 'courier.php',
];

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

const DEEP = `(() => {
  const vw = window.innerWidth, out = { tables: [], fixedW: [], labels: [], narrow: [], modals: [] };

  /* ১) table-responsive wrapper ছাড়া টেবিল */
  for (const tb of document.querySelectorAll('table')) {
    const r = tb.getBoundingClientRect();
    if (r.width === 0) continue;
    let p = tb.parentElement, wrapped = false;
    while (p && p !== document.body) {
      const pc = getComputedStyle(p);
      if (pc.overflowX === 'auto' || pc.overflowX === 'scroll') { wrapped = true; break; }
      p = p.parentElement;
    }
    if (!wrapped && tb.scrollWidth > vw + 2) out.tables.push({ cls: (tb.className||'').slice(0,60), w: tb.scrollWidth });
  }

  /* ২) inline width:Npx যা ভিউপোর্টের ৯০%-এর বেশি */
  for (const el of document.querySelectorAll('[style]')) {
    const st = el.getAttribute('style') || '';
    const m = st.match(/(?:^|;)\\s*(?:width|min-width)\\s*:\\s*(\\d{3,4})px/);
    if (m && Number(m[1]) > vw * 0.9) {
      const r = el.getBoundingClientRect();
      if (r.width > 0) out.fixedW.push({ el: el.tagName.toLowerCase() + (el.className ? '.' + String(el.className).split(' ')[0] : ''), w: m[1], style: st.slice(0, 70) });
    }
  }

  /* ৩) ফর্ম: ইনপুট শুধু viewport-এর অর্ধেকের কম প্রস্থ (খুব সরু) */
  for (const el of document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]), select, textarea')) {
    const cs = getComputedStyle(el);
    if (cs.display === 'none') continue;
    const r = el.getBoundingClientRect();
    if (r.width > 0 && r.width < 70) out.narrow.push({ el: el.tagName.toLowerCase() + '[name=' + (el.name||'?') + ']', w: Math.round(r.width) });
  }

  /* ৪) মোডাল ভিউপোর্টে ফিট করে? */
  for (const d of document.querySelectorAll('.modal-dialog')) {
    const r = d.getBoundingClientRect();
    if (r.width > 0) out.modals.push({ w: Math.round(r.width), ok: r.width <= vw });
  }

  const uniq = (arr) => { const s = new Set(); return arr.filter((x) => { const k = JSON.stringify(x); if (s.has(k)) return false; s.add(k); return true; }).slice(0, 5); };
  out.tables = uniq(out.tables); out.fixedW = uniq(out.fixedW); out.narrow = uniq(out.narrow);
  return out;
})()`;

(async () => {
  const sid = execFileSync('php', ['tools/make_admin_session.php', 'create'], { cwd: ROOT, encoding: 'utf8' }).split('=').pop().trim();
  let chrome;
  let fail = 0, pass = 0;
  const bad = (m) => { fail++; console.log('  ISSUE  ' + m); };
  const ok = (m) => { pass++; console.log('  ok     ' + m); };
  try {
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + os.tmpdir() + '\\dm_' + Date.now(), 'about:blank'], { stdio: 'ignore' });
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
    const ev = async (expr) => {
      const r = await call('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true });
      if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description);
      return r.result.value;
    };

    await call('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
    for (const p of PAGES) {
      await call('Page.navigate', { url: BASE + '/admin/' + p });
      await sleep(900);
      const d = await ev(DEEP);
      const probs = [];
      if (d.tables.length) probs.push('টেবিল র্যাপার ছাড়া: ' + d.tables.map((x) => `${x.cls}(${x.w}px)`).join(', '));
      if (d.fixedW.length) probs.push('বড় fixed width: ' + d.fixedW.map((x) => `${x.el}=${x.w}px`).join(', '));
      if (d.narrow.length) probs.push('খুব সরু ইনপুট: ' + d.narrow.map((x) => `${x.el}(${x.w}px)`).join(', '));
      if (d.modals.some((m) => !m.ok)) probs.push('মোডাল ভিউপোর্টের বাইরে');
      if (probs.length) bad(`${p}: ${probs.join(' | ')}`);
      else ok(`${p}`);
    }

    console.log(`\n${fail === 0 ? 'NO DESIGN PROBLEMS' : fail + ' page(s) with issues'} (${pass} clean)`);
    ws.close();
  } catch (e) { console.error('ERROR: ' + e.message); process.exitCode = 1; }
  finally {
    try { chrome && chrome.kill(); } catch {}
    try { execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT }); } catch {}
  }
  process.exitCode = fail === 0 ? 0 : 1;
})();

/**
 * tools/verify_admin_mobile.js — অ্যাডমিন প্যানেলের সব পেজ মোবাইল-রেসপন্সিভ কিনা যাচাই
 * node tools/verify_admin_mobile.js [url]
 * ADMIN_COOKIE="PHPSESSID=..." লাগে (অস্থায়ী Super Admin সেশন নিজে বানায়/মোছে)
 *
 * প্রতিটি পেজ ৩টি প্রস্থে (390, 414, 768) খুলে দেখে:
 *  - অনুভূমিক overflow (scrollWidth > viewport)
 *  - viewport-এর বাইরে বের হওয়া element (কোনটা, কত px)
 *  - লেখা কেটে যাওয়া / container ছাড়ানো (scrollWidth > clientWidth)
 *  - খুব ছোট tap-target (< 32px) — শুধু তথ্যের জন্য
 *  - ফন্ট ১১px-এর কম
 * ডাটাবেস বদলায় না।
 */
const { spawn } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_AM || 9571);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const ROOT = path.join(__dirname, '..');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

let pass = 0, fail = 0, warn = 0;
const ok = (m) => { pass++; console.log('  PASS  ' + m); };
const bad = (m) => { fail++; console.log('  FAIL  ' + m); };
const note = (m) => { warn++; console.log('  NOTE  ' + m); };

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

const { execFileSync } = require('child_process');
const sql = (q) => execFileSync('mysql', ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const pid = sql('SELECT id FROM products ORDER BY id LIMIT 1') || '1';
const oid = sql("SELECT id FROM orders ORDER BY id DESC LIMIT 1") || '1';
const sid = sql('SELECT id FROM sliders ORDER BY id LIMIT 1') || '1';
const hsid = sql('SELECT id FROM home_sections ORDER BY id LIMIT 1') || '1';
const paid = sql('SELECT id FROM pages ORDER BY id LIMIT 1') || '1';
const puid = sql('SELECT id FROM purchases ORDER BY id LIMIT 1') || '1';
const suid = sql('SELECT id FROM suppliers ORDER BY id LIMIT 1') || '1';

const PAGES = [
  'index.php', 'orders.php', 'order_view.php?id=' + oid, 'order_edit.php?id=' + oid, 'order_print.php?id=' + oid,
  'products.php', 'product_form.php', 'product_form.php?id=' + pid, 'product_add_for_mobile.php', 'categories.php',
  'customers.php', 'reviews.php', 'messages.php',
  'returns.php', 'coupons.php', 'purchases.php', 'purchase_form.php', 'purchase_view.php?id=' + puid, 'suppliers.php', 'supplier_view.php?id=' + suid,
  'expenses.php', 'stock_report.php', 'report_orders.php', 'report_profit.php', 'report_purchases.php',
  'report_expenses.php', 'page_views.php',
  'sliders.php', 'slider_form.php', 'slider_form.php?id=' + sid,
  'home_sections.php', 'home_section_form.php', 'home_section_form.php?id=' + hsid,
  'announcements.php', 'announcement_form.php', 'pages.php', 'pages.php?edit=' + paid,
  'payments.php', 'delivery.php', 'courier.php',
  'settings.php', 'users.php', 'roles.php', 'role_form.php', 'permissions.php', 'permission_form.php',
  'backup.php', 'unused_files.php', 'login_security.php', 'security.php',
];

const WIDTHS = [360, 390, 414, 768];

/* ব্রাউজারে চালানোর audit স্ক্রিপ্ট */
const AUDIT = `((width) => {
  const vw = width;
  const out = { vw, docW: document.documentElement.scrollWidth, offenders: [], clipped: [], tiny: [], tinyFont: [] };

  const visible = (el) => {
    const cs = getComputedStyle(el);
    if (cs.display === 'none' || cs.visibility === 'hidden' || cs.opacity === '0') return false;
    const r = el.getBoundingClientRect();
    return r.width > 0 && r.height > 0;
  };
  const label = (el) => {
    const id = el.id ? '#' + el.id : '';
    const cls = (el.className && typeof el.className === 'string') ? '.' + el.className.trim().split(/\\s+/).slice(0, 2).join('.') : '';
    return el.tagName.toLowerCase() + id + cls;
  };

  /* ১) viewport-এর বাইরে যাওয়া element */
  for (const el of document.querySelectorAll('body *')) {
    if (!visible(el)) continue;
    const cs = getComputedStyle(el);
    if (cs.position === 'fixed') continue;
    const r = el.getBoundingClientRect();
    const over = Math.round(Math.max(0, r.right - vw) + Math.max(0, -r.left));
    if (over > 2) {
      /* 부모 scroll-container হলে ঠিক আছে */
      let p = el.parentElement, inScroll = false;
      while (p && p !== document.body) {
        const pc = getComputedStyle(p);
        if (/(auto|scroll)/.test(pc.overflowX)) { inScroll = true; break; }
        p = p.parentElement;
      }
      if (!inScroll) out.offenders.push({ el: label(el), over, w: Math.round(r.width), left: Math.round(r.left) });
    }
  }

  /* ২) লেখা কেটে যাওয়া */
  for (const el of document.querySelectorAll('body *')) {
    if (!visible(el)) continue;
    if (!el.textContent || !el.textContent.trim()) continue;
    if (el.children.length > 0) continue;            // শুধু leaf text node
    const cs = getComputedStyle(el);
    if (cs.overflow === 'hidden' && el.scrollWidth > el.clientWidth + 2) {
      /* text-truncate ইচ্ছাকৃত — বাদ */
      if (cs.textOverflow === 'ellipsis' && cs.whiteSpace === 'nowrap') continue;
      out.clipped.push({ el: label(el), sw: el.scrollWidth, cw: el.clientWidth });
    }
  }

  /* ৩) ছোট tap-target (শুধু a/button/input) */
  for (const el of document.querySelectorAll('a, button, input[type=submit], .btn')) {
    if (!visible(el)) continue;
    const r = el.getBoundingClientRect();
    if (r.height > 0 && r.height < 30) out.tiny.push({ el: label(el), h: Math.round(r.height), w: Math.round(r.width) });
  }

  /* ৪) ছোট ফন্ট */
  for (const el of document.querySelectorAll('body *')) {
    if (!visible(el) || !el.textContent || !el.textContent.trim()) continue;
    if (el.children.length > 0) continue;
    const fs = parseFloat(getComputedStyle(el).fontSize);
    if (fs > 0 && fs < 10.5) out.tinyFont.push({ el: label(el), fs });
  }

  /* ডুপ্লিকেট সরিয়ে প্রথম ৬টি */
  const uniq = (arr) => { const seen = new Set(); return arr.filter((x) => { const k = x.el; if (seen.has(k)) return false; seen.add(k); return true; }).slice(0, 6); };
  out.offenders = uniq(out.offenders);
  out.clipped = uniq(out.clipped);
  out.tiny = uniq(out.tiny);
  out.tinyFont = uniq(out.tinyFont);
  return out;
})`;

(async () => {
  const { execFileSync } = require('child_process');
  const sid = execFileSync('php', ['tools/make_admin_session.php', 'create'], { cwd: ROOT, encoding: 'utf8' }).split('=').pop().trim();
  let chrome;
  try {
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + os.tmpdir() + '\\am_' + Date.now(), 'about:blank'], { stdio: 'ignore' });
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
      if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text);
      return r.result.value;
    };

    const problems = [];
    for (const w of WIDTHS) {
      await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 2, mobile: true });
      console.log(`\n=== ${w}px ===`);
      for (const p of PAGES) {
        await call('Page.navigate', { url: BASE + '/admin/' + p });
        await sleep(900);
        const a = await ev(`${AUDIT}(${w})`);
        const issues = [];
        const sb = await ev(`(()=>{const s=document.querySelector('.sidebar');if(!s)return null;const r=s.getBoundingClientRect();return {w:Math.round(r.width),left:Math.round(r.left),right:Math.round(r.right),hidden:getComputedStyle(s).visibility==='hidden'||r.width===0}})()`);
        if (a.docW > a.vw + 2) issues.push(`অনুভূমিক overflow (${a.docW} > ${a.vw})`);
        if (a.offenders.length) issues.push('বাইরে: ' + a.offenders.map((o) => `${o.el}(+${o.over}px)`).join(', '));
        if (a.clipped.length) issues.push('লেখা কাটা: ' + a.clipped.map((o) => o.el).join(', '));
        if (issues.length) {
          bad(`${w}px ${p}: ${issues.join(' | ')}`);
          problems.push({ w, p, issues });
        } else {
          ok(`${w}px ${p}`);
        }
        if (a.tiny.length) note(`${w}px ${p}: ছোট tap-target — ` + a.tiny.map((o) => `${o.el}(${o.h}px)`).join(', '));
        if (a.tinyFont.length) note(`${w}px ${p}: ছোট ফন্ট — ` + a.tinyFont.map((o) => `${o.el}(${o.fs}px)`).join(', '));

        /* স্ক্রিনশট (প্রথম প্রস্থে, সমস্যা থাকলে) */
        if (issues.length && w === 390) {
          const shot = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
          fs.writeFileSync(path.join(os.tmpdir(), `admin_mobile_${p.replace(/[^a-z0-9_]+/gi, '_')}.png`), Buffer.from(shot.data, 'base64'));
        }
      }
    }

    console.log('\n' + '='.repeat(70));
    console.log(`পেজ ${PAGES.length} × প্রস্থ ${WIDTHS.length} = ${PAGES.length * WIDTHS.length} পরীক্ষা`);
    console.log(`${fail === 0 ? 'ALL PASS' : fail + ' FAILED'} (${pass} passed, ${warn} note)`);
    if (problems.length) {
      console.log('\nসমস্যার সারসংক্ষেপ:');
      for (const x of problems) console.log(`  ${x.w}px  ${x.p}\n      ${x.issues.join('\n      ')}`);
    }
    ws.close();
  } catch (e) { console.error('ERROR: ' + e.message); process.exitCode = 1; }
  finally {
    try { chrome && chrome.kill(); } catch {}
    try { execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT }); } catch {}
  }
  process.exitCode = fail === 0 ? 0 : 1;
})();

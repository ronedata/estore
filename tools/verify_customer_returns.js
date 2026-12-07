/**
 * tools/verify_customer_returns.js — গ্রাহকের পাতায় কুপন ও ফেরত: success.php-তে ছাড়ের সারি, অর্ডার-বিবরণে "কুপন (CODE)" লেবেল ও ফেরত-কার্ড
 * node tools/run_suite.js verify_customer_returns.js http://estore.test
 * "[T] CR" গ্রাহক/পণ্য ও ORD9984xxxx অর্ডার নিজে বানায়-মোছে।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_CR || 9520);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const PHP = process.env.PHP_BIN || 'php';
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const MOB1 = '01733355501', MOB2 = '01733355502';
const CSRF = 'a'.repeat(32);
const sessionAdmin = () => { const sid = require('crypto').randomBytes(13).toString('hex'); fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:11:"Super Admin";admin_permissions|a:1:{i:0;s:14:"view_dashboard";}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`); return sid; };
let ADMIN_SID = '';

function cleanup() {
  try {
    const oids = sql("SELECT id FROM orders WHERE order_code LIKE 'ORD9984%'").split('\n').filter(Boolean);
    if (oids.length) {
      const i = oids.join(',');
      sql(`DELETE FROM customer_return_items WHERE return_id IN (SELECT id FROM customer_returns WHERE order_id IN (${i}))`);
      sql(`DELETE FROM customer_returns WHERE order_id IN (${i})`);
      for (const t of ['order_payments', 'order_items', 'order_status_history']) sql(`DELETE FROM ${t} WHERE order_id IN (${i})`);
      sql(`DELETE FROM orders WHERE id IN (${i})`);
    }
    sql(`DELETE FROM customers WHERE mobile IN ('${MOB1}','${MOB2}')`);
    sql(`DELETE FROM customer_login_attempts WHERE mobile IN ('${MOB1}','${MOB2}')`);
    const pids = sql("SELECT id FROM products WHERE name LIKE '[T] CR%'").split('\n').filter(Boolean);
    if (pids.length) { sql(`DELETE FROM stock_movements WHERE product_id IN (${pids.join(',')})`); sql(`DELETE FROM products WHERE id IN (${pids.join(',')})`); }
  } catch (e) { console.log('cleanup: ' + e.message); }
  if (ADMIN_SID) try { fs.unlinkSync(`C:/laragon/tmp/sess_${ADMIN_SID}`); } catch {}
}

function send(ws, id, method, params = {}) {
  return new Promise((resolve, reject) => {
    const to = setTimeout(() => reject(new Error('timeout: ' + method)), 30000);
    const onMsg = (ev) => { const m = JSON.parse(ev.data); if (m.id === id) { clearTimeout(to); ws.removeEventListener('message', onMsg); m.error ? reject(new Error(JSON.stringify(m.error))) : resolve(m.result); } };
    ws.addEventListener('message', onMsg);
    ws.send(JSON.stringify({ id, method, params }));
  });
}

function client(cookie = '') {
  const c = { cookie };
  c.req = async (p, data) => {
    const o = { redirect: 'manual', headers: c.cookie ? { Cookie: c.cookie } : {} };
    if (data) { o.method = 'POST'; o.headers['Content-Type'] = 'application/x-www-form-urlencoded'; o.body = new URLSearchParams(data).toString(); }
    const r = await fetch(BASE + p, o);
    const set = (r.headers.getSetCookie ? r.headers.getSetCookie() : []).map((x) => x.split(';')[0]).find((x) => x.startsWith('PHPSESSID='));
    if (set) c.cookie = set;
    return { status: r.status, loc: r.headers.get('location') || '', text: await r.text() };
  };
  c.login = async (mobile) => {
    const page = await c.req('/account.php');
    const t = (page.text.match(/name="csrf" value="([^"]+)"/) || [])[1] || '';
    return (await c.req('/account.php', { csrf: t, mode: 'login', mobile, password: 'testpass123' })).status === 302;
  };
  return c;
}

(async () => {
  cleanup();
  let chrome;
  const before = [sql('SELECT COUNT(*) FROM orders'), sql('SELECT COUNT(*) FROM customers'), sql('SELECT COUNT(*) FROM products')].join('/');
  try {
    const hash = execFileSync(PHP, ['-r', "echo password_hash('testpass123', PASSWORD_DEFAULT);"], { encoding: 'utf8' }).trim();
    sql(`INSERT INTO customers (mobile, name, password_hash, active) VALUES ('${MOB1}', '[T] CR One', '${hash}', 1), ('${MOB2}', '[T] CR Two', '${hash}', 1)`);
    const C1 = sql(`SELECT id FROM customers WHERE mobile='${MOB1}'`);
    sql("INSERT INTO products (name, price, stock, active, cost_price) VALUES ('[T] CR Toy', 500, 20, 1, 200)");
    const P = sql("SELECT id FROM products WHERE name='[T] CR Toy'");
    const mk = (code, sub, disc, by, coupon, status) => {
      const tok = require('crypto').randomBytes(16).toString('hex');
      sql(`INSERT INTO orders (order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, discount, discount_note, discount_by, coupon_code, total, payment_method, status, customer_id, public_token, created_at) VALUES ('${code}','[T] CR One','${MOB1}','[T] ঠিকানা','dhaka',0,${sub},${disc},${disc > 0 ? "'note'" : 'NULL'},${by ? `'${by}'` : 'NULL'},${coupon ? `'${coupon}'` : 'NULL'},${sub - disc},'COD','${status}',${C1},'${tok}',NOW())`);
      const id = sql(`SELECT id FROM orders WHERE order_code='${code}'`);
      sql(`INSERT INTO order_items (order_id, product_id, qty, price, cost) VALUES (${id}, ${P}, ${sub / 500}, 500, 200)`);
      return { id, tok };
    };
    const O = mk('ORD99840001', 1000, 100, 'coupon', 'ZTCUST10', 'delivered');
    const A = mk('ORD99840002', 1000, 50, 'admin', 'ZTCUST10', 'delivered');
    const N = mk('ORD99840003', 500, 0, null, null, 'pending');
    sql(`INSERT INTO order_payments (order_id, amount, method, received_at, created_at) VALUES (${O.id}, 900, 'cash', CURDATE(), NOW())`);
    sql(`UPDATE orders SET paid_amount=900, payment_status='paid' WHERE id=${O.id}`);
    const out = execFileSync(PHP, ['-r', `require 'includes/config.php'; require 'includes/returns.php'; $p=get_pdo(); $it=cr_items($p, ${O.id}); $id=array_key_first($it); var_export(cr_create($p, ${O.id}, [$id=>['qty'=>1,'restock'=>false]], 'INTERNALREASON', '450', 'cash', 'INTERNALNOTE', date('Y-m-d')));`], { encoding: 'utf8', cwd: path.join(__dirname, '..') });
    check(/true/.test(out), 'ফিক্সচার: ১টি পণ্য ফেরত (নষ্ট, রিফান্ড ৪৫০) → ' + out.replace(/\s+/g, ' ').slice(0, 60));
    const F = mk('ORD99840004', 500, 0, null, null, 'delivered');
    execFileSync(PHP, ['-r', `require 'includes/config.php'; require 'includes/returns.php'; $p=get_pdo(); $it=cr_items($p, ${F.id}); $id=array_key_first($it); cr_create($p, ${F.id}, [$id=>['qty'=>1,'restock'=>true]], 'INTERNALREASON', '0', '', '', date('Y-m-d'));`], { encoding: 'utf8', cwd: path.join(__dirname, '..') });
    ADMIN_SID = sessionAdmin();

    console.log('\n=== success.php (গোপন কোড দিয়ে) ===');
    const pub = client();
    let h = (await pub.req('/success.php?t=' + O.tok)).text;
    check(h.includes('id="sumDiscount"') && h.includes('কুপন (ZTCUST10)') && /−৳100|−\s*৳\s*100/.test(h.replace(/&minus;/g, '−')), 'কুপনের অর্ডারে "কুপন (ZTCUST10) −৳100" সারি');
    check(h.includes('সাবটোটাল') && h.includes('সর্বমোট') && /৳900/.test(h), 'সাবটোটাল ১০০০, ছাড় ১০০, সর্বমোট ৳900 — যোগফল মেলে');
    h = (await pub.req('/success.php?t=' + A.tok)).text;
    check(h.includes('id="sumDiscount"') && h.includes('ডিসকাউন্ট') && !h.includes('কুপন (ZTCUST10)'), 'অ্যাডমিনের দেওয়া ছাড়ে (coupon_code থাকলেও) লেবেল "ডিসকাউন্ট", কুপনের নাম নয়');
    h = (await pub.req('/success.php?t=' + N.tok)).text;
    check(!h.includes('id="sumDiscount"'), 'ছাড় না থাকলে সারি নেই');
    check(!(await pub.req('/success.php?t=' + 'f'.repeat(32))).text.includes('sumDiscount'), 'ভুল কোডে কিছু দেখায় না');

    console.log('\n=== অর্ডার-বিবরণ (লগইন করা গ্রাহক) ===');
    const c1 = client(); check(await c1.login(MOB1), 'গ্রাহক ১ লগইন');
    h = (await c1.req('/single_order_details.php?id=' + O.id)).text;
    check((h.match(/কুপন \(ZTCUST10\)/g) || []).length >= 3, 'ছাড়ের লেবেল "কুপন (ZTCUST10)" তিন জায়গায় (সারসংক্ষেপ, টেবিল, মোবাইল)');
    check(h.includes('id="odReturns"') && h.includes('[T] CR Toy &times; 1') && /ফেরত-মূল্য <strong>৳450/.test(h), 'ফেরত-কার্ড: পণ্য ×১, ফেরত-মূল্য ৳450');
    check(/রিফান্ড: <strong[^>]*>৳450<\/strong> \(নগদ\)/.test(h), 'রিফান্ড ৳450 (নগদ)');
    check(h.includes('id="odNetTotal"') && /id="odNetTotal">৳450</.test(h) && (h.match(/ফেরতের পর মোট/g) || []).length >= 3, '"ফেরতের পর মোট ৳450" তিন জায়গায় (৯০০ − ৪৫০)');
    check(!/INTERNALREASON|INTERNALNOTE|damaged|back in stock/.test(h), 'অভ্যন্তরীণ কারণ, নোট ও "damaged" গ্রাহককে দেখায় না');
    check(!h.includes('>test<') && !/দিয়েছেন|coupon</.test(h.replace(/ZTCUST10/g, '')), 'কে করেছে (অ্যাডমিন) বা discount_by গ্রাহককে দেখায় না');
    h = (await c1.req('/single_order_details.php?id=' + A.id)).text;
    check(!h.includes('id="odReturns"') && h.includes('ডিসকাউন্ট') && !h.includes('কুপন (ZTCUST10)') && !h.includes('ফেরতের পর মোট'), 'ফেরত-ছাড়া অর্ডারে কার্ড/সারি নেই; অ্যাডমিন-ছাড়ে "ডিসকাউন্ট"');
    h = (await c1.req('/single_order_details.php?id=' + N.id)).text;
    check(!h.includes('id="odReturns"') && !h.includes('ফেরত'), 'সাধারণ অর্ডারে ফেরতের কিছুই নেই');
    const c2 = client(); await c2.login(MOB2);
    h = (await c2.req('/single_order_details.php?id=' + O.id)).text;
    check(!h.includes('id="odReturns"') && !h.includes('ZTCUST10') && !h.includes('[T] CR Toy'), 'অন্য গ্রাহক এই অর্ডার দেখলে ফেরত/কুপন কিছুই পায় না (গোপনীয়তা অক্ষত)');

    console.log('');
    console.log('=== ফেরতের স্ট্যাটাস (ডেলিভারড-এর পর) ===');
    let hs = (await c1.req('/single_order_details.php?id=' + O.id)).text;
    check(/id="odReturnState">Partly returned</.test(hs) && /id="odReturnStep".*?Partly returned</s.test(hs) && /ডেলিভারড/.test(hs), 'কিছু পণ্য ফেরত: স্ট্যাটাসে "ডেলিভারড" + "Partly returned" ব্যাজ ও টাইমলাইনের শেষে "Partly returned"');
    hs = (await c1.req('/single_order_details.php?id=' + F.id)).text;
    check(/id="odReturnState">Returned</.test(hs) && /id="odReturnStep".*?Returned</s.test(hs), 'সব পণ্য ফেরত: "Returned"');
    hs = (await c1.req('/single_order_details.php?id=' + A.id)).text;
    check(!hs.includes('odReturnState') && !hs.includes('odReturnStep'), 'ফেরত-ছাড়া ডেলিভারড অর্ডারে এই ব্যাজ নেই');
    hs = (await c1.req('/single_order_details.php?id=' + N.id)).text;
    check(!hs.includes('odReturnState'), 'পেন্ডিং অর্ডারে নেই');
    const adm = client('PHPSESSID=' + ADMIN_SID);
    hs = (await adm.req('/admin/order_view.php?id=' + O.id)).text;
    check(/id="ovReturnState"[^>]*>Partly returned</.test(hs), 'অ্যাডমিনের অর্ডার-ভিউ: "Partly returned"');
    hs = (await adm.req('/admin/order_view.php?id=' + F.id)).text;
    check(/id="ovReturnState"[^>]*>Returned</.test(hs), 'অ্যাডমিনের অর্ডার-ভিউ: সব ফেরত → "Returned"');
    hs = (await adm.req('/admin/orders.php?q=ORD99840001')).text;
    check(/ret-badge[^>]*>Partly returned</.test(hs), 'অ্যাডমিনের অর্ডার-তালিকা: "Partly returned" ব্যাজ');
    hs = (await adm.req('/admin/orders.php?q=ORD99840004')).text;
    check(/ret-badge[^>]*>Returned</.test(hs), 'অ্যাডমিনের অর্ডার-তালিকা: সব ফেরত → "Returned"');
    hs = (await adm.req('/admin/orders.php?q=ORD99840002')).text;
    check(!hs.includes('ret-badge'), 'ফেরত-ছাড়া অর্ডারে ব্যাজ নেই');
    console.log('\n=== headless Chrome ===');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'cr_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable'); await call('Network.setCacheDisabled', { cacheDisabled: true });
    await call('Network.setCookie', { name: 'PHPSESSID', value: c1.cookie.split('=')[1], domain: new URL(BASE).hostname, path: '/' });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    const shot = async (n) => { const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, n + '.png'), Buffer.from(s.data, 'base64')); };
    for (const w of [1326, 390]) {
      await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 });
      await call('Page.navigate', { url: `${BASE}/single_order_details.php?id=${O.id}` }); await sleep(2800);
      check(await ev(`document.documentElement.scrollWidth <= ${w + 1}`) && await ev("!!document.getElementById('odReturns')"), `${w}px: অর্ডার-বিবরণ স্ক্রিনের ভেতরে, ফেরত-কার্ড আছে`);
      await ev("document.getElementById('odReturns').scrollIntoView({behavior:'instant', block:'center'})"); await sleep(500);
      await shot('cust_returns_' + w);
    }
    await call('Page.navigate', { url: `${BASE}/success.php?t=${O.tok}` }); await sleep(2800);
    check(await ev("document.documentElement.scrollWidth <= 391"), '390px: success.php স্ক্রিনের ভেতরে');
    await ev("document.getElementById('sumDiscount').scrollIntoView({behavior:'instant', block:'center'})"); await sleep(500); await shot('cust_success_390');
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  check([sql('SELECT COUNT(*) FROM orders'), sql('SELECT COUNT(*) FROM customers'), sql('SELECT COUNT(*) FROM products')].join('/') === before, 'টেস্ট শেষে অর্ডার, গ্রাহক ও পণ্য আগের সংখ্যায়');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

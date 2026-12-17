/**
 * tools/verify_return_requests.js — গ্রাহকের ফেরত-আবেদন: জমা, নিয়ম, মালিকানা, CSRF, অনুমোদন/বাতিল, সম্পন্ন, মোবাইল
 * node tools/run_suite.js verify_return_requests.js http://estore.test
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_RQ || 9531);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const PHP = process.env.PHP_BIN || 'php';
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const MOB1 = '01733355511', MOB2 = '01733355512';
const CSRF = 'a'.repeat(32);
const sessionAdmin = () => { const sid = require('crypto').randomBytes(13).toString('hex'); fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:11:"Super Admin";admin_permissions|a:1:{i:0;s:14:"view_dashboard";}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`); return sid; };
let ADMIN_SID = '';

function cleanup() {
  try {
    const oids = sql("SELECT id FROM orders WHERE order_code LIKE 'ORD9985%'").split('\n').filter(Boolean);
    if (oids.length) {
      const i = oids.join(',');
      sql(`DELETE FROM return_request_items WHERE request_id IN (SELECT id FROM return_requests WHERE order_id IN (${i}))`);
      sql(`DELETE FROM return_requests WHERE order_id IN (${i})`);
      sql(`DELETE FROM customer_return_items WHERE return_id IN (SELECT id FROM customer_returns WHERE order_id IN (${i}))`);
      sql(`DELETE FROM customer_returns WHERE order_id IN (${i})`);
      for (const t of ['order_payments', 'order_items', 'order_status_history']) sql(`DELETE FROM ${t} WHERE order_id IN (${i})`);
      sql(`DELETE FROM orders WHERE id IN (${i})`);
    }
    sql(`DELETE FROM customers WHERE mobile IN ('${MOB1}','${MOB2}')`);
    sql(`DELETE FROM customer_login_attempts WHERE mobile IN ('${MOB1}','${MOB2}')`);
    const pids = sql("SELECT id FROM products WHERE name LIKE '[T] RQ%'").split('\n').filter(Boolean);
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
  const count = () => ['orders', 'customers', 'products', 'return_requests', 'return_request_items', 'customer_returns'].map((t) => sql('SELECT COUNT(*) FROM ' + t)).join('/');
  let before = '', days = '', throttleMax = '0';
  try {
    await fetch(BASE + '/track_orders.php');
    before = count();
    days = sql("SELECT value FROM settings WHERE `key`='return_request_days'");
    throttleMax = sql('SELECT COALESCE(MAX(id),0) FROM public_throttle');
    sql("UPDATE settings SET value='7' WHERE `key`='return_request_days'");
    const hash = execFileSync(PHP, ['-r', "echo password_hash('testpass123', PASSWORD_DEFAULT);"], { encoding: 'utf8' }).trim();
    sql(`INSERT INTO customers (mobile, name, password_hash, active) VALUES ('${MOB1}', '[T] RQ One', '${hash}', 1), ('${MOB2}', '[T] RQ Two', '${hash}', 1)`);
    const C1 = sql(`SELECT id FROM customers WHERE mobile='${MOB1}'`);
    sql("INSERT INTO products (name, price, stock, active, cost_price) VALUES ('[T] RQ Toy', 500, 20, 1, 200)");
    const P = sql("SELECT id FROM products WHERE name='[T] RQ Toy'");
    const mk = (code, status, age) => {
      sql(`INSERT INTO orders (order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, total, payment_method, status, customer_id, public_token, created_at) VALUES ('${code}','[T] RQ One','${MOB1}','[T] ঠিকানা','dhaka',0,1000,1000,'COD','${status}',${C1},'${require('crypto').randomBytes(16).toString('hex')}',NOW() - INTERVAL ${age} DAY)`);
      const id = sql(`SELECT id FROM orders WHERE order_code='${code}'`);
      sql(`DELETE FROM order_status_history WHERE order_id=${id}`);
      sql(`INSERT INTO order_items (order_id, product_id, qty, price, cost) VALUES (${id}, ${P}, 2, 500, 200)`);
      return { id, item: sql(`SELECT id FROM order_items WHERE order_id=${id}`) };
    };
    const O = mk('ORD99850001', 'delivered', 1), OLD = mk('ORD99850002', 'delivered', 30), PEND = mk('ORD99850003', 'pending', 1);
    const LATE = mk('ORD99850004', 'delivered', 30);
    sql(`INSERT INTO order_status_history (order_id, from_status, to_status, source, created_at) VALUES (${LATE.id}, 'shipped', 'delivered', 'admin', NOW())`);

    const c1 = client(); check(await c1.login(MOB1), 'গ্রাহক ১ লগইন');
    const c2 = client(); await c2.login(MOB2);
    const page = async (o) => (await c1.req('/single_order_details.php?id=' + o.id)).text;
    const rows = (o, w = '') => sql(`SELECT COUNT(*) FROM return_requests WHERE order_id=${o.id} ${w}`);
    const post = async (c, o, extra) => c.req('/return_request.php', { csrf: ((await c.req('/track_orders.php')).text.match(/name="csrf-token" content="([^"]+)"/) || [])[1] || '', order_id: o.id, action: 'create', reason: 'সাইজ মেলেনি', [`qty[${o.item}]`]: '1', ...extra });

    console.log('\n=== কে আবেদন করতে পারেন ===');
    check((await page(O)).includes('id="rqForm"'), 'নতুন Delivered অর্ডারে ফর্ম আছে');
    check(!(await page(OLD)).includes('id="rqForm"'), '৩০ দিন আগের অর্ডারে ফর্ম নেই');
    check((await page(LATE)).includes('id="rqForm"'), 'অর্ডার পুরোনো হলেও আজ ডেলিভারি হলে ফর্ম আছে');
    check(!(await page(PEND)).includes('id="odRequest"'), 'পেন্ডিং অর্ডারে কার্ডই নেই');
    const dash = async () => (await c1.req('/account_dashboard.php')).text;
    const retLinks = (d) => (d.match(/class="ac-ordret"/g) || []).length;
    let d0 = await dash();
    check(retLinks(d0) === 2 && d0.includes('#odRequest"><i class="fa-solid fa-rotate-left"></i> ফেরত দিন'), 'অর্ডার তালিকায় শুধু যোগ্য ২টি অর্ডারে "ফেরত দিন" লিংক');
    check(!/<a class="ac-ord"[^>]*>(?:(?!<\/a>)[^])*<a /.test(d0), 'লিংকের ভেতরে লিংক নেই');
    await post(c1, OLD); await post(c1, PEND);
    check(rows(OLD) === '0' && rows(PEND) === '0', 'সরাসরি POST করেও পুরোনো/পেন্ডিং অর্ডারে আবেদন হয় না');
    const other = await post(c2, O);
    check(other.status === 302 && other.loc.includes('track_orders') && rows(O) === '0', 'অন্য গ্রাহক এই অর্ডারে আবেদন করতে পারেন না');
    const noCsrf = await c1.req('/return_request.php', { order_id: O.id, action: 'create', reason: 'সাইজ মেলেনি', [`qty[${O.item}]`]: '1' });
    check(noCsrf.status === 403 && rows(O) === '0', 'CSRF ছাড়া 403');
    for (const [extra, what] of [[{ [`qty[${O.item}]`]: '3' }, 'বেশি পরিমাণ'], [{ [`qty[${O.item}]`]: '-1' }, 'ঋণাত্মক'], [{ [`qty[${O.item}]`]: '0' }, 'শূন্য'], [{ reason: 'xyz' }, 'অজানা কারণ'], [{ [`qty[${O.item}]`]: '0', [`qty[${PEND.item}]`]: '1' }, 'অন্য অর্ডারের পণ্য']]) {
      const r = await post(c1, O, extra);
      check(r.status === 302 && rows(O) === '0', what + ' বাতিল');
    }

    console.log('\n=== জমা, প্রত্যাহার, অনুমোদন ===');
    await post(c1, O, { details: '<script>x</script>' });
    let h = await page(O);
    check(rows(O, "AND status='pending'") === '1' && h.includes('অপেক্ষমাণ') && h.includes('&lt;script&gt;x') && !h.includes('<script>x'), 'আবেদন জমা, লেখা escape হয়ে দেখায়');
    await post(c1, O);
    check(rows(O) === '1', 'চলমান আবেদন থাকলে দ্বিতীয়টি হয় না');
    check(retLinks(await dash()) === 1, 'চলমান আবেদন থাকলে সেই অর্ডারে "ফেরত দিন" লিংক নেই');
    let rid = sql(`SELECT id FROM return_requests WHERE order_id=${O.id}`);
    await post(c1, O, { action: 'cancel', request_id: rid });
    check(rows(O, "AND status='cancelled'") === '1', 'গ্রাহক প্রত্যাহার করতে পারেন');
    await post(c1, O);
    rid = sql(`SELECT id FROM return_requests WHERE order_id=${O.id} AND status='pending'`);
    ADMIN_SID = sessionAdmin();
    const adm = client('PHPSESSID=' + ADMIN_SID);
    let a = (await adm.req('/admin/returns.php')).text;
    check(a.includes('id="rqTable"') && a.includes('ORD99850001') && /nav-badge[^>]*data-count="/.test(a), 'অ্যাডমিন তালিকা ও মেনু-ব্যাজে আবেদন');
    const decide = (action, note = '') => adm.req('/admin/order_return.php', { csrf: CSRF, order_id: O.id, request_id: rid, action, admin_note: note });
    await decide('reject');
    check(rows(O, "AND status='pending'") === '1', 'কারণ ছাড়া Reject হয় না');
    sql(`UPDATE orders SET status='shipped' WHERE id=${O.id}`);
    await decide('approve');
    check(rows(O, "AND status='pending'") === '1', 'অর্ডার Delivered না থাকলে Approve হয় না');
    sql(`UPDATE orders SET status='delivered' WHERE id=${O.id}`);
    await decide('approve', 'পণ্যটি পাঠান');
    check(rows(O, "AND status='approved'") === '1' && sql(`SELECT stock FROM products WHERE id=${P}`) === '20' && sql(`SELECT returned_amount FROM orders WHERE id=${O.id}`) === '0.00', 'Approve: স্টক ও টাকা বদলায় না');
    h = await page(O);
    check(h.includes('অনুমোদিত') && h.includes('পণ্যটি পাঠান'), 'গ্রাহক অনুমোদন ও বার্তা দেখেন');
    a = (await adm.req('/admin/order_view.php?id=' + O.id)).text;
    check(new RegExp(`name="qty\\[${O.item}\\]" min="0" max="2" value="1"`).test(a) && a.includes('value="সাইজ মেলেনি" maxlength'), 'ফেরত-ফর্মে পরিমাণ ও কারণ আগে থেকে বসানো');
    await adm.req('/admin/order_return.php', { csrf: CSRF, order_id: O.id, action: 'create', [`qty[${O.item}]`]: '1', [`restock[${O.item}]`]: '1', reason: 'সাইজ মেলেনি', refund: '0' });
    check(rows(O, "AND status='completed' AND return_id IS NOT NULL") === '1', 'ফেরত সংরক্ষণে আবেদন "completed"');
    const retId = sql(`SELECT id FROM customer_returns WHERE order_id=${O.id}`);
    const dr = await dash();
    check((dr.match(/class="ac-pill ac-retpill">Partly returned/g) || []).length === 1, 'ফেরত নেওয়া অর্ডারের তালিকায় "Partly returned" ব্যাজ');
    await adm.req('/admin/order_return.php', { csrf: CSRF, order_id: O.id, action: 'delete', return_id: retId });
    check(rows(O, "AND status='approved' AND return_id IS NULL") === '1', 'ফেরত মুছলে আবেদন আবার "approved"');
    check(!(await dash()).includes('ac-retpill">'), 'ফেরত মুছলে তালিকার ব্যাজ চলে যায়');
    await decide('reject', 'পণ্য ব্যবহার করা');
    check(rows(O, "AND status='rejected'") === '1' && (await page(O)).includes('পণ্য ব্যবহার করা'), 'Reject-এর কারণ গ্রাহক দেখেন');

    const msg = () => sql(`SELECT IFNULL(admin_note,'-') FROM return_requests WHERE id=${rid}`);
    await decide('note', 'নতুন বার্তা <b>x</b>');
    const hm = await page(O);
    check(msg() === 'নতুন বার্তা <b>x</b>' && hm.includes('নতুন বার্তা &lt;b&gt;x'), 'অ্যাডমিন বার্তা বদলাতে পারেন, গ্রাহক নতুনটি দেখেন');
    await decide('note', '');
    check(msg() === 'নতুন বার্তা <b>x</b>', 'Reject করা আবেদনের বার্তা ফাঁকা করা যায় না');
    await adm.req('/admin/order_return.php', { csrf: 'bad', order_id: O.id, request_id: rid, action: 'note', admin_note: 'hack' });
    await post(c1, O, { action: 'note', request_id: rid, admin_note: 'hack' });
    check(msg() === 'নতুন বার্তা <b>x</b>', 'CSRF ছাড়া বা গ্রাহকের দিক থেকে বার্তা বদলায় না');
    a = (await adm.req('/admin/order_view.php?id=' + O.id)).text;
    check(a.includes('Edit Message') && a.includes('Save Message'), 'অ্যাডমিনে Edit Message আছে');
    sql(`UPDATE return_requests SET status='pending' WHERE id=${rid}`);
    await decide('note', '');
    check(msg() === '-', 'অন্য অবস্থায় বার্তা মুছে ফেলা যায়');
    await decide('note', 'আগের বার্তা');
    await decide('approve');
    check(msg() === 'আগের বার্তা', 'ফাঁকা ঘরে Approve করলে আগের বার্তা থাকে');

    const st = () => sql(`SELECT status FROM return_requests WHERE id=${rid}`);
    sql(`DELETE FROM return_request_items WHERE request_id IN (SELECT id FROM return_requests WHERE order_id=${O.id} AND id<>${rid})`);
    sql(`DELETE FROM return_requests WHERE order_id=${O.id} AND id<>${rid}`);
    await decide('reject', 'প্রথম কারণ');
    a = (await adm.req('/admin/order_view.php?id=' + O.id)).text;
    check(st() === 'rejected' && a.includes('value="approve"') && !a.includes('value="reject"'), 'Approved থেকে Reject; Rejected-এ শুধু Approve বাটন');
    await decide('approve');
    check(st() === 'approved' && msg() === '-', 'Rejected থেকে আবার Approve, পুরোনো বাতিলের কারণ মুছে যায়');
    a = (await adm.req('/admin/order_view.php?id=' + O.id)).text;
    check(a.includes('value="reject"') && !a.includes('value="approve"'), 'Approved-এ শুধু Reject বাটন');
    await decide('reject', 'দ্বিতীয় কারণ');
    await post(c1, O);
    await decide('approve');
    check(st() === 'rejected' && rows(O, "AND status='pending'") === '1', 'গ্রাহকের নতুন আবেদন চলমান থাকলে পুরোনোটি Approve হয় না');

    console.log('\n=== সময়সীমার সেটিং ===');
    await adm.req('/admin/returns.php', { csrf: CSRF, days: '999' });
    check(sql("SELECT value FROM settings WHERE `key`='return_request_days'") === '7', 'অবৈধ সংখ্যা সংরক্ষণ হয় না');
    await adm.req('/admin/returns.php', { csrf: CSRF, days: '0' });
    check(!(await page(LATE)).includes('id="rqForm"') && retLinks(await dash()) === 0, '0 দিলে ফর্ম ও তালিকার লিংক বন্ধ');
    await adm.req('/admin/returns.php', { csrf: CSRF, days: '7' });

    console.log('\n=== headless Chrome ===');
    await post(c1, LATE, { details: 'বাক্স খোলার পর দেখি একটি অংশ ভাঙা। ছবি পাঠাতে পারব।' });
    sql(`UPDATE return_requests SET admin_note='পণ্যটি কুরিয়ারে পাঠান, পেলে রিফান্ড দেওয়া হবে।' WHERE order_id=${LATE.id}`);
    h = await page(LATE);
    check(/class="rq-title">সাইজ মেলেনি<\/h4>\s*<p class="rq-desc">বাক্স/.test(h) && h.includes('class="rq-note"><strong>দোকানের বার্তা'), 'কারণ শিরোনামে, নিচে বিবরণ, দোকানের বার্তা আলাদা বক্সে');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'rq_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    const view = async (cookie, url, sel, name, w) => {
      await call('Network.setCookie', { name: 'PHPSESSID', value: cookie.split('=')[1], domain: new URL(BASE).hostname, path: '/' });
      await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 });
      await call('Page.navigate', { url: BASE + url }); await sleep(2800);
      check(await ev(`document.documentElement.scrollWidth <= ${w + 1} && !!document.querySelector('${sel}')`), `${name} ${w}px: স্ক্রিনের ভেতরে`);
      await ev(`(document.querySelector('#odRequest details')||{}).open = true; document.querySelector('${sel}').scrollIntoView({behavior:'instant', block:'center'})`); await sleep(500);
      const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, `${name}_${w}.png`), Buffer.from(s.data, 'base64'));
    };
    const FORM = mk('ORD99850005', 'delivered', 1);
    for (const w of [1326, 390]) {
      await call('Network.setCookie', { name: 'PHPSESSID', value: c1.cookie.split('=')[1], domain: new URL(BASE).hostname, path: '/' });
      await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 });
      await call('Page.navigate', { url: BASE + '/account_dashboard.php' }); await sleep(2800);
      await ev("document.getElementById('tab-orders').click(); document.querySelector('.ac-ordret').scrollIntoView({behavior:'instant', block:'center'})"); await sleep(600);
      check(await ev(`document.documentElement.scrollWidth <= ${w + 1} && !!document.querySelector('.ac-ordret a') && document.querySelector('.ac-ordret a').offsetHeight >= 30`), `rq_dash ${w}px: "ফেরত দিন" দেখা যায়, স্ক্রিনের ভেতরে`);
      const sd = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, `rq_dash_${w}.png`), Buffer.from(sd.data, 'base64'));
      await view(c1.cookie, '/single_order_details.php?id=' + FORM.id, '#rqForm', 'rq_form', w);
      await view(c1.cookie, '/single_order_details.php?id=' + LATE.id, '#odRequest', 'rq_pending', w);
      await view(adm.cookie, '/admin/order_view.php?id=' + LATE.id, '.rq-admin', 'rq_admin_order', w);
      await ev("document.querySelector('.rq-admin input[name=admin_note]').focus()");
      for (const type of ['keyDown', 'keyUp']) await call('Input.dispatchKeyEvent', { type, key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: type === 'keyDown' ? String.fromCharCode(13) : '' });
      await sleep(1500);
      check(rows(LATE, "AND status='pending'") === '1', `${w}px: কারণের ঘরে Enter চাপলে Approve হয় না`);
      await view(adm.cookie, '/admin/returns.php', '#rqCard', 'rq_admin_list', w);
    }
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally {
    try { chrome && chrome.kill(); } catch {}
    cleanup();
    if (days !== '') sql(`UPDATE settings SET value='${days}' WHERE \`key\`='return_request_days'`);
    sql(`DELETE FROM public_throttle WHERE bucket='return_request' AND id > ${throttleMax}`);
  }
  check(count() === before, 'টেস্ট শেষে ডাটা আগের অবস্থায়');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

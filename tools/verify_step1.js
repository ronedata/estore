/**
 * tools/verify_step1.js — SKU ফিল্ড, কার্ট খালি, গ্রাহকের পাসওয়ার্ড বদল, অপঠিত মেসেজ ব্যাজ, CSS/JS ?v=
 * node tools/verify_step1.js [url]
 * "[T]" পণ্য, গ্রাহক, মেসেজ ও অস্থায়ী সেশন নিজে বানায়-মোছে।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_S1 || 9511);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const PHP = process.env.PHP_BIN || 'php';
const ROOT = path.join(__dirname, '..');
const SESS_DIR = 'C:/laragon/tmp';
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const hashOf = (pw) => execFileSync(PHP, ['-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', pw], { encoding: 'utf8' }).trim();
const CSRF = 'a'.repeat(32);
const MOB = '01733344466';
const sids = [];

const adminSession = (role, perms) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  const pl = perms.map((p, i) => `i:${i};s:${p.length}:"${p}";`).join('');
  fs.writeFileSync(`${SESS_DIR}/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${role.length}:"${role}";admin_permissions|a:${perms.length}:{${pl}}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  sids.push(sid);
  return sid;
};

function client(cookie = '') {
  const c = { cookie };
  c.req = async (p, data) => {
    const o = { redirect: 'manual', headers: c.cookie ? { Cookie: c.cookie } : {} };
    if (data) { o.method = 'POST'; o.headers['Content-Type'] = 'application/x-www-form-urlencoded'; o.body = new URLSearchParams(data).toString(); }
    const r = await fetch(BASE + p, o);
    const set = (r.headers.getSetCookie ? r.headers.getSetCookie() : []).map((x) => x.split(';')[0]).find((x) => x.startsWith('PHPSESSID='));
    if (set) c.cookie = set;
    return { status: r.status, location: r.headers.get('location') || '', text: await r.text() };
  };
  c.token = async (p) => ((await c.req(p)).text.match(/name="csrf-token" content="([^"]+)"/) || [])[1] || '';
  return c;
}

function cleanup() {
  try {
    const ids = sql("SELECT id FROM products WHERE name LIKE '[T] S1%'").split('\n').filter(Boolean);
    if (ids.length) {
      for (const t of ['home_section_products', 'product_images', 'product_videos', 'stock_movements']) sql(`DELETE FROM ${t} WHERE product_id IN (${ids})`);
      sql(`DELETE FROM products WHERE id IN (${ids})`);
    }
    sql(`DELETE FROM customer_password_resets WHERE customer_id IN (SELECT id FROM customers WHERE mobile='${MOB}')`);
    sql("DELETE FROM customer_password_resets WHERE token_hash=REPEAT('b',64)");
    sql(`DELETE FROM customer_login_attempts WHERE mobile='${MOB}'`);
    sql(`DELETE FROM customers WHERE mobile='${MOB}' AND name LIKE '[T]%'`);
    sql("DELETE FROM contact_messages WHERE name LIKE '[T] S1%'");
  } catch (e) { console.log('cleanup: ' + e.message); }
  for (const s of sids) try { fs.unlinkSync(`${SESS_DIR}/sess_${s}`); } catch {}
}

function send(ws, id, method, params = {}) {
  return new Promise((resolve, reject) => {
    const to = setTimeout(() => reject(new Error('timeout: ' + method)), 30000);
    const onMsg = (ev) => { const m = JSON.parse(ev.data); if (m.id === id) { clearTimeout(to); ws.removeEventListener('message', onMsg); m.error ? reject(new Error(JSON.stringify(m.error))) : resolve(m.result); } };
    ws.addEventListener('message', onMsg);
    ws.send(JSON.stringify({ id, method, params }));
  });
}

(async () => {
  cleanup();
  let chrome;
  const count = () => [sql('SELECT COUNT(*) FROM products'), sql('SELECT COUNT(*) FROM customers'), sql('SELECT COUNT(*) FROM contact_messages')].join('/');
  const before = count();
  try {
    const SA = adminSession('Super Admin', ['view_dashboard']);
    const NOMSG = adminSession('Staff', ['view_dashboard', 'manage_products']);
    const admin = client('PHPSESSID=' + SA);
    const cat = sql('SELECT id FROM categories ORDER BY id LIMIT 1');

    console.log('\n=== CSS/JS ক্যাশ ভার্সন ===');
    const home = (await client().req('/index.php')).text;
    for (const f of ['css/theme.css', 'css/components.css', 'js/announcements.js', 'js/home.js']) {
      const m = home.match(new RegExp(`(?:href|src)="([^"]*assets/${f}\\?v=(\\d+))"`));
      const real = Math.floor(fs.statSync(path.join(ROOT, 'assets', f)).mtimeMs / 1000);
      check(!!m && Number(m[2]) === real, `${f} লিংকে ফাইলের সময় অনুযায়ী ?v=`);
      if (m) check((await fetch(new URL(m[1], BASE))).status === 200, `${f} ?v= সহ 200`);
    }

    console.log('\n=== SKU ===');
    const save = (extra) => admin.req('/admin/product_form.php', { csrf: CSRF, id: '0', category_id: cat, price: '100', compare_at_price: '', stock: '5', tags: '', specifications: '', description: '', badge_color: '', youtube_url: '', active: 'on', save_product: '1', ...extra });
    const skuOf = (name) => sql(`SELECT IFNULL(sku,'<null>') FROM products WHERE name='${name}'`);
    await save({ name: '[T] S1 A', sku: '  T-S1-100  ' });
    check(skuOf('[T] S1 A') === 'T-S1-100', 'নতুন পণ্যে SKU সংরক্ষণ হয় (ফাঁকা অংশ ছাঁটা)');
    const idA = sql("SELECT id FROM products WHERE name='[T] S1 A'");
    check((await admin.req('/admin/product_form.php?id=' + idA)).text.includes('value="T-S1-100"'), 'এডিট ফর্মে SKU দেখায়');
    check((await client().req('/product_details.php?id=' + idA)).text.includes('SKU: T-S1-100'), 'পণ্য পেজে SKU দেখায়');
    await save({ name: '[T] S1 B', sku: 'T-S1-100' });
    check(skuOf('[T] S1 B') === '<null>', 'ডুপ্লিকেট SKU সংরক্ষণ হয় না, পণ্যের বাকি তথ্য থাকে');
    check((await admin.req('/admin/products.php')).text.includes('তাই SKU সংরক্ষণ হয়নি'), 'ডুপ্লিকেটের সতর্কবার্তা দেখায়');
    await save({ name: '[T] S1 C', sku: 'x'.repeat(41) });
    check(skuOf('[T] S1 C') === '<null>', '৪০ অক্ষরের বেশি SKU বাতিল');
    await save({ id: idA, name: '[T] S1 A', sku: 'T-S1-100' });
    check(skuOf('[T] S1 A') === 'T-S1-100', 'নিজের SKU রেখে আপডেট করা যায়');
    await save({ id: idA, name: '[T] S1 A' });
    check(skuOf('[T] S1 A') === 'T-S1-100', 'ফর্মে sku না এলে আগেরটি অক্ষত');
    check(/name="sku"[^>]*value=""/.test((await admin.req('/admin/product_form.php?copy=' + idA)).text), 'কপি ফর্মে SKU ফাঁকা');
    await save({ id: idA, name: '[T] S1 A', sku: '' });
    check(skuOf('[T] S1 A') === '<null>', 'ফাঁকা দিলে NULL');

    console.log('\n=== কার্ট খালি ===');
    const idB = sql("SELECT id FROM products WHERE name='[T] S1 B'");
    const shop = client();
    let tk = await shop.token('/cart.php');
    const fill = async () => { for (const p of [idA, idB]) await shop.req('/cart_add.php', { csrf: tk, product_id: p, qty: '1' }); };
    const inCart = async () => ((await shop.req('/cart.php')).text.match(/class="cart-row"/g) || []).length;
    await fill();
    check(await inCart() === 2, 'কার্টে ২টি পণ্য');
    await shop.req('/cart_remove.php?all=1');
    check(await inCart() === 2, 'GET লিংকে কার্ট খালি হয় না');
    const bad = await shop.req('/cart_remove.php', { all: '1', csrf: 'wrong' });
    check(bad.location.includes('csrf_error') && await inCart() === 2, 'ভুল CSRF → প্রত্যাখ্যান, কার্ট অক্ষত');
    await shop.req('/cart_remove.php', { all: '1', csrf: tk, next: 'cart.php' });
    check(await inCart() === 0, 'বৈধ POST → কার্ট খালি');

    console.log('\n=== গ্রাহকের পাসওয়ার্ড বদল ===');
    sql(`INSERT INTO customers (mobile, name, password_hash, active) VALUES ('${MOB}', '[T] S1', '${hashOf('oldpass123')}', 1)`);
    const cid = sql(`SELECT id FROM customers WHERE mobile='${MOB}'`);
    const login = async (pw) => { const c = client(); const t = await c.token('/account.php'); const r = await c.req('/account.php', { csrf: t, mode: 'login', mobile: MOB, password: pw }); return { c, ok: r.status === 302 }; };
    const me = await login('oldpass123');
    check(me.ok, 'পুরোনো পাসওয়ার্ডে লগইন');
    tk = await me.c.token('/account_dashboard.php');
    sql(`INSERT INTO customer_password_resets (customer_id, token_hash, expires_at, created_at) VALUES (${cid}, '${'b'.repeat(64)}', DATE_ADD(NOW(), INTERVAL 1 DAY), NOW())`);
    const hash = () => sql(`SELECT password_hash FROM customers WHERE id=${cid}`);
    const h0 = hash();
    const change = async (cur, n1, n2, t = tk) => (await me.c.req('/account_dashboard.php', { csrf: t, action: 'password', current_password: cur, new_password: n1, new_password2: n2 })).text;
    check((await change('oldpass123', 'newpass456', 'newpass456', 'wrong')).includes('মেয়াদোত্তীর্ণ') && hash() === h0, 'ভুল CSRF বাতিল');
    check((await change('nope', 'newpass456', 'newpass456')).includes('বর্তমান পাসওয়ার্ড ভুল') && hash() === h0, 'ভুল বর্তমান পাসওয়ার্ড বাতিল');
    check((await change('oldpass123', 'abc', 'abc')).includes('কমপক্ষে ৬ অক্ষরের') && hash() === h0, 'ছোট পাসওয়ার্ড বাতিল');
    check((await change('oldpass123', 'newpass456', 'other789')).includes('মিলছে না') && hash() === h0, 'দুই পাসওয়ার্ড না মিললে বাতিল');
    check((await change('oldpass123', 'oldpass123', 'oldpass123')).includes('আলাদা দিন') && hash() === h0, 'আগের পাসওয়ার্ডই দিলে বাতিল');
    check((await change('oldpass123', 'newpass456', 'newpass456')).includes('পাসওয়ার্ড বদলানো হয়েছে') && hash() !== h0, 'সঠিক তথ্যে পাসওয়ার্ড বদল');
    check(sql(`SELECT COUNT(*) FROM customer_password_resets WHERE customer_id=${cid} AND used_at IS NULL`) === '0', 'ঝুলে থাকা রিসেট লিংক বাতিল');
    check((await me.c.req('/account_dashboard.php')).status === 200, 'বদলের পরও লগইন থাকে');
    check(!(await login('oldpass123')).ok && (await login('newpass456')).ok, 'পুরোনোটি অচল, নতুনটিতে লগইন');
    tk = await me.c.token('/account_dashboard.php');
    let last = '';
    for (let i = 0; i < 25 && !last.includes('অনেকবার ভুল'); i++) last = await change('nope', 'zzzzzz1', 'zzzzzz1');
    const h1 = hash();
    check(last.includes('অনেকবার ভুল') && (await change('newpass456', 'zzzzzz1', 'zzzzzz1')).includes('অনেকবার ভুল') && hash() === h1, 'বারবার ভুল হলে আটকায়, সঠিকটিও তখন নয়');
    sql(`DELETE FROM customer_login_attempts WHERE mobile='${MOB}'`);

    console.log('\n=== অপঠিত মেসেজ ব্যাজ ===');
    for (const n of [1, 2]) sql(`INSERT INTO contact_messages (name, contact, message, ip, is_read) VALUES ('[T] S1 ${n}', 'x', 'y', '203.0.113.9', 0)`);
    const unread = Number(sql('SELECT COUNT(*) FROM contact_messages WHERE is_read=0'));
    const label = unread > 99 ? '99+' : String(unread);
    const dash = (await admin.req('/admin/index.php')).text;
    check((dash.match(new RegExp(`class="nav-badge"[^>]*data-count="${label.replace('+', '\\+')}"`, 'g')) || []).length === 2, `গ্রুপ ও মেনুতে ব্যাজ ${label}`);
    check(!(await client('PHPSESSID=' + NOMSG).req('/admin/products.php')).text.includes('class="nav-badge"'), 'মেসেজ পারমিশন না থাকলে ব্যাজ নেই');

    console.log('\n=== headless Chrome ===');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 's1_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    let accept = false, dialogs = 0;
    ws.addEventListener('message', (e) => { const m = JSON.parse(e.data); if (m.method === 'Page.javascriptDialogOpening') { dialogs++; call('Page.handleJavaScriptDialog', { accept }).catch(() => {}); } });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })).result.value;
    const host = new URL(BASE).hostname;
    const as = async (cookie) => { await call('Network.clearBrowserCookies'); const [name, value] = cookie.split('='); await call('Network.setCookie', { name, value, domain: host, path: '/' }); };
    const go = async (p, w) => { await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 }); await call('Page.navigate', { url: BASE + p }); await sleep(2000); };
    const shot = async (name) => { const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, name + '.png'), Buffer.from(s.data, 'base64')); };
    const overflow = () => ev('document.documentElement.scrollWidth > 391');

    tk = await shop.token('/cart.php'); await fill();
    await as(shop.cookie); await go('/cart.php', 390);
    check(await ev("!!document.getElementById('cartClearBtn')") && !(await overflow()), '390px: "কার্ট খালি করুন" বাটন আছে, overflow নেই');
    await ev("document.getElementById('cartClearBtn').scrollIntoView({block:'center',behavior:'instant'})"); await sleep(1200); await shot('s1_cart');
    await ev("document.getElementById('cartClearBtn').click()"); await sleep(1500);
    check(dialogs === 1 && await ev("document.querySelectorAll('.cart-row').length") === 2, 'নিশ্চিতকরণে "না" দিলে কার্ট অক্ষত');
    accept = true;
    await ev("document.getElementById('cartClearBtn').click()"); await sleep(2500);
    check(dialogs === 2 && await ev("document.querySelectorAll('.cart-row').length") === 0, '"হ্যাঁ" দিলে কার্ট খালি');

    await as(me.c.cookie); await go('/account_dashboard.php', 390);
    check(await ev("document.querySelectorAll('#password input[type=password]').length") === 3 && !(await overflow()), '390px: পাসওয়ার্ড ফর্ম আছে, overflow নেই');
    await ev("document.getElementById('password').scrollIntoView({block:'center',behavior:'instant'})"); await sleep(1200); await shot('s1_password');

    await as('PHPSESSID=' + SA);
    await go('/admin/index.php', 1326);
    const vis = "[...document.querySelectorAll('.nav-badge')].filter(b => b.getClientRects().length).length";
    check(await ev(vis) === 1, 'গ্রুপ বন্ধ থাকলে গ্রুপ-শিরোনামে ব্যাজ দৃশ্যমান'); await shot('s1_badge_closed');
    await go('/admin/messages.php', 1326);
    check(await ev(vis) === 1 && await ev("!!document.querySelector('.nav-group-body a.active .nav-badge')"), 'গ্রুপ খোলা থাকলে মেনুর পাশে ব্যাজ'); await shot('s1_badge_open');
    await go('/admin/product_form.php', 390);
    check(await ev("!!document.getElementById('pfSku')") && !(await overflow()), '390px: SKU ঘর আছে, overflow নেই');
    await ev("document.getElementById('pfSku').scrollIntoView({block:'center'})"); await shot('s1_sku');
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  const after = count();
  if (after !== before) console.log('    products/customers/messages before=' + before + ' after=' + after);
  check(after === before, 'টেস্ট শেষে পণ্য/গ্রাহক/মেসেজ আগের সংখ্যায়');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

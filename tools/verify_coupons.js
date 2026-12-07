/**
 * tools/verify_coupons.js — কুপন: অ্যাডমিন পাতা, চেকআউটে যাচাই (coupon_check.php), অর্ডারে প্রয়োগ, সীমা, বাতিলে ফাঁকা, মোবাইল/ডেস্কটপ UI
 * node tools/run_suite.js verify_coupons.js http://estore.test
 * "ZT" কুপন, "[T] CP" পণ্য ও "[T] Coupon" অর্ডার নিজে বানায়-মোছে। KEEP_DEMO=1 দিলে কিছুই মোছে না।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_CP || 9518);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const CSRF = 'a'.repeat(32);
const sids = [];
const T0 = new Date(Date.now() - 2000).toISOString().slice(0, 19).replace('T', ' ');
const session = (role, perms) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  const pl = perms.map((p, i) => `i:${i};s:${p.length}:"${p}";`).join('');
  fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${role.length}:"${role}";admin_permissions|a:${perms.length}:{${pl}}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  sids.push(sid);
  return sid;
};

function cleanup() {
  if (process.env.KEEP_DEMO) return;
  try {
    const oids = sql("SELECT id FROM orders WHERE customer_name='[T] Coupon'").split('\n').filter(Boolean);
    if (oids.length) {
      const i = oids.join(',');
      sql(`DELETE FROM coupon_redemptions WHERE order_id IN (${i})`);
      for (const t of ['order_items', 'order_status_history']) sql(`DELETE FROM ${t} WHERE order_id IN (${i})`);
      sql(`DELETE FROM orders WHERE id IN (${i})`);
    }
    const cids = sql("SELECT id FROM coupons WHERE code LIKE 'ZT%'").split('\n').filter(Boolean);
    if (cids.length) { sql(`DELETE FROM coupon_redemptions WHERE coupon_id IN (${cids.join(',')})`); sql(`DELETE FROM coupons WHERE id IN (${cids.join(',')})`); }
    const pids = sql("SELECT id FROM products WHERE name LIKE '[T] CP%'").split('\n').filter(Boolean);
    if (pids.length) { sql(`DELETE FROM stock_movements WHERE product_id IN (${pids.join(',')})`); sql(`DELETE FROM products WHERE id IN (${pids.join(',')})`); }
    sql(`DELETE FROM public_throttle WHERE bucket='coupon' AND created_at >= '${T0}'`);
  } catch (e) { console.log('cleanup: ' + e.message); }
  for (const s of sids) try { fs.unlinkSync(`C:/laragon/tmp/sess_${s}`); } catch {}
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
  c.token = async () => ((await c.req('/cart.php')).text.match(/name="csrf-token" content="([^"]+)"/) || [])[1] || '';
  return c;
}

(async () => {
  cleanup();
  let chrome;
  const before = [sql('SELECT COUNT(*) FROM orders'), sql('SELECT COUNT(*) FROM coupons'), sql('SELECT COUNT(*) FROM products')].join('/');
  try {
    const SA = session('Super Admin', ['view_dashboard']);
    const NOPERM = session('Staff', ['view_dashboard']);
    const admin = client('PHPSESSID=' + SA);
    const aPost = (data, sid = SA) => client('PHPSESSID=' + sid).req('/admin/coupons.php', { csrf: CSRF, ...data });
    const cnt = (code) => Number(sql(`SELECT COUNT(*) FROM coupons WHERE code='${code}'`));

    console.log('\n=== অ্যাডমিন: প্রবেশাধিকার ===');
    check((await client().req('/admin/coupons.php')).status === 302, 'লগইন ছাড়া খোলে না');
    check((await client('PHPSESSID=' + NOPERM).req('/admin/coupons.php')).status !== 200, 'manage_orders ছাড়া খোলে না');
    await aPost({ action: 'save', id: '0', code: 'ZTNOPERM', type: 'percent', value: '5' }, NOPERM);
    check(cnt('ZTNOPERM') === 0, 'পারমিশন ছাড়া কুপন তৈরি হয় না');
    await client('PHPSESSID=' + SA).req('/admin/coupons.php', { csrf: 'wrong', action: 'save', id: '0', code: 'ZTBADCSRF', type: 'percent', value: '5' });
    check(cnt('ZTBADCSRF') === 0, 'ভুল CSRF → তৈরি হয় না');

    console.log('\n=== অ্যাডমিন: তৈরি ও যাচাই ===');
    let h = (await admin.req('/admin/coupons.php')).text;
    check(h.includes('id="cpTable"') && h.includes('id="cpNew"'), 'তালিকা ও "New Coupon" বাটন আছে');
    h = (await admin.req('/admin/coupons.php?new=1')).text;
    check(h.includes('id="cpForm"') && h.includes('name="code"') && h.includes('name="per_mobile_limit"'), 'নতুন কুপনের ফর্ম');
    const mk = (code, extra) => aPost({ action: 'save', id: '0', type: 'percent', value: '10', max_discount: '100', min_order: '500', per_mobile_limit: '1', active: '1', note: '[T] টেস্ট', code, ...extra });
    await mk('ztweb10');
    check(cnt('ZTWEB10') === 1, 'ছোট হাতের কোড দিলেও বড় হাতে সংরক্ষণ');
    await mk('ZTFLAT50', { type: 'fixed', value: '50', max_discount: '', min_order: '', usage_limit: '1', per_mobile_limit: '' });
    check(cnt('ZTFLAT50') === 1 && /^50/.test(sql("SELECT value FROM coupons WHERE code='ZTFLAT50'")), 'ফিক্সড কুপন তৈরি');
    h = (await admin.req('/admin/coupons.php')).text;
    check(h.includes('ZTWEB10') && h.includes('ZTFLAT50') && h.includes('10% (max ৳100)') && h.includes('৳50') && h.includes('Active'), 'তালিকায় দুটি কুপন, বর্ণনা ও Active');
    await mk('ZTWEB10');
    h = (await admin.req('/admin/coupons.php?new=1')).text;
    check(cnt('ZTWEB10') === 1 && /আগে থেকেই আছে/.test(h), 'ডুপ্লিকেট কোড বাতিল, বার্তা');
    for (const [label, patch] of [['০ মান', { value: '0' }], ['১০১%', { value: '101' }], ['ছোট কোড', { code: 'ZT' }], ['ভুল তারিখ', { starts_on: '2026-05-10', ends_on: '2026-05-01' }], ['অবৈধ সীমা', { usage_limit: 'x' }]]) {
      await mk(label === 'ছোট কোড' ? 'ZT' : 'ZTBAD' + Math.floor(Math.random() * 1e6), patch);
    }
    check(Number(sql("SELECT COUNT(*) FROM coupons WHERE code LIKE 'ZTBAD%' OR code='ZT'")) === 0, 'অবৈধ ইনপুটে কিছুই তৈরি হয় না');
    const idW = sql("SELECT id FROM coupons WHERE code='ZTWEB10'"), idF = sql("SELECT id FROM coupons WHERE code='ZTFLAT50'");
    h = (await admin.req('/admin/coupons.php?edit=' + idW)).text;
    check(/value="ZTWEB10"/.test(h) && h.includes('কুপন সম্পাদনা'), 'সম্পাদনা ফর্মে বর্তমান মান');
    await aPost({ action: 'save', id: idW, code: 'ZTWEB10', type: 'percent', value: '10', max_discount: '100', min_order: '500', per_mobile_limit: '1', active: '1', note: '[T] আপডেট' });
    check(sql(`SELECT note FROM coupons WHERE id=${idW}`) === '[T] আপডেট', 'সম্পাদনা সংরক্ষণ হয়');

    console.log('\n=== চেকআউট: যাচাই (coupon_check.php) ===');
    sql("INSERT INTO products (name, price, stock, active) VALUES ('[T] CP A', 400, 50, 1)");
    const PA = sql("SELECT id FROM products WHERE name='[T] CP A'");
    const did = sql('SELECT id FROM delivery_districts ORDER BY id LIMIT 1');
    const shop = client();
    const tk = await shop.token();
    const chk = (data, c = shop) => c.req('/coupon_check.php', { csrf: tk, ...data }).then((r) => ({ ...r, j: (() => { try { return JSON.parse(r.text); } catch { return {}; } })() }));
    let r = await chk({ code: 'ZTWEB10' });
    check(r.status === 200 && r.j.ok === false && /কার্ট খালি/.test(r.j.msg), 'কার্ট খালি হলে বার্তা');
    await shop.req('/cart_add.php', { csrf: tk, product_id: PA, qty: '1' });
    r = await chk({ code: 'ZTWEB10' });
    check(r.j.ok === false && /৳500/.test(r.j.msg), 'সাবটোটাল ৪০০ < সর্বনিম্ন ৫০০ → বাতিল, বার্তায় ৳500');
    await shop.req('/cart_add.php', { csrf: tk, product_id: PA, qty: '1' });
    r = await chk({ code: 'zt web10' });
    check(r.j.ok === true && Number(r.j.discount) === 80 && r.j.code === 'ZTWEB10', 'সাবটোটাল ৮০০: ১০% = ৮০ (ছোট হাতের/স্পেসসহ কোডও চলে)');
    r = await chk({ code: 'ZTNOPE' });
    check(r.j.ok === false && r.j.discount === 0 && /সঠিক নয়/.test(r.j.msg), 'অজানা কোড');
    r = await chk({ code: ['x'] });
    check(r.status === 200 && r.j.ok === false, 'অ্যারে কোডে ক্র্যাশ নেই');
    r = await shop.req('/coupon_check.php', { csrf: 'wrong', code: 'ZTWEB10' });
    check(r.status === 403, 'ভুল CSRF → 403');
    r = await shop.req('/coupon_check.php');
    check(r.status === 403, 'GET → 403');
    r = await chk({ code: 'ZTFLAT50', discount: '99999', total: '1' });
    check(r.j.ok === true && Number(r.j.discount) === 50, 'ক্লায়েন্টের পাঠানো discount/total উপেক্ষা (ফিক্সড ৫০)');
    sql(`UPDATE coupons SET active=0 WHERE id=${idF}`);
    r = await chk({ code: 'ZTFLAT50' });
    check(r.j.ok === false && /বন্ধ/.test(r.j.msg), 'বন্ধ কুপন চলে না');
    sql(`UPDATE coupons SET active=1 WHERE id=${idF}`);

    console.log('\n=== অর্ডারে প্রয়োগ ===');
    const stock = () => Number(sql(`SELECT stock FROM products WHERE id=${PA}`));
    const orderData = (mobile, coupon) => ({ csrf: tk, district_id: did, customer_name: '[T] Coupon', mobile, address: '[T] ঠিকানা', payment_method: 'COD', ...(coupon !== undefined ? { coupon_code: coupon } : {}) });
    const buy = async (mobile, coupon, qty = '2') => {
      const c = client(); const t = await c.token();
      await c.req('/cart_add.php', { csrf: t, product_id: PA, qty });
      return { c, r: await c.req('/place_order.php', { ...orderData(mobile, coupon), csrf: t }) };
    };
    const lastOrder = (mobile) => sql(`SELECT CONCAT_WS('|', id, subtotal, discount, shipping_fee, total, IFNULL(coupon_code,'-'), IFNULL(discount_note,'-'), IFNULL(discount_by,'-')) FROM orders WHERE mobile='${mobile}' ORDER BY id DESC LIMIT 1`).split('|');
    let s0 = stock();
    let { r: p1 } = await buy('01788800001', 'ztweb10');
    let o = lastOrder('01788800001');
    check(p1.status === 302 && p1.loc.includes('success.php'), 'কুপনসহ অর্ডার সফল (success-এ যায়)');
    check(Number(o[1]) === 800 && Number(o[2]) === 80 && Number(o[4]) === 800 - 80 + Number(o[3]) && o[5] === 'ZTWEB10', `সাবটোটাল ৮০০, ছাড় ৮০, মোট = ৮০০ − ৮০ + ডেলিভারি ${o[3]} = ${o[4]}`);
    check(o[6] === 'কুপন: ZTWEB10' && o[7] === 'coupon', 'discount_note "কুপন: ZTWEB10", discount_by "coupon"');
    check(sql(`SELECT COUNT(*) FROM coupon_redemptions WHERE order_id=${o[0]} AND amount=80 AND mobile='01788800001'`) === '1', 'ব্যবহার-রেকর্ড (৮০, মোবাইলসহ)');
    check(stock() === s0 - 2, 'স্টক ২ কমেছে');
    h = (await admin.req('/admin/order_view.php?id=' + o[0])).text;
    check(h.includes('কুপন: ZTWEB10') && /ডিসকাউন্ট/.test(h), 'অ্যাডমিনের অর্ডার পাতায় কুপনের নোট ও ডিসকাউন্ট');
    h = (await admin.req('/admin/coupons.php')).text;
    check(/ZTWEB10[\s\S]*?<td data-label="Used"[^>]*>\s*1/.test(h), 'কুপন-তালিকায় ব্যবহার ১');

    console.log('\n=== সীমা ও ফাঁকি ===');
    s0 = stock();
    let b = await buy('01788800001', 'ZTWEB10');
    check(b.r.status === 302 && b.r.loc.includes('checkout.php') && sql("SELECT COUNT(*) FROM orders WHERE mobile='01788800001'") === '1' && stock() === s0, 'একই মোবাইলে আবার ব্যবহার → অর্ডার হয় না, স্টক অপরিবর্তিত');
    h = (await b.c.req('/checkout.php')).text;
    check(/কুপন প্রযোজ্য নয়/.test(h) && /এই মোবাইল নম্বরে/.test(h), 'চেকআউটে কারণসহ ত্রুটি');
    b = await buy('01788800002', 'ZTWEB10');
    check(b.r.status === 302 && b.r.loc.includes('success.php'), 'অন্য মোবাইলে একই কুপন চলে');
    b = await buy('01788800003', 'ZTFLAT50', '1');
    o = lastOrder('01788800003');
    check(b.r.loc.includes('success.php') && Number(o[2]) === 50 && Number(o[1]) === 400 && o[5] === 'ZTFLAT50', 'ফিক্সড কুপন: সাবটোটাল ৪০০, ছাড় ৫০');
    b = await buy('01788800004', 'ZTFLAT50', '1');
    check(b.r.loc.includes('checkout.php') && sql("SELECT COUNT(*) FROM orders WHERE mobile='01788800004'") === '0', 'ব্যবহারের সীমা (১) শেষ → চতুর্থ অর্ডারে চলে না');
    h = (await b.c.req('/checkout.php')).text;
    check(/সীমা শেষ/.test(h), 'বার্তা: সীমা শেষ');
    const fo = lastOrder('01788800003');
    sql(`UPDATE orders SET status='cancelled' WHERE id=${fo[0]}`);
    b = await buy('01788800004', 'ZTFLAT50', '1');
    check(b.r.loc.includes('success.php'), 'আগের অর্ডার বাতিল হলে সেই ব্যবহার ফাঁকা → আবার চলে');
    b = await buy('01788800005', 'ZTNOPE');
    check(b.r.loc.includes('checkout.php') && sql("SELECT COUNT(*) FROM orders WHERE mobile='01788800005'") === '0', 'ভুয়া কুপন কোডে অর্ডার হয় না');
    sql(`UPDATE coupons SET ends_on='2020-01-01' WHERE id=${idW}`);
    b = await buy('01788800006', 'ZTWEB10');
    check(b.r.loc.includes('checkout.php') && sql("SELECT COUNT(*) FROM orders WHERE mobile='01788800006'") === '0', 'চেকআউট খোলা অবস্থায় মেয়াদ শেষ হলে অর্ডারের সময় ধরা পড়ে');
    sql(`UPDATE coupons SET ends_on=NULL WHERE id=${idW}`);
    b = await buy('01788800007', 'ZTWEB10', '1');
    check(b.r.loc.includes('checkout.php') && /৳500/.test((await b.c.req('/checkout.php')).text), 'অর্ডারের সময় সর্বনিম্ন অর্ডারও যাচাই (৪০০ < ৫০০)');
    b = await buy('01788800008', undefined);
    o = lastOrder('01788800008');
    check(b.r.loc.includes('success.php') && Number(o[2]) === 0 && o[5] === '-' && o[7] === '-' && Number(o[4]) === 800 + Number(o[3]), 'কুপন ছাড়া অর্ডার আগের মতো (ছাড় ০, কোড নেই)');
    b = await buy('01788800009', '');
    check(b.r.loc.includes('success.php') && Number(lastOrder('01788800009')[2]) === 0, 'কুপন ঘর ফাঁকা পাঠালেও স্বাভাবিক');

    console.log('\n=== রেট-লিমিট ===');
    let limited = 0;
    for (let i = 0; i < 35; i++) { const x = await chk({ code: 'ZTNOPE' + i }); if (x.status === 429) limited++; }
    check(limited > 0, `বারবার চেষ্টায় ৪২৯ (${limited}বার আটকেছে)`);
    sql(`DELETE FROM public_throttle WHERE bucket='coupon' AND created_at >= '${T0}'`);

    console.log('\n=== অ্যাডমিন: বন্ধ ও মোছা ===');
    await aPost({ action: 'toggle', id: idF });
    check(sql(`SELECT active FROM coupons WHERE id=${idF}`) === '0', 'Deactivate কাজ করে');
    await aPost({ action: 'delete', id: idF });
    check(cnt('ZTFLAT50') === 1, 'ব্যবহার-হওয়া কুপন মোছা যায় না');
    await mk('ZTUNUSED', {});
    await aPost({ action: 'delete', id: sql("SELECT id FROM coupons WHERE code='ZTUNUSED'") });
    check(cnt('ZTUNUSED') === 0, 'অব্যবহৃত কুপন মোছা যায়');

    console.log('\n=== headless Chrome: চেকআউট ===');
    sql(`UPDATE coupons SET active=1 WHERE id=${idF}`);
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'cp_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable'); await call('Network.setCacheDisabled', { cacheDisabled: true });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })).result.value;
    const shopper = client(); const st = await shopper.token();
    await shopper.req('/cart_add.php', { csrf: st, product_id: PA, qty: '2' });
    await call('Network.setCookie', { name: 'PHPSESSID', value: shopper.cookie.split('=')[1], domain: new URL(BASE).hostname, path: '/' });
    const go = async (w) => { await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 }); await call('Page.navigate', { url: BASE + '/checkout.php' }); await sleep(2800); };
    const shot = async (n) => { const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, n + '.png'), Buffer.from(s.data, 'base64')); };
    const totalTxt = () => ev("document.getElementById('sumTotal').textContent");
    const num = (s) => Number(String(s).replace(/[^\d]/g, ''));
    for (const w of [1326, 390]) {
      await go(w);
      const t0 = num(await totalTxt());
      check(await ev("!!document.getElementById('cpnInput') && !!document.getElementById('cpnApply')") && await ev(`document.documentElement.scrollWidth <= ${w + 1}`), `${w}px: কুপন-ঘর আছে, overflow নেই`);
      await ev("document.getElementById('cpnInput').value='ztnope'; document.getElementById('cpnApply').click()"); await sleep(1500);
      check((await ev("document.getElementById('cpnMsg').textContent")).includes('সঠিক নয়') && num(await totalTxt()) === t0 && await ev("document.getElementById('sumCouponRow').style.display === 'none'"), `${w}px: ভুল কোডে লাল বার্তা, মোট অপরিবর্তিত`);
      await ev("document.getElementById('cpnInput').value='ztweb10'; document.getElementById('cpnApply').click()"); await sleep(1800);
      const t1 = num(await totalTxt());
      check(t1 === t0 - 80 && await ev("document.getElementById('sumCouponRow').style.display !== 'none' && document.getElementById('sumCoupon').textContent.includes('80')") && (await ev("document.getElementById('couponHidden').value")) === 'ZTWEB10', `${w}px: প্রয়োগে "কুপন (ZTWEB10) −৳80" সারি, মোট ${t0} → ${t1}, লুকানো ঘরে কোড`);
      check((await ev("document.getElementById('cpnApply').textContent")).includes('সরান') && await ev("document.getElementById('cpnInput').readOnly"), `${w}px: বাটন "সরান", ইনপুট লক`);
      if (w === 390) { await ev("document.getElementById('coSummary').scrollIntoView({behavior:'instant'})"); await sleep(500); await shot('coupon_checkout_390'); }
      else await shot('coupon_checkout');
      await ev("document.getElementById('cpnApply').click()"); await sleep(400);
      check(num(await totalTxt()) === t0 && (await ev("document.getElementById('couponHidden').value")) === '' && await ev("document.getElementById('sumCouponRow').style.display === 'none'"), `${w}px: "সরান" চাপলে আগের মোটে ফেরে`);
    }
    await go(1326);
    await ev("document.getElementById('cpnInput').value='ZTWEB10'; document.getElementById('cpnApply').click()"); await sleep(1800);
    await ev("document.getElementById('cDistrict').value = '" + did + "'; document.getElementById('cDistrict').dispatchEvent(new Event('change',{bubbles:true}))"); await sleep(500);
    const ship = num(await ev("document.getElementById('sumShip').textContent")), sub = num(await ev("document.getElementById('sumSubtotal').textContent"));
    check(num(await totalTxt()) === sub - 80 + ship, `জেলা বদলালেও মোট = সাবটোটাল ${sub} − ৮০ + ডেলিভারি ${ship}`);
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  if (!process.env.KEEP_DEMO) {
    const after = [sql('SELECT COUNT(*) FROM orders'), sql('SELECT COUNT(*) FROM coupons'), sql('SELECT COUNT(*) FROM products')].join('/');
    check(after === before, 'টেস্ট শেষে অর্ডার, কুপন ও পণ্য আগের সংখ্যায়');
  }
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

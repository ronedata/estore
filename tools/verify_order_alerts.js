/**
 * tools/verify_order_alerts.js — নতুন অর্ডারের নোটিফিকেশন: JSON এন্ডপয়েন্ট, ঘণ্টা/ব্যাজ/পপ-আপ/শব্দ (headless Chrome), দেখা-চিহ্ন, মোবাইল
 * node tools/run_suite.js verify_order_alerts.js http://estore.test
 * "[T] Alert" অর্ডার ও "[T] NA" পণ্য নিজে বানায়-মোছে; আসল অর্ডারের "দেখা" অবস্থা শেষে আগের মতো ফেরায়।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_NA || 9519);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const CSRF = 'a'.repeat(32);
const sids = [];
const session = (role, perms) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  const pl = perms.map((p, i) => `i:${i};s:${p.length}:"${p}";`).join('');
  fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${role.length}:"${role}";admin_permissions|a:${perms.length}:{${pl}}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  sids.push(sid);
  return sid;
};
const realUnseen = sql("SELECT id FROM orders WHERE admin_seen_at IS NULL").split('\n').filter(Boolean);

function cleanup() {
  try {
    const oids = sql("SELECT id FROM orders WHERE customer_name='[T] Alert'").split('\n').filter(Boolean);
    if (oids.length) {
      const i = oids.join(',');
      for (const t of ['order_items', 'order_status_history']) sql(`DELETE FROM ${t} WHERE order_id IN (${i})`);
      sql(`DELETE FROM orders WHERE id IN (${i})`);
    }
    const pids = sql("SELECT id FROM products WHERE name LIKE '[T] NA%'").split('\n').filter(Boolean);
    if (pids.length) { sql(`DELETE FROM stock_movements WHERE product_id IN (${pids.join(',')})`); sql(`DELETE FROM products WHERE id IN (${pids.join(',')})`); }
    sql("UPDATE orders SET admin_seen_at = created_at WHERE admin_seen_at IS NULL");
    if (realUnseen.length) sql(`UPDATE orders SET admin_seen_at = NULL WHERE id IN (${realUnseen.join(',')})`);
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
  const before = [sql('SELECT COUNT(*) FROM orders'), sql('SELECT COUNT(*) FROM products')].join('/');
  try {
    const SA = session('Super Admin', ['view_dashboard']);
    const NOPERM = session('Staff', ['view_dashboard']);
    const admin = client('PHPSESSID=' + SA);
    sql("INSERT INTO products (name, price, stock, active) VALUES ('[T] NA A', 100, 100, 1)");
    const PA = sql("SELECT id FROM products WHERE name='[T] NA A'");
    const did = sql('SELECT id FROM delivery_districts ORDER BY id LIMIT 1');
    let seq = 0;
    const buy = async () => {
      const c = client(); const t = await c.token();
      await c.req('/cart_add.php', { csrf: t, product_id: PA, qty: '1' });
      const mobile = '0177770' + String(++seq).padStart(4, '0');
      const r = await c.req('/place_order.php', { csrf: t, district_id: did, customer_name: '[T] Alert', mobile, address: '[T] ঠিকানা', payment_method: 'COD' });
      const row = sql(`SELECT CONCAT_WS('|', id, order_code) FROM orders WHERE mobile='${mobile}' ORDER BY id DESC LIMIT 1`).split('|');
      return { ok: r.loc.includes('success.php'), id: Number(row[0]), code: row[1] };
    };
    const feed = async (sid = SA) => { const r = await client('PHPSESSID=' + sid).req('/admin/new_orders.php'); let j = {}; try { j = JSON.parse(r.text); } catch {} return { status: r.status, j }; };
    const markAll = () => client('PHPSESSID=' + SA).req('/admin/new_orders.php', { csrf: CSRF, action: 'mark_all' });

    console.log('\n=== JSON এন্ডপয়েন্ট ===');
    check((await client().req('/admin/new_orders.php')).status === 401, 'লগইন ছাড়া 401');
    check((await feed(NOPERM)).status === 403, 'manage_orders ছাড়া 403');
    await markAll();
    let f = await feed();
    check(f.status === 200 && f.j.ok === true && f.j.count === 0 && Array.isArray(f.j.items) && f.j.items.length === 0 && Number(f.j.latest_id) > 0, 'শুরুতে গণনা ০, তালিকা ফাঁকা, latest_id আছে');
    const A = await buy();
    check(A.ok, 'গ্রাহক নতুন অর্ডার দিল (' + A.code + ')');
    f = await feed();
    check(f.j.count === 1 && f.j.items[0].id === A.id && f.j.items[0].code === A.code && f.j.items[0].name === '[T] Alert' && /^৳/.test(f.j.items[0].total) && f.j.items[0].url.includes('order_view.php?id=' + A.id) && f.j.latest_id === A.id, 'ফিডে গণনা ১; কোড, নাম, টাকা, লিংক, latest_id ঠিক');
    check((await client('PHPSESSID=' + SA).req('/admin/new_orders.php', { csrf: 'wrong', action: 'mark_all' })).status === 403 && (await feed()).j.count === 1, 'ভুল CSRF-এ Mark all হয় না');
    check((await client('PHPSESSID=' + NOPERM).req('/admin/new_orders.php', { csrf: CSRF, action: 'mark_all' })).status === 403 && (await feed()).j.count === 1, 'পারমিশন ছাড়া Mark all হয় না');
    check((await client('PHPSESSID=' + SA).req('/admin/new_orders.php', { csrf: CSRF, action: 'hack' })).status === 400, 'অজানা action → 400');

    console.log('\n=== অর্ডার খুললে "দেখা" ===');
    let h = (await admin.req('/admin/orders.php?q=' + A.code)).text;
    check(h.includes('na-new-badge'), 'অর্ডার-তালিকায় না-দেখা অর্ডারে "New" ব্যাজ');
    const np = await client('PHPSESSID=' + NOPERM).req('/admin/order_view.php?id=' + A.id);
    check(!np.text.includes('[T] ঠিকানা') && (await feed()).j.count === 1, 'পারমিশন ছাড়া অর্ডার খুললে তথ্য আসে না এবং "দেখা" চিহ্নিত হয় না');
    h = (await admin.req('/admin/order_view.php?id=' + A.id)).text;
    check(/id="naBell"[^>]*data-count="0"/.test(h), 'অর্ডার খোলা পাতাতেই ঘণ্টার গণনা ০ (খোলার আগেই চিহ্নিত)');
    check((await feed()).j.count === 0, 'ফিডে গণনা ০');
    h = (await admin.req('/admin/orders.php?q=' + A.code)).text;
    check(!h.includes('na-new-badge'), 'দেখা অর্ডারে "New" ব্যাজ নেই');
    h = (await admin.req('/admin/index.php')).text;
    check(h.includes('id="naPanel"') && h.includes('admin-alerts.js?v=') && h.includes('class="na-bell na-bell-top"') && /na-count"[^>]*hidden/.test(h) && !/nav-badge" title="নতুন"/.test(h), 'গণনা ০ → ব্যাজ লুকানো; ঘণ্টা (সাইডবার+টপবার), প্যানেল ও JS আছে');
    h = (await client('PHPSESSID=' + NOPERM).req('/admin/index.php')).text;
    check(!h.includes('id="naBell"') && !h.includes('naPanel'), 'পারমিশন ছাড়া অ্যাডমিনের পাতায় ঘণ্টা নেই');

    console.log('\n=== headless Chrome ===');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--autoplay-policy=no-user-gesture-required', '--user-data-dir=' + path.join(os.tmpdir(), 'na_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable'); await call('Network.setCacheDisabled', { cacheDisabled: true });
    await call('Page.addScriptToEvaluateOnNewDocument', { source: "window.__osc=0;(function(){var A=window.AudioContext||window.webkitAudioContext;if(!A)return;var o=A.prototype.createOscillator;A.prototype.createOscillator=function(){window.__osc++;return o.apply(this,arguments)}})()" });
    await call('Network.setCookie', { name: 'PHPSESSID', value: SA, domain: new URL(BASE).hostname, path: '/' });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })).result.value;
    const go = async (p, w) => { await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 }); await call('Page.navigate', { url: BASE + p }); await sleep(2500); };
    const shot = async (n) => { const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, n + '.png'), Buffer.from(s.data, 'base64')); };
    const click = async (x, y) => { for (const type of ['mousePressed', 'mouseReleased']) await call('Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 }); };
    const poll = async () => { await ev('window.AdminAlerts.poll()'); await sleep(500); };
    const ui = () => ev(`(()=>{const b=document.getElementById('naBell').querySelector('.na-count');const nb=document.querySelector('#adminNav a[href$="/admin/orders.php"] .nav-badge');const gb=document.querySelector('#adminNav .nav-group[data-group="sales"] .nav-group-toggle .nav-badge');const to=document.querySelector('.na-toast');return {count:b.hidden?0:b.textContent.trim(),title:document.title,nav:nb?nb.getAttribute('data-count'):null,group:gb?gb.getAttribute('data-count'):null,toast:to&&to.classList.contains('show')?to.textContent:'',osc:window.__osc||0,items:[...document.querySelectorAll('#naPanel .na-item b')].map(e=>e.textContent)}})()`);

    await go('/admin/index.php', 1326);
    let u = await ui();
    check(u.count === 0 && !/^\(/.test(u.title) && u.nav === null && await ev("!!window.AdminAlerts"), 'শুরুতে ব্যাজ নেই, শিরোনামে সংখ্যা নেই, JS চালু');
    await click(700, 500);
    const B = await buy();
    await poll();
    u = await ui();
    check(u.count === '1' && /^\(1\)/.test(u.title) && u.nav === '1' && u.group === '1', 'নতুন অর্ডার → ঘণ্টায় ১, শিরোনাম "(1) …", Orders মেনুর ব্যাজ ১, Sales গ্রুপ-ব্যাজ ১ (পেজ রিলোড ছাড়া)');
    check(u.toast.includes('নতুন অর্ডার ' + B.code) && u.toast.includes('[T] Alert'), 'পপ-আপ: "নতুন অর্ডার ' + B.code + '", গ্রাহকের নাম');
    check(u.osc >= 2, 'শব্দ বেজেছে (দুই-সুরের বিপ, oscillator ' + u.osc + ')');
    const C = await buy();
    await poll();
    u = await ui();
    check(u.count === '2' && u.toast.includes(C.code) && u.osc >= 4, 'দ্বিতীয় অর্ডার → গণনা ২, পপ-আপে নতুনটির কোড, আবার শব্দ');
    await poll();
    check((await ui()).osc === u.osc, 'নতুন অর্ডার না এলে বারবার পোলে শব্দ বাজে না');

    await ev("document.getElementById('naBell').click()"); await sleep(900);
    check(await ev("document.getElementById('naPanel').classList.contains('show')"), 'ঘণ্টায় ক্লিক → প্যানেল খোলে');
    u = await ui();
    check(u.items.length === 2 && u.items[0] === C.code && u.items[1] === B.code, 'প্যানেলে ২টি অর্ডার, নতুনটি আগে (' + u.items.join(', ') + ')');
    check(await ev("document.querySelector('#naPanel .na-item').getAttribute('href').includes('order_view.php?id=" + C.id + "')"), 'প্রতিটি সারি অর্ডারের পাতায় লিংক');
    await shot('alerts_panel');
    await ev("document.querySelector('#naPanel .na-sound').click()"); await sleep(300);
    check((await ev("localStorage.getItem('naSound')")) === '0', 'শব্দ বন্ধ করলে পছন্দ সংরক্ষিত (localStorage)');
    const oscBefore = (await ui()).osc;
    const D = await buy();
    await poll();
    u = await ui();
    check(u.count === '3' && u.osc === oscBefore && u.toast.includes(D.code), 'শব্দ বন্ধ: নতুন অর্ডারে পপ-আপ ও গণনা আসে, কিন্তু শব্দ বাজে না');
    await ev("document.querySelector('#naPanel .na-sound').click()"); await sleep(200);
    await ev("document.querySelector('#naPanel .na-mark').click()"); await sleep(1500);
    u = await ui();
    check(u.count === 0 && !/^\(/.test(u.title) && u.nav === null && u.group === null && u.items.length === 0, 'Mark all seen → ঘণ্টা, শিরোনাম, মেনু-ব্যাজ সব পরিষ্কার, তালিকা ফাঁকা');
    check((await feed()).j.count === 0, 'সার্ভারেও গণনা ০');
    await ev("document.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape'}))"); await sleep(200);
    check(!(await ev("document.getElementById('naPanel').classList.contains('show')")), 'Esc চাপলে প্যানেল বন্ধ');
    await click(900, 700); await sleep(200);

    console.log('\n=== অর্ডার খোলা ও রিলোড ===');
    const E = await buy();
    await go('/admin/orders.php?q=' + E.code, 1326);
    check(await ev("!!document.querySelector('.na-new-badge')") && (await ui()).count === '1', 'রিলোডে সার্ভার-রেন্ডার করা ব্যাজ ১ ও তালিকায় "New"');
    await go('/admin/order_view.php?id=' + E.id, 1326);
    check((await ui()).count === 0, 'অর্ডার খুললে ঘণ্টার গণনা ০');

    console.log('\n=== মোবাইল ===');
    const F = await buy();
    await go('/admin/index.php', 390);
    const m = await ev(`(()=>{const b=document.querySelector('.na-bell-top');const r=b.getBoundingClientRect();return {vis:getComputedStyle(b).display!=='none'&&r.width>0,right:r.right,vw:innerWidth,cnt:b.querySelector('.na-count').hidden?0:b.querySelector('.na-count').textContent.trim()}})()`);
    check(m.vis && m.cnt === '1' && m.right <= m.vw, 'টপবারে ঘণ্টা দেখা যায়, ব্যাজ ১');
    await ev("document.querySelector('.na-bell-top').click()"); await sleep(900);
    const p = await ev(`(()=>{const r=document.getElementById('naPanel').getBoundingClientRect();return {l:r.left,r:r.right,t:r.top,b:r.bottom,vw:innerWidth,vh:innerHeight,open:document.getElementById('naPanel').classList.contains('show'),page:document.documentElement.scrollWidth}})()`);
    check(p.open && p.l >= 0 && p.r <= p.vw + 1 && p.b <= p.vh && p.page <= 391, '৩৯০px: প্যানেল স্ক্রিনের ভেতরে, পাতা চওড়া হয়নি');
    await shot('alerts_mobile');
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  check([sql('SELECT COUNT(*) FROM orders'), sql('SELECT COUNT(*) FROM products')].join('/') === before, 'টেস্ট শেষে অর্ডার ও পণ্য আগের সংখ্যায়');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

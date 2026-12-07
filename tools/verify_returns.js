/**
 * tools/verify_returns.js — গ্রাহক ফেরত/রিফান্ড: অ্যাডমিন পাতা (HTTP + headless Chrome), পাহারা, রিপোর্ট, মোবাইল
 * node tools/run_suite.js verify_returns.js http://estore.test
 * "[T] RV" পণ্য ও ORD9981xxxx অর্ডার (২০১৯) নিজে বানায়-মোছে। KEEP_DEMO=1 দিলে কিছুই মোছে না (দেখানোর জন্য)।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_RV || 9517);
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

function cleanup() {
  if (process.env.KEEP_DEMO) return;
  try {
    const ids = sql("SELECT id FROM orders WHERE order_code LIKE 'ORD9981%'").split('\n').filter(Boolean);
    const pids = sql("SELECT id FROM products WHERE name LIKE '[T] RV%'").split('\n').filter(Boolean);
    if (ids.length) {
      const i = ids.join(',');
      sql(`DELETE FROM customer_return_items WHERE return_id IN (SELECT id FROM customer_returns WHERE order_id IN (${i}))`);
      sql(`DELETE FROM customer_returns WHERE order_id IN (${i})`);
      for (const t of ['order_payments', 'order_status_history', 'order_items']) sql(`DELETE FROM ${t} WHERE order_id IN (${i})`);
      sql(`DELETE FROM orders WHERE id IN (${i})`);
    }
    if (pids.length) { sql(`DELETE FROM stock_movements WHERE product_id IN (${pids.join(',')})`); sql(`DELETE FROM products WHERE id IN (${pids.join(',')})`); }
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

(async () => {
  cleanup();
  let chrome;
  const before = [sql('SELECT COUNT(*) FROM orders'), sql('SELECT COUNT(*) FROM products'), sql('SELECT COUNT(*) FROM customer_returns')].join('/');
  try {
    const SA = session('Super Admin', ['view_dashboard']);
    const NOPERM = session('Staff', ['view_dashboard']);
    const req = async (p, sid, data) => {
      const o = { redirect: 'manual', headers: sid ? { Cookie: 'PHPSESSID=' + sid } : {} };
      if (data) { o.method = 'POST'; o.headers['Content-Type'] = 'application/x-www-form-urlencoded'; o.body = new URLSearchParams(data).toString(); }
      const r = await fetch(BASE + p, o);
      return { status: r.status, loc: r.headers.get('location') || '', text: await r.text() };
    };

    sql("INSERT INTO products (name, price, stock, active, cost_price) VALUES ('[T] RV A', 100, 20, 1, 40), ('[T] RV B', 250, 20, 1, 100)");
    const PA = sql("SELECT id FROM products WHERE name='[T] RV A'"), PB = sql("SELECT id FROM products WHERE name='[T] RV B'");
    const mkOrder = (code, sub, disc, ship, status, when) => { sql(`INSERT INTO orders (order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, discount, total, payment_method, status, created_at) VALUES ('${code}','[T] Ret','01700000000','[T]','dhaka',${ship},${sub},${disc},${sub - disc + ship},'COD','${status}','${when}')`); return sql(`SELECT id FROM orders WHERE order_code='${code}'`); };
    const mkItem = (oid, pid, q, price, cost) => { sql(`INSERT INTO order_items (order_id, product_id, qty, price, cost) VALUES (${oid},${pid},${q},${price},${cost})`); return sql(`SELECT id FROM order_items WHERE order_id=${oid} AND product_id=${pid}`); };
    const O = mkOrder('ORD99810001', 1000, 0, 0, 'delivered', '2019-05-05 10:00:00');
    const IA = mkItem(O, PA, 5, 100, 40), IB = mkItem(O, PB, 2, 250, 100);
    sql(`INSERT INTO order_payments (order_id, amount, method, received_at, created_at) VALUES (${O}, 1000, 'cash', '2019-05-06', NOW())`);
    sql(`UPDATE orders SET paid_amount=1000, payment_status='paid' WHERE id=${O}`);
    const P = mkOrder('ORD99810002', 100, 0, 0, 'pending', '2019-05-06 10:00:00');
    mkItem(P, PA, 1, 100, 40);
    const stock = (pid) => Number(sql(`SELECT stock FROM products WHERE id=${pid}`));
    const ord = (oid, col) => sql(`SELECT ${col} FROM orders WHERE id=${oid}`);
    const post = (data, sid = SA) => req('/admin/order_return.php', sid, { csrf: CSRF, order_id: O, ...data });

    console.log('\n=== প্রবেশাধিকার ও CSRF ===');
    check((await req('/admin/order_return.php', '', { order_id: O })).status === 302, 'লগইন ছাড়া POST → redirect');
    let r = await post({ action: 'create', [`qty[${IA}]`]: '1' }, NOPERM);
    check(r.status !== 200 && Number(sql('SELECT COUNT(*) FROM customer_returns')) === Number(before.split('/')[2]), 'manage_orders ছাড়া ফেরত নেওয়া যায় না');
    r = await req('/admin/order_return.php', SA, { csrf: 'wrong', order_id: O, action: 'create', [`qty[${IA}]`]: '1' });
    check(sql(`SELECT COUNT(*) FROM customer_returns WHERE order_id=${O}`) === '0', 'ভুল CSRF → ফেরত হয় না');
    check((await req('/admin/returns.php', NOPERM)).status !== 200, 'Returns তালিকাও পারমিশন ছাড়া বন্ধ');

    console.log('\n=== Returns পাতা থেকে ফেরত শুরু ===');
    const hFind = (await req('/admin/returns.php', SA)).text;
    check(hFind.includes('id="crFind"') && hFind.includes('name="find"') && hFind.includes('id="crFindBtn"'), 'Returns পাতায় অর্ডার-নম্বরের ঘর ও Add Return বাটন');
    r = await req('/admin/returns.php?find=ORD99810001', SA);
    check(r.status === 302 && r.loc.includes(`order_view.php?id=${O}`) && r.loc.includes('retCard'), 'পূর্ণ কোড দিলে অর্ডারের ফেরত-ফর্মে যায়');
    r = await req(`/admin/returns.php?find=${O}`, SA);
    check(r.status === 302 && r.loc.includes(`order_view.php?id=${O}`), 'শুধু সংখ্যা (id) দিলেও যায়');
    r = await req('/admin/returns.php?find=ord' + O, SA);
    check(r.status === 302 && r.loc.includes(`id=${O}`), '"ord<সংখ্যা>" লিখলেও যায়');
    r = await req('/admin/returns.php?find=ORD99810002', SA);
    check(r.status === 200 && r.text.includes('id="crFindMsg"') && /Pending অবস্থায়/.test(r.text) && /Delivered করতে হবে/.test(r.text), 'Pending অর্ডারে ব্যাখ্যাসহ বার্তা (যায় না)');
    r = await req('/admin/returns.php?find=ZZZ-nothing', SA);
    check(r.status === 200 && /কোনো অর্ডার পাওয়া যায়নি/.test(r.text), 'অজানা নম্বরে "অর্ডার পাওয়া যায়নি"');
    r = await req('/admin/returns.php?find[]=1', SA);
    check(r.status === 200 && !/Fatal|Warning/.test(r.text), 'অ্যারে ইনপুটে ক্র্যাশ নেই');
    check((await req('/admin/returns.php?find=ORD99810001', NOPERM)).status !== 302 || !(await req('/admin/returns.php?find=ORD99810001', NOPERM)).loc.includes('order_view'), 'পারমিশন ছাড়া এই পথেও ঢোকা যায় না');

    console.log('\n=== অর্ডার পাতা ===');
    let h = (await req('/admin/order_view.php?id=' + O, SA)).text;
    check(h.includes('id="retCard"') && h.includes('id="retForm"') && h.includes('id="retNone"'), 'Delivered অর্ডারে ফেরত-কার্ড, ফর্ম ও "ফেরত নেই" লেখা');
    check(h.includes(`name="qty[${IA}]"`) && h.includes(`name="qty[${IB}]"`) && (h.match(/name="restock\[/g) || []).length === 2, 'প্রতিটি পণ্যে পরিমাণ ও "Back to Stock" ঘর');
    h = (await req('/admin/order_view.php?id=' + P, SA)).text;
    check(h.includes('id="retLocked"') && !h.includes('id="retForm"') && /order_edit\.php\?id=/.test(h.match(/id="retLocked"[\s\S]*?<\/div>/)[0]), 'Pending অর্ডারে ফর্ম নেই; "শুধু Delivered" লেখা ও স্ট্যাটাস বদলের লিংক');

    console.log('\n=== ফেরত নেওয়া (HTTP) ===');
    r = await post({ action: 'create', [`qty[${IA}]`]: '1', [`restock[${IA}]`]: '1', return_date: '2019-05-10', refund: '0' });
    h = (await req('/admin/order_view.php?id=' + O, SA)).text;
    check(/ফেরতের কারণ লিখতে হবে/.test(h) && sql(`SELECT COUNT(*) FROM customer_returns WHERE order_id=${O}`) === '0' && stock(PA) === 20, 'কারণ ছাড়া ফেরত হয় না (বার্তা আসে, স্টক অপরিবর্তিত)');
    r = await post({ action: 'create', [`qty[${IA}]`]: '1', [`restock[${IA}]`]: '1', return_date: '2019-05-10', refund: '0', reason: '   ' });
    check(sql(`SELECT COUNT(*) FROM customer_returns WHERE order_id=${O}`) === '0', 'শুধু ফাঁকা (স্পেস) কারণও চলে না');
    r = await post({ action: 'create', [`qty[${IA}]`]: '9', return_date: '2019-05-10', refund: '0', reason: 'কারণ' });
    h = (await req('/admin/order_view.php?id=' + O, SA)).text;
    check(h.includes('id="ovFlash"') && /সর্বোচ্চ 5টি/.test(h) && stock(PA) === 20, 'বাকির বেশি → ত্রুটির বার্তা, স্টক অপরিবর্তিত');
    r = await post({ action: 'create', [`qty[${IA}]`]: '2', [`restock[${IA}]`]: '1', [`qty[${IB}]`]: '1', return_date: '2019-05-10', reason: 'সাইজ মেলেনি', refund: '450', method: 'cash', note: 'নগদ ফেরত' });
    h = (await req('/admin/order_view.php?id=' + O, SA)).text;
    check(r.status === 302 && r.loc.includes('retCard') && h.includes('ফেরত সংরক্ষণ হয়েছে'), 'ফেরত সংরক্ষণ → retCard-এ redirect ও সফল বার্তা');
    check(stock(PA) === 22 && stock(PB) === 20, 'A (restock) স্টক +২; B (restock ঘর টিক ছাড়া) স্টক অপরিবর্তিত');
    check(Number(ord(O, 'returned_amount')) === 450 && Number(ord(O, 'refunded_amount')) === 450, 'ফেরত ৪৫০ (২×১০০ + ১×২৫০), রিফান্ড ৪৫০');
    check(h.includes('id="ovReturned"') && h.includes('id="ovRefunded"') && !h.includes('id="ovPendingRefund"'), 'সারসংক্ষেপে ফেরত ও রিফান্ডের সারি, রিফান্ড বাকি নেই');
    check(h.includes('id="retTable"') && h.includes('damaged') && h.includes('back in stock') && h.includes('সাইজ মেলেনি'), 'ফেরত-তালিকায় নষ্ট চিহ্ন, স্টকে-ফেরা চিহ্ন ও কারণ');
    check(h.includes('মোট ৳550 (ফেরতের পর)') || /মোট ৳550/.test(h), 'পেমেন্ট-কার্ডে নিট মোট ৳550');

    console.log('\n=== পরে রিফান্ড ===');
    const O2 = mkOrder('ORD99810003', 600, 0, 0, 'delivered', '2019-05-08 10:00:00');
    const J1 = mkItem(O2, PA, 6, 100, 40);
    sql(`INSERT INTO order_payments (order_id, amount, method, received_at, created_at) VALUES (${O2}, 600, 'bkash', '2019-05-09', NOW())`); sql(`UPDATE orders SET paid_amount=600, payment_status='paid' WHERE id=${O2}`);
    await req('/admin/order_return.php', SA, { csrf: CSRF, order_id: O2, action: 'create', [`qty[${J1}]`]: '2', [`restock[${J1}]`]: '1', return_date: '2019-05-11', refund: '0', reason: 'পণ্য নষ্ট' });
    h = (await req('/admin/order_view.php?id=' + O2, SA)).text;
    check(h.includes('id="ovPendingRefund"') && h.includes('id="refundForm"') && /রিফান্ড বাকি ৳200/.test(h), 'রিফান্ড না দিলে "রিফান্ড বাকি ৳200" ও Add Refund ফর্ম');
    const RID2 = sql(`SELECT id FROM customer_returns WHERE order_id=${O2}`);
    await req('/admin/order_return.php', SA, { csrf: CSRF, order_id: O2, action: 'refund', return_id: RID2, amount: '999', method: 'bkash' });
    check(Number(ord(O2, 'refunded_amount')) === 0, 'বাকির বেশি রিফান্ড বাতিল');
    await req('/admin/order_return.php', SA, { csrf: CSRF, order_id: O, action: 'refund', return_id: RID2, amount: '100', method: 'bkash' });
    check(Number(ord(O2, 'refunded_amount')) === 0, 'অন্য অর্ডারের return_id দিয়ে রিফান্ড হয় না');
    await req('/admin/order_return.php', SA, { csrf: CSRF, order_id: O2, action: 'refund', return_id: RID2, amount: '200', method: 'bkash', note: 'পরে পাঠানো' });
    h = (await req('/admin/order_view.php?id=' + O2, SA)).text;
    check(Number(ord(O2, 'refunded_amount')) === 200 && !h.includes('id="refundForm"') && !h.includes('id="ovPendingRefund"'), 'পরে ২০০ রিফান্ড → বাকি নেই, ফর্ম সরে গেছে');

    console.log('\n=== পাহারা ===');
    r = await req('/admin/orders.php', SA, { csrf: CSRF, update_status: '1', order_id: O, status: 'cancelled' });
    check(sql(`SELECT status FROM orders WHERE id=${O}`) === 'delivered' && stock(PA) === 24, 'ফেরত-থাকা অর্ডার বাতিল করা যায় না (স্টক অপরিবর্তিত)');
    r = await req('/admin/order_status.php', SA, { csrf: CSRF, id: O, status: 'cancelled' });
    check(sql(`SELECT status FROM orders WHERE id=${O}`) === 'delivered', 'order_status.php দিয়েও বাতিল হয় না');
    r = await req('/admin/order_edit.php?id=' + O, SA, { csrf: CSRF, save: '1', customer_name: '[T] Ret', mobile: '01700000000', address: '[T]', status: 'delivered', shipping_fee: '0', [`qty[${IA}]`]: '9', [`qty[${IB}]`]: '2' });
    check(sql(`SELECT qty FROM order_items WHERE id=${IA}`) === '5', 'ফেরত-থাকা অর্ডারে পরিমাণ বদলানো যায় না');
    r = await req('/admin/order_edit.php?id=' + O, SA, { csrf: CSRF, save: '1', customer_name: '[T] Ret', mobile: '01700000000', address: 'নতুন ঠিকানা [T]', status: 'delivered', shipping_fee: '0', [`qty[${IA}]`]: '5', [`qty[${IB}]`]: '2' });
    check(sql(`SELECT address FROM orders WHERE id=${O}`).includes('নতুন ঠিকানা') && sql(`SELECT qty FROM order_items WHERE id=${IA}`) === '5', 'ঠিকানা বদলানো যায়, পরিমাণ অক্ষত');
    check(Number(ord(O, 'returned_amount')) === 450, 'order_edit-এর পরও ফেরত ৪৫০ অক্ষত');

    console.log('\n=== Returns তালিকা ও রিপোর্ট ===');
    h = (await req('/admin/returns.php?type=custom&from=2019-05-01&to=2019-05-31', SA)).text;
    check(h.includes('id="crTable"') && h.includes('ORD99810001') && h.includes('ORD99810003') && />2</.test(h.match(/id="kCount">(\d+)</) ? '>' + h.match(/id="kCount">(\d+)</)[1] + '<' : ''), 'তালিকায় দুটি ফেরত ও দুটি অর্ডার-কোড');
    check(/id="kValue">৳650</.test(h) && /id="kRefund">৳650</.test(h), 'মোট ফেরত-মূল্য ৳650 (৪৫০+২০০), রিফান্ড ৳650');
    check(!(await req('/admin/returns.php?type=custom&from=2019-06-01&to=2019-06-30', SA)).text.includes('ORD99810001'), 'অন্য মাসে নেই');
    h = (await req('/admin/report_orders.php?type=custom&from=2019-05-01&to=2019-05-31', SA)).text;
    check(h.includes('id="kReturns"') && /ফেরত বাদ ৳650/.test(h), 'বিক্রয় রিপোর্টে "ফেরত বাদ ৳650"');
    h = (await req('/admin/report_profit.php?type=custom&from=2019-05-01&to=2019-05-31', SA)).text;
    check(h.includes('id="sReturns"') && /id="sReturns"[^>]*>[^<]*650/.test(h), 'লাভ-ক্ষতি বিবরণীতে ফেরত বাদ ৫৫০... ৬৫০ দেখায়');

    console.log('\n=== headless Chrome ===');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'rv_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable'); await call('Network.setCacheDisabled', { cacheDisabled: true });
    let confirms = 0; ws.addEventListener('message', (e) => { if (JSON.parse(e.data).method === 'Page.javascriptDialogOpening') { confirms++; call('Page.handleJavaScriptDialog', { accept: true }).catch(() => {}); } });
    await call('Network.setCookie', { name: 'PHPSESSID', value: SA, domain: new URL(BASE).hostname, path: '/' });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })).result.value;
    const go = async (p, w) => { await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 }); await call('Page.navigate', { url: BASE + p }); await sleep(2500); };
    const shot = async (n) => { const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, n + '.png'), Buffer.from(s.data, 'base64')); };

    const O3 = mkOrder('ORD99810004', 1000, 100, 50, 'delivered', '2019-05-12 10:00:00');
    const K1 = mkItem(O3, PA, 4, 100, 40), K2 = mkItem(O3, PB, 2, 250, 100);
    sql(`INSERT INTO order_payments (order_id, amount, method, received_at, created_at) VALUES (${O3}, 950, 'cash', '2019-05-13', NOW())`); sql(`UPDATE orders SET paid_amount=950, payment_status='paid' WHERE id=${O3}`);
    await go('/admin/order_view.php?id=' + O3, 1326);
    check(await ev("document.getElementById('retSubmit').disabled") && (await ev("document.getElementById('retPreview').textContent")).includes('পরিমাণ দিন'), 'কিছু না দিলে Save বন্ধ');
    await ev(`(()=>{const q=document.querySelector('input[name="qty[${K1}]"]');q.value='2';q.dispatchEvent(new Event('input',{bubbles:true}))})()`);
    check(!(await ev("document.getElementById('retSubmit').disabled")) && (await ev("document.getElementById('retRefund').value")) === '180', 'পরিমাণ ২ দিলে Save চালু, রিফান্ড নিজে ১৮০ (২×(১০০−১০% ডিসকাউন্ট))');
    check((await ev("document.getElementById('retPreview').textContent")).includes('৳180'), 'প্রিভিউ লাইনে ৳180');
    await ev(`(()=>{const q=document.querySelector('input[name="qty[${K1}]"]');q.value='99';q.dispatchEvent(new Event('input',{bubbles:true}))})()`);
    check((await ev(`document.querySelector('input[name="qty[${K1}]"]').value`)) === '4', 'সর্বোচ্চের (৪) বেশি দিলে ৪-এ থামে');
    await ev(`(()=>{const q=document.querySelector('input[name="qty[${K1}]"]');q.value='1';q.dispatchEvent(new Event('input',{bubbles:true}))})()`);
    await ev("document.getElementById('retRefund').value='50'; document.getElementById('retRefund').dispatchEvent(new Event('input',{bubbles:true}))");
    await ev(`(()=>{const q=document.querySelector('input[name="qty[${K2}]"]');q.value='1';q.dispatchEvent(new Event('input',{bubbles:true}))})()`);
    check((await ev("document.getElementById('retRefund').value")) === '50', 'হাতে রিফান্ড লিখলে আর নিজে বদলায় না');
    check((await ev("document.getElementById('retForm').checkValidity()")) === false && (await ev("document.getElementById('retReason').required")) && (await ev("document.querySelectorAll('#retReasons option').length")) >= 5, 'ব্রাউজার: কারণ ফাঁকা থাকলে ফর্ম জমা হয় না; কারণের ঘর আবশ্যক ও সাধারণ কারণের তালিকা আছে');
    await ev("document.querySelector('#retForm input[name=reason]').value='দাগ ছিল'");
    await ev(`document.querySelector('input[name="restock[${K2}]"]').checked = false`);
    await ev("document.getElementById('retCard').scrollIntoView({behavior:'instant'})"); await sleep(600);
    await shot('returns_form');
    await ev("document.getElementById('retSubmit').click()"); await sleep(2500);
    check(sql(`SELECT COUNT(*) FROM customer_returns WHERE order_id=${O3}`) === '1' && Number(ord(O3, 'refunded_amount')) === 50, 'ব্রাউজার থেকে ফেরত সংরক্ষণ (রিফান্ড ৫০)');
    check(await ev("!!document.getElementById('refundForm') && !!document.getElementById('ovPendingRefund')"), 'রিফান্ড বাকি ব্যাজ ও Add Refund ফর্ম দেখায়');
    await ev("document.getElementById('retCard').scrollIntoView({behavior:'instant'})"); await sleep(600);
    await shot('returns_card');
    for (const w of [1326, 390]) {
      await go('/admin/order_view.php?id=' + O3, w);
      check(await ev(`document.documentElement.scrollWidth <= ${w + 1}`), `${w}px: অর্ডার পাতা স্ক্রিনের ভেতরে`);
    }
    await go('/admin/returns.php?type=custom&from=2019-05-01&to=2019-05-31', 390);
    check(await ev('document.documentElement.scrollWidth <= 391') && await ev("!!document.querySelector('.sidebar a.active[href$=\"returns.php\"]') || !!document.querySelector('.sidebar')"), '390px: Returns তালিকা স্ক্রিনের ভেতরে');
    await shot('returns_list_390');
    await go('/admin/returns.php?type=custom&from=2019-05-01&to=2019-05-31', 1326);
    check(await ev("!!document.querySelector('.sidebar a.active[href$=\"returns.php\"]')"), 'Returns মেনু সক্রিয়');
    await shot('returns_list');
    await go('/admin/order_view.php?id=' + O3, 1326);
    await ev("document.querySelector('#retTable form button').click()"); await sleep(2500);
    check(confirms >= 1 && sql(`SELECT COUNT(*) FROM customer_returns WHERE order_id=${O3}`) === '0' && stock(PA) === 24 && stock(PB) === 20, 'ব্রাউজারে Delete: নিশ্চিতকরণ → ফেরত মুছে, স্টক আগের অবস্থায় (A: ২৪)');
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  if (!process.env.KEEP_DEMO) {
    const after = [sql('SELECT COUNT(*) FROM orders'), sql('SELECT COUNT(*) FROM products'), sql('SELECT COUNT(*) FROM customer_returns')].join('/');
    check(after === before, 'টেস্ট শেষে অর্ডার, পণ্য ও ফেরত আগের সংখ্যায়');
  }
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

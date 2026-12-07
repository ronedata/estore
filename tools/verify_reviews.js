/**
 * tools/verify_reviews.js — রিভিউ: নাম-ছাড়া ফর্ম, শুধু রেটিং/লেখা/ছবি, নাম ঢাকা (R***), অ্যাডমিনে ছবি দেখা, অটো-অনুমোদন (HTTP + headless Chrome)
 * node tools/run_suite.js verify_reviews.js http://estore.test
 * "[T] RV" গ্রাহক/পণ্য ও ORD9985xxxx অর্ডার নিজে বানায়-মোছে; আপলোড হওয়া রিভিউ-ছবিও মোছে; review_auto_approve আগের মানে ফেরায়।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_RVW || 9521);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const PHP = process.env.PHP_BIN || 'php';
const ROOT = path.join(__dirname, '..');
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const CSRF = 'a'.repeat(32);
const MOBS = ['01733355521', '01733355522', '01733355523', '01733355524', '01733355525'];
const sids = [];
const session = (role, perms) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  const pl = perms.map((p, i) => `i:${i};s:${p.length}:"${p}";`).join('');
  fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${role.length}:"${role}";admin_permissions|a:${perms.length}:{${pl}}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  sids.push(sid);
  return sid;
};
const origAuto = sql("SELECT `value` FROM settings WHERE `key`='review_auto_approve'");

function cleanup() {
  try {
    const pids = sql("SELECT id FROM products WHERE name LIKE '[T] RV%'").split('\n').filter(Boolean);
    if (pids.length) {
      const imgs = sql(`SELECT image FROM product_reviews WHERE product_id IN (${pids.join(',')}) AND image IS NOT NULL`).split('\n').filter(Boolean);
      for (const im of imgs) try { fs.unlinkSync(path.join(ROOT, im)); } catch {}
      sql(`DELETE FROM product_reviews WHERE product_id IN (${pids.join(',')})`);
    }
    const oids = sql("SELECT id FROM orders WHERE order_code LIKE 'ORD9985%'").split('\n').filter(Boolean);
    if (oids.length) { const i = oids.join(','); sql(`DELETE FROM order_items WHERE order_id IN (${i})`); sql(`DELETE FROM orders WHERE id IN (${i})`); }
    if (pids.length) sql(`DELETE FROM products WHERE id IN (${pids.join(',')})`);
    sql(`DELETE FROM customers WHERE mobile IN (${MOBS.map((m) => `'${m}'`).join(',')})`);
    sql(`DELETE FROM customer_login_attempts WHERE mobile IN (${MOBS.map((m) => `'${m}'`).join(',')})`);
    sql(`DELETE FROM public_throttle WHERE bucket='review' AND created_at >= '${T0}'`);
    if (origAuto === '') sql("DELETE FROM settings WHERE `key`='review_auto_approve'"); else sql(`UPDATE settings SET \`value\`='${origAuto}' WHERE \`key\`='review_auto_approve'`);
  } catch (e) { console.log('cleanup: ' + e.message); }
  for (const s of sids) try { fs.unlinkSync(`C:/laragon/tmp/sess_${s}`); } catch {}
}
const T0 = new Date(Date.now() - 2000).toISOString().slice(0, 19).replace('T', ' ');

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
  const run = async (p, o) => {
    o.redirect = 'manual'; o.headers = { ...(o.headers || {}), ...(c.cookie ? { Cookie: c.cookie } : {}) };
    const r = await fetch(BASE + p, o);
    const set = (r.headers.getSetCookie ? r.headers.getSetCookie() : []).map((x) => x.split(';')[0]).find((x) => x.startsWith('PHPSESSID='));
    if (set) c.cookie = set;
    return { status: r.status, loc: r.headers.get('location') || '', text: await r.text() };
  };
  c.get = (p) => run(p, {});
  c.post = (p, data) => run(p, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(data).toString() });
  c.multipart = (p, fields, file) => { const fd = new FormData(); for (const [k, v] of Object.entries(fields)) fd.append(k, v); if (file) fd.append('image', new Blob([file.buf], { type: file.type || 'image/png' }), file.name || 'photo.png'); return run(p, { method: 'POST', body: fd }); };
  c.login = async (mobile) => { const pg = await c.get('/account.php'); const t = (pg.text.match(/name="csrf" value="([^"]+)"/) || [])[1] || ''; return (await c.post('/account.php', { csrf: t, mode: 'login', mobile, password: 'testpass123' })).status === 302; };
  c.csrf = async (pid) => ((await c.get('/product_details.php?id=' + pid)).text.match(/name="csrf" value="([^"]+)"/) || [])[1] || '';
  return c;
}

// ছোট বৈধ PNG (১×১)
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

(async () => {
  cleanup();
  let chrome;
  const before = [sql('SELECT COUNT(*) FROM product_reviews'), sql('SELECT COUNT(*) FROM customers'), sql('SELECT COUNT(*) FROM products'), sql('SELECT COUNT(*) FROM orders')].join('/');
  try {
    const hash = execFileSync(PHP, ['-r', "echo password_hash('testpass123', PASSWORD_DEFAULT);"], { encoding: 'utf8' }).trim();
    const names = ['Rahim Uddin', 'সুমন আহমেদ', 'Tania', 'Imran', 'Buyer Five'];
    names.forEach((n, i) => sql(`INSERT INTO customers (mobile, name, password_hash, active) VALUES ('${MOBS[i]}', '${n}', '${hash}', 1)`));
    sql("INSERT INTO products (name, price, stock, active) VALUES ('[T] RV Toy', 300, 50, 1)");
    const P = sql("SELECT id FROM products WHERE name='[T] RV Toy'");
    const cid = MOBS.map((m) => sql(`SELECT id FROM customers WHERE mobile='${m}'`));
    // প্রথম ৪ জনের delivered অর্ডার আছে; পঞ্চমজনের নেই
    cid.slice(0, 4).forEach((id, i) => {
      sql(`INSERT INTO orders (order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, total, payment_method, status, customer_id) VALUES ('ORD998500${i + 1}','[T] RV','${MOBS[i]}','[T]','dhaka',0,300,300,'COD','delivered',${id})`);
      sql(`INSERT INTO order_items (order_id, product_id, qty, price) VALUES (${sql(`SELECT id FROM orders WHERE order_code='ORD998500${i + 1}'`)}, ${P}, 1, 300)`);
    });
    sql("DELETE FROM settings WHERE `key`='review_auto_approve'");
    const SA = session('Super Admin', ['view_dashboard']);
    const NOPERM = session('Staff', ['view_dashboard']);
    const admin = client('PHPSESSID=' + SA);
    const rv = (i) => sql(`SELECT CONCAT_WS('|', id, rating, IFNULL(comment,'<null>'), IFNULL(image,'<null>'), status, name) FROM product_reviews WHERE product_id=${P} AND customer_id=${cid[i]} ORDER BY id DESC LIMIT 1`).split('|');
    const rvCount = () => Number(sql(`SELECT COUNT(*) FROM product_reviews WHERE product_id=${P}`));
    const unthrottle = () => sql(`DELETE FROM public_throttle WHERE bucket='review' AND created_at >= '${T0}'`);
    const cs = []; for (let i = 0; i < 5; i++) { const c = client(); check(await c.login(MOBS[i]), `গ্রাহক ${i + 1} লগইন`); const orig = c.multipart; c.multipart = (p, fl, file) => { if (p.includes('review_submit')) unthrottle(); return orig(p, fl, file); }; cs.push(c); }

    console.log('\n=== ফর্ম ===');
    let h = (await cs[0].get('/product_details.php?id=' + P)).text;
    const form = (h.match(/<form[^>]*id="reviewForm"[\s\S]*?<\/form>/) || [''])[0];
    check(form.length > 0, 'ক্রেতার জন্য রিভিউ ফর্ম আছে');
    check(!/<input[^>]*name="name"/.test(form) && !/rvName/.test(form) && !/আপনার নাম \*/.test(form), 'নামের ঘর নেই');
    check(!/input[^>]*name="rating"[^>]*checked/.test(form) && (form.match(/name="rating"/g) || []).length === 5, 'রেটিং ৫টি স্টার, কোনোটিই আগে থেকে বাছা নয়');
    check(!/<textarea[^>]*required/.test(form) && !/name="comment"[^>]*required/.test(form), 'লেখার ঘর আবশ্যক নয়');
    check(/type="file"[^>]*name="images\[\]"[^>]*multiple/.test(form) && !/name="images\[\]"[^>]*required/.test(form) && /id="rvDrop"/.test(form) && /সর্বোচ্চ 3টি/.test(form) && /1MB/.test(form), 'ছবির ঘর: সুন্দর আপলোড-বক্স, একাধিক, সর্বোচ্চ ৩টি, ১MB, আবশ্যক নয়');
    check(/যেকোনো একটি/.test(form) && /R\*\*\*/.test(form), 'ব্যাখ্যা: "যেকোনো একটি দিলেই হবে" ও "R***"');
    check(/অ্যাডমিন অনুমোদনের পর/.test(form), 'অটো-অনুমোদন বন্ধ থাকলে "অনুমোদনের পর" লেখা');
    h = (await cs[4].get('/product_details.php?id=' + P)).text;
    check(!h.includes('id="reviewForm"') && /আগে এই পণ্যটি কিনতে হবে/.test(h), 'যে কেনেনি তাকে ফর্ম নেই, "আগে কিনতে হবে"');

    console.log('\n=== জমা দেওয়া: কিছু না দিলে ===');
    let t = await cs[0].csrf(P);
    let r = await cs[0].multipart('/review_submit.php', { csrf: t, product_id: P, rating: '', comment: '   ' });
    h = (await cs[0].get('/product_details.php?id=' + P)).text;
    check(r.status === 302 && /অন্তত একটি দিন/.test(h) && rvCount() === 0, 'খালি জমা → "রেটিং, লেখা বা ছবি — অন্তত একটি দিন", কিছু সংরক্ষিত হয় না');
    r = await cs[0].multipart('/review_submit.php', { csrf: 'wrong', product_id: P, rating: '5' });
    check(rvCount() === 0, 'ভুল CSRF-এ রিভিউ হয় না');
    r = await client().multipart('/review_submit.php', { csrf: t, product_id: P, rating: '5' });
    check(r.status === 302 && rvCount() === 0, 'লগইন ছাড়া রিভিউ হয় না');
    r = await cs[4].multipart('/review_submit.php', { csrf: await cs[4].csrf(P), product_id: P, rating: '5' });
    check(rvCount() === 0, 'যে কেনেনি তার রিভিউ হয় না');

    console.log('\n=== শুধু রেটিং ===');
    r = await cs[0].multipart('/review_submit.php', { csrf: t, product_id: P, rating: '4' });
    let a = rv(0);
    check(a[1] === '4' && a[2] === '' && a[3] === '<null>' && a[4] === 'pending' && a[5] === 'Rahim Uddin', 'শুধু রেটিং ৪ সংরক্ষিত, pending; নাম = অ্যাকাউন্টের নাম (ফর্মে নাম দেওয়া হয়নি)');
    h = (await cs[0].get('/product_details.php?id=' + P)).text;
    check(/অনুমোদনের জন্য জমা আছে|পর্যালোচনার জন্য জমা/.test(h) && !h.includes('id="reviewForm"'), 'জমার পর ফর্ম সরে "জমা আছে" বার্তা');
    r = await cs[0].multipart('/review_submit.php', { csrf: t, product_id: P, rating: '5' });
    check(rvCount() === 1, 'একই গ্রাহকের দ্বিতীয় রিভিউ হয় না');

    console.log('\n=== শুধু লেখা, শুধু ছবি ===');
    await cs[1].multipart('/review_submit.php', { csrf: await cs[1].csrf(P), product_id: P, comment: 'খুব ভালো খেলনা, বাচ্চা খুশি' });
    a = rv(1);
    check(a[1] === '0' && a[2] === 'খুব ভালো খেলনা, বাচ্চা খুশি' && a[3] === '<null>', 'শুধু লেখা: রেটিং ০ ("রেটিং নেই"), ছবি নেই');
    await cs[2].multipart('/review_submit.php', { csrf: await cs[2].csrf(P), product_id: P }, { buf: PNG, name: 'p.png' });
    a = rv(2);
    check(a[1] === '0' && a[2] === '' && /^uploads\/reviews\/rv_\d{14}_[0-9a-f]{6}\.png$/.test(a[3]) && fs.existsSync(path.join(ROOT, a[3])), 'শুধু ছবি: রেটিং ০, লেখা ফাঁকা, ছবি uploads/reviews/-এ সংরক্ষিত');
    const imgPath = a[3];
    const bad = await cs[3].multipart('/review_submit.php', { csrf: await cs[3].csrf(P), product_id: P, comment: 'লেখা' }, { buf: Buffer.from('not an image'), name: 'x.png' });
    h = (await cs[3].get('/product_details.php?id=' + P)).text;
    check(rvCount() === 3 && /ছবি সর্বোচ্চ 1MB/.test(h) && h.includes('id="reviewForm"'), 'নকল ছবি → ত্রুটির বার্তা, রিভিউ হয় না, ফর্ম থাকে (আবার দিতে পারবে)');
    await cs[3].multipart('/review_submit.php', { csrf: await cs[3].csrf(P), product_id: P }, { buf: Buffer.concat([PNG, Buffer.alloc(1.5 * 1024 * 1024)]), name: 'big.png' });
    check(rvCount() === 3, '১MB-এর বেশি ছবি → রিভিউ হয় না');

    console.log('\n=== পাবলিক পাতা: অনুমোদনের আগে ===');
    h = (await client().get('/product_details.php?id=' + P)).text;
    check(!/review-card/.test(h) && /রিভিউ \(0\)/.test(h), 'অনুমোদনের আগে কিছুই প্রকাশিত নয়, রিভিউ (0)');

    console.log('\n=== অ্যাডমিনে দেখা ===');
    h = (await admin.get('/admin/reviews.php')).text;
    check(h.includes('Rahim Uddin') && h.includes('সুমন আহমেদ'), 'অ্যাডমিন পুরো নাম দেখে');
    check(h.includes('id="rvAutoForm"') && />Off</.test(h) && h.includes('Turn On'), 'Auto Approve সুইচ আছে, এখন Off');
    check(/\(লেখা নেই\)/.test(h) && />—</.test(h) === true || h.includes('—'), 'লেখা/রেটিং না থাকলে "(লেখা নেই)" ও "—"');
    const m = h.match(/<a href="([^"]*uploads\/reviews\/[^"]+)"[^>]*class="rv-img-link"[\s\S]*?<img src="([^"]+)"/);
    check(!!m && m[1] === BASE.replace(/^https?:\/\/[^/]+/, '') + '/' + imgPath && m[2] === m[1], 'ছবির ঠিকানা root-থেকে পূর্ণ (/uploads/reviews/…), /admin/-এর আপেক্ষিক নয়: ' + (m ? m[2] : 'নেই'));
    const ir = await fetch(BASE + (m ? m[2] : '/x'));
    check(ir.status === 200 && (ir.headers.get('content-type') || '').startsWith('image/'), 'ছবির ঠিকানা সত্যিই ছবি দেয় (200, image/*)');
    const apr = (id, action = 'approve') => admin.post('/admin/reviews.php', { csrf: CSRF, action, id, back: 'reviews.php' });
    const ids = [0, 1, 2].map((i) => rv(i)[0]);
    await client('PHPSESSID=' + NOPERM).post('/admin/reviews.php', { csrf: CSRF, action: 'approve', id: ids[0] });
    check(rv(0)[4] === 'pending', 'পারমিশন ছাড়া অনুমোদন হয় না');
    for (const id of ids) await apr(id);
    check([0, 1, 2].every((i) => rv(i)[4] === 'approved'), 'অ্যাডমিন তিনটিই অনুমোদন করল');

    console.log('\n=== পাবলিক পাতা: অনুমোদনের পর ===');
    h = (await client().get('/product_details.php?id=' + P)).text;
    check(/রিভিউ \(3\)/.test(h) && (h.match(/class="review-card"/g) || []).length === 3, 'রিভিউ (3), ৩টি কার্ড');
    check(h.includes('R***') && h.includes('স***') && h.includes('T***'), 'নাম ঢাকা: R***, স*** (বাংলা নামেও), T***');
    check(!/Rahim|Uddin|সুমন|আহমেদ|Tania|Imran/.test(h.replace(/<script[\s\S]*?<\/script>/g, '')), 'পুরো নাম বা নামের বাকি অংশ কোথাও নেই (শুধু R***, স***, T***)');
    const cards = h.match(/<div class="review-card">[\s\S]*?<\/div>\s*<\/div>\s*(?=<div class="review-card">|<div class="card-box")/g) || [];
    check(h.includes('★★★★☆') && (h.match(/class="review-stars"/g) || []).length === 1, 'রেটিং থাকা একটিতেই তারা (★★★★☆); লেখা/ছবি-ওয়ালা দুটিতে তারা নেই');
    check(new RegExp('<img src="' + BASE.replace(/^https?:\/\/[^/]+/, '').replace(/\//g, '\\/') + '\\/' + imgPath.replace(/[/.]/g, '\\$&') + '"').test(h), 'পাবলিক পাতায় ছবির ঠিকানা root-থেকে পূর্ণ');
    check(/খুব ভালো খেলনা, বাচ্চা খুশি/.test(h), 'শুধু-লেখা রিভিউয়ের লেখা দেখায়');
    check(/4\s*রেটিং \(1\)/.test(h.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ')) || /4 রেটিং \(1\)/.test(h), 'গড় রেটিং ৪ (১টি রেটিং) — রেটিং-ছাড়া দুটি গড়ে ধরা হয়নি');
    check(/রিভিউ \(3\)/.test(h) && !/রিভিউ \(1\)/.test(h), 'মোট রিভিউ ৩, রেটিং-সংখ্যা আলাদা');

    console.log('\n=== অটো-অনুমোদন ===');
    check((await client('PHPSESSID=' + NOPERM).post('/admin/reviews.php', { csrf: CSRF, action: 'auto_approve', on: '1' })).status !== 200 || sql("SELECT IFNULL((SELECT `value` FROM settings WHERE `key`='review_auto_approve'),'')") !== '1', 'পারমিশন ছাড়া অটো-অনুমোদন চালু হয় না');
    await admin.post('/admin/reviews.php', { csrf: 'wrong', action: 'auto_approve', on: '1' });
    check(sql("SELECT IFNULL((SELECT `value` FROM settings WHERE `key`='review_auto_approve'),'')") !== '1', 'ভুল CSRF-এ চালু হয় না');
    await admin.post('/admin/reviews.php', { csrf: CSRF, action: 'auto_approve', on: '1' });
    h = (await admin.get('/admin/reviews.php')).text;
    check(sql("SELECT `value` FROM settings WHERE `key`='review_auto_approve'") === '1' && /id="rvAutoState">On</.test(h) && h.includes('Turn Off') && /সরাসরি প্রকাশিত/.test(h), 'চালু: সেটিং 1, স্ট্যাটাস On, বোতাম "Turn Off", বার্তা');
    h = (await cs[3].get('/product_details.php?id=' + P)).text;
    check(/রিভিউ জমা দিলেই সাইটে প্রকাশিত হবে/.test(h), 'গ্রাহকের ফর্মে "জমা দিলেই প্রকাশিত হবে"');
    await cs[3].multipart('/review_submit.php', { csrf: await cs[3].csrf(P), product_id: P, rating: '5', comment: 'অটো পরীক্ষা' });
    a = rv(3);
    check(a[4] === 'approved' && a[1] === '5', 'অটো-অনুমোদন চালু: নতুন রিভিউ সরাসরি approved');
    h = (await client().get('/product_details.php?id=' + P)).text;
    check(/রিভিউ \(4\)/.test(h) && /অটো পরীক্ষা/.test(h) && h.includes('I***'), 'অ্যাডমিনের কিছু না করেই পাবলিক পাতায় প্রকাশিত (I***)');
    check(/রিভিউ প্রকাশিত হয়েছে|প্রকাশিত হয়েছে/.test((await cs[3].get('/product_details.php?id=' + P)).text), 'গ্রাহক "প্রকাশিত হয়েছে" বার্তা পায়');
    await admin.post('/admin/reviews.php', { csrf: CSRF, action: 'auto_approve', on: '0' });
    check(sql("SELECT `value` FROM settings WHERE `key`='review_auto_approve'") === '0', 'বন্ধ করা যায়');
    await apr(rv(3)[0], 'reject');
    h = (await client().get('/product_details.php?id=' + P)).text;
    check(/রিভিউ \(3\)/.test(h) && !/অটো পরীক্ষা/.test(h), 'বাতিল (reject) করলে পাবলিক থেকে সরে যায়');

    console.log('\n=== headless Chrome ===');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'rvw_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const tg = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(tg.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (mth, p) => send(ws, id++, mth, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable'); await call('Network.setCacheDisabled', { cacheDisabled: true });
    const host = new URL(BASE).hostname;
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    const go = async (p, w) => { await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 }); await call('Page.navigate', { url: BASE + p }); await sleep(2600); };
    const shot = async (n) => { const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, n + '.png'), Buffer.from(s.data, 'base64')); };
    const as = async (cookie) => { await call('Network.clearBrowserCookies'); const [n, v] = cookie.split('='); await call('Network.setCookie', { name: n, value: v, domain: host, path: '/' }); };

    // অতিথি-চোখে (লগইন ছাড়া) রিভিউ-তালিকা
    await as('PHPSESSID=none');
    for (const w of [1326, 390]) {
      await go('/product_details.php?id=' + P, w);
      await ev("(document.querySelector('[data-tab=reviews]')||{click(){}}).click()"); await sleep(600);
      check(await ev(`document.documentElement.scrollWidth <= ${w + 1}`) && await ev("document.querySelectorAll('.review-card').length") === 3, `${w}px: পাবলিক রিভিউ-তালিকা স্ক্রিনের ভেতরে, ৩টি কার্ড`);
      await ev("document.querySelector('.review-card').scrollIntoView({behavior:'instant',block:'center'})"); await sleep(400);
      if (w === 390) await shot('reviews_public_390');
      check(await ev("[...document.querySelectorAll('.review-card img')].every(i => i.complete && i.naturalWidth > 0)"), `${w}px: রিভিউয়ের ছবি লোড হয়েছে (ভাঙা নয়)`);
    }
    // গ্রাহকের ফর্ম: ক্লায়েন্ট যাচাই
    await as(cs[3].cookie);
    sql(`DELETE FROM product_reviews WHERE product_id=${P} AND customer_id=${cid[3]}`);
    await go('/product_details.php?id=' + P, 390);
    await ev("(document.querySelector('[data-tab=reviews]')||{click(){}}).click()"); await sleep(500);
    check(await ev("!!document.getElementById('reviewForm') && !document.querySelector('#reviewForm input[name=name]')"), '৩৯০px: ফর্ম আছে, নামের ঘর নেই');
    await ev("document.getElementById('reviewForm').querySelector('button[type=submit]').click()"); await sleep(600);
    check(await ev("getComputedStyle(document.getElementById('rvErr')).display !== 'none' && document.getElementById('rvErr').textContent.includes('অন্তত একটি')") && rvCount() === 3, 'খালি জমা চাপলে ব্রাউজারেই লাল বার্তা, সার্ভারে যায় না');
    await ev("document.getElementById('star4').click()"); await ev("document.getElementById('rvClearRating').click()");
    check(!(await ev("!!document.querySelector('#reviewForm input[name=rating]:checked')")), '"রেটিং বাদ দিন" চাপলে রেটিং মুছে যায়');
    await ev("document.getElementById('reviewForm').scrollIntoView({behavior:'instant',block:'center'})"); await sleep(400); await shot('reviews_form_390');
    await ev("document.getElementById('star5').click()");
    await ev("document.getElementById('reviewForm').querySelector('button[type=submit]').click()"); await sleep(3000);
    check(rv(3)[1] === '5' && rv(3)[2] === '', 'শুধু রেটিং বেছে জমা দিলে ব্রাউজার থেকেই রিভিউ সংরক্ষিত');
    // অ্যাডমিন পাতায় ছবি
    await as('PHPSESSID=' + SA);
    for (const w of [1326, 390]) {
      await go('/admin/reviews.php', w);
      check(await ev(`document.documentElement.scrollWidth <= ${w + 1}`), `${w}px: অ্যাডমিন রিভিউ পাতা স্ক্রিনের ভেতরে`);
      await ev("document.querySelectorAll('.rv-img-link img').forEach(i => i.scrollIntoView({behavior:'instant'}))"); await sleep(900);
      check(await ev("[...document.querySelectorAll('.rv-img-link img')].length >= 1 && [...document.querySelectorAll('.rv-img-link img')].every(i => i.complete && i.naturalWidth > 0)"), `${w}px: অ্যাডমিন রিভিউ পাতায় ছবি দেখা যায় (লোড হয়েছে)`);
      if (w === 1326) { await ev("document.querySelector('.rv-img-link').scrollIntoView({behavior:'instant',block:'center'})"); await sleep(400); await shot('reviews_admin'); }
    }
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  check([sql('SELECT COUNT(*) FROM product_reviews'), sql('SELECT COUNT(*) FROM customers'), sql('SELECT COUNT(*) FROM products'), sql('SELECT COUNT(*) FROM orders')].join('/') === before, 'টেস্ট শেষে রিভিউ, গ্রাহক, পণ্য ও অর্ডার আগের সংখ্যায়');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

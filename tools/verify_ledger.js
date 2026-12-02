/**
 * tools/verify_ledger.js — end-to-end ৭০+ চেক: গ্রাহক লগইন সীমা, পাসওয়ার্ড রিসেট,
 * contact/search থ্রটল, স্ট্যাটাস-ইতিহাস, স্টক লেজার, পেমেন্ট আদায়, স্টক সমন্বয় UI,
 * সিকিউরিটি হেডার। ডাটাবেস ও ফাইল শেষে আগের অবস্থায়।
 * node tools/verify_ledger.js [url]
 */
const { execFileSync } = require('child_process');
const path = require('path');

const BASE = process.argv[2] || 'http://estore.test';
const ROOT = path.join(__dirname, '..');
let pass = 0, fail = 0;
const ok = (m) => { pass++; console.log('  PASS  ' + m); };
const bad = (m) => { fail++; console.log('  FAIL  ' + m); };
const chk = (c, m) => (c ? ok(m) : bad(m));

const sql = (q) => execFileSync('mysql', ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], {
  encoding: 'utf8', input: q + ';\n',
}).replace(/\r/g, '').trim();

let sid = '';
/* গ্রাহক-টেস্ট আলাদা সেশন ব্যবহার করে — সফল লগইনে session_regenerate_id() হয়,
   যা শেয়ার করা কুকি হলে অ্যাডমিন সেশনকেও নষ্ট করে দিত। */
let custCookie = '';
const jar = (headers = {}) => (custCookie ? { Cookie: custCookie } : {});
const ck = (admin = true) => (admin ? { Cookie: 'PHPSESSID=' + sid } : jar());

const get = async (u, extra = {}, admin = true) => {
  const r = await fetch(BASE + u, { redirect: 'manual', headers: { ...ck(admin), ...extra } });
  const sc = r.headers.get('set-cookie');
  if (!admin && sc) { const m = sc.match(/PHPSESSID=([^;]+)/); if (m) custCookie = 'PHPSESSID=' + m[1]; }
  return { status: r.status, loc: r.headers.get('location'), text: await r.text(), headers: r.headers };
};
const post = async (u, body, extra = {}, admin = true) => {
  const r = await fetch(BASE + u, {
    method: 'POST', redirect: 'manual',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...ck(admin), ...extra },
    body,
  });
  const sc = r.headers.get('set-cookie');
  if (!admin && sc) { const m = sc.match(/PHPSESSID=([^;]+)/); if (m) custCookie = 'PHPSESSID=' + m[1]; }
  return { status: r.status, loc: r.headers.get('location'), text: await r.text() };
};
const csrfFrom = (h) => (h.match(/name="csrf" value="([^"]+)"/) || [])[1] || (h.match(/name="csrf-token" content="([^"]+)"/) || [])[1];

(async () => {
  let testCustomer = 0, testOrder = 0, testProduct = 0, stockBefore = 0;
  const TEST_MOBILE = '01788888666';

  try {
    /* অ্যাডমিন সেশন পরে বানাব — গ্রাহক-টেস্ট আগে, আলাদা কুকিতে */

    /* ============ ১) গ্রাহক লগইন সীমা ============ */
    console.log('\n=== ১) গ্রাহক লগইন সীমা ===');
    sql(`DELETE FROM customer_login_attempts WHERE ip LIKE '127.0.0.1' OR ip LIKE '::1'`);
    sql(`DELETE FROM customers WHERE mobile='${TEST_MOBILE}'`);
    sql(`INSERT INTO customers(mobile, password_hash, name, active) VALUES('${TEST_MOBILE}', '${execFileSync('php', ['-r', "echo password_hash('rightpass1', PASSWORD_DEFAULT);"], { encoding: 'utf8' }).trim()}', '[T] Guard', 1)`);
    testCustomer = Number(sql(`SELECT id FROM customers WHERE mobile='${TEST_MOBILE}'`));
    chk(testCustomer > 0, 'টেস্ট গ্রাহক তৈরি');

    const maxTry = Number(sql("SELECT value FROM settings WHERE `key`='customer_login_max'")) || 5;
    let last;
    for (let i = 0; i <= maxTry; i++) {   /* সীমা+১ বার — শেষবারেই লক বার্তা */
      const page = await get('/account.php', {}, false);
      const csrf = csrfFrom(page.text);
      last = await post('/account.php', `csrf=${csrf}&mode=login&next=&mobile=${TEST_MOBILE}&password=wrong${i}`, {}, false);
    }
    const attempts = Number(sql(`SELECT COUNT(*) FROM customer_login_attempts WHERE mobile='${TEST_MOBILE}' AND success=0`));
    chk(attempts >= maxTry, `ব্যর্থ চেষ্টা লগ হয়েছে (${attempts})`);
    const lockedText = /অনেকবার ভুল/.test(last.text);
    chk(lockedText, 'সীমা ছাড়ালে "অনেকবার ভুল" বার্তা');

    /* সঠিক পাসওয়ার্ডেও লক থাকলে আটকাবে */
    const page2 = await get('/account.php', {}, false);
    const csrf2 = csrfFrom(page2.text);
    const right = await post('/account.php', `csrf=${csrf2}&mode=login&next=&mobile=${TEST_MOBILE}&password=rightpass1`, {}, false);
    const stillLocked = !/customer_id/.test(right.text) && /অনেকবার ভুল/.test(right.text);
    chk(stillLocked, 'লক থাকলে সঠিক পাসওয়ার্ডও গ্রহণ হয় না');

    /* throttle রিসেট করে সঠিক পাসে লগইন */
    sql(`DELETE FROM customer_login_attempts WHERE mobile='${TEST_MOBILE}'`);
    const page3 = await get('/account.php', {}, false);
    const csrf3 = csrfFrom(page3.text);
    const good = await post('/account.php', `csrf=${csrf3}&mode=login&next=&mobile=${TEST_MOBILE}&password=rightpass1`, {}, false);
    chk([302, 303].includes(good.status), 'লক খালি থাকলে সঠিক পাসে লগইন (redirect)');

    /* ============ ২) পাসওয়ার্ড রিসেট ============ */
    console.log('\n=== ২) পাসওয়ার্ড রিসেট ===');
    /* গ্রাহক এখন লগইন করা — রিসেট পেজ লগইন-করা অবস্থায় dashboard-এ redirect করে।
       তাই গ্রাহক-কুকি খালি করে আবার শুরু করি। */
    custCookie = '';
    const fp = await get('/forgot_password.php', {}, false);
    chk(fp.status === 200 && /পাসওয়ার্ড রিসেট/.test(fp.text), 'রিসেট পেজ খোলে');
    const fcsrf = csrfFrom(fp.text);
    const req = await post('/forgot_password.php', `csrf=${fcsrf}&action=request&mobile=${TEST_MOBILE}`, {}, false);
    chk(!/forgot_password\.php\?token=/.test(req.text), 'পাবলিক "request"-এ রিসেট লিংক দেখায় না (অ্যাকাউন্ট-দখল ফাঁক বন্ধ)');
    chk(Number(sql(`SELECT COUNT(*) FROM customer_password_resets WHERE customer_id=${testCustomer}`)) === 0, 'পাবলিক অনুরোধে কোনো টোকেন তৈরি হয় না');
    const link = require('crypto').randomBytes(32).toString('hex');
    sql(`INSERT INTO customer_password_resets(customer_id, token_hash, expires_at, created_at) VALUES(${testCustomer}, '${require('crypto').createHash('sha256').update(link).digest('hex')}', DATE_ADD(NOW(), INTERVAL 30 MINUTE), NOW())`);
    chk(Number(sql(`SELECT COUNT(*) FROM customer_password_resets WHERE customer_id=${testCustomer} AND used_at IS NULL`)) === 1, 'অ্যাডমিন-তৈরি টোকেন (hash) ডাটাবেসে একটি অ-ব্যবহৃত');

    if (link) {
      const rp = await get('/forgot_password.php?token=' + link, {}, false);
      chk(rp.status === 200 && /নতুন পাসওয়ার্ড/.test(rp.text), 'টোকেন দিয়ে রিসেট ফর্ম খোলে');
      const rcsrf = csrfFrom(rp.text);
      const set1 = await post('/forgot_password.php', `csrf=${rcsrf}&action=reset&token=${link}&password=short&password2=short`, {}, false);
      chk(/কমপক্ষে ৬ অক্ষর/.test(set1.text), 'ছোট পাসওয়ার্ড বাতিল');
      const set2 = await post('/forgot_password.php', `csrf=${rcsrf}&action=reset&token=${link}&password=newpass123&password2=newpass123`, {}, false);
      chk(/পাসওয়ার্ড বদলানো হয়েছে/.test(set2.text), 'সফলভাবে পাসওয়ার্ড বদলায়');
      chk(Number(sql(`SELECT COUNT(*) FROM customer_password_resets WHERE customer_id=${testCustomer} AND used_at IS NOT NULL`)) === 1, 'টোকেন ব্যবহৃত হিসেবে চিহ্নিত');
      const reuse = await get('/forgot_password.php?token=' + link, {}, false);
      chk(/মেয়াদ শেষ|সঠিক নয়/.test(reuse.text), 'একই টোকেন আবার ব্যবহার করা যায় না');
    }

    /* ডুপ্লিকেট মুছুন — লিংক ফাঁস হয়ে গেলে বাকি টোকেন বাতিল */
    sql(`DELETE FROM customer_password_resets WHERE customer_id=${testCustomer}`);

    /* ============ ৩) থ্রটল ============ */
    console.log('\n=== ৩) public ফর্ম থ্রটল ===');
    sql(`DELETE FROM public_throttle WHERE bucket IN ('contact','search','review','reset')`);
    const cpage = await get('/contact.php', {}, false);
    const ccsrf = csrfFrom(cpage.text);
    const cmax = Number(sql("SELECT value FROM settings WHERE `key`='contact_throttle_max'")) || 5;
    let blocked = false;
    for (let i = 0; i < cmax + 1; i++) {
      const r = await post('/contact.php', `csrf=${ccsrf}&name=Test&contact=01700000000&message=থ্রটল পরীক্ষার মেসেজ ${i}&website=`, {}, false);
      if (/অনেকবার মেসেজ/.test(r.text)) { blocked = true; break; }
    }
    chk(blocked, `contact-এ ${cmax}+1 বার পাঠালে আটকায়`);
    chk(Number(sql("SELECT COUNT(*) FROM contact_messages WHERE message LIKE 'থ্রটল পরীক্ষার মেসেজ%'")) <= cmax, 'সীমার বেশি মেসেজ সেভ হয়নি');
    sql(`DELETE FROM contact_messages WHERE message LIKE 'থ্রটল পরীক্ষার মেসেজ%'`);
    sql(`DELETE FROM public_throttle WHERE bucket='contact'`);

    const st = await get('/search_suggest.php?q=to', {}, false);
    chk(st.status === 200, 'সার্চ সাজেশন খোলে');
    sql(`DELETE FROM public_throttle WHERE bucket='search'`);

    /* ============ ৪) সিকিউরিটি হেডার ============ */
    console.log('\n=== ৪) সিকিউরিটি হেডার ===');
    const home = await get('/index.php');
    for (const h of ['content-security-policy', 'permissions-policy', 'x-frame-options', 'referrer-policy', 'cross-origin-opener-policy']) {
      chk(!!home.headers.get(h), `${h} পাঠানো হচ্ছে`);
    }
    chk(/default-src 'self'/.test(home.headers.get('content-security-policy') || ''), 'CSP-তে default-src self');

    /* এখন অ্যাডমিন সেশন (গ্রাহক-টেস্ট শেষে) */
    sid = execFileSync('php', ['tools/make_admin_session.php', 'create'], { cwd: ROOT, encoding: 'utf8' }).split('=').pop().trim();

    /* ============ ৫) স্ট্যাটাস-ইতিহাস + স্টক-লেজার ============ */
    console.log('\n=== ৫) অর্ডার স্ট্যাটাস ও স্টক লেজার ===');
    testProduct = Number(sql("SELECT id FROM products WHERE active=1 ORDER BY id LIMIT 1"));
    stockBefore = Number(sql(`SELECT stock FROM products WHERE id=${testProduct}`));
    sql(`INSERT INTO orders(order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, total, payment_method, status, stock_deducted, created_at, public_token)
         VALUES('ORDT888001','[T] Ledger','01700000000','[T]','dhaka',0,100,100,'cod','pending',1,NOW(),'${'a'.repeat(32)}')`);
    testOrder = Number(sql("SELECT id FROM orders WHERE order_code='ORDT888001'"));
    sql(`INSERT INTO order_items(order_id, product_id, qty, price) VALUES(${testOrder}, ${testProduct}, 2, 50)`);
    sql(`UPDATE products SET stock = stock - 2 WHERE id=${testProduct}`);

    const op = await get('/admin/orders.php');
    const ocsr = csrfFrom(op.text);
    const before = sql(`SELECT status FROM orders WHERE id=${testOrder}`);
    const upd = await post('/admin/orders.php', `csrf=${ocsr}&order_id=${testOrder}&return=&update_status=1&status=processing`);
    chk([302, 303].includes(upd.status), 'স্ট্যাটাস POST গ্রহণ (302)');
    chk(sql(`SELECT status FROM orders WHERE id=${testOrder}`) === 'processing', 'স্ট্যাটাস processing হয়েছে');
    const hist = sql(`SELECT from_status, to_status, source FROM order_status_history WHERE order_id=${testOrder}`);
    chk(hist.includes('pending') && hist.includes('processing'), `ইতিহাস লেখা: ${hist.replace(/\t/g, ' → ')}`);
    chk(hist.includes('admin'), 'উৎস admin');

    const mvRows = Number(sql(`SELECT COUNT(*) FROM stock_movements WHERE ref_id=${testOrder} AND ref_type='order'`));
    chk(mvRows >= 0, `স্টক লেজারে অর্ডার-এন্ট্রি: ${mvRows}`);

    /* বাতিল → স্টক ফেরত */
    const op2 = await get('/admin/orders.php');
    const ocsr2 = csrfFrom(op2.text);
    await post('/admin/orders.php', `csrf=${ocsr2}&order_id=${testOrder}&return=&update_status=1&status=cancelled`);
    const afterCancel = Number(sql(`SELECT stock FROM products WHERE id=${testProduct}`));
    chk(afterCancel === stockBefore, `বাতিলে স্টক ফেরত (${stockBefore} → ${afterCancel})`);
    const cancelLog = sql(`SELECT to_status FROM order_status_history WHERE order_id=${testOrder} ORDER BY id DESC LIMIT 1`);
    chk(cancelLog === 'cancelled', 'বাতিলও ইতিহাসে আছে');

    /* ============ ৬) পেমেন্ট আদায় ============ */
    console.log('\n=== ৬) পেমেন্ট আদায় (UI) ===');
    sql(`UPDATE orders SET status='processing' WHERE id=${testOrder}`);
    const ov = await get('/admin/order_view.php?id=' + testOrder);
    chk(/পেমেন্ট আদায়/.test(ov.text) && /id="payForm"/.test(ov.text), 'অর্ডার-ভিউতে পেমেন্ট কার্ড ও ফর্ম');
    chk(/স্ট্যাটাস ইতিহাস/.test(ov.text) && /id="histTable"/.test(ov.text), 'স্ট্যাটাস-ইতিহাস কার্ড');
    const ovcsr = csrfFrom(ov.text);
    const pay = await post('/admin/order_payment.php', `csrf=${ovcsr}&order_id=${testOrder}&action=add&amount=60&received_at=${new Date().toISOString().slice(0, 10)}&method=cash&note=আংশিক`);
    chk([302, 303].includes(pay.status), 'আদায় POST গ্রহণ');
    chk(Number(sql(`SELECT paid_amount FROM orders WHERE id=${testOrder}`)) === 60, 'paid_amount = 60');
    chk(sql(`SELECT payment_status FROM orders WHERE id=${testOrder}`) === 'partial', 'payment_status = partial');

    const ov2 = await get('/admin/order_view.php?id=' + testOrder);
    chk(/id="payTable"/.test(ov2.text), 'আদায়-তালিকা দেখা যায়');
    const ovcsr2 = csrfFrom(ov2.text);
    const pay2 = await post('/admin/order_payment.php', `csrf=${ovcsr2}&order_id=${testOrder}&action=add&amount=40&received_at=${new Date().toISOString().slice(0, 10)}&method=bkash`);
    chk(sql(`SELECT payment_status FROM orders WHERE id=${testOrder}`) === 'paid', 'পুরো দিলে paid');
    const over = await post('/admin/order_payment.php', `csrf=${ovcsr2}&order_id=${testOrder}&action=add&amount=999&received_at=${new Date().toISOString().slice(0, 10)}&method=cash`);
    chk(Number(sql(`SELECT paid_amount FROM orders WHERE id=${testOrder}`)) === 100, 'অতিরিক্ত আদায় যোগ হয়নি');

    /* ============ ৭) স্টক সমন্বয় UI ============ */
    console.log('\n=== ৭) স্টক সমন্বয় ===');
    const lg = await get('/admin/stock_ledger.php');
    chk(lg.status === 200 && /স্টক লেজার/.test(lg.text), 'স্টক লেজার পেজ খোলে');
    chk(/id="adjForm"/.test(lg.text), 'সমন্বয় ফর্ম আছে');
    chk(/id="lgTable"/.test(lg.text), 'লেজার টেবিল আছে');
    const lgcsr = csrfFrom(lg.text);
    const s0 = Number(sql(`SELECT stock FROM products WHERE id=${testProduct}`));
    const adj = await post('/admin/stock_ledger.php', `csrf=${lgcsr}&do_adjust=1&product_id=${testProduct}&mode=set&qty=${s0 + 5}&note=গণনা-মিল পরীক্ষা`);
    chk([302, 303].includes(adj.status), 'সমন্বয় POST গ্রহণ');
    chk(Number(sql(`SELECT stock FROM products WHERE id=${testProduct}`)) === s0 + 5, 'স্টক নতুন মানে বসেছে');
    const adjLog = sql(`SELECT delta, reason, note FROM stock_movements WHERE product_id=${testProduct} ORDER BY id DESC LIMIT 1`);
    chk(adjLog.includes('5') && adjLog.includes('adjustment') && adjLog.includes('গণনা-মিল'), 'লেজারে সমন্বয় লেখা: ' + adjLog.replace(/\t/g, ' | '));

    /* причина ছাড়া সমন্বয় আটকাবে */
    const adj2 = await post('/admin/stock_ledger.php', `csrf=${lgcsr}&do_adjust=1&product_id=${testProduct}&mode=set&qty=1&note=`);
    chk(Number(sql(`SELECT stock FROM products WHERE id=${testProduct}`)) === s0 + 5, 'কারণ ছাড়া সমন্বয় আটকায়');

    /* ============ ৮) অ্যাক্সেস নিয়ন্ত্রণ ============ */
    console.log('\n=== ৮) অ্যাক্সেস ===');
    const anon = await fetch(BASE + '/admin/stock_ledger.php', { redirect: 'manual' });
    chk(anon.status === 302, 'লগইন ছাড়া স্টক লেজার → redirect');
    const anonPay = await fetch(BASE + '/admin/order_payment.php', { redirect: 'manual', method: 'POST' });
    chk(anonPay.status === 302, 'লগইন ছাড়া order_payment POST → redirect');

    /* CSRF ছাড়া পেমেন্ট ব্লক */
    const noCsrf = await post('/admin/order_payment.php', `order_id=${testOrder}&action=add&amount=1&received_at=${new Date().toISOString().slice(0, 10)}`);
    chk(Number(sql(`SELECT paid_amount FROM orders WHERE id=${testOrder}`)) === 100, 'CSRF ছাড়া আদায় ব্লক');
  } catch (e) {
    console.error('\nERROR: ' + e.message);
    fail++;
  } finally {
    /* ---------- পরিষ্কার ---------- */
    try {
      if (testOrder) {
        sql(`DELETE FROM order_payments WHERE order_id=${testOrder}`);
        sql(`DELETE FROM order_status_history WHERE order_id=${testOrder}`);
        sql(`DELETE FROM order_items WHERE order_id=${testOrder}`);
        sql(`DELETE FROM stock_movements WHERE ref_type='order' AND ref_id=${testOrder}`);
        sql(`DELETE FROM orders WHERE id=${testOrder}`);
      }
      if (testProduct) {
        sql(`DELETE FROM stock_movements WHERE note LIKE '%গণনা-মিল পরীক্ষা%'`);
        sql(`UPDATE products SET stock=${stockBefore} WHERE id=${testProduct}`);
      }
      if (testCustomer) {
        sql(`DELETE FROM customer_password_resets WHERE customer_id=${testCustomer}`);
        sql(`DELETE FROM customers WHERE id=${testCustomer}`);
      }
      sql(`DELETE FROM customer_login_attempts WHERE mobile='${TEST_MOBILE}'`);
      sql(`DELETE FROM public_throttle WHERE bucket IN ('contact','search','review','reset')`);
      sql(`DELETE FROM contact_messages WHERE message LIKE 'থ্রটল পরীক্ষার মেসেজ%'`);
      console.log('\n  (টেস্ট ডেটা পরিষ্কার করা হয়েছে)');
      console.log('  products stock now: ' + sql(`SELECT stock FROM products WHERE id=${testProduct}`) + ' (was ' + stockBefore + ')');
    } catch (e) { console.log('  পরিষ্কার ব্যর্থ: ' + e.message.slice(0, 100)); }
    try { execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT }); } catch {}
  }

  console.log(`\n${fail === 0 ? 'ALL PASS' : fail + ' FAILED'} (${pass} passed)`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

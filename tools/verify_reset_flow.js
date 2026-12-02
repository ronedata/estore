/**
 * tools/verify_reset_flow.js — গ্রাহকের পাসওয়ার্ড রিসেট: পাবলিক পেজ লিংক ফাঁস করে না; অ্যাডমিন লিংক বানায়; লিংক একবারই কাজ করে
 * node tools/verify_reset_flow.js [url]   ([T] গ্রাহক ও অস্থায়ী সেশন নিজে বানায়-মোছে)
 */
const { execFileSync } = require('child_process');
const fs = require('fs');
const BASE = process.argv[2] || 'http://estore.test';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const CSRF = 'a'.repeat(32);
const mk = (role, perms) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  const pl = perms.map((p, i) => `i:${i};s:${Buffer.byteLength(p)}:"${p}";`).join('');
  fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${Buffer.byteLength(role)}:"${role}";admin_permissions|a:${perms.length}:{${pl}}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  return sid;
};
const req = (p, sid, o = {}) => fetch(BASE + p, { redirect: 'manual', ...o, headers: { ...(sid ? { Cookie: 'PHPSESSID=' + sid } : {}), ...(o.headers || {}) } });
const form = (data) => ({ method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(data).toString() });
const cookieOf = (r) => (r.headers.getSetCookie ? r.headers.getSetCookie() : []).map((c) => c.split(';')[0]).join('; ');

(async () => {
  const sids = [];
  const MOB = '01733344455';
  const FAKEHASH = '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234';
  try {
    sql("DELETE FROM customers WHERE name LIKE '[T]%'");
    sql(`INSERT INTO customers (mobile, name, password_hash, active) VALUES ('${MOB}', '[T] রিসেট', '${FAKEHASH}', 1)`);
    const cid = sql(`SELECT id FROM customers WHERE mobile='${MOB}'`);
    const oldHash = sql(`SELECT password_hash FROM customers WHERE id=${cid}`);
    const resets = () => Number(sql(`SELECT COUNT(*) FROM customer_password_resets WHERE customer_id=${cid}`));
    const SA = mk('Super Admin', ['view_dashboard']); sids.push(SA);
    const STAFF = mk('Staff', ['manage_orders']); sids.push(STAFF);

    console.log('\n=== পাবলিক পেজ: লিংক ফাঁস নেই ===');
    const r0 = await req('/forgot_password.php');
    const h0 = await r0.text();
    const m = (h0.match(/name="csrf-token" content="([^"]+)"/) || [])[1] || '';
    const cookie = cookieOf(r0);
    check(r0.status === 200 && !/name="mobile"/.test(h0) && /fpContact/.test(h0), 'পেজ খোলে; মোবাইল-ফর্ম নেই, যোগাযোগের নির্দেশ আছে');
    const r1 = await fetch(BASE + '/forgot_password.php', { redirect: 'manual', method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: cookie }, body: new URLSearchParams({ csrf: m, action: 'request', mobile: MOB }).toString() });
    const h1 = await r1.text();
    check(!/forgot_password\.php\?token/.test(h1) && !/token=[a-f0-9]{16}/.test(h1), 'সঠিক মোবাইল দিয়ে "request" পাঠালেও কোনো রিসেট লিংক দেখায় না');
    check(resets() === 0, 'কোনো রিসেট টোকেন তৈরি হয়নি');
    const r1b = await fetch(BASE + '/forgot_password.php?token=' + 'a'.repeat(64));
    check(/সঠিক নয়|মেয়াদ/.test(await r1b.text()), 'অজানা টোকেনে "লিংক সঠিক নয়"');

    console.log('\n=== অ্যাডমিন লিংক বানায় ===');
    await req('/admin/customers.php', STAFF, form({ csrf: CSRF, action: 'reset_link', id: cid }));
    check(resets() === 0, 'manage_customers ছাড়া কর্মী লিংক বানাতে পারে না');
    await req('/admin/customers.php', SA, form({ csrf: 'x'.repeat(32), action: 'reset_link', id: cid }));
    check(resets() === 0, 'ভুল CSRF-এ লিংক হয় না');
    const r = await req('/admin/customers.php', SA, form({ csrf: CSRF, action: 'reset_link', id: cid }));
    check(r.status === 302 && resets() === 1, 'সঠিক অনুরোধে ১টি টোকেন তৈরি');
    const page = await (await req('/admin/customers.php', SA)).text();
    const link = ((page.match(/id="resetLinkUrl"[^>]*value="([^"]+)"/) || [])[1] || '').replace(/&amp;/g, '&');
    check(/forgot_password\.php\?token=[a-f0-9]{64}$/.test(link), 'অ্যাডমিন পেজে লিংক দেখা যায়');
    const page2 = await (await req('/admin/customers.php', SA)).text();
    check(!/resetLinkUrl/.test(page2), 'রিফ্রেশে লিংক আর দেখা যায় না (একবারই)');
    const plain = link.split('token=')[1] || 'zzzz';
    check(sql(`SELECT COUNT(*) FROM customer_password_resets WHERE token_hash='${plain}'`) === '0', 'ডাটাবেসে প্লেইন টোকেন নেই (hash করে রাখা)');
    sql(`UPDATE customers SET active=0 WHERE id=${cid}`);
    const before = resets();
    await req('/admin/customers.php', SA, form({ csrf: CSRF, action: 'reset_link', id: cid }));
    check(resets() === before, 'ব্লক করা গ্রাহকের জন্য লিংক হয় না');
    sql(`UPDATE customers SET active=1 WHERE id=${cid}`);

    console.log('\n=== লিংক দিয়ে পাসওয়ার্ড বদল ===');
    const path = '?token=' + plain;
    const rp = await req('/forgot_password.php' + path);
    const hp = await rp.text();
    check(/name="password2"/.test(hp), 'লিংক খুললে নতুন-পাসওয়ার্ড ফর্ম');
    const ck = cookieOf(rp);
    const cs = (hp.match(/name="csrf" value="([^"]+)"/) || [])[1] || '';
    const post = (pw, pw2) => fetch(BASE + '/forgot_password.php' + path, { redirect: 'manual', method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: ck }, body: new URLSearchParams({ csrf: cs, action: 'reset', token: plain, password: pw, password2: pw2 }).toString() }).then((x) => x.text());
    let t = await post('abc', 'abc');
    check(/৬ অক্ষর/.test(t) && sql(`SELECT password_hash FROM customers WHERE id=${cid}`) === oldHash, 'ছোট পাসওয়ার্ড বাতিল, হ্যাশ অক্ষত');
    t = await post('newpass123', 'different');
    check(/মিলছে না/.test(t) && sql(`SELECT password_hash FROM customers WHERE id=${cid}`) === oldHash, 'দুই পাসওয়ার্ড না মিললে বাতিল');
    t = await post('newpass123', 'newpass123');
    check(/বদলানো হয়েছে/.test(t) && sql(`SELECT password_hash FROM customers WHERE id=${cid}`) !== oldHash, 'সঠিক পাসওয়ার্ডে বদলায়');
    t = await post('another456', 'another456');
    check(/সঠিক নয়|মেয়াদ/.test(t), 'একই লিংক দ্বিতীয়বার কাজ করে না');
    const nh = sql(`SELECT password_hash FROM customers WHERE id=${cid}`);
    check(/^\$2y\$/.test(nh) && nh.length >= 60 && !nh.includes('newpass123'), 'নতুন পাসওয়ার্ড hash করে রাখা');
  } catch (e) { console.error('ERROR: ' + e.stack); fail++; }
  finally {
    try { sql("DELETE FROM customer_password_resets WHERE customer_id IN (SELECT id FROM customers WHERE name LIKE '[T]%')"); sql("DELETE FROM customers WHERE name LIKE '[T]%'"); } catch (e) {}
    for (const s of sids) { try { fs.unlinkSync(`C:/laragon/tmp/sess_${s}`); } catch (e) {} }
  }
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exit(fail === 0 ? 0 : 1);
})();

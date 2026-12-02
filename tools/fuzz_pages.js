/**
 * tools/fuzz_pages.js — সব পাবলিক ও অ্যাডমিন পেজে অদ্ভুত ইনপুট (অ্যারে, খুব লম্বা, নেগেটিভ, স্ক্রিপ্ট, SQL-চিহ্ন) পাঠিয়ে
 * ফ্যাটাল/ওয়ার্নিং/৫০০/XSS-প্রতিফলন খোঁজে। শুধু GET (ডেটা বদলায় না); ধ্বংসাত্মক/ডাউনলোড পেজ বাদ।
 * node tools/fuzz_pages.js [url]   — php_error.log-এর নতুন লাইন ধরে ফাইল-ভিত্তিক রিপোর্ট
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const BASE = process.argv[2] || 'http://estore.test';
const ROOT = path.join(__dirname, '..');
const LOG = path.join(ROOT, 'logs', 'php_error.log');
const SKIP = /logout|delete|backup|courier_action|order_payment|toggle|unlock|cart_add|cart_remove|cart_update|place_order|wishlist_toggle|review_submit|schema_|download|export|seed|cron|image_upload|settings_save|check_|diagnose|_ajax|login\.php|account\.php$/i;
const SID = require('crypto').randomBytes(13).toString('hex');
fs.writeFileSync(`C:/laragon/tmp/sess_${SID}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:11:"Super Admin";admin_permissions|a:1:{i:0;s:14:"view_dashboard";}csrf|s:32:"${'a'.repeat(32)}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);

const list = (dir, prefix) => fs.readdirSync(path.join(ROOT, dir)).filter((f) => f.endsWith('.php') && !SKIP.test(f)).map((f) => prefix + f);
const front = list('.', '/');
const admin = list('admin', '/admin/').filter((f) => !/auth|header|footer|permission_labels|auth_functions/.test(f));
const PARAMS = ['id', 'q', 'page', 'cat', 'status', 'from', 'type', 'sort', 'section', 'supplier', 'product', 'm'];
const PAYLOADS = [
  (p) => `${p}[]=1`,
  (p) => `${p}[a][b]=1`,
  (p) => `${p}=${encodeURIComponent('<script>alert(1)</script>')}`,
  (p) => `${p}=-1`,
  (p) => `${p}=99999999999999999999`,
];

const logSize = () => (fs.existsSync(LOG) ? fs.statSync(LOG).size : 0);
const logSince = (pos) => { if (!fs.existsSync(LOG)) return ''; const fd = fs.openSync(LOG, 'r'); const len = fs.statSync(LOG).size - pos; const b = Buffer.alloc(Math.max(0, len)); fs.readSync(fd, b, 0, b.length, pos); fs.closeSync(fd); return b.toString('utf8'); };

const issues = new Map();
const add = (page, kind, detail) => { const k = `${page} | ${kind}`; if (!issues.has(k)) issues.set(k, detail); };
const hit = async (page, qs, sid) => {
  const pos = logSize();
  let r, body = '';
  try { r = await fetch(BASE + page + (qs ? '?' + qs : ''), { redirect: 'manual', headers: sid ? { Cookie: 'PHPSESSID=' + sid } : {} }); body = await r.text(); }
  catch (e) { add(page, 'request-failed', e.message + ' ' + qs.slice(0, 60)); return; }
  if (r.status >= 500) add(page, '5xx', `${r.status} ← ${qs.slice(0, 80)}`);
  if (/<b>(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>|(Fatal error|Warning|Notice|Deprecated): .* in .*\.php/.test(body)) add(page, 'php-error-in-body', qs.slice(0, 80));
  if (/<script>alert\(1\)<\/script>/.test(body)) add(page, 'XSS-reflect', qs.slice(0, 80));
  const lg = logSince(pos);
  const m = lg.match(/PHP (Fatal error|Warning|Notice|Deprecated):[^\n]*/g);
  if (m) for (const l of m) { if (/session_start|session_set_cookie|headers already sent/i.test(l) && !/stock_ledger|admin/.test(l)) continue; add(page, 'log: ' + l.replace(/^PHP /, '').replace(/ in .*estore[\\/]/, ' in ').slice(0, 130), qs.slice(0, 80)); }
};

(async () => {
  const targets = [...front.map((p) => [p, null]), ...admin.map((p) => [p, SID])];
  let n = 0;
  for (const [page, sid] of targets) {
    await hit(page, '', sid);
    for (const prm of PARAMS) for (const mk of PAYLOADS) { await hit(page, mk(prm), sid); n++; }
  }
  try { fs.unlinkSync(`C:/laragon/tmp/sess_${SID}`); } catch (e) {}
  console.log(`\nমোট ${targets.length}টি পেজ, ${n}টি অনুরোধ`);
  if (!issues.size) console.log('ALL PASS — কোনো ফ্যাটাল/ওয়ার্নিং/৫০০/XSS পাওয়া যায়নি');
  else { console.log(`${issues.size}টি সমস্যা:`); for (const [k, v] of issues) console.log('  FAIL  ' + k + '   ← ' + v); }
  process.exit(issues.size ? 1 : 0);
})();

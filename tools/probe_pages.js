/**
 * tools/probe_pages.js — সব ফ্রন্ট/অ্যাডমিন পেজ লোড করে HTTP স্ট্যাটাস, PHP warning/notice/fatal,
 * ডুপ্লিকেট id, ফুটো হওয়া path, খালি পেজ ইত্যাদি খোঁজে। ডাটাবেস বদলায় না।
 * node tools/probe_pages.js [url]
 */
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const BASE = process.argv[2] || 'http://estore.test';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const ROOT = path.join(__dirname, '..');
const LOG = path.join(ROOT, 'logs', 'php_error.log');
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();

let pass = 0, fail = 0, warns = 0;
const ok = (m) => { pass++; console.log('  PASS  ' + m); };
const bad = (m) => { fail++; console.log('  FAIL  ' + m); };
const warn = (m) => { warns++; console.log('  WARN  ' + m); };
const check = (c, m) => (c ? ok(m) : bad(m));

const pid = sql("SELECT id FROM products WHERE active=1 ORDER BY id LIMIT 1");
const cat = sql("SELECT id FROM categories WHERE active=1 ORDER BY id LIMIT 1");
const ord = sql("SELECT id FROM orders ORDER BY id DESC LIMIT 1");
const ordTok = sql("SELECT public_token FROM orders ORDER BY id DESC LIMIT 1");

const logSize = () => { try { return fs.statSync(LOG).size; } catch { return 0; } };

async function get(u, cookie) {
  const before = logSize();
  const r = await fetch(BASE + u, { headers: cookie ? { Cookie: cookie } : {}, redirect: 'manual' });
  const text = await r.text();
  const grew = logSize() - before;
  return { status: r.status, loc: r.headers.get('location'), text, grew };
}

const leakRe = /(Fatal error|Uncaught|Stack trace|SQLSTATE|Warning:|Notice:|Deprecated:|Array to string|Undefined (variable|array key|property|index)|Trying to access array offset)/;
const pathLeakRe = /(C:\\\\laragon|\/home\/|\/var\/www|PDOException)/;

function audit(name, res, opts = {}) {
  const problems = [];
  if (!opts.allowStatus && res.status !== 200) problems.push('status ' + res.status);
  if (opts.expectStatus && res.status !== opts.expectStatus) problems.push('status ' + res.status + ' (expected ' + opts.expectStatus + ')');
  const m = res.text.match(leakRe);
  if (m) problems.push('PHP error text: ' + m[1]);
  if (pathLeakRe.test(res.text)) problems.push('filesystem path leak');
  if (res.text.length < (opts.minLen ?? 500)) problems.push('body too short (' + res.text.length + ')');
  if (!/<\/html>/i.test(res.text) && !opts.noHtml) problems.push('no closing </html>');
  if (res.grew > 0) problems.push('new php_error.log lines (' + res.grew + ' bytes)');
  // duplicate element ids (script/style ফেলে — JS স্ট্রিং-এর ভেতরের id নকল ধরা হবে না)
  const markup = res.text.replace(/<script[\s\S]*?<\/script>/gi, '').replace(/<style[\s\S]*?<\/style>/gi, '');
  const ids = [...markup.matchAll(/\sid="([^"]+)"/g)].map((x) => x[1]);
  const dupes = ids.filter((v, i) => ids.indexOf(v) !== i);
  if (dupes.length) problems.push('duplicate id: ' + [...new Set(dupes)].join(', '));
  if (problems.length) bad(`${name} → ${problems.join('; ')}`);
  else ok(name + ' (' + res.status + ', ' + res.text.length + 'B)');
}

(async () => {
  const sid = execFileSync('php', ['tools/make_admin_session.php', 'create'], { encoding: 'utf8', cwd: ROOT }).split('=').pop().trim();
  const ACK = 'PHPSESSID=' + sid;

  console.log('\n=== ফ্রন্ট-এন্ড পেজ ===');
  const front = [
    ['index.php', '/'],
    ['shop.php', '/shop.php'],
    ['shop.php?section=', '/shop.php?section=' + cat],
    ['shop.php search', '/shop.php?q=toy'],
    ['category', '/category_products.php?id=' + cat],
    ['deals', '/deals.php'],
    ['product_details', '/product_details.php?id=' + pid],
    ['product.php (legacy)', '/product.php?id=' + pid],
    ['cart', '/cart.php'],
    ['checkout', '/checkout.php'],
    ['wishlist', '/wishlist.php'],
    ['account', '/account.php'],
    ['track_orders', '/track_orders.php'],
    ['track by mobile', '/track_orders.php?m=01708166045'],
    ['contact', '/contact.php'],
    ['about', '/about.php'],
    ['privacy', '/privacy_policy.php'],
    ['terms', '/terms.php'],
    ['products_more (fragment)', '/products_more.php?offset=0&limit=4', { minLen: 2, noHtml: true, allowStatus: true }],
    ['search_suggest', '/search_suggest.php?q=toy', { minLen: 2, noHtml: true }],
    ['cart_count', '/cart_count.php', { minLen: 1, noHtml: true }],
    ['success (no token)', '/success.php', { allowStatus: true, minLen: 0 }],
    ['single_order_details (no token)', '/single_order_details.php?id=' + ord, { allowStatus: true, minLen: 0, noHtml: true }],
  ];
  for (const [name, u, o] of front) audit(name, await get(u), o || {});

  console.log('\n=== অ্যাডমিন পেজ (Super Admin) ===');
  const adminPages = [
    'index.php', 'orders.php', 'order_view.php?id=' + ord, 'order_print.php?id=' + ord,
    'order_edit.php?id=' + ord, 'products.php', 'product_form.php', 'product_form.php?id=' + pid,
    'product_add_for_mobile.php', 'categories.php', 'sliders.php', 'slider_form.php',
    'sliders.php?placement=side', 'home_sections.php', 'announcements.php', 'announcement_form.php',
    'pages.php', 'reviews.php', 'customers.php', 'messages.php', 'payments.php', 'delivery.php',
    'courier.php', 'login_security.php', 'security.php', 'settings.php', 'users.php', 'roles.php',
    'permissions.php', 'backup.php', 'page_views.php', 'stock_report.php', 'expenses.php',
    'purchases.php', 'purchase_form.php', 'suppliers.php', 'report_orders.php', 'report_profit.php',
    'report_purchases.php', 'report_expenses.php', 'api_product_search.php?q=a',
  ];
  for (const p of adminPages) audit('/admin/' + p, await get('/admin/' + p, ACK), { minLen: 2, noHtml: /api_/.test(p) });

  console.log('\n=== অ্যাডমিন: অননুমোদিত ও অস্তিত্বহীন ===');
  let r = await get('/admin/orders.php');
  check(r.status === 302 && /login/.test(r.loc || ''), 'লগইন ছাড়া orders.php → login-এ redirect (' + r.status + ')');
  r = await get('/admin/backup.php');
  check(r.status === 302, 'লগইন ছাড়া backup.php → redirect');

  console.log('\n=== সংবেদনশীল পাথ ওয়েব থেকে বন্ধ ===');
  for (const u of ['/includes/config.php', '/includes/live.config.php', '/database/estore_schema_demo.sql', '/tools/security_audit_report.json', '/logs/php_error.log']) {
    const rr = await fetch(BASE + u, { redirect: 'manual' });
    check(rr.status === 403 || rr.status === 404, u + ' → ' + rr.status);
  }

  console.log('\n=== অ্যারে/অবৈধ ইনপুটে ক্র্যাশ নেই ===');
  for (const u of [
    '/shop.php?q[]=x&cat[]=y&sort[]=z&page[]=2',
    '/category_products.php?id[]=1',
    '/product_details.php?id[]=1',
    '/track_orders.php?m[]=1&c[]=2',
    '/cart.php?next[]=x',
    '/deals.php?x[]=1',
    '/account.php?next[]=x',
    '/checkout.php?next[]=x',
  ]) {
    const rr = await get(u);
    const hit = /(Fatal error|Uncaught|SQLSTATE|Warning:|Notice:|Array to string|Undefined variable|Trying to access array offset)/.test(rr.text);
    check(rr.status < 500 && !hit, u + ' → ' + rr.status + (hit ? ' WITH PHP ERROR' : ''));
  }

  console.log('\n=== অ্যাডমিন: অ্যারে ইনপুট ===');
  for (const u of [
    'orders.php?q[]=1&from[]=a&to[]=b&status[]=c&page[]=2',
    'products.php?q[]=1&cat[]=2&per[]=10&page[]=3',
    'expenses.php?type[]=x&year[]=1',
    'purchases.php?status[]=x&supplier[]=1',
    'report_orders.php?type[]=x',
    'report_profit.php?basis[]=x',
    'stock_report.php?low[]=1&cat[]=2',
    'page_views.php?page[]=1',
    'customers.php?q[]=1',
  ]) {
    const rr = await get('/admin/' + u, ACK);
    const hit = /(Fatal error|Uncaught|SQLSTATE|Warning:|Notice:|Array to string|Undefined variable|Trying to access array offset)/.test(rr.text);
    check(rr.status < 500 && !hit, u + ' → ' + rr.status + (hit ? ' WITH PHP ERROR' : ''));
  }

  execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT });
  console.log(`\n${fail === 0 ? 'ALL PASS' : fail + ' FAILED'} (${pass} passed${warns ? ', ' + warns + ' warnings' : ''})\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

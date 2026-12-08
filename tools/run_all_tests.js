/**
 * tools/run_all_tests.js — সব টেস্ট একটার পর একটা চালায় (একসাথে চালালে শেয়ার্ড DB-তে
 * পরস্পরকে ভাঙে)। admin-নির্ভর টেস্টগুলোকে অস্থায়ী সেশন দেয়, শেষে মুছে ফেলে।
 * node tools/run_all_tests.js [url]
 */
const { spawnSync } = require('child_process');
const path = require('path');

const ROOT = path.join(__dirname, '..');
const URL = process.argv[2] || 'http://estore.test';
require('./lib/testlock').acquire('run_all_tests.js');

const phpTests = [
  'test_session_security.php', 'test_image_processor.php', 'test_all_image_sizes.php',
  'test_wishlist_ui.php', 'test_stock_flow.php', 'test_order_discount.php',
  'test_order_access.php', 'test_delivery.php', 'test_announcements.php',
  'test_reports.php', 'test_costs.php', 'test_purchases.php', 'test_finance.php',
  'test_home_sections.php', 'test_login_security.php', 'test_steadfast.php',
];
const jsLogicTests = ['test_csrf.js', 'test_cart_wishlist.js'];
const browserTests = [
  'verify_bottom_nav.js', 'verify_see_all.js', 'verify_hero.js', 'verify_search_suggest.js',
  'verify_cart_qty.js', 'verify_order_font.js', 'verify_admin_brand.js', 'verify_admin_nav.js',
  'verify_dashboard.js', 'verify_reports.js', 'verify_finance.js', 'verify_discount.js',
  'verify_order_print.js', 'verify_order_edit_ui.js', 'verify_product_images.js',
  'verify_products_page.js', 'verify_announcements.js', 'verify_delivery.js',
  'verify_order_tracking.js', 'verify_costs.js', 'verify_purchases.js',
  'verify_full_journey.js', 'verify_steadfast.js', 'verify_backup_ui.js',
];
const needsAdmin = [
  'verify_permissions_ui.js', 'verify_admin_sidebar.js', 'verify_page_views.js',
  'verify_admin_nav.js', 'verify_admin_brand.js', 'verify_product_images.js',
  'verify_review_moderation.js', 'verify_slider_form.js', 'verify_home_sections.js',
];

const results = [];
const OK = /ALL PASS|ALL SIZES OK|ALL TARGETS OK|SESSION CONFIG OK|FAIL 0\b|PASS \d+ \| FAIL 0/i;

function run(cmd, args, name, env) {
  process.stdout.write(`\n▶ ${name}\n`);
  const r = spawnSync(cmd, args, { cwd: ROOT, encoding: 'utf8', timeout: 900000, env: { ...process.env, ...env } });
  const out = ((r.stdout || '') + (r.stderr || '')).replace(/\r/g, '');
  const last = out.trim().split('\n').slice(-2).join(' ').trim();
  const hardFail = /(\d+ FAILED)|FAIL {2}/.test(out) && !/FAIL 0\b/.test(out);
  const pass = OK.test(out) && !hardFail;
  results.push({ name, pass, last });
  console.log(pass ? `  ✅ ${last.slice(0, 130)}` : `  ❌ ${last.slice(0, 170)}`);
}

for (const t of phpTests) run('php', [path.join('tools', t)], t);
for (const t of jsLogicTests) run('node', [path.join('tools', t), URL], t);

const sid = require('child_process').execFileSync('php', ['tools/make_admin_session.php', 'create'], { cwd: ROOT, encoding: 'utf8' }).split('=').pop().trim();
const AENV = { ADMIN_COOKIE: 'PHPSESSID=' + sid };
try {
  for (const t of browserTests) run('node', [path.join('tools', t), URL], t, AENV);
  for (const t of needsAdmin) run('node', [path.join('tools', t), URL], t, AENV);
} finally {
  require('child_process').execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT });
}

console.log('\n' + '='.repeat(72));
const failed = results.filter((r) => !r.pass);
for (const r of results) console.log(`${r.pass ? 'PASS' : 'FAIL'}  ${r.name}`);
console.log('='.repeat(72));
console.log(`${results.length - failed.length}/${results.length} suites passed`);
process.exitCode = failed.length ? 1 : 0;

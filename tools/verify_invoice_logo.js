/**
 * tools/verify_invoice_logo.js — ইনভয়েসে লোগো/ফলব্যাক যাচাই
 * node tools/verify_invoice_logo.js [url]
 *
 *  ১) লোগো সেট থাকলে ও ফাইল বিদ্যমান → <img class="store-logo"> এবং ছবি ২০০
 *  ২) লোগো খালি/ভাঙা হলে → লোগো-ইমেজ নয়, বদলে অক্ষর-বক্স + দোকানের নাম
 *  `settings.store_logo` শুরুতে snapshot করে শেষে হুবহু ফেরায়।
 */
const { execFileSync } = require('child_process');
const BASE = process.argv[2] || 'http://estore.test';
const ROOT = require('path').join(__dirname, '..');

let pass = 0, fail = 0;
const ok = (m) => { pass++; console.log('  PASS  ' + m); };
const bad = (m) => { fail++; console.log('  FAIL  ' + m); };

const sql = (q) => execFileSync('mysql', ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();

(async () => {
  const sid = execFileSync('php', ['tools/make_admin_session.php', 'create'], { cwd: ROOT, encoding: 'utf8' }).split('=').pop().trim();
  const CK = { Cookie: 'PHPSESSID=' + sid };
  const oid = sql('SELECT id FROM orders ORDER BY id DESC LIMIT 1');
  const origLogo = sql("SELECT value FROM settings WHERE `key`='store_logo'");
  const origName = sql("SELECT value FROM settings WHERE `key`='store_name'");

  const page = async () => {
    const r = await fetch(`${BASE}/admin/order_print.php?id=${oid}`, { headers: CK });
    return { status: r.status, html: await r.text() };
  };

  try {
    console.log('\n=== লোগো থাকলে ===');
    const logoFile = require('fs').readdirSync(require('path').join(ROOT, 'uploads', 'site_logo')).find((f) => /^store_logo_.*\.(png|jpe?g|webp)$/i.test(f));
    sql(`UPDATE settings SET value='/uploads/site_logo/${logoFile}' WHERE \`key\`='store_logo'`);
    let r = await page();
    const m = r.html.match(/<img src="([^"]+)"[^>]*class="store-logo"/);
    r.status === 200 ? ok('ইনভয়েস খোলে (২০০)') : bad('status ' + r.status);
    m ? ok('লোগো <img> আছে: ' + m[1]) : bad('লোগো ইমেজ নেই');
    if (m) {
      const url = m[1].startsWith('http') ? m[1] : BASE + m[1];
      const ir = await fetch(url);
      ir.ok ? ok('লোগোর ছবি লোড হয় (' + ir.status + ', ' + ir.headers.get('content-type') + ')') : bad('লোগো লোড ' + ir.status);
    }
    /class="store-logo-fallback"/.test(r.html) ? bad('লোগো থাকা সত্ত্বেও ফলব্যাক দেখাচ্ছে') : ok('লোগো থাকলে ফলব্যাক দেখায় না');
    r.html.includes('<h5>Toy BD</h5>') ? bad('লোগো থাকা সত্ত্বেও নাম দেখাচ্ছে (শুধু লোগো হওয়া উচিত)') : ok('লোগো থাকলে নাম দেখায় না (শুধু লোগো)');

    console.log('\n=== ফোন/ইমেইলে আইকন ===');
    const svgs = r.html.match(/<svg viewBox="0 0 24 24"/g) || [];
    svgs.length === 2 ? ok('ফোন ও ইমেইলে ২টি inline SVG আইকন') : bad('SVG আইকন: ' + svgs.length);
    /class="store-contact/.test(r.html) ? ok('যোগাযোগ-ব্লক (store-contact) আছে') : bad('যোগাযোগ-ব্লক নেই');
    /store-contact svg\{width:14px/.test(r.html) ? ok('আইকন 14×14px স্টাইল') : bad('আইকন স্টাইল নেই');
    /@page\{ size:A4/.test(r.html) ? ok('প্রিন্ট A4 সেটআপ অক্ষত') : bad('প্রিন্ট সেটআপ নেই');

    console.log('\n=== লোগো না থাকলে ===');
    sql("UPDATE settings SET value='' WHERE `key`='store_logo'");
    r = await page();
    /<img[^>]*class="store-logo"/.test(r.html) ? bad('লোগো নেই তবুও img') : ok('লোগো-ইমেজ নেই');
    /Toy BD/.test(r.html) ? ok('দোকানের নাম দেখা যায়') : bad('নাম নেই');
    /<h5>/.test(r.html) ? ok('নাম-ভিত্তিক ফলব্যাক দেখায়') : bad('ফলব্যাক নেই');
    /<h5>[^<]*Toy BD[^<]*<\/h5>/.test(r.html) ? ok('লোগো না থাকলে দোকানের নাম দেখায়') : bad('নাম নেই');

    console.log('\n=== ভাঙা লোগো পাথ (ফাইল নেই) ===');
    sql("UPDATE settings SET value='/uploads/site_logo/does-not-exist.png' WHERE `key`='store_logo'");
    r = await page();
    /<img[^>]*class="store-logo"/.test(r.html) ? bad('ভাঙা পথে img বসিয়েছে') : ok('ফাইল না থাকলে img বসায় না');
    /<h5>[^<]*Toy BD[^<]*<\/h5>/.test(r.html) ? ok('ভাঙা লোগোয় নাম-ফলব্যাক') : bad('ফলব্যাক নেই');
    /Warning:|Fatal/.test(r.html) ? bad('পেজে PHP warning') : ok('কোনো PHP warning নেই');
  } finally {
    sql(`UPDATE settings SET value='${origLogo.replace(/'/g, "''")}' WHERE \`key\`='store_logo'`);
    const back = sql("SELECT value FROM settings WHERE `key`='store_logo'");
    back === origLogo ? console.log('\n  store_logo ফেরানো হয়েছে: ' + (back || '(খালি)')) : console.log('\n  ⚠ store_logo ফেরানো যায়নি');
    execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT });
  }
  console.log(`\n${fail === 0 ? 'ALL PASS' : fail + ' FAILED'} (${pass} passed)`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

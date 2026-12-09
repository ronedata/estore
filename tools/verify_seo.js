/**
 * tools/verify_seo.js — শেয়ার প্রিভিউ ট্যাগ, sitemap, robots, ব্যক্তিগত পেজে noindex
 * node tools/run_suite.js verify_seo.js http://estore.test
 * "[T] SEO" পণ্য নিজে বানায়-মোছে।
 */
const { execFileSync } = require('child_process');
const BASE = process.argv[2] || 'http://estore.test';
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(process.env.MYSQL_BIN || 'mysql', ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const get = async (p) => { const r = await fetch(BASE + p, { redirect: 'manual' }); return { status: r.status, type: r.headers.get('content-type') || '', text: await r.text() }; };
const meta = (h, k) => (h.match(new RegExp(`<meta (?:property|name)="${k}" content="([^"]*)"`)) || [])[1];
const canon = (h) => (h.match(/<link rel="canonical" href="([^"]*)"/) || [])[1];
const KEYS = ['google_site_verification', 'store_share_image', 'share_channels'];
const saved = {};
for (const k of KEYS) saved[k] = sql(`SELECT COUNT(*), COALESCE(MAX(value),'') FROM settings WHERE \`key\`='${k}'`).split('	');
const restoreSettings = () => { for (const k of KEYS) { sql(`DELETE FROM settings WHERE \`key\`='${k}'`); if (saved[k][0] !== '0') sql(`INSERT INTO settings(\`key\`,\`value\`) VALUES ('${k}','${(saved[k][1] || '').replace(/'/g, "''")}')`); } };
const setSetting = (k, v) => sql(`INSERT INTO settings(\`key\`,\`value\`) VALUES ('${k}','${v}') ON DUPLICATE KEY UPDATE value=VALUES(value)`);
const cleanup = () => { sql("DELETE FROM products WHERE name LIKE '[T] SEO%'"); restoreSettings(); };

(async () => {
  cleanup();
  const views = sql('SELECT COUNT(*) FROM products');
  try {
    sql(`INSERT INTO products (name, price, stock, active, description) VALUES ('[T] SEO "খেলনা" </script><b>', 1234, 0, 1, '<p>বিবরণ   "এক"</p>\\n<script>alert(1)</script>')`);
    sql("INSERT INTO products (name, price, stock, active) VALUES ('[T] SEO Hidden', 10, 1, 0)");
    const id = sql("SELECT id FROM products WHERE name LIKE '[T] SEO%' AND active=1");
    const hid = sql("SELECT id FROM products WHERE name='[T] SEO Hidden'");

    let h = (await get(`/product_details.php?id=${id}&utm_source=fb&x="><b>`)).text;
    check(meta(h, 'og:type') === 'product' && meta(h, 'og:title').startsWith('[T] SEO &quot;') && !meta(h, 'og:title').includes('<'), 'পণ্য: og:type ও escape করা শিরোনাম');
    check(meta(h, 'og:description').startsWith('দাম ৳1,234 — বিবরণ &quot;এক&quot;') && !meta(h, 'og:description').includes('<'), 'বিবরণে দাম আগে, HTML ছাড়া');
    check(meta(h, 'product:price:amount') === '1234.00' && meta(h, 'product:availability') === 'out of stock', 'দাম ও স্টক অবস্থা');
    check(canon(h) === `${BASE}/product_details.php?id=${id}` && meta(h, 'og:url') === canon(h), 'canonical-এ বাড়তি প্যারামিটার নেই');
    const ld = (h.match(/<script type="application\/ld\+json">(.*?)<\/script>/s) || [])[1] || '';
    let j = null; try { j = JSON.parse(ld); } catch {}
    check(j && j.name.includes('</script>') && j.offers.price === '1234.00' && !ld.includes('<'), 'JSON-LD বৈধ ও নিরাপদ');
    const enc = encodeURIComponent(canon(h));
    check(h.includes(`sharer/sharer.php?u=${enc}"`) && /id="shareWa"[^>]*href="https:\/\/wa\.me\/\?text=[^"<>]+"/.test(h) && h.includes(`data-url="${canon(h)}"`), 'শেয়ার বাটন: Facebook, WhatsApp, লিংক কপি');
    const ids = (html) => ['Fb', 'Wa', 'Tg', 'X', 'Copy'].filter((i) => html.includes(`id="share${i}"`)).join(',');
    check(ids(h) === 'Fb,Wa,Copy', 'শেয়ার মাধ্যম ডিফল্ট: Facebook, WhatsApp, কপি');
    setSetting('share_channels', 'telegram,x,copy');
    let ph = (await get(`/product_details.php?id=${id}`)).text;
    check(ids(ph) === 'Tg,X,Copy' && /id="shareTg"[^>]*href="https:\/\/t\.me\/share\/url\?url=[^"]+&amp;text=/.test(ph) && /id="shareX"[^>]*href="https:\/\/twitter\.com\/intent\/tweet\?url=/.test(ph), 'বাছাই করা মাধ্যমই দেখায়, লিংক ঠিক');
    setSetting('share_channels', 'whatsapp');
    ph = (await get(`/product_details.php?id=${id}`)).text;
    check(ids(ph) === 'Wa' && ph.includes('wa.me/?text=') && ph.includes('%20-%20http'), 'শুধু WhatsApp: "নাম - লিংক"');
    setSetting('share_channels', 'evil,<b>');
    ph = (await get(`/product_details.php?id=${id}`)).text;
    check(ids(ph) === '' && !ph.includes('<b>'), 'অচেনা মান বাদ');
    setSetting('share_channels', '-');
    ph = (await get(`/product_details.php?id=${id}`)).text;
    check(!ph.includes('id="pdShare"') && !ph.includes('id="shareCopy"'), 'সব বন্ধ থাকলে শেয়ার অংশই নেই');
    sql("DELETE FROM settings WHERE `key`='share_channels'");
    const img = meta(h, 'og:image');
    check(!img || /^https?:\/\//.test(img), 'og:image পূর্ণ ঠিকানা');

    const real = sql("SELECT id FROM products WHERE active=1 AND image<>'' AND name NOT LIKE '[T]%' ORDER BY id LIMIT 1");
    const ri = meta((await get('/product_details.php?id=' + real)).text, 'og:image');
    check(!!ri && (await fetch(ri)).ok, 'আসল পণ্যের শেয়ার-ছবি খোলে: ' + ri);

    for (const p of ['/', '/shop.php', '/deals.php', '/about.php', '/contact.php', '/terms.php', '/privacy_policy.php']) {
      h = (await get(p)).text;
      check(!!canon(h) && !!meta(h, 'description') && !!meta(h, 'og:title'), p + ': canonical, description, og:title');
    }
    check(meta((await get('/shop.php?q=abc')).text, 'robots') === 'noindex, follow', 'সার্চ ফলাফল noindex');
    for (const p of ['/cart.php', '/track_orders.php', '/account.php', '/forgot_password.php', '/success.php?t=' + 'a'.repeat(32), '/product_details.php?id=' + hid]) {
      h = (await get(p)).text;
      check(meta(h, 'robots') === 'noindex, nofollow' && !h.includes('og:') && !canon(h), p.slice(0, 40) + ': noindex, কোনো শেয়ার-ট্যাগ নেই');
    }

    setSetting('google_site_verification', 'TestCode_123-abcdef');
    setSetting('store_share_image', 'uploads/default.jpg');
    h = (await get('/')).text;
    check(meta(h, 'google-site-verification') === 'TestCode_123-abcdef', 'হোমে Google verification meta');
    check((meta(h, 'og:image') || '').endsWith('/uploads/default.jpg'), 'হোমের og:image-এ শেয়ার ছবি');
    check(!(await get('/cart.php')).text.includes('google-site-verification'), 'ব্যক্তিগত পেজে verification meta নেই');
    setSetting('google_site_verification', '"><script>x</script>');
    check(!(await get('/')).text.includes('google-site-verification'), 'অবৈধ কোড দেখায় না');
    setSetting('google_site_verification', '');
    check(!(await get('/')).text.includes('google-site-verification'), 'ফাঁকা কোডে meta নেই');

    const s = await get('/sitemap.xml');
    check(s.status === 200 && s.type.includes('xml') && s.text.includes(`product_details.php?id=${id}</loc>`) && !s.text.includes(`product_details.php?id=${hid}</loc>`), 'sitemap-এ সক্রিয় পণ্য আছে, বন্ধ পণ্য নেই');
    check(!/admin|account|cart|checkout|order/.test(s.text), 'sitemap-এ ব্যক্তিগত পেজ নেই');
    const r = await get('/robots.txt');
    check(r.status === 200 && r.text.includes('Disallow: /admin/') && r.text.includes(`Sitemap: ${BASE}/sitemap.xml`), 'robots.txt');
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { cleanup(); }
  check(sql('SELECT COUNT(*) FROM products') === views, 'টেস্ট শেষে পণ্যের সংখ্যা আগের মতো');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

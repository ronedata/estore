/**
 * tools/verify_thumbs.js — পণ্যের ছোট (WebP) ছবি: বানানো, তালিকায় দেখানো, ফলব্যাক, মোছা, অ্যাডমিন পেজের সুরক্ষা
 * node tools/run_suite.js verify_thumbs.js http://estore.test
 * শুধু নিজের "[T] TH" পণ্য ও "thtest_" ফাইল নিয়ে কাজ করে।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_TH || 9541);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const PHP = process.env.PHP_BIN || 'php';
const ROOT = path.join(__dirname, '..');
const PDIR = path.join(ROOT, 'uploads', 'products_image');
const TDIR = path.join(ROOT, 'uploads', 'thumbs');
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const CSRF = 'a'.repeat(32);
const sids = [];
const session = (role) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${role.length}:"${role}";admin_permissions|a:2:{i:0;s:8:"settings";i:1;s:15:"manage_products";}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  sids.push(sid);
  return 'PHPSESSID=' + sid;
};
const req = async (p, cookie = '', data) => {
  const o = { redirect: 'manual', headers: cookie ? { Cookie: cookie } : {} };
  if (data) { o.method = 'POST'; o.headers['Content-Type'] = 'application/x-www-form-urlencoded'; o.body = new URLSearchParams(data).toString(); }
  const r = await fetch(BASE + p, o);
  return { status: r.status, type: r.headers.get('content-type') || '', loc: r.headers.get('location') || '', text: await r.text() };
};
const mkJpg = (file, w, h) => execFileSync(PHP, ['-r', `$i=imagecreatetruecolor(${w},${h});imagefilledrectangle($i,0,0,${w},${h},imagecolorallocate($i,30,90,200));imagefilledrectangle($i,${w / 4},${h / 4},${w * 3 / 4},${h * 3 / 4},imagecolorallocate($i,220,40,40));imagejpeg($i,'${file.replace(/\\/g, '/')}',92);`]);
const dims = (f) => execFileSync(PHP, ['-r', `$i=getimagesize('${f.replace(/\\/g, '/')}');echo $i[0],'x',$i[1],' ',$i['mime'];`], { encoding: 'utf8' });

function cleanup() {
  try {
    const ids = sql("SELECT id FROM products WHERE name LIKE '[T] TH%'").split('\n').filter(Boolean);
    if (ids.length) { sql(`DELETE FROM product_images WHERE product_id IN (${ids.join(',')})`); sql(`DELETE FROM stock_movements WHERE product_id IN (${ids.join(',')})`); sql(`DELETE FROM products WHERE id IN (${ids.join(',')})`); }
  } catch (e) { console.log('cleanup: ' + e.message); }
  for (const d of [PDIR, TDIR]) if (fs.existsSync(d)) for (const f of fs.readdirSync(d)) if (f.startsWith('thtest_')) try { fs.unlinkSync(path.join(d, f)); } catch {}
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
  const count = () => ['products', 'product_images'].map((t) => sql('SELECT COUNT(*) FROM ' + t)).join('/');
  let before = '';
  try {
    await fetch(BASE + '/shop.php');
    before = count();
    const A = 'thtest_a.jpg', B = 'thtest_b.png';
    mkJpg(path.join(PDIR, A), 1000, 800);
    execFileSync(PHP, ['-r', `$i=imagecreatetruecolor(300,300);imagepng($i,'${path.join(PDIR, B).replace(/\\/g, '/')}');`]);
    sql("INSERT INTO products (name, price, stock, active, cost_price) VALUES ('[T] TH Toy', 500, 20, 1, 200), ('[T] TH Plain', 300, 5, 1, 100)");
    const P1 = sql("SELECT id FROM products WHERE name='[T] TH Toy'"), P2 = sql("SELECT id FROM products WHERE name='[T] TH Plain'");
    sql(`UPDATE products SET image='/uploads/products_image/${A}' WHERE id=${P1}`);
    sql(`UPDATE products SET image='/uploads/products_image/${B}' WHERE id=${P2}`);
    sql(`INSERT INTO product_images (product_id, image, sort_order) VALUES (${P1}, '/uploads/products_image/${A}', 0), (${P2}, '/uploads/products_image/${B}', 0)`);

    console.log('\n=== ছোট কপি নেই: আসল ছবিই দেখায় ===');
    let shop = (await req('/shop.php?q=' + encodeURIComponent('[T] TH'))).text;
    check(shop.includes('/uploads/products_image/' + A) && !shop.includes('/uploads/thumbs/'), 'ছোট কপি না থাকলে কার্ডে আসল ছবি');

    console.log('\n=== অ্যাডমিন পেজের সুরক্ষা ===');
    const sup = session('Super Admin'), staff = session('Staff');
    check((await req('/admin/thumbs.php')).status === 302, 'লগইন ছাড়া রিডাইরেক্ট');
    check((await req('/admin/thumbs.php', staff)).status === 403, 'Super Admin ছাড়া 403');
    check((await req('/admin/thumbs.php', staff, { csrf: CSRF })).status === 403, 'Super Admin ছাড়া POST 403');
    check((await req('/admin/thumbs.php', sup, { x: '1' })).status === 403, 'CSRF ছাড়া POST 403');
    let page = (await req('/admin/thumbs.php', sup)).text;
    check(page.includes('id="thStats"') && page.includes('id="thBuild"') && /Image Thumbs/.test(page), 'Super Admin পেজ ও বাটন দেখে');
    check(!fs.existsSync(path.join(TDIR, A + '.webp')), 'পেজ দেখলেই ফাইল বানায় না');

    console.log('\n=== বানানো ===');
    const post = await req('/admin/thumbs.php', sup, { csrf: CSRF });
    check(post.status === 302, 'Build POST রিডাইরেক্ট');
    const ta = path.join(TDIR, A + '.webp'), tb = path.join(TDIR, B + '.webp');
    check(fs.existsSync(ta) && fs.existsSync(tb), 'jpg ও png দুটোরই ছোট WebP কপি বানিয়েছে');
    check(dims(ta) === '400x400 image/webp', 'ছোট কপি 400×400 WebP: ' + dims(ta));
    check(fs.statSync(ta).size < fs.statSync(path.join(PDIR, A)).size, 'ছোট কপি আসলের চেয়ে হালকা');
    check(dims(path.join(PDIR, A)) === '1000x800 image/jpeg', 'আসল ছবি অপরিবর্তিত');
    page = (await req('/admin/thumbs.php', sup)).text;
    check(/id="thFlash"/.test(page) && /ছোট ছবি বানানো হয়েছে/.test(page), 'ফলাফলের বার্তা');

    console.log('\n=== সাইটে দেখানো ===');
    shop = (await req('/shop.php?q=' + encodeURIComponent('[T] TH'))).text;
    check(shop.includes('/uploads/thumbs/' + A + '.webp') && shop.includes('/uploads/thumbs/' + B + '.webp'), 'শপের কার্ডে ছোট ছবি');
    const tr = await fetch(BASE + '/uploads/thumbs/' + A + '.webp');
    check(tr.status === 200 && (tr.headers.get('content-type') || '').includes('image/webp'), 'ছোট ছবির URL খোলে (image/webp)');
    const sug = JSON.parse((await req('/search_suggest.php?q=' + encodeURIComponent('[T] TH Toy'))).text);
    check(sug.length >= 1 && sug[0].image.includes('/uploads/thumbs/'), 'সার্চ সাজেশনে ছোট ছবি');
    const pd = (await req('/product_details.php?id=' + P1)).text;
    check(pd.includes('/uploads/products_image/' + A) && !pd.includes('/uploads/thumbs/' + A), 'পণ্যের পেজের মূল ছবি আসলটাই');
    fs.unlinkSync(tb);
    shop = (await req('/shop.php?q=' + encodeURIComponent('[T] TH'))).text;
    check(shop.includes('/uploads/products_image/' + B) && shop.includes('/uploads/thumbs/' + A + '.webp'), 'একটি ছোট কপি মুছলে শুধু সেটির জন্য আসল ছবিতে ফেরে');
    const again = await req('/admin/thumbs.php', sup, { csrf: CSRF });
    check(fs.existsSync(tb), 'আবার Build চাপলে বাকিটা বানায়');

    console.log('\n=== মোছা ও Unused Files ===');
    const old = new Date(Date.now() - 3 * 86400000);
    fs.utimesSync(ta, old, old); fs.utimesSync(path.join(PDIR, 'thtest_b.png'), old, old);
    const un = (await req('/admin/unused_files.php?scan=1', sup)).text;
    check(!un.includes('thtest_a.jpg.webp') && !un.includes('thumbs/'), 'পুরোনো (২৪ ঘণ্টার বেশি) thumbs/ ফাইল Unused Files তালিকায় আসে না');
    const del = await req('/admin/product_delete.php', sup, { csrf: CSRF, id: P1 });
    check(!fs.existsSync(path.join(PDIR, A)) && !fs.existsSync(ta), 'পণ্য মুছলে আসল ও ছোট ছবি দুটোই যায়');
    check(fs.existsSync(path.join(PDIR, B)) && fs.existsSync(tb), 'অন্য পণ্যের ছবি অক্ষত');

    console.log('\n=== headless Chrome ===');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'th_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    await call('Emulation.setDeviceMetricsOverride', { width: 1326, height: 900, deviceScaleFactor: 1, mobile: false });
    await call('Page.navigate', { url: BASE + '/shop.php?q=' + encodeURIComponent('[T] TH') }); await sleep(2800);
    check(await ev("[...document.querySelectorAll('img')].some(i => i.src.includes('/uploads/thumbs/thtest_b.png.webp') && i.complete && i.naturalWidth === 300 || i.src.includes('/uploads/thumbs/thtest_b.png.webp') && i.naturalWidth === 400)"), 'ব্রাউজারে ছোট ছবি লোড হয়ে দেখা যায়');
    const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, 'thumbs_shop.png'), Buffer.from(s.data, 'base64'));
    await call('Network.setCookie', { name: 'PHPSESSID', value: sup.split('=')[1], domain: new URL(BASE).hostname, path: '/' });
    await call('Page.navigate', { url: BASE + '/admin/thumbs.php' }); await sleep(2500);
    check(await ev("document.documentElement.scrollWidth <= 1327 && !!document.getElementById('thStats')"), 'অ্যাডমিন পেজ স্ক্রিনের ভেতরে');
    const s2 = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, 'thumbs_admin.png'), Buffer.from(s2.data, 'base64'));
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally {
    try { chrome && chrome.kill(); } catch {}
    cleanup();
  }
  check(count() === before, 'টেস্ট শেষে ডাটা আগের অবস্থায়');
  check(!fs.existsSync(TDIR) || fs.readdirSync(TDIR).filter((f) => f.startsWith('thtest_')).length === 0, 'টেস্টের ছোট ছবি মুছে গেছে');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

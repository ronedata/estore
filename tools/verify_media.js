/**
 * tools/verify_media.js — Media Manager: Overview, Folders, ফিল্টার, পাতা, সুরক্ষা, মেনু
 * node tools/run_suite.js verify_media.js http://estore.test
 * শুধু নিজের "mmtest_dir/" ফোল্ডারের ফাইল বানায় ও মোছে।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_MM || 9551);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const PHP = process.env.PHP_BIN || 'php';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const ROOT = path.join(__dirname, '..');
const UP = path.join(ROOT, 'uploads');
const DIR = path.join(UP, 'mmtest_dir');
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const CSRF = 'a'.repeat(32);
const sids = [];
const session = (role) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${role.length}:"${role}";admin_permissions|a:1:{i:0;s:8:"settings";}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  sids.push(sid);
  return 'PHPSESSID=' + sid;
};
const req = async (p, cookie = '') => {
  const r = await fetch(BASE + p, { redirect: 'manual', headers: cookie ? { Cookie: cookie } : {} });
  return { status: r.status, loc: r.headers.get('location') || '', text: await r.text() };
};
const cleanup = () => {
  try {
    const ids = sql("SELECT id FROM products WHERE name LIKE '[T] MM%'").split('\n').filter(Boolean);
    if (ids.length) { for (const t of ['product_images', 'product_videos']) sql(`DELETE FROM ${t} WHERE product_id IN (${ids.join(',')})`); sql(`DELETE FROM products WHERE id IN (${ids.join(',')})`); }
  } catch (e) { console.log('cleanup: ' + e.message); }
  for (const f of [path.join(UP, 'products_image', 'mmtest_cmp.jpg'), path.join(UP, 'products_image', 'mmtest_cmp2.png'), path.join(UP, 'thumbs', 'mmtest_cmp.jpg.webp'), path.join(UP, 'thumbs', 'mmtest_cmp2.png.webp')]) try { fs.unlinkSync(f); } catch {}
  try { fs.rmSync(DIR, { recursive: true, force: true }); } catch {}
  for (const s of sids) try { fs.unlinkSync(`C:/laragon/tmp/sess_${s}`); } catch {}
};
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
  try {
    fs.mkdirSync(DIR, { recursive: true });
    const gif = Buffer.from('R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==', 'base64');
    for (let i = 1; i <= 55; i++) fs.writeFileSync(path.join(DIR, `mmtest_${String(i).padStart(2, '0')}.gif`), gif);
    fs.writeFileSync(path.join(DIR, 'mmtest_clip.mp4'), Buffer.alloc(5000));
    fs.writeFileSync(path.join(DIR, 'mmtest_big.gif'), Buffer.concat([gif, Buffer.alloc(200000)]));
    const old = new Date(Date.now() - 400 * 86400000); fs.utimesSync(path.join(DIR, 'mmtest_01.gif'), old, old);

    const sup = session('Super Admin'), staff = session('Staff');
    console.log('\n=== সুরক্ষা ===');
    check((await req('/admin/media.php')).status === 302, 'লগইন ছাড়া রিডাইরেক্ট');
    check((await req('/admin/media.php', staff)).status === 403, 'Super Admin ছাড়া 403');

    console.log('\n=== Overview ===');
    let o = (await req('/admin/media.php', sup)).text;
    check(/id="mmTabs"/.test(o) && ['Overview', 'Folders', 'Unused Files', 'Image Thumbs'].every((t) => o.includes(t)), 'চারটি ট্যাব');
    check(/id="mmStats"/.test(o) && /মোট ফাইল/.test(o) && /মোট সাইজ/.test(o), 'মোট ফাইল ও সাইজ');
    check(/id="mmByFolder"/.test(o) && o.includes('mmtest_dir') && /57 ফাইল/.test(o), 'ফোল্ডার অনুযায়ী তালিকায় নিজের ফোল্ডার, ৫৭ ফাইল');
    check(/id="mmBig"[^]*mmtest_dir\/mmtest_big\.gif/.test(o), 'সবচেয়ে বড় ফাইলের তালিকায় বড় ফাইলটি');
    check(/id="mmLinks"/.test(o) && /ছোট কপি আছে/.test(o), 'Unused Files ও Image Thumbs-এর সারাংশ');
    check(!/id="navMedia"|>Unused Files<\/span>\s*<\/a>\s*<\/li>/.test('') && (o.match(/Media Manager/g) || []).length >= 2, 'মেনুতে "Media Manager"');
    check(!/href="unused_files\.php"[^>]*>\s*<i[^>]*><\/i>\s*<span>Unused Files/.test(o) && !/href="thumbs\.php"[^>]*>\s*<i[^>]*><\/i>\s*<span>Image Thumbs/.test(o), 'সাইডবারে আলাদা Unused Files/Image Thumbs মেনু নেই');

    console.log('\n=== Folders ===');
    let f = (await req('/admin/media.php?tab=folders&dir=mmtest_dir', sup)).text;
    check(/id="mmCount">57টি ফাইল · mmtest_dir · পাতা 1\/2/.test(f), 'ফোল্ডার বেছে ৫৭ ফাইল, ২ পাতা');
    check((f.match(/class="mm-card"/g) || []).length === 48, 'প্রথম পাতায় ৪৮টি');
    f = (await req('/admin/media.php?tab=folders&dir=mmtest_dir&page=2', sup)).text;
    check((f.match(/class="mm-card"/g) || []).length === 9 && /পাতা 2\/2/.test(f), 'দ্বিতীয় পাতায় বাকি ৯টি');
    f = (await req('/admin/media.php?tab=folders&dir=mmtest_dir&type=video', sup)).text;
    check((f.match(/class="mm-card"/g) || []).length === 1 && f.includes('mmtest_clip.mp4') && f.includes('fa-film'), 'শুধু ভিডিও ফিল্টার');
    f = (await req('/admin/media.php?tab=folders&dir=mmtest_dir&type=image&q=mmtest_0', sup)).text;
    check(/9টি ফাইল/.test(f), 'নামে খোঁজা (mmtest_0 → ০১–০৯ = ৯টি)');
    f = (await req('/admin/media.php?tab=folders&dir=mmtest_dir&sort=size', sup)).text;
    check(f.indexOf('mmtest_big.gif') < f.indexOf('mmtest_clip.mp4') && f.indexOf('mmtest_big.gif') < f.indexOf('mmtest_02.gif'), 'সাইজ অনুযায়ী বড় আগে');
    f = (await req('/admin/media.php?tab=folders&dir=mmtest_dir&sort=old', sup)).text;
    check(f.indexOf('mmtest_01.gif') < f.indexOf('mmtest_02.gif') && f.indexOf('mmtest_01.gif') > 0, 'পুরোনো আগে (১ নম্বর ফাইলের তারিখ ৪০০ দিন আগে)');
    f = (await req('/admin/media.php?tab=folders&dir=' + encodeURIComponent('../includes') + '&type=zzz&sort=zzz&page=-5', sup)).text;
    check(/class="mm-card"/.test(f) && !/includes\//.test(f.replace(/href="[^"]*"/g, '')) && /পাতা 1\//.test(f), 'অবৈধ dir/type/sort/page নিরাপদে সব ফোল্ডারে ফেরে');
    f = (await req('/admin/media.php?tab=folders&q=' + encodeURIComponent('"><script>alert(1)</script>'), sup)).text;
    check(!f.includes('<script>alert(1)') && f.includes('&lt;script&gt;'), 'খোঁজার লেখা escape হয়');
    for (const p of ['/admin/thumbs.php', '/admin/unused_files.php']) {
      const r = (await req(p, sup)).text;
      check(/id="mmTabs"/.test(r) && /nav-link py-1 px-3 active/.test(r), p + ' এ Media Manager-এর ট্যাব');
    }

    console.log('\n=== By Product ===');
    const cnt0 = sql('SELECT COUNT(*) FROM products') + '/' + sql('SELECT COUNT(*) FROM product_images') + '/' + sql('SELECT COUNT(*) FROM product_videos');
    sql("INSERT INTO products (name, price, stock, active, cost_price, image) VALUES ('[T] MM Toy <b>x</b>', 100, 5, 1, 50, '/uploads/mmtest_dir/mmtest_02.gif'), ('[T] MM Empty', 100, 5, 1, 50, '')");
    const P1 = sql("SELECT id FROM products WHERE name LIKE '[T] MM Toy%'"), P2 = sql("SELECT id FROM products WHERE name='[T] MM Empty'");
    sql(`INSERT INTO product_images (product_id, image, sort_order) VALUES (${P1}, '/uploads/mmtest_dir/mmtest_02.gif', 0), (${P1}, '/uploads/mmtest_dir/mmtest_gone.gif', 1)`);
    sql(`INSERT INTO product_videos (product_id, type, url, sort_order) VALUES (${P1}, 'file', '/uploads/mmtest_dir/mmtest_clip.mp4', 0), (${P1}, 'youtube', 'https://www.youtube.com/watch?v=abc', 1)`);
    let pr = (await req('/admin/media.php?tab=products&q=' + encodeURIComponent('[T] MM'), sup)).text;
    check(/id="mmPFilters"/.test(pr) && /id="mmPCount">2টি পণ্য/.test(pr), 'By Product ট্যাবে নাম দিয়ে খুঁজে ২টি পণ্য');
    check(pr.includes('&lt;b&gt;x&lt;/b&gt;') && !pr.includes('<b>x</b>'), 'পণ্যের নাম escape হয়');
    check(/ফাইল নেই 1টি/.test(pr) && /ছবি নেই/.test(pr), 'ভাঙা ছবির ও ছবিহীন পণ্য চিহ্নিত');
    check(/id="mmPCount">1টি পণ্য/.test((await req('/admin/media.php?tab=products&f=noimg&q=' + encodeURIComponent('[T] MM'), sup)).text), '"ছবি নেই" ফিল্টার');
    check(/id="mmPCount">1টি পণ্য/.test((await req('/admin/media.php?tab=products&f=missing&q=' + encodeURIComponent('[T] MM'), sup)).text), '"ফাইল নেই" ফিল্টার');
    check(/id="mmPCount">1টি পণ্য/.test((await req('/admin/media.php?tab=products&f=video&q=' + encodeURIComponent('[T] MM'), sup)).text), '"ভিডিও আছে" ফিল্টার');
    check(/id="mmPCount">1টি পণ্য/.test((await req('/admin/media.php?tab=products&q=' + P2, sup)).text), 'ID দিয়ে খোঁজা');
    check(/id="mmPCount">0টি পণ্য/.test((await req('/admin/media.php?tab=products&f=zzz&q=' + encodeURIComponent('"><script>alert(1)</script>'), sup)).text) && !(await req('/admin/media.php?tab=products&q=' + encodeURIComponent('"><script>alert(1)</script>'), sup)).text.includes('<script>alert(1)'), 'অবৈধ ফিল্টার নিরাপদ, খোঁজার লেখা escape');
    let pd = (await req('/admin/media.php?tab=products&pid=' + P1, sup)).text;
    check(/id="mmProduct"/.test(pd) && /id="mmImgTable"/.test(pd) && pd.includes('mmtest_dir/mmtest_02.gif'), 'পণ্যের বিস্তারিতে ছবির তালিকা');
    check(/table-danger/.test(pd) && pd.includes('mmtest_gone.gif') && /ফাইল নেই/.test(pd), 'বিস্তারিতে ভাঙা ছবি লাল');
    check(/1×1/.test(pd) && /প্রধান/.test(pd) && /গ্যালারি/.test(pd), 'মাপ (px) ও প্রধান/গ্যালারি ভূমিকা');
    check(pd.includes('mmtest_dir/mmtest_clip.mp4') && pd.includes('YouTube:'), 'ভিডিও (ফাইল ও YouTube)');
    check(/id="mmPList"/.test((await req('/admin/media.php?tab=products&pid=99999999', sup)).text), 'অজানা পণ্য-ID হলে তালিকায় ফেরে');
    const fu = (await req('/admin/media.php?tab=folders&dir=mmtest_dir&q=mmtest_02', sup)).text;
    check(/class="mm-use"[^>]*>প্রধান ছবি: \[T\] MM Toy/.test(fu) && /গ্যালারি: \[T\] MM Toy/.test(fu), 'Folders-এ ফাইলে "কোথায় ব্যবহার হচ্ছে" চিহ্ন');
    check(/mmtest_02\.gif/.test((await req('/admin/media.php?tab=folders&dir=mmtest_dir&use=used', sup)).text) && !/mmtest_03\.gif/.test((await req('/admin/media.php?tab=folders&dir=mmtest_dir&use=used', sup)).text), '"ডাটাবেসে ব্যবহৃত" ফিল্টার');
    check(/mmtest_03\.gif/.test((await req('/admin/media.php?tab=folders&dir=mmtest_dir&use=none', sup)).text) && !/mmtest_02\.gif/.test((await req('/admin/media.php?tab=folders&dir=mmtest_dir&use=none', sup)).text), '"ডাটাবেসে নেই" ফিল্টার');
    check(!/media\.php\?tab=products[^"]*pid=/.test((await req('/admin/media.php', staff)).text), 'Staff-এ কিছুই দেখায় না');

    console.log('\n=== Compare ===');
    const gd = (f, w, h, fmt) => execFileSync(PHP, ['-r', `$i=imagecreatetruecolor(${w},${h});for($x=0;$x<${w};$x+=20)imagefilledrectangle($i,$x,0,$x+9,${h},imagecolorallocate($i,($x*3)%255,90,200));image${fmt}($i,'${f.replace(/\\/g, '/')}');`]);
    gd(path.join(UP, 'products_image', 'mmtest_cmp.jpg'), 1000, 800, 'jpeg');
    gd(path.join(UP, 'products_image', 'mmtest_cmp2.png'), 600, 600, 'png');
    sql(`INSERT INTO product_images (product_id, image, sort_order) VALUES (${P1}, '/uploads/products_image/mmtest_cmp.jpg', 5), (${P1}, '/uploads/products_image/mmtest_cmp2.png', 6)`);
    execFileSync(PHP, ['-r', `require '${ROOT.replace(/\\/g, '/')}/includes/config.php'; require '${ROOT.replace(/\\/g, '/')}/includes/image_processor.php'; estore_make_thumb(PRODUCT_UPLOAD_DIR . '/mmtest_cmp.jpg');`]);
    let cp = (await req('/admin/media.php?tab=compare', sup)).text;
    check(/id="mmCmpStats"/.test(cp) && /id="mmCmpList"/.test(cp) && /মোট বাঁচছে/.test(cp), 'Compare ট্যাবে সারাংশ ও তালিকা');
    cp = (await req('/admin/media.php?tab=compare&sort=name', sup)).text;
    const iA = cp.indexOf('mmtest_cmp.jpg'), iB = cp.indexOf('mmtest_cmp2.png');
    check(iA > 0 && iB > iA, 'দুটি নতুন ছবিই তালিকায় (নাম অনুযায়ী)');
    const secA = cp.slice(iA, iB), secB = cp.slice(iB, iB + 2500);
    check(/আসল<\/b> · 1000×800 px/.test(secA) && /ছোট<\/b> · 400×400 px/.test(secA), 'আসল 1000×800 বনাম ছোট 400×400 px');
    check(/badge text-bg-success">−\d+%/.test(secA), 'কত % কমেছে ব্যাজ');
    check(/\/uploads\/thumbs\/mmtest_cmp\.jpg\.webp/.test(secA) && /products_image\/mmtest_cmp\.jpg/.test(secA), 'দুই পাশে আসল ও ছোট ছবির লিংক');
    check(/আসল<\/b> · 600×600 px/.test(secB) && /ছোট কপি নেই/.test(secB), 'ছোট কপি না থাকা ছবিতে "ছোট কপি নেই"');
    cp = (await req('/admin/media.php?tab=compare&s=without', sup)).text;
    check(cp.includes('mmtest_cmp2.png') && !cp.includes('mmtest_cmp.jpg'), '"ছোট কপি নেই" ফিল্টার');
    cp = (await req('/admin/media.php?tab=compare&s=with', sup)).text;
    check(cp.includes('mmtest_cmp.jpg') && !cp.includes('mmtest_cmp2.png'), '"ছোট কপি আছে" ফিল্টার');
    cp = (await req('/admin/media.php?tab=compare&s=zzz&sort=zzz&page=-9', sup)).text;
    check(/id="mmCmpCount"/.test(cp) && /পাতা 1\//.test(cp), 'অবৈধ ফিল্টার/সাজানো/পাতা নিরাপদ');
    check(!/id="mmCmpList"/.test((await req('/admin/media.php?tab=compare', staff)).text), 'Staff-এ Compare দেখায় না');
    check(['Overview', 'Folders', 'By Product', 'Compare', 'Unused Files', 'Image Thumbs'].every((t) => cp.includes(t)), 'ছয়টি ট্যাব');

    console.log('\n=== headless Chrome ===');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'mm_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    await call('Network.setCookie', { name: 'PHPSESSID', value: sup.split('=')[1], domain: new URL(BASE).hostname, path: '/' });
    for (const w of [1326, 390]) {
      await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 });
      for (const [url, sel, name] of [['/admin/media.php', '#mmByFolder', 'overview'], ['/admin/media.php?tab=folders&dir=mmtest_dir', '#mmGrid', 'folders'], ['/admin/media.php?tab=products', '#mmPList', 'products'], ['/admin/media.php?tab=products&pid=' + P1, '#mmImgTable', 'product'], ['/admin/media.php?tab=compare&sort=name', '#mmCmpList', 'compare']]) {
        await call('Page.navigate', { url: BASE + url }); await sleep(2500);
        check(await ev(`document.documentElement.scrollWidth <= ${w + 1} && !!document.querySelector('${sel}')`), `${name} ${w}px: স্ক্রিনের ভেতরে`);
        const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, `media_${name}_${w}.png`), Buffer.from(s.data, 'base64'));
      }
    }
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  check(!fs.existsSync(DIR), 'টেস্টের ফোল্ডার মুছে গেছে');
  check(sql("SELECT COUNT(*) FROM products WHERE name LIKE '[T] MM%'") === '0', 'টেস্টের পণ্য মুছে গেছে');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

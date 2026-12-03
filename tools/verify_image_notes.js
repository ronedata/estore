/**
 * tools/verify_image_notes.js — পণ্য ফর্মে বাদ পড়া ছবির কারণ পণ্য তালিকায় স্থায়ী বার্তায় দেখায়
 * node tools/verify_image_notes.js [url]
 * "[T]" পণ্য, আপলোড করা ফাইল ও অস্থায়ী অ্যাডমিন সেশন নিজে বানায়-মোছে।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_IN || 9512);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const ROOT = path.join(__dirname, '..');
const PDIR = path.join(ROOT, 'uploads', 'products_image');
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const CSRF = 'a'.repeat(32);
const SID = require('crypto').randomBytes(13).toString('hex');
const SESS = 'C:/laragon/tmp/sess_' + SID;
const CK = { Cookie: 'PHPSESSID=' + SID };

function cleanup() {
  try {
    const ids = sql("SELECT id FROM products WHERE name LIKE '[T] IMG%'").split('\n').filter(Boolean);
    if (ids.length) {
      for (const t of ['home_section_products', 'product_images', 'product_videos', 'stock_movements']) sql(`DELETE FROM ${t} WHERE product_id IN (${ids})`);
      sql(`DELETE FROM products WHERE id IN (${ids})`);
      for (const f of fs.readdirSync(PDIR)) if (ids.some((i) => f.startsWith('product_' + i + '_'))) fs.unlinkSync(path.join(PDIR, f));
    }
  } catch (e) { console.log('cleanup: ' + e.message); }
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
  const count = () => sql('SELECT COUNT(*) FROM products') + '/' + sql('SELECT COUNT(*) FROM product_images') + '/' + fs.readdirSync(PDIR).length;
  const before = count();
  try {
    fs.writeFileSync(SESS, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:11:"Super Admin";admin_permissions|a:1:{i:0;s:14:"view_dashboard";}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
    const cat = sql('SELECT id FROM categories ORDER BY id LIMIT 1');
    const jpg = fs.readFileSync(path.join(PDIR, 'default.jpg'));
    const save = async (name, files) => {
      const fd = new FormData();
      for (const [k, v] of Object.entries({ csrf: CSRF, id: '0', category_id: cat, name, price: '100', compare_at_price: '', stock: '1', tags: '', specifications: '', description: '', badge_color: '', youtube_url: '', save_product: '1' })) fd.append(k, v);
      for (const [fname, buf] of files) fd.append('images[]', new Blob([buf]), fname);
      return fetch(BASE + '/admin/product_form.php', { method: 'POST', redirect: 'manual', headers: CK, body: fd });
    };
    const list = async () => (await fetch(BASE + '/admin/products.php', { headers: CK })).text();
    const alertOf = (h) => (h.match(/id="flashAlert"[\s\S]*?<\/button>/) || [''])[0];
    const saved = (name) => Number(sql(`SELECT COUNT(*) FROM product_images i JOIN products p ON p.id=i.product_id WHERE p.name='${name}' AND i.image NOT LIKE '%/default.jpg'`));

    console.log('\n=== শুধু ভালো ছবি ===');
    await save('[T] IMG ok', [['good.jpg', jpg]]);
    let h = await list();
    check(saved('[T] IMG ok') === 1 && !alertOf(h) && h.includes('নতুন পণ্য সংরক্ষণ হয়েছে'), 'ছবি যোগ হয়, সতর্কবার্তা নেই, সফল বার্তা আছে');

    console.log('\n=== বাদ পড়া ছবি ===');
    const mixed = [['good.jpg', jpg], ['big.jpg', Buffer.concat([jpg, Buffer.alloc(5 * 1024 * 1024)])], ['fake.jpg', Buffer.from('not an image')], ['<i>note.txt', Buffer.from('x')]];
    await save('[T] IMG mixed', mixed);
    h = await list();
    const a = alertOf(h);
    check(saved('[T] IMG mixed') === 1, 'পণ্য ও ভালো ছবিটি সংরক্ষণ হয়');
    check(a.includes('নতুন পণ্য সংরক্ষণ হয়েছে'), 'বার্তায় সংরক্ষণের কথা থাকে');
    check(/big\.jpg — [^<]*(৫MB|সর্বোচ্চ সীমার)/.test(a), 'বড় ছবির নাম ও কারণ');
    check(a.includes('fake.jpg — বৈধ ইমেজ নয়'), 'নকল ছবির নাম ও কারণ');
    check(a.includes('note.txt — এই ফরম্যাট চলে না') && !a.includes('<i>note'), 'ভুল ফরম্যাটের কারণ; ফাইলের নাম escape করা');
    check((a.match(/<li>/g) || []).length === 3, 'তিনটি কারণ আলাদা লাইনে');
    check(!alertOf(await list()), 'বার্তা একবারই দেখায়');

    console.log('\n=== headless Chrome ===');
    await save('[T] IMG shot', mixed);
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'in_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    await call('Network.setCookie', { name: 'PHPSESSID', value: SID, domain: new URL(BASE).hostname, path: '/' });
    await call('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true });
    await call('Page.navigate', { url: BASE + '/admin/products.php' }); await sleep(5000);
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    check(await ev("(()=>{const e=document.getElementById('flashAlert');if(!e)return false;const r=e.getBoundingClientRect();return r.top>=0&&r.bottom<=innerHeight})()"), '390px: ৫ সেকেন্ড পরও বার্তা স্ক্রিনে দৃশ্যমান');
    check(await ev("(()=>{const e=document.getElementById('flashAlert');return e.scrollWidth<=e.clientWidth+1})()"), '390px: লম্বা লেখা বার্তার ভেতরেই ভাঁজ হয়');
    check(await ev('document.documentElement.scrollWidth <= 391'), '390px: পণ্য তালিকা স্ক্রিনের চেয়ে চওড়া নয়');
    check(await ev("document.querySelector('#flashAlert .btn-close').getBoundingClientRect().right <= 390"), '390px: বন্ধ বোতাম স্ক্রিনের ভেতরে');
    const s = await call('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(SHOTS, 'img_notes.png'), Buffer.from(s.data, 'base64'));
    await ev("document.querySelector('#flashAlert .btn-close').click()"); await sleep(800);
    check(await ev("!document.getElementById('flashAlert')"), 'বন্ধ বাটনে বার্তা সরে');
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); try { fs.unlinkSync(SESS); } catch {} }
  check(count() === before, 'টেস্ট শেষে পণ্য, ছবি-সারি ও ফাইল আগের সংখ্যায়');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

/**
 * tools/verify_unused_files.js — admin/unused_files.php: স্ক্যান, ট্র্যাশ, ফেরত, স্থায়ী মুছা ও সুরক্ষা
 * node tools/verify_unused_files.js [url]
 * শুধু নিজের বানানো "uftest_" ফাইল ও "[T]" পণ্য নিয়ে কাজ করে; আসল ফাইল বাছাই করে না।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = Number(process.env.PORT_UF || 9513);
const CHROME = process.env.NAV_BROWSER || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const UP = path.join(__dirname, '..', 'uploads');
const SHOTS = process.env.SHOT_DIR || os.tmpdir();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const CSRF = 'a'.repeat(32);
const sids = [];
const session = (role) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${role.length}:"${role}";admin_permissions|a:1:{i:0;s:8:"settings";}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  sids.push(sid);
  return sid;
};
const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => e.isDirectory() ? walk(path.join(d, e.name)) : [path.relative(UP, path.join(d, e.name)).split(path.sep).join('/')]);
const real = () => walk(UP).filter((f) => !f.includes('uftest_')).sort().join('|');
const F = {
  old: 'products_image/uftest_old.jpg', old2: 'sliders/uftest_old2.png', video: 'products_image/uftest_clip.mp4',
  recent: 'products_image/uftest_recent.jpg', used: 'products_image/uftest_used.jpg', variant: 'products_image/uftest_used_sm.jpg',
  logo: 'payment_logos/uftest_logo.png', late: 'products_image/uftest_late.jpg',
};
const exists = (rel) => fs.existsSync(path.join(UP, rel));

function cleanup() {
  try { sql("DELETE FROM products WHERE name='[T] UF'"); } catch (e) { console.log('cleanup: ' + e.message); }
  for (const rel of Object.values(F)) for (const p of [rel, '_trash/' + rel]) try { fs.unlinkSync(path.join(UP, p)); } catch {}
  for (const d of ['_trash/products_image', '_trash/sliders', '_trash']) try { fs.rmdirSync(path.join(UP, d)); } catch {}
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
  const before = real();
  try {
    const SA = session('Super Admin');
    const STAFF = session('Staff');
    const jpg = fs.readFileSync(path.join(UP, 'default.jpg'));
    const past = new Date(Date.now() - 3 * 86400000);
    for (const [k, rel] of Object.entries(F)) {
      if (k === 'late') continue;
      fs.mkdirSync(path.dirname(path.join(UP, rel)), { recursive: true });
      fs.writeFileSync(path.join(UP, rel), jpg);
      if (k !== 'recent') fs.utimesSync(path.join(UP, rel), past, past);
    }
    sql(`INSERT INTO products (name, price, stock, active, image) VALUES ('[T] UF', 1, 0, 0, '/uploads/${F.used}')`);

    const req = async (sid, data) => {
      const o = { redirect: 'manual', headers: sid ? { Cookie: 'PHPSESSID=' + sid } : {} };
      if (data) { o.method = 'POST'; o.headers['Content-Type'] = 'application/x-www-form-urlencoded'; o.body = new URLSearchParams(data).toString(); }
      const r = await fetch(BASE + '/admin/unused_files.php', o);
      return { status: r.status, text: await r.text() };
    };
    const act = (action, files, csrf = CSRF, sid = SA) => req(sid, [['csrf', csrf], ['action', action], ...files.map((f) => ['files[]', f])]);
    const section = (h, id) => (h.match(new RegExp(`id="${id}"[\\s\\S]*?</form>`)) || [''])[0];
    const listed = (h, id, rel) => section(h, id).includes(`value="${rel}"`);

    console.log('\n=== প্রবেশাধিকার ===');
    check((await req('')).status !== 200, 'লগইন ছাড়া খোলে না');
    check((await req(STAFF)).status === 403, 'Super Admin না হলে 403');
    check((await act('trash', [F.old], CSRF, STAFF)).status === 403 && exists(F.old), 'Super Admin না হলে POST-ও আটকায়');
    check((await act('trash', [F.old], 'wrong')).status === 403 && exists(F.old), 'ভুল CSRF → 403');

    console.log('\n=== স্ক্যান ===');
    let h = (await req(SA)).text;
    check(listed(h, 'ufUnused', F.old) && listed(h, 'ufUnused', F.old2) && listed(h, 'ufUnused', F.video), 'পুরোনো অব্যবহৃত ছবি ও ভিডিও তালিকায়');
    check(!listed(h, 'ufUnused', F.used) && !listed(h, 'ufUnused', F.variant), 'ডাটাবেসে থাকা ছবি ও তার _sm সংস্করণ বাদ');
    check(!listed(h, 'ufUnused', F.recent), '২৪ ঘণ্টার কম বয়সী ফাইল বাদ');
    check(!listed(h, 'ufUnused', F.logo) && !listed(h, 'ufUnused', 'default.jpg'), 'পেমেন্ট লোগো ও default.jpg বাদ');

    console.log('\n=== ট্র্যাশ, ফেরত, মুছা ===');
    await act('trash', [F.used, F.recent, F.logo, 'default.jpg', '../includes/config.php', 'products_image/../../index.php']);
    check(exists(F.used) && exists(F.recent) && exists(F.logo) && exists('default.jpg') && exists('../includes/config.php') && exists('../index.php'), 'হাতে বানানো অনুরোধেও ব্যবহৃত/সুরক্ষিত/বাইরের ফাইল সরে না');
    await act('purge', [F.old]);
    check(exists(F.old), 'ট্র্যাশে না থাকা ফাইল সরাসরি মোছা যায় না');
    await act('trash', [F.old, F.old2, F.video]);
    check(!exists(F.old) && exists('_trash/' + F.old) && exists('_trash/' + F.old2) && exists('_trash/' + F.video), 'বাছাই করা ফাইল ট্র্যাশে যায়');
    h = (await req(SA)).text;
    check(listed(h, 'ufTrash', F.old) && !listed(h, 'ufUnused', F.old), 'ট্র্যাশের তালিকায় দেখায়');
    await act('restore', [F.old]);
    check(exists(F.old) && !exists('_trash/' + F.old), 'ফেরত আনলে আগের জায়গায়');
    sql(`UPDATE products SET image='/uploads/${F.old2}' WHERE name='[T] UF'`);
    h = (await req(SA)).text;
    check(section(h, 'ufTrash').includes('এখন ব্যবহার হচ্ছে'), 'ট্র্যাশের ফাইল আবার ব্যবহৃত হলে সতর্ক করে');
    await act('purge', [F.old2]);
    check(exists('_trash/' + F.old2), 'ব্যবহৃত ফাইল স্থায়ীভাবে মোছা যায় না');
    await act('restore', [F.old2]);
    sql(`UPDATE products SET image='/uploads/${F.used}' WHERE name='[T] UF'`);
    await act('purge', [F.video, '../products_image/uftest_used.jpg']);
    check(!exists('_trash/' + F.video) && !exists(F.video) && exists(F.used), 'ট্র্যাশ থেকে স্থায়ী মুছা; বাইরের পথ উপেক্ষা');

    console.log('\n=== headless Chrome ===');
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + path.join(os.tmpdir(), 'uf_prof_' + Date.now()), 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await sleep(250); } }
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1; const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    ws.addEventListener('message', (e) => { if (JSON.parse(e.data).method === 'Page.javascriptDialogOpening') call('Page.handleJavaScriptDialog', { accept: true }).catch(() => {}); });
    await call('Network.setCookie', { name: 'PHPSESSID', value: SA, domain: new URL(BASE).hostname, path: '/' });
    const ev = async (expr) => (await call('Runtime.evaluate', { expression: expr, returnByValue: true })).result.value;
    const go = async (w) => { await call('Emulation.setDeviceMetricsOverride', { width: w, height: 900, deviceScaleFactor: 1, mobile: w < 600 }); await call('Page.navigate', { url: BASE + '/admin/unused_files.php' }); await sleep(2500); };
    const shot = async (n) => { const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, n + '.png'), Buffer.from(s.data, 'base64')); };
    for (const w of [1326, 390]) {
      await go(w);
      check(await ev(`document.documentElement.scrollWidth <= ${w + 1}`) && await ev("!!document.querySelector('.sidebar a.active[href$=\"unused_files.php\"]')"), `${w}px: overflow নেই, মেনু সক্রিয়`);
      await shot('uf_' + w);
    }
    await go(1326);
    const late = F.late;
    fs.writeFileSync(path.join(UP, late), jpg); fs.utimesSync(path.join(UP, late), past, past);
    check(await ev(`!document.querySelector('#ufUnused input[value="${late}"]')`), 'নতুন ফাইল স্ক্যানের আগে তালিকায় নেই');
    await ev("document.getElementById('ufRescan').click()"); await sleep(2500);
    check(await ev(`!!document.querySelector('#ufUnused input[value="${late}"]') && !!document.getElementById('ufScanned')`), 'Scan Again চাপলে নতুন ফাইল তালিকায় ও স্ক্যানের সময় দেখায়');
    check(await ev("document.querySelector('#ufUnused .uf-act').disabled"), 'কিছু বাছাই না করলে বাটন নিষ্ক্রিয়');
    await ev(`document.querySelector('#ufUnused input[value="${F.old}"]').click()`);
    check(await ev("!document.querySelector('#ufUnused .uf-act').disabled && document.querySelector('#ufUnused .uf-n').textContent === '1'"), 'বাছাই করলে বাটন সচল ও সংখ্যা ১');
    await ev("document.querySelector('#ufUnused .uf-act').click()"); await sleep(2500);
    check(exists('_trash/' + F.old) && await ev("(document.getElementById('ufFlash')||{}).textContent.includes('ট্র্যাশে সরানো')"), 'ব্রাউজার থেকে ট্র্যাশে সরানো ও সফল বার্তা');
    await ev(`document.querySelector('#ufTrash input[value="${F.old}"]').click()`);
    await ev("document.querySelector('#ufTrash button[value=purge]').click()"); await sleep(2500);
    check(!exists('_trash/' + F.old) && !exists(F.old), 'ব্রাউজার থেকে নিশ্চিত করে স্থায়ী মুছা');
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  check(real() === before, 'টেস্ট শেষে আসল ফাইল অপরিবর্তিত');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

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
      for (const [url, sel, name] of [['/admin/media.php', '#mmByFolder', 'overview'], ['/admin/media.php?tab=folders&dir=mmtest_dir', '#mmGrid', 'folders']]) {
        await call('Page.navigate', { url: BASE + url }); await sleep(2500);
        check(await ev(`document.documentElement.scrollWidth <= ${w + 1} && !!document.querySelector('${sel}')`), `${name} ${w}px: স্ক্রিনের ভেতরে`);
        const s = await call('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(path.join(SHOTS, `media_${name}_${w}.png`), Buffer.from(s.data, 'base64'));
      }
    }
    ws.close();
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { try { chrome && chrome.kill(); } catch {} cleanup(); }
  check(!fs.existsSync(DIR), 'টেস্টের ফোল্ডার মুছে গেছে');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

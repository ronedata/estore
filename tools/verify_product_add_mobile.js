/**
 * tools/verify_product_add_mobile.js — ৩৯০px মোবাইল ভিউপোর্টে সত্যিই পণ্য যোগ করে যাচাই
 * node tools/verify_product_add_mobile.js [url]
 *
 * যা পরীক্ষা করে:
 *  ১) ফর্ম লেআউট — overflow নেই, সব ফিল্ড viewport-এর ভেতরে, টেক্সট/সিলেক্ট পুরো প্রস্থ,
 *     Save বাটন, ছবি আপলোড ইনপুট ও মোবাইল ক্যামেরা ইনপুট (capture=environment) আছে
 *  ২) আসল সাবমিট (ছবি সহ) — নাম/মূল্য/স্টক/তুলনামূলক দাম/ক্রয়মূল্য/বিবরণ/ক্যাটেগরি/হোম-সেকশন
 *     ভরে Save চাপে; ডাটাবেসে সারি, ছবির সারি+ফাইল, ৭০০×৭০০ প্রসেস যাচাই
 *  ৩) নতুন পণ্য অ্যাডমিন তালিকায় দেখা যায়
 * `[T]` পণ্য ও তার ছবি শেষে নিজে মুছে ফেলে; ডাটা অপরিবর্তিত।
 */
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const ROOT = path.join(__dirname, '..');
const BASE = process.argv[2] || 'http://estore.test';
const PORT = 9587;
const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => execFileSync('mysql', ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();

let pass = 0, fail = 0;
function checkNarrow(layout) {
  const SKIP = ['checkbox', 'radio', 'submit', 'button', 'color', 'file', 'reset'];
  const textish = layout.fields.filter((f) => f.tag !== 'button' && !SKIP.includes(String(f.t).toLowerCase()));
  const narrow = textish.filter((f) => f.w < 150);
  narrow.length === 0
    ? ok('সব টেক্সট/সিলেক্ট ফিল্ড প্রায় পুরো প্রস্থ')
    : bad('সরু ফিল্ড: ' + narrow.map((f) => f.n + '(' + f.w + 'px)').join(', '));
}
const ok = (m) => { pass++; console.log('  PASS  ' + m); };
const bad = (m) => { fail++; console.log('  FAIL  ' + m); };

function send(ws, id, method, params = {}) {
  return new Promise((resolve, reject) => {
    const onMsg = (ev) => {
      let m; try { m = JSON.parse(ev.data); } catch { return; }
      if (m.id === id) { ws.removeEventListener('message', onMsg); m.error ? reject(new Error(JSON.stringify(m.error))) : resolve(m.result); }
    };
    ws.addEventListener('message', onMsg);
    ws.send(JSON.stringify({ id, method, params }));
  });
}

(async () => {
  const sid = execFileSync('php', ['tools/make_admin_session.php', 'create'], { cwd: ROOT, encoding: 'utf8' }).split('=').pop().trim();
  const NAME = '[T] মোবাইল টেস্ট পণ্য ' + Date.now();
  let chrome;
  try {
    chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' + os.tmpdir() + '\\ap_' + Date.now(), 'about:blank'], { stdio: 'ignore' });
    let ready = false;
    for (let i = 0; i < 40; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); ready = true; break; } catch { await sleep(250); } }
    if (!ready) throw new Error('DevTools নেই');
    const t = await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' }).then((x) => x.json());
    const ws = new WebSocket(t.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
    let id = 1;
    const call = (m, p) => send(ws, id++, m, p);
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    await call('Network.setCookie', { name: 'PHPSESSID', value: sid, domain: new URL(BASE).hostname, path: '/' });
    await call('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
    const ev = async (expr) => {
      const r = await call('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true });
      if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text);
      return r.result.value;
    };

    console.log('\n=== ১) ফর্ম লোড ও লেআউট (390px) ===');
    await call('Page.navigate', { url: BASE + '/admin/product_form.php' });
    await sleep(1500);

    const layout = await ev(`(() => {
      const vw = innerWidth, out = { vw, docW: document.documentElement.scrollWidth, fields: [], tiny: [], offscreen: [] };
      for (const el of document.querySelectorAll('#productForm input:not([type=hidden]), #productForm select, #productForm textarea, #productForm button')) {
        const cs = getComputedStyle(el); if (cs.display === 'none') continue;
        const r = el.getBoundingClientRect(); if (r.width === 0) continue;
        out.fields.push({ n: el.name || el.type || el.tagName, t: el.type || el.tagName.toLowerCase(), tag: el.tagName.toLowerCase(), w: Math.round(r.width), h: Math.round(r.height) });
        if (r.right > vw + 1 || r.left < -1) out.offscreen.push(el.name || el.tagName);
        if (r.height < 32 && el.tagName !== 'INPUT') out.tiny.push((el.name||el.tagName) + ':' + Math.round(r.height) + 'px');
      }
      out.labelCount = document.querySelectorAll('#productForm label').length;
      out.saveBtn = !!document.querySelector('#productForm button[name=save_product]');
      out.uploadInput = !!document.querySelector('#productForm input[type=file][name="images[]"]');
      out.cameraBtn = !!document.querySelector('#cameraInput');
      return out;
    })()`);
    console.log('  ফিল্ড:', layout.fields.length, '| লেবেল:', layout.labelCount, '| docW:', layout.docW, '/', layout.vw);
    layout.docW <= layout.vw + 2 ? ok('ফর্মে অনুভূমিক overflow নেই') : bad(`overflow: ${layout.docW} > ${layout.vw}`);
    layout.offscreen.length === 0 ? ok('সব ফিল্ড viewport-এর ভেতরে') : bad('বাইরে: ' + layout.offscreen.join(', '));
    const narrowText = layout.fields.filter(() => false); // নিচে আলাদা চেক
    checkNarrow(layout);
    layout.saveBtn ? ok('Save বাটন আছে') : bad('Save বাটন নেই');
    layout.uploadInput ? ok('ছবি আপলোড ইনপুট আছে') : bad('ছবি ইনপুট নেই');
    layout.cameraBtn ? ok('মোবাইল ক্যামেরা ইনপুট আছে (capture=environment)') : bad('ক্যামেরা ইনপুট নেই');

    console.log('\n=== ২) ফর্ম ভরে সাবমিট (ছবি সহ) ===');
    /* ছবি তৈরি: ১০০x১০০ PNG */
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
    const tmpImg = path.join(os.tmpdir(), 'mobile_test_product.png');
    fs.writeFileSync(tmpImg, png);

    await call('DOM.enable');
    const doc = await call('DOM.getDocument', { depth: -1 });
    const node = await call('DOM.querySelector', { nodeId: doc.root.nodeId, selector: '#imagesInput' });
    if (!node.nodeId) throw new Error('imagesInput পাওয়া যায়নি');
    await call('DOM.setFileInputFiles', { nodeId: node.nodeId, files: [tmpImg] });
    ok('ছবি ফাইল ইনপুটে বসানো হয়েছে');

    const filled = await ev(`(() => {
      const f = document.getElementById('productForm');
      const set = (sel, v) => { const el = f.querySelector(sel); if (!el) return false; el.value = v; el.dispatchEvent(new Event('input', {bubbles:true})); el.dispatchEvent(new Event('change', {bubbles:true})); return true; };
      const r = {};
      r.name = set('[name=name]', ${JSON.stringify(NAME)});
      r.price = set('[name=price]', '1250');
      r.stock = set('[name=stock]', '7');
      r.compare = set('[name=compare_at_price]', '1500');
      r.cost = set('[name=cost_price]', '900');
      r.desc = set('[name=description]', 'মোবাইল স্ক্রিন থেকে যোগ করা টেস্ট পণ্য');
      const cat = f.querySelector('[name=category_id]');
      if (cat && cat.options.length > 1) { cat.selectedIndex = 1; cat.dispatchEvent(new Event('change', {bubbles:true})); r.cat = true; }
      const sec = f.querySelector('[name="section_ids[]"]');
      if (sec) { sec.checked = true; r.section = true; }
      return r;
    })()`);
    console.log('  ভরা হয়েছে:', JSON.stringify(filled));
    filled.name && filled.price && filled.stock ? ok('নাম/মূল্য/স্টক ভরা হয়েছে') : bad('কিছু ফিল্ড ভরা যায়নি');

    const before = Number(sql('SELECT COUNT(*) FROM products'));
    const submit = await ev(`(() => {
      const f = document.getElementById('productForm');
      const b = f.querySelector('button[name=save_product]');
      if (!b) return 'no-button';
      b.click();
      return 'clicked';
    })()`);
    await sleep(3500);
    const after = Number(sql('SELECT COUNT(*) FROM products'));
    const row = sql(`SELECT id, name, price, stock, compare_at_price, cost_price, image FROM products WHERE name='${NAME.replace(/'/g, "''")}'`);
    console.log('  submit:', submit, '| পণ্য সংখ্যা:', before, '→', after, '| row:', row || '(নেই)');
    if (after === before + 1 && row) ok('মোবাইল ফর্ম থেকে পণ্য তৈরি হয়েছে');
    else bad('পণ্য তৈরি হয়নি');

    if (row) {
      const [pid, pname, price, stock, cmp, cost, image] = row.split('\t');
      price === '1250.00' ? ok('মূল্য সঠিক (1250)') : bad('মূল্য ভুল: ' + price);
      stock === '7' ? ok('স্টক সঠিক (7)') : bad('স্টক ভুল: ' + stock);
      cost === '900.00' ? ok('ক্রয়মূল্য সঠিক (900)') : bad('ক্রয়মূল্য ভুল: ' + cost);
      const imgCount = Number(sql(`SELECT COUNT(*) FROM product_images WHERE product_id=${pid}`));
      console.log('  ছবি সারি:', imgCount, '| main:', image);
      imgCount >= 1 ? ok('ছবি ডাটাবেসে যোগ হয়েছে') : bad('ছবি যোগ হয়নি');
      const fileOk = image && fs.existsSync(path.join(ROOT, image.replace(/^\//, '')));
      fileOk ? ok('ছবির ফাইল ডিস্কে আছে') : bad('ছবির ফাইল নেই: ' + image);
      /* ৭০০x৭০০ প্রসেস হয়েছে? */
      if (fileOk) {
        const probe = path.join(os.tmpdir(), '_imgsize.php');
        fs.writeFileSync(probe, '<?php $f=$argv[1]; $i=@getimagesize($f); echo $i ? $i[0]."x".$i[1] : "FAIL";');
        const absImg = path.join(ROOT, image.replace(/^\//, ''));
        const size = execFileSync('php', [probe, absImg], { encoding: 'utf8' }).trim();
        size === '700x700' ? ok('ছবি 700×700 প্রসেস হয়েছে') : bad('ছবির মাপ: ' + size);
      }
      fs.writeFileSync(path.join(os.tmpdir(), 'mobile_pid.txt'), pid);
    }

    console.log('\n=== ৩) নতুন পণ্য তালিকা/হোমে দেখা যায় ===');
    await call('Page.navigate', { url: BASE + '/admin/products.php' });
    await sleep(1600);
    const listed = await ev(`document.body.innerText.includes(${JSON.stringify(NAME)})`);
    listed ? ok('পণ্য তালিকায় দেখা যাচ্ছে') : bad('তালিকায় নেই');

    const shot = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
    fs.writeFileSync(path.join(os.tmpdir(), 'mobile_products_list.png'), Buffer.from(shot.data, 'base64'));

    ws.close();
  } catch (e) { console.error('ERROR: ' + e.message); process.exitCode = 1; }
  finally {
    try { chrome && chrome.kill(); } catch {}
    /* টেস্ট পণ্য ও ছবি পরিষ্কার */
    try {
      const pid = sql(`SELECT id FROM products WHERE name='${NAME.replace(/'/g, "''")}'`);
      if (pid) {
        const imgs = sql(`SELECT image FROM product_images WHERE product_id=${pid}`).split('\n').filter(Boolean);
        for (const im of imgs) {
          const p = path.join(ROOT, im.replace(/^\//, ''));
          for (const ext of ['', '.webp']) { try { if (fs.existsSync(p + ext)) fs.unlinkSync(p + ext); } catch {} }
        }
        sql(`DELETE FROM product_images WHERE product_id=${pid}`);
        sql(`DELETE FROM home_section_products WHERE product_id=${pid}`);
        sql(`DELETE FROM products WHERE id=${pid}`);
        console.log('  (টেস্ট পণ্য #' + pid + ' মুছে ফেলা হয়েছে)');
      }
    } catch (e) { console.log('  পরিষ্কার ব্যর্থ: ' + e.message); }
    try { execFileSync('php', ['tools/make_admin_session.php', 'destroy', sid], { cwd: ROOT }); } catch {}
  }
  console.log(`\n${fail === 0 ? 'ALL PASS' : fail + ' FAILED'} (${pass} passed)`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

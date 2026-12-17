/**
 * tools/verify_slider_opt.js — Slider/Side-card ছবি: আপলোডে WebP, পুরোনো ছবির হালকা কপি, হোম পেজে ব্যবহার, ফলব্যাক, মোছা
 * node tools/run_suite.js verify_slider_opt.js http://estore.test
 * শুধু নিজের "[T] SO" স্লাইডার ও "thtest_so" ফাইল নিয়ে কাজ করে।
 */
const { execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PHP = process.env.PHP_BIN || 'php';
const MYSQL = process.env.MYSQL_BIN || 'mysql';
const ROOT = path.join(__dirname, '..');
const UP = path.join(ROOT, 'uploads');
const SL = path.join(UP, 'sliders');
const AN = path.join(UP, 'announcements');
const OPT = path.join(UP, 'opt');
const CT = path.join(UP, 'categories');
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const sql = (q) => execFileSync(MYSQL, ['-uroot', '-N', '--default-character-set=utf8mb4', 'estore'], { encoding: 'utf8', input: q + ';\n' }).replace(/\r/g, '').trim();
const CSRF = 'a'.repeat(32);
const sids = [];
const session = (role) => {
  const sid = require('crypto').randomBytes(13).toString('hex');
  fs.writeFileSync(`C:/laragon/tmp/sess_${sid}`, `admin_id|i:1;admin_username|s:4:"test";admin_role_name|s:${role.length}:"${role}";admin_permissions|a:4:{i:0;s:8:"settings";i:1;s:14:"manage_sliders";i:2;s:20:"manage_announcements";i:3;s:17:"manage_categories";}csrf|s:32:"${CSRF}";__sid_rotated|i:${Math.floor(Date.now() / 1000)};`);
  sids.push(sid);
  return 'PHPSESSID=' + sid;
};
const req = async (p, cookie = '', data) => {
  const o = { redirect: 'manual', headers: cookie ? { Cookie: cookie } : {} };
  if (data instanceof FormData) { o.method = 'POST'; o.body = data; }
  else if (data) { o.method = 'POST'; o.headers['Content-Type'] = 'application/x-www-form-urlencoded'; o.body = new URLSearchParams(data).toString(); }
  const r = await fetch(BASE + p, o);
  return { status: r.status, loc: r.headers.get('location') || '', type: r.headers.get('content-type') || '', text: await r.text() };
};
const gd = (file, w, h, fmt, noise) => execFileSync(PHP, ['-r', `mt_srand(7);$i=imagecreatetruecolor(${w},${h});for($y=0;$y<${h};$y+=2)for($x=0;$x<${w};$x+=2){$v=(int)(($x*255/${w}+$y*255/${h})/2);$n=mt_rand(-${noise},${noise});$c=imagecolorallocate($i,max(0,min(255,$v+$n)),max(0,min(255,255-$v+$n)),max(0,min(255,128+$n)));imagefilledrectangle($i,$x,$y,$x+1,$y+1,$c);}image${fmt}($i,'${file.replace(/\\/g, '/')}');`]);
const info = (f) => execFileSync(PHP, ['-r', `$i=getimagesize('${f.replace(/\\/g, '/')}');echo $i[0],'x',$i[1],' ',$i['mime'];`], { encoding: 'utf8' });

const optBefore = new Set(fs.existsSync(OPT) ? fs.readdirSync(OPT) : []);
function cleanup() {
  if (fs.existsSync(OPT)) for (const f of fs.readdirSync(OPT)) if (!optBefore.has(f)) try { fs.unlinkSync(path.join(OPT, f)); } catch {}
  try {
    const rows = sql("SELECT image FROM sliders WHERE title LIKE '[T] SO%'").split('\n').filter(Boolean);
    for (const img of rows) { const n = path.basename(img); for (const f of [path.join(SL, n), path.join(OPT, n + '.webp'), path.join(OPT, n + '.webp.skip')]) try { fs.unlinkSync(f); } catch {} }
    sql("DELETE FROM sliders WHERE title LIKE '[T] SO%'");
    const ann = sql("SELECT image FROM announcements WHERE title LIKE '[T] SO%'").split('\n').filter(Boolean);
    for (const img of ann) { const n = path.basename(img); for (const f of [path.join(AN, n), path.join(OPT, n + '.webp'), path.join(OPT, n + '.webp.skip')]) try { fs.unlinkSync(f); } catch {} }
    sql("DELETE FROM announcements WHERE title LIKE '[T] SO%'");
    const cts = sql("SELECT image FROM categories WHERE name LIKE '[T] SO%'").split('\n').filter(Boolean);
    for (const img of cts) { const n = path.basename(img); for (const f of [path.join(CT, n), path.join(OPT, n + '.webp'), path.join(OPT, n + '.webp.skip')]) try { fs.unlinkSync(f); } catch {} }
    sql("DELETE FROM categories WHERE name LIKE '[T] SO%'");
  } catch (e) { console.log('cleanup: ' + e.message); }
  for (const d of [SL, OPT, AN, CT]) if (fs.existsSync(d)) for (const f of fs.readdirSync(d)) if (f.startsWith('thtest_so')) try { fs.unlinkSync(path.join(d, f)); } catch {}
  for (const s of sids) try { fs.unlinkSync(`C:/laragon/tmp/sess_${s}`); } catch {}
}

(async () => {
  cleanup();
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'so_'));
  const before = sql('SELECT COUNT(*) FROM sliders') + '/' + sql('SELECT COUNT(*) FROM announcements') + '/' + sql('SELECT COUNT(*) FROM categories');
  try {
    const sup = session('Super Admin'), staff = session('Staff');

    console.log('\n=== আপলোড: WebP হয়ে সংরক্ষণ ===');
    const up = async (placement, title, file, w, h) => {
      const fd = new FormData();
      for (const [k, v] of Object.entries({ csrf: CSRF, placement, title, link_type: 'url', link_value: '/', theme: 'purple', sort_order: '0', active: '1', btn_label: 'Shop Now', btn_bg: '#ff5252' })) fd.append(k, v);
      fd.append('image', new Blob([fs.readFileSync(file)], { type: 'image/png' }), 'banner.png');
      await req('/admin/slider_form.php', sup, fd);
      return sql(`SELECT image FROM sliders WHERE title='${title}'`);
    };
    const heroPng = path.join(tmp, 'hero.png'), sidePng = path.join(tmp, 'side.png');
    gd(heroPng, 1600, 900, 'png', 10); gd(sidePng, 900, 600, 'png', 10);
    const hImg = await up('hero', '[T] SO hero', heroPng), sImg = await up('side', '[T] SO side', sidePng);
    check(/^uploads\/sliders\/slider_\d+_[0-9a-f]+\.webp$/.test(hImg), 'Hero ছবি .webp নামে সংরক্ষণ: ' + hImg);
    check(/\.webp$/.test(sImg), 'Side-card ছবিও .webp');
    check(fs.existsSync(path.join(ROOT, hImg)) && info(path.join(ROOT, hImg)) === '1200x675 image/webp', 'Hero 1200×675 WebP');
    check(fs.existsSync(path.join(ROOT, sImg)) && info(path.join(ROOT, sImg)) === '600x375 image/webp', 'Side-card 600×375 WebP');
    check(fs.statSync(path.join(ROOT, hImg)).size < fs.statSync(heroPng).size / 3, `Hero: PNG ${Math.round(fs.statSync(heroPng).size / 1024)} KB → WebP ${Math.round(fs.statSync(path.join(ROOT, hImg)).size / 1024)} KB`);
    const home0 = (await req('/')).text;
    check(home0.includes(path.basename(hImg)) && home0.includes(path.basename(sImg)), 'হোম পেজে নতুন Hero ও Side-card দেখায়');

    console.log('\n=== পুরোনো PNG: হালকা কপি ===');
    const old = 'thtest_so_old.png', small = 'thtest_so_small.jpg';
    gd(path.join(SL, old), 1200, 675, 'png', 14); gd(path.join(SL, small), 300, 169, 'jpeg', 3);
    sql(`INSERT INTO sliders (placement, image, title, link_type, link_value, theme, sort_order, active) VALUES ('hero','uploads/sliders/${old}','[T] SO old','url','/','purple',-5,1), ('hero','uploads/sliders/${small}','[T] SO small','url','/','purple',-4,1)`);
    const oldId = sql("SELECT id FROM sliders WHERE title='[T] SO old'");
    let pg = (await req('/admin/thumbs.php', sup)).text;
    check(/id="thSliders"/.test(pg) && /id="thSlTable"/.test(pg) && pg.includes(old) && /<span class="text-warning">বাকি<\/span>/.test(pg), 'Image Thumbs পেজে PNG ছবি "বাকি"');
    check(new RegExp(small + '[^]*?ঠিক আছে').test(pg), 'ছোট JPG "ঠিক আছে" (কাজ লাগবে না)');
    check(!fs.existsSync(path.join(OPT, old + '.webp')), 'পেজ দেখলেই কপি বানায় না');
    check((await req('/admin/thumbs.php', staff, { csrf: CSRF, action: 'opt' })).status === 403, 'Super Admin ছাড়া 403');
    check((await req('/admin/thumbs.php', sup, { action: 'opt' })).status === 403, 'CSRF ছাড়া 403');
    const post = await req('/admin/thumbs.php', sup, { csrf: CSRF, action: 'opt' });
    check(post.status === 302, 'Optimize POST রিডাইরেক্ট');
    const oo = path.join(OPT, old + '.webp');
    check(fs.existsSync(oo) && info(oo).endsWith('image/webp'), 'হালকা WebP কপি বানিয়েছে');
    check(fs.statSync(oo).size < fs.statSync(path.join(SL, old)).size * 0.5, `PNG ${Math.round(fs.statSync(path.join(SL, old)).size / 1024)} KB → ${Math.round(fs.statSync(oo).size / 1024)} KB`);
    check(info(oo).startsWith('1200x675'), 'মাপ একই (1200×675)');
    check(!fs.existsSync(path.join(OPT, small + '.webp')), 'ছোট JPG-র কপি বানায়নি');
    pg = (await req('/admin/thumbs.php', sup)).text;
    check(/badge text-bg-success">−\d+%/.test(pg) && /id="thOptDone"/.test(pg) && /id="thFlash"/.test(pg), 'ফলাফল: % ব্যাজ, "বাকি কিছু নেই", বার্তা');
    check(info(path.join(SL, old)).startsWith('1200x675 image/png'), 'আসল PNG অপরিবর্তিত');

    console.log('\n=== হোম পেজ ===');
    let home = (await req('/')).text;
    check(home.includes('/uploads/opt/' + old + '.webp') && !home.includes('/uploads/sliders/' + old), 'হোম পেজ হালকা কপি দেখায়');
    const ir = await fetch(BASE + '/uploads/opt/' + old + '.webp');
    check(ir.status === 200 && (ir.headers.get('content-type') || '').includes('image/webp'), 'হালকা কপির URL খোলে (image/webp)');
    check(home.includes('/uploads/sliders/' + small), 'কপি না থাকা ছবি আসলটাই দেখায়');
    fs.unlinkSync(oo);
    home = (await req('/')).text;
    check(home.includes('/uploads/sliders/' + old) && !home.includes('/uploads/opt/' + old), 'হালকা কপি মুছলে আসল ছবিতে ফলব্যাক');
    await req('/admin/thumbs.php', sup, { csrf: CSRF, action: 'opt' });
    check(fs.existsSync(oo), 'আবার Optimize চাপলে কপি ফিরে আসে');
    const un = (await req('/admin/unused_files.php?scan=1', sup)).text;
    check(!un.includes('opt/'), 'Unused Files তালিকায় opt/ ফাইল আসে না');

    console.log('\n=== মোছা ===');
    const del = await req('/admin/sliders.php', sup, { csrf: CSRF, action: 'delete', id: oldId });
    check(!fs.existsSync(path.join(SL, old)) && !fs.existsSync(oo), 'স্লাইডার মুছলে আসল ও হালকা কপি দুটোই যায়');
    check(fs.existsSync(path.join(SL, small)), 'অন্য স্লাইডারের ছবি অক্ষত');

    console.log('\n=== Announcement ছবি ===');
    const alphaPng = path.join(tmp, 'ann_alpha.png'), annGif = path.join(tmp, 'ann.gif');
    execFileSync(PHP, ['-r', `$i=imagecreatetruecolor(1200,600);imagealphablending($i,false);imagesavealpha($i,true);imagefill($i,0,0,imagecolorallocatealpha($i,0,0,0,127));imagefilledellipse($i,600,300,500,400,imagecolorallocatealpha($i,200,40,40,0));imagepng($i,'${alphaPng.replace(/\\/g, '/')}');$g=imagecreatetruecolor(40,40);imagegif($g,'${annGif.replace(/\\/g, '/')}');`]);
    const annUp = async (title, file, mime, name) => {
      const fd = new FormData();
      for (const [k, v] of Object.entries({ csrf: CSRF, kind: 'popup', title, message: 'x', color: 'blue', delay_sec: '3', reshow: 'always', active: '1' })) fd.append(k, v);
      fd.append('image', new Blob([fs.readFileSync(file)], { type: mime }), name);
      await req('/admin/announcement_form.php', sup, fd);
      return sql(`SELECT image FROM announcements WHERE title='${title}'`);
    };
    const aImg = await annUp('[T] SO ann png', alphaPng, 'image/png', 'a.png');
    check(/^uploads\/announcements\/ann_\d+_[0-9a-f]+\.webp$/.test(aImg), 'Announcement PNG আপলোড .webp হয়ে সংরক্ষণ: ' + aImg);
    const ai = info(path.join(ROOT, aImg));
    check(ai === '900x450 image/webp', 'সর্বোচ্চ ৯০০px চওড়া WebP (' + ai + ')');
    const alpha = execFileSync(PHP, ['-r', `$i=imagecreatefromwebp('${path.join(ROOT, aImg).replace(/\\/g, '/')}');echo (imagecolorat($i,5,5)>>24)&127;`], { encoding: 'utf8' });
    check(Number(alpha) > 100, 'স্বচ্ছ অংশ স্বচ্ছই থাকে (alpha ' + alpha + ')');
    check(fs.statSync(path.join(ROOT, aImg)).size < 60 * 1024, 'ফাইল হালকা (' + Math.round(fs.statSync(path.join(ROOT, aImg)).size / 1024) + ' KB)');
    const gImg = await annUp('[T] SO ann gif', annGif, 'image/gif', 'g.gif');
    check(/\.gif$/.test(gImg) && info(path.join(ROOT, gImg)).endsWith('image/gif'), 'GIF যেমন আছে তেমন (.gif)');
    sql("UPDATE announcements SET active=0 WHERE title='[T] SO ann gif'");
    const oldAnn = 'thtest_so_ann.png';
    gd(path.join(AN, oldAnn), 900, 500, 'png', 14);
    sql(`INSERT INTO announcements (kind, title, message, image, color, delay_sec, reshow, active) VALUES ('popup','[T] SO ann old','x','uploads/announcements/${oldAnn}','blue',3,'always',1)`);
    pg = (await req('/admin/thumbs.php', sup)).text;
    check(pg.includes(oldAnn) && /Announcement/.test(pg), 'Image Thumbs পেজে Announcement ছবির সারি');
    await req('/admin/thumbs.php', sup, { csrf: CSRF, action: 'opt' });
    const ao = path.join(OPT, oldAnn + '.webp');
    check(fs.existsSync(ao) && fs.statSync(ao).size < fs.statSync(path.join(AN, oldAnn)).size * 0.5, `পুরোনো Announcement PNG ${Math.round(fs.statSync(path.join(AN, oldAnn)).size / 1024)} KB → ${Math.round(fs.statSync(ao).size / 1024)} KB`);
    check(!fs.existsSync(path.join(OPT, path.basename(gImg) + '.webp')), 'GIF-র হালকা কপি বানায় না (অ্যানিমেশন নষ্ট হতো)');
    home = (await req('/')).text;
    check(home.includes('/uploads/opt/' + oldAnn + '.webp') && !home.includes('/uploads/announcements/' + oldAnn), 'হোম পেজের পপআপে হালকা কপি');
    fs.unlinkSync(ao);
    check((await req('/')).text.includes('/uploads/announcements/' + oldAnn), 'কপি না থাকলে পপআপে আসল ছবি');
    await req('/admin/thumbs.php', sup, { csrf: CSRF, action: 'opt' });
    const aid = sql("SELECT id FROM announcements WHERE title='[T] SO ann old'");
    await req('/admin/announcements.php', sup, { csrf: CSRF, action: 'delete', id: aid });
    check(!sql(`SELECT id FROM announcements WHERE id=${aid}`) && !fs.existsSync(path.join(AN, oldAnn)) && !fs.existsSync(ao), 'ঘোষণা মুছলে আসল ও হালকা কপি দুটোই যায়');

    console.log('\n=== Category ছবি ===');
    const catPng = path.join(tmp, 'cat.png');
    gd(catPng, 800, 800, 'png', 12);
    const cfd = new FormData();
    for (const [k, v] of Object.entries({ csrf: CSRF, name: '[T] SO cat new', sort_order: '99', active: '1' })) cfd.append(k, v);
    cfd.append('image', new Blob([fs.readFileSync(catPng)], { type: 'image/png' }), 'c.png');
    await req('/admin/categories.php', sup, cfd);
    const cImg = sql("SELECT image FROM categories WHERE name='[T] SO cat new'");
    check(/^uploads\/categories\/cat_\d+_[0-9a-f]+\.webp$/.test(cImg), 'Category PNG আপলোড .webp হয়ে সংরক্ষণ: ' + cImg);
    check(cImg && info(path.join(ROOT, cImg)) === '400x400 image/webp', 'Category ছবি 400×400 WebP');
    check(cImg && fs.statSync(path.join(ROOT, cImg)).size < fs.statSync(catPng).size / 3, 'Category ছবি হালকা');
    const oldCat = 'thtest_so_cat.png';
    gd(path.join(CT, oldCat), 800, 800, 'png', 14);
    sql(`INSERT INTO categories (name, image, sort_order, active) VALUES ('[T] SO cat old','uploads/categories/${oldCat}',98,1)`);
    const cid = sql("SELECT id FROM categories WHERE name='[T] SO cat old'");
    pg = (await req('/admin/thumbs.php', sup)).text;
    check(pg.includes(oldCat) && /Category/.test(pg), 'Image Thumbs পেজে Category ছবির সারি');
    await req('/admin/thumbs.php', sup, { csrf: CSRF, action: 'opt' });
    const co = path.join(OPT, oldCat + '.webp');
    check(fs.existsSync(co) && fs.statSync(co).size < fs.statSync(path.join(CT, oldCat)).size * 0.5, `পুরোনো Category PNG ${Math.round(fs.statSync(path.join(CT, oldCat)).size / 1024)} KB → ${fs.existsSync(co) ? Math.round(fs.statSync(co).size / 1024) : '?'} KB`);
    home = (await req('/')).text;
    check(home.includes('/uploads/opt/' + oldCat + '.webp') && !home.includes('/uploads/categories/' + oldCat), 'হোম পেজে Category হালকা কপি');
    const cp = (await req('/category_products.php?id=' + cid)).text;
    check(cp.includes('/uploads/opt/' + oldCat + '.webp'), 'ক্যাটাগরি পেজে হালকা কপি');
    fs.unlinkSync(co);
    check((await req('/')).text.includes('/uploads/categories/' + oldCat), 'কপি না থাকলে আসল ছবি');
    await req('/admin/thumbs.php', sup, { csrf: CSRF, action: 'opt' });
    await req('/admin/categories.php', sup, { csrf: CSRF, delete_id: cid });
    check(!sql(`SELECT id FROM categories WHERE id=${cid}`) && !fs.existsSync(path.join(CT, oldCat)) && !fs.existsSync(co), 'ক্যাটাগরি মুছলে আসল ও হালকা কপি দুটোই যায়');
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally { cleanup(); try { fs.rmSync(tmp, { recursive: true, force: true }); } catch {} }
  check(sql('SELECT COUNT(*) FROM sliders') + '/' + sql('SELECT COUNT(*) FROM announcements') + '/' + sql('SELECT COUNT(*) FROM categories') === before, 'টেস্ট শেষে স্লাইডার, ঘোষণা ও ক্যাটাগরি আগের সংখ্যায়');
  check(!fs.existsSync(OPT) || fs.readdirSync(OPT).filter((f) => f.includes('thtest_so')).length === 0, 'টেস্টের ফাইল মুছে গেছে');
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

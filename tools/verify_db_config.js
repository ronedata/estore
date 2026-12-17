/**
 * tools/verify_db_config.js — ডাটাবেসের তথ্য private/db.php থেকে: সাইট চলে, ফোল্ডার ব্লক, ফাইল না থাকলে/ভুল হলে নিরাপদ ত্রুটি, Git-এ যায় না
 * node tools/run_suite.js verify_db_config.js http://estore.test
 * কয়েক সেকেন্ডের জন্য private/db.php সরিয়ে আবার ফিরিয়ে দেয় (ব্যর্থ হলেও ফেরত দেয়)।
 */
const { execFileSync, spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const BASE = process.argv[2] || 'http://estore.test';
const PHP = process.env.PHP_BIN || 'php';
const ROOT = path.join(__dirname, '..');
const DB = path.join(ROOT, 'private', 'db.php');
const HOLD = path.join(ROOT, 'private', 'db.php.verify-hold');
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };
const get = async (p) => { const r = await fetch(BASE + p, { redirect: 'manual' }); return { status: r.status, type: r.headers.get('content-type') || '', text: await r.text() }; };
const git = (...a) => spawnSync('git', a, { cwd: ROOT, encoding: 'utf8' }).stdout.replace(/\r/g, '').trim();
const cli = () => spawnSync(PHP, ['-r', "require 'includes/config.php'; echo 'LOADED';"], { cwd: ROOT, encoding: 'utf8' });

(async () => {
  if (!fs.existsSync(DB) && fs.existsSync(HOLD)) fs.renameSync(HOLD, DB);
  const original = fs.readFileSync(DB, 'utf8');
  try {
    console.log('\n=== সাইট ও ব্লক ===');
    const home = await get('/');
    check(home.status === 200 && home.text.includes('<!doctype html>'), 'private/db.php থাকলে হোম পেজ 200');
    check((await get('/shop.php')).status === 200 && (await get('/search_suggest.php?q=a')).status === 200, 'শপ ও সার্চ কাজ করে (ডাটাবেস সংযোগ ঠিক)');
    for (const p of ['/private/db.php', '/private/live.db.php', '/private/', '/private/index.html', '/private/.htaccess']) {
      const r = await get(p);
      check(r.status === 403 && !/host|pass|root/i.test(r.text.replace(/forbidden|you don't have permission/gi, '')), `${p} → 403, কিছু ফাঁস হয় না`);
    }

    console.log('\n=== ফাইল না থাকলে ===');
    fs.renameSync(DB, HOLD);
    const miss = await get('/');
    check(miss.status === 503 && miss.text.includes('সাময়িক সমস্যা'), 'ফাইল না থাকলে 503 ও ভদ্র বার্তা');
    check(!/private|db\.php|DB_|root|localhost|password|Fatal|Warning|Stack/i.test(miss.text), 'বার্তায় পথ, ফাইলের নাম বা তথ্য কিছুই নেই');
    const c1 = cli();
    check(c1.status === 1 && !c1.stdout.includes('LOADED') && /private\/db\.php/.test(c1.stderr), 'CLI-তে exit 1 ও স্পষ্ট বার্তা');

    console.log('\n=== অসম্পূর্ণ ফাইল ===');
    fs.writeFileSync(DB, "<?php return ['host' => 'localhost'];\n");
    const bad = await get('/');
    check(bad.status === 503 && !/localhost|private|DB_/i.test(bad.text), 'নাম/ইউজার ছাড়া ফাইলে 503, কিছু ফাঁস হয় না');
    fs.writeFileSync(DB, "<?php return 'oops';\n");
    check((await get('/')).status === 503, 'অ্যারে নয় এমন ফাইলে 503');
    fs.writeFileSync(DB, "<?php return ['host'=>'localhost','name'=>'estore','user'=>'root'];\n");
    check((await get('/')).status === 200 && cli().stdout.includes('LOADED'), 'port/pass না দিলেও ডিফল্ট দিয়ে চলে');

    console.log('\n=== পুনরুদ্ধার ও Git ===');
    fs.renameSync(HOLD, DB);
  } catch (e) { fail++; console.log('  FAIL  ' + e.stack); }
  finally {
    if (fs.existsSync(HOLD)) { fs.renameSync(HOLD, DB); }
    else fs.writeFileSync(DB, original);
  }
  check(fs.readFileSync(DB, 'utf8') === original && !fs.existsSync(HOLD), 'private/db.php আগের অবস্থায় ফিরেছে');
  check((await get('/')).status === 200, 'আবার হোম পেজ 200');
  const cfg = fs.readFileSync(path.join(ROOT, 'includes', 'config.php'), 'utf8');
  check(!/define\(\s*['"]DB_(USER|PASS|NAME|HOST)['"]\s*,\s*['"][^'"]/.test(cfg), 'config.php-তে ডাটাবেসের কোনো মান লেখা নেই');
  const tracked = git('ls-files', 'private').split('\n');
  check(tracked.every((f) => !/\.php$/.test(f)) && tracked.includes('private/.htaccess'), 'Git-এ private/ থেকে কোনো .php ফাইল নেই');
  check(git('check-ignore', 'private/db.php') === 'private/db.php' && git('check-ignore', 'private/live.db.php') === 'private/live.db.php', 'private/db.php ও live.db.php .gitignore-এ');
  if (fs.existsSync(path.join(ROOT, 'private', 'live.db.php'))) {
    const lv = JSON.parse(execFileSync(PHP, ['-r', "echo json_encode(array_map('strlen', require 'private/live.db.php'));"], { cwd: ROOT, encoding: 'utf8' }));
    check(['host', 'port', 'name', 'user', 'pass'].every((k) => lv[k] > 0), 'private/live.db.php-তে পাঁচটি মানই আছে');
    check(!/live\.db\.php/.test(git('ls-files')) && !/live\.db\.php/.test(git('status', '--short', '--untracked-files=all')), 'live.db.php Git-এর তালিকায় বা staged-এ আসে না');
  }
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exitCode = fail === 0 ? 0 : 1;
})();

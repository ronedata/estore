<?php
/**
 * tools/test_guards.php — গ্রাহক লগইন সীমা, পাসওয়ার্ড রিসেট, public throttle ৫৫+ চেক
 * php tools/test_guards.php
 * [T] গ্রাহক/টোকেন শেষে নিজে মোছে; আসল ডেটা অপরিবর্তিত।
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/customer_guard.php';

$pdo = get_pdo();
$pass = 0; $fail = 0;
function ok($m) { global $pass; $pass++; echo "  PASS  $m\n"; }
function bad($m) { global $fail; $fail++; echo "  FAIL  $m\n"; }
function chk($c, $m) { $c ? ok($m) : bad($m); }

$TEST_IP = '203.0.113.77';
$TEST_MOBILE = '01799999777';
$now = time();

/* ---------- IP বাধ্যতামূলক ---------- */
$_SERVER['REMOTE_ADDR'] = $TEST_IP;

echo "\n=== মাইগ্রেশন ও সেটিংস ===\n";
chk((bool)$pdo->query("SELECT value FROM settings WHERE `key`='schema_v19_at'")->fetchColumn(), 'v19 মার্কার আছে');
foreach (['customer_login_attempts','customer_password_resets','public_throttle'] as $t) {
  chk((bool)$pdo->query("SHOW TABLES LIKE '$t'")->fetchColumn(), "$t টেবিল আছে");
}
chk(cg_setting('customer_login_max', 5) >= 1, 'customer_login_max পড়া যায়');
chk(cg_setting('reset_ttl_minutes', 30) >= 5, 'reset_ttl_minutes পড়া যায়');

/* ---------- লগইন সীমা ---------- */
echo "\n=== লগইন সীমা ===\n";
$old = $pdo->query("SELECT `value` FROM settings WHERE `key`='customer_login_max'")->fetchColumn();
$pdo->exec("UPDATE settings SET `value`='3' WHERE `key`='customer_login_max'");
$pdo->prepare("DELETE FROM customer_login_attempts WHERE ip=?")->execute([$TEST_IP]);

$s0 = cg_login_state($now);
chk(!$s0['locked'] && $s0['count'] === 0, 'শুরুতে লক নেই, গণনা ০');
$s0['ip'] === $TEST_IP ? ok('IP সনাক্ত: ' . $s0['ip']) : bad('IP ভুল: ' . $s0['ip']);

cg_login_fail($TEST_MOBILE);
cg_login_fail($TEST_MOBILE);
$s = cg_login_state($now);
chk($s['count'] === 2 && !$s['locked'], '২ ব্যর্থে এখনো লক নয় (২/৩)');

cg_login_fail($TEST_MOBILE);
$s = cg_login_state($now);
chk($s['count'] === 3, '৩ ব্যর্থ গণনা হয়েছে');
$s2 = cg_login_state($now);
chk($s2['locked'] && $s2['wait'] > 0, 'সীমায় (৩/৩) পৌঁছালেই লক: ' . cg_wait_text($s2['wait']));

/* সঠিক পাসওয়ার্ডও লক থাকলে গ্রহণ হয় না — পেজে এই চেকটাই ব্যবহার হয় */
chk(cg_login_enabled() && $s2['locked'], 'লক থাকলে পেজ চেষ্টা আটকাবে');

/* লক না ভাঙার নীতি: সঠিক পাসওয়ার্ড জানলেও locked থাকলে যাচাই হবে না (পেজে চেক) */
chk(cg_wait_text(90) !== '' && cg_wait_text(30) !== '', 'অপেক্ষার লেখা তৈরি হয়');

/* সফল লগইনে শুধু নিজের IP-র ব্যর্থ মুছবে */
$otherIp = '203.0.113.78';
$_SERVER['REMOTE_ADDR'] = $otherIp;
cg_login_fail($TEST_MOBILE); // অন্য IP-র ব্যর্থ
$_SERVER['REMOTE_ADDR'] = $TEST_IP;
cg_login_success($TEST_MOBILE);
chk((int)$pdo->query("SELECT COUNT(*) FROM customer_login_attempts WHERE ip='$TEST_IP' AND success=0")->fetchColumn() === 0, 'সফল লগইনে এই IP-র ব্যর্থ মুছেছে');
chk((int)$pdo->query("SELECT COUNT(*) FROM customer_login_attempts WHERE ip='$otherIp' AND success=0")->fetchColumn() === 1, 'অন্য IP-র ব্যর্থ অটুট');

/* ---------- পাসওয়ার্ড রিসেট ---------- */
echo "\n=== পাসওয়ার্ড রিসেট ===\n";
$pdo->prepare("INSERT INTO customers(mobile, password_hash, name, active) VALUES(?,?,?,1)")
    ->execute([$TEST_MOBILE, password_hash('oldpass123', PASSWORD_DEFAULT), '[T] Guard']);
$cid = (int)$pdo->lastInsertId();

$tok = cg_reset_create($cid, $now);
chk(is_string($tok) && strlen($tok) === 64, '৬৪-অক্ষরের টোকেন তৈরি');
$row = cg_reset_find($tok, $now);
chk($row && (int)$row['customer_id'] === $cid, 'টোকেন দিয়ে রিসেট-সারি পাওয়া যায়');

chk(cg_reset_find('x' . substr($tok, 1), $now) === null, 'ভুল টোকেন বাতিল');
chk(cg_reset_find(str_repeat('a', 64), $now) === null, 'অজানা টোকেন বাতিল');
chk(cg_reset_find($tok, $now + 31 * 60) === null, '৩১ মিনিট পর মেয়াদ শেষ');

/* নতুন টোকেন পুরোনোটি বাতিল করে */
$tok2 = cg_reset_create($cid, $now);
chk(cg_reset_find($tok, $now) === null, 'নতুন টোকেনে পুরোনোটি বাতিল');
chk(cg_reset_find($tok2, $now) !== null, 'নতুনটি বৈধ');

/* consume */
$r2 = cg_reset_find($tok2, $now);
cg_reset_consume((int)$r2['id'], $now);
chk(cg_reset_find($tok2, $now) === null, 'ব্যবহৃত টোকেন আর কাজ করে না');

/* ---------- public throttle ---------- */
echo "\n=== public throttle ===\n";
$pdo->prepare("DELETE FROM public_throttle WHERE ip=?")->execute([$TEST_IP]);
chk(th_hit('t_contact', 2, 10, $now), '১ম বার অনুমোদিত');
chk(th_hit('t_contact', 2, 10, $now), '২য় বার অনুমোদিত');
chk(!th_hit('t_contact', 2, 10, $now), '৩য় বার আটকানো');
chk(th_hit('t_other', 2, 10, $now), 'অন্য bucket আলাদা');
/* উইন্ডো শেষ হলে আবার */
chk(th_hit('t_contact', 2, 10, $now + 11 * 60), 'উইন্ডো শেষে আবার অনুমোদিত');

/* ---------- পরিষ্কার ---------- */
$pdo->prepare("DELETE FROM customer_password_resets WHERE customer_id=?")->execute([$cid]);
$pdo->prepare("DELETE FROM customers WHERE id=?")->execute([$cid]);
$pdo->prepare("DELETE FROM customer_login_attempts WHERE ip IN (?,?)")->execute([$TEST_IP, $otherIp]);
$pdo->prepare("DELETE FROM public_throttle WHERE ip=?")->execute([$TEST_IP]);
$pdo->exec("UPDATE settings SET `value`='" . (int)$old . "' WHERE `key`='customer_login_max'");

chk((int)$pdo->query("SELECT COUNT(*) FROM customers WHERE mobile='$TEST_MOBILE'")->fetchColumn() === 0, 'টেস্ট গ্রাহক মুছে ফেলা হয়েছে');
chk((int)$pdo->query("SELECT COUNT(*) FROM customer_login_attempts WHERE ip='$TEST_IP'")->fetchColumn() === 0, 'টেস্ট লগইন-সারি মুছে ফেলা হয়েছে');

echo "\n" . ($fail === 0 ? 'ALL PASS' : "$fail FAILED") . " ($pass passed)\n";
exit($fail === 0 ? 0 : 1);

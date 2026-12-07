<?php
/**
 * tools/test_coupons.php — কুপন লজিক (cp_*): কোড-নিয়ম, ছাড়ের হিসাব, তারিখ, সীমা, মোবাইল-সীমা, বাতিল অর্ডারে ব্যবহার ফাঁকা, অ্যাডমিন যাচাই
 * node tools/run_suite.js test_coupons.php
 * "ZT" দিয়ে শুরু কোডের কুপন ও ORD9982xxxx অর্ডার নিজে বানায়-মোছে।
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/coupons.php';

$pdo = get_pdo();
$pass = 0; $fail = 0;
function chk($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }
function eqf($a, $b) { return abs((float)$a - (float)$b) < 0.005; }

function cleanup(PDO $pdo) {
  $ids = $pdo->query("SELECT id FROM orders WHERE order_code LIKE 'ORD9982%'")->fetchAll(PDO::FETCH_COLUMN);
  if ($ids) { $in = implode(',', array_map('intval', $ids)); $pdo->exec("DELETE FROM coupon_redemptions WHERE order_id IN ($in)"); $pdo->exec("DELETE FROM orders WHERE id IN ($in)"); }
  $cids = $pdo->query("SELECT id FROM coupons WHERE code LIKE 'ZT%'")->fetchAll(PDO::FETCH_COLUMN);
  if ($cids) { $in = implode(',', array_map('intval', $cids)); $pdo->exec("DELETE FROM coupon_redemptions WHERE coupon_id IN ($in)"); $pdo->exec("DELETE FROM coupons WHERE id IN ($in)"); }
}
cleanup($pdo);

echo "\n=== মাইগ্রেশন ===\n";
chk((bool)$pdo->query("SELECT value FROM settings WHERE `key`='schema_v21_at'")->fetchColumn(), 'মার্কার schema_v21_at');
chk((bool)$pdo->query("SHOW TABLES LIKE 'coupons'")->fetchColumn() && (bool)$pdo->query("SHOW TABLES LIKE 'coupon_redemptions'")->fetchColumn(), 'দুটি টেবিল আছে');
chk((bool)$pdo->query("SHOW COLUMNS FROM orders LIKE 'coupon_code'")->fetchColumn(), 'orders.coupon_code আছে');
chk(ensure_estore_schema_v21($pdo, true) && cp_ready($pdo), 'মাইগ্রেশন আবার চালালে ত্রুটি নেই');

echo "\n=== কোড স্বাভাবিকীকরণ ===\n";
chk(cp_normalize(' zt save-10 ') === 'ZTSAVE-10', 'স্পেস বাদ, বড় হাতের');
foreach (['', 'ab', str_repeat('A', 41), 'ZT$%', 'ঈদ২০', [1], null] as $bad) chk(cp_normalize($bad) === '', 'অবৈধ কোড বাতিল: ' . json_encode($bad, JSON_UNESCAPED_UNICODE));

echo "\n=== অ্যাডমিন ইনপুট যাচাই ===\n";
$base = ['code' => 'ZTBASE', 'type' => 'percent', 'value' => '10', 'max_discount' => '200', 'min_order' => '500', 'starts_on' => '', 'ends_on' => '', 'usage_limit' => '', 'per_mobile_limit' => '1', 'active' => '1', 'note' => '[T] টেস্ট'];
[$d, $e] = cp_clean_input($base);
chk($d !== null && $d['code'] === 'ZTBASE' && eqf($d['value'], 10) && eqf($d['max_discount'], 200) && eqf($d['min_order'], 500) && $d['per_mobile_limit'] === 1 && $d['usage_limit'] === null && $d['active'] === 1, 'সঠিক ইনপুট গ্রহণ');
foreach ([
  ['value' => '0'], ['value' => '-5'], ['value' => 'abc'], ['value' => '101'], ['value' => ['x']], ['type' => 'hack'], ['code' => 'a'],
  ['min_order' => '-1'], ['max_discount' => '0'], ['max_discount' => 'x'], ['starts_on' => '2026-13-40'], ['starts_on' => '2026-05-10', 'ends_on' => '2026-05-01'],
  ['usage_limit' => '0'], ['usage_limit' => '1.5'], ['per_mobile_limit' => '-2'], ['usage_limit' => 'abc'],
] as $patch) { [$d, $e] = cp_clean_input(array_merge($base, $patch)); chk($d === null && $e !== '', 'অবৈধ ইনপুট বাতিল: ' . json_encode($patch, JSON_UNESCAPED_UNICODE)); }
[$d] = cp_clean_input(array_merge($base, ['type' => 'fixed', 'value' => '1000001']));
chk($d === null, 'ফিক্সড ছাড় সীমার বেশি বাতিল');
[$d] = cp_clean_input(array_merge($base, ['type' => 'fixed', 'value' => '100', 'max_discount' => '50']));
chk($d !== null && $d['max_discount'] === null, 'ফিক্সডে "সর্বোচ্চ ছাড়" উপেক্ষা (null)');
[$d] = cp_clean_input(array_merge($base, ['min_order' => '']));
chk($d !== null && eqf($d['min_order'], 0), 'ফাঁকা সর্বনিম্ন অর্ডার = ০');

echo "\n=== সংরক্ষণ, ডুপ্লিকেট, মোছা ===\n";
[$ok, $msg, $id1] = cp_save($pdo, array_merge($base, ['code' => 'zt p10']));
chk($ok && $id1 > 0 && cp_find($pdo, 'ZTP10') !== null, 'কুপন তৈরি (কোড বড় হাতের ZTP10)');
[$ok] = cp_save($pdo, array_merge($base, ['code' => 'ZTP10']));
chk(!$ok, 'ডুপ্লিকেট কোড বাতিল');
[$ok] = cp_save($pdo, array_merge($base, ['code' => 'ZTP10', 'value' => '15']), $id1);
chk($ok && eqf(cp_find($pdo, 'ZTP10')['value'], 15), 'নিজের কোড রেখে আপডেট');
[$ok, $msg, $id2] = cp_save($pdo, array_merge($base, ['code' => 'ZTFIX', 'type' => 'fixed', 'value' => '100', 'min_order' => '0', 'per_mobile_limit' => '']));
chk($ok, 'ফিক্সড কুপন তৈরি');
[$ok] = cp_save($pdo, array_merge($base, ['code' => 'ZTFIX2']), $id2);
chk($ok && cp_find($pdo, 'ZTFIX') === null && cp_find($pdo, 'ZTFIX2') !== null, 'কোড বদলানো যায়');
cp_save($pdo, array_merge($base, ['code' => 'ZTFIX', 'type' => 'fixed', 'value' => '100', 'min_order' => '0', 'per_mobile_limit' => '']), $id2);

echo "\n=== ছাড়ের হিসাব ===\n";
cp_save($pdo, array_merge($base, ['code' => 'ZTP10', 'value' => '10', 'max_discount' => '', 'min_order' => '0', 'per_mobile_limit' => '']), $id1);
$r = cp_evaluate($pdo, 'zt p10', 1000);
chk($r['ok'] && eqf($r['discount'], 100), '১০% × ১০০০ = ১০০ (ছোট হাতের কোড ও স্পেস চলে)');
$r = cp_evaluate($pdo, 'ZTP10', 333.33);
chk($r['ok'] && eqf($r['discount'], 33.33), '১০% × ৩৩৩.৩৩ = ৩৩.৩৩ (দুই দশমিক)');
cp_save($pdo, array_merge($base, ['code' => 'ZTP10', 'value' => '50', 'max_discount' => '200', 'min_order' => '0', 'per_mobile_limit' => '']), $id1);
chk(eqf(cp_evaluate($pdo, 'ZTP10', 1000)['discount'], 200), '৫০% × ১০০০ = ৫০০ → সর্বোচ্চ ২০০-এ থামে');
chk(eqf(cp_evaluate($pdo, 'ZTP10', 300)['discount'], 150), 'সর্বোচ্চের নিচে ছাঁটা হয় না (৫০% × ৩০০ = ১৫০)');
chk(eqf(cp_evaluate($pdo, 'ZTFIX', 1000)['discount'], 100), 'ফিক্সড ১০০');
chk(eqf(cp_evaluate($pdo, 'ZTFIX', 60)['discount'], 60), 'ফিক্সড ১০০ কিন্তু সাবটোটাল ৬০ → ৬০ (সাবটোটালের বেশি নয়)');
chk(!cp_evaluate($pdo, 'ZTFIX', 0)['ok'], 'সাবটোটাল ০ হলে ছাড় হয় না');
chk(!cp_evaluate($pdo, 'ZTNOPE', 1000)['ok'] && cp_evaluate($pdo, 'ZTNOPE', 1000)['msg'] === 'কুপন কোড সঠিক নয়।', 'অজানা কোড');
chk(!cp_evaluate($pdo, '', 1000)['ok'] && !cp_evaluate($pdo, ['x'], 1000)['ok'], 'ফাঁকা ও অ্যারে কোড বাতিল');
chk(cp_describe(cp_find($pdo, 'ZTP10')) === '50% (max ৳200)' && cp_describe(cp_find($pdo, 'ZTFIX')) === '৳100', 'বর্ণনা-লেখা');

echo "\n=== সর্বনিম্ন অর্ডার ===\n";
cp_save($pdo, array_merge($base, ['code' => 'ZTMIN', 'value' => '10', 'max_discount' => '', 'min_order' => '500', 'per_mobile_limit' => '']));
$r = cp_evaluate($pdo, 'ZTMIN', 499.99);
chk(!$r['ok'] && strpos($r['msg'], '৳500') !== false, '৪৯৯.৯৯ < ৫০০ বাতিল, বার্তায় ৳500');
chk(cp_evaluate($pdo, 'ZTMIN', 500)['ok'], 'ঠিক ৫০০-এ চলে');

echo "\n=== তারিখ ও সক্রিয় ===\n";
$now = strtotime('2026-06-15 12:00:00');
cp_save($pdo, array_merge($base, ['code' => 'ZTDATE', 'min_order' => '0', 'per_mobile_limit' => '', 'starts_on' => '2026-06-10', 'ends_on' => '2026-06-20']));
chk(cp_evaluate($pdo, 'ZTDATE', 1000, null, $now)['ok'], 'মেয়াদের ভেতরে চলে');
chk(cp_evaluate($pdo, 'ZTDATE', 1000, null, strtotime('2026-06-10 00:00:00'))['ok'] && cp_evaluate($pdo, 'ZTDATE', 1000, null, strtotime('2026-06-20 23:59:59'))['ok'], 'শুরু ও শেষ দিনেও চলে (সীমা সহ)');
$r = cp_evaluate($pdo, 'ZTDATE', 1000, null, strtotime('2026-06-09 23:59:59'));
chk(!$r['ok'] && strpos($r['msg'], 'চালু হয়নি') !== false, 'শুরুর আগে চলে না');
$r = cp_evaluate($pdo, 'ZTDATE', 1000, null, strtotime('2026-06-21 00:00:01'));
chk(!$r['ok'] && strpos($r['msg'], 'মেয়াদ শেষ') !== false, 'শেষের পরে চলে না');
$cid = (int)cp_find($pdo, 'ZTDATE')['id'];
cp_toggle($pdo, $cid);
$r = cp_evaluate($pdo, 'ZTDATE', 1000, null, $now);
chk(!$r['ok'] && strpos($r['msg'], 'বন্ধ') !== false, 'বন্ধ করা কুপন চলে না');
cp_toggle($pdo, $cid);
chk(cp_evaluate($pdo, 'ZTDATE', 1000, null, $now)['ok'], 'আবার চালু করলে চলে');

echo "\n=== ব্যবহারের সীমা ও মোবাইল-সীমা ===\n";
$mkOrder = function ($code, $mobile, $status = 'pending') use ($pdo) {
  $pdo->prepare("INSERT INTO orders (order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, total, payment_method, status) VALUES (?,'[T] Coupon',?,'[T]','dhaka',0,1000,1000,'COD',?)")->execute([$code, $mobile, $status]);
  return (int)$pdo->lastInsertId();
};
cp_save($pdo, array_merge($base, ['code' => 'ZTLIM', 'value' => '10', 'max_discount' => '', 'min_order' => '0', 'usage_limit' => '2', 'per_mobile_limit' => '1']));
$lim = (int)cp_find($pdo, 'ZTLIM')['id'];
$o1 = $mkOrder('ORD99820001', '01711111111');
chk(cp_evaluate($pdo, 'ZTLIM', 1000, '01711111111')['ok'], 'ব্যবহারের আগে চলে');
chk(cp_redeem($pdo, $lim, $o1, '01711111111', 100), 'ব্যবহার রেকর্ড হয়');
chk(!cp_redeem($pdo, $lim, $o1, '01711111111', 100), 'একই অর্ডারে দ্বিতীয় রেকর্ড হয় না (unique)');
$r = cp_evaluate($pdo, 'ZTLIM', 1000, '01711111111');
chk(!$r['ok'] && strpos($r['msg'], 'এই মোবাইল') !== false, 'একই মোবাইলে আবার চলে না');
chk(cp_evaluate($pdo, 'ZTLIM', 1000, '01722222222')['ok'] && cp_evaluate($pdo, 'ZTLIM', 1000)['ok'], 'অন্য মোবাইলে ও মোবাইল-না-জানা অবস্থায় চলে');
$o2 = $mkOrder('ORD99820002', '01722222222');
cp_redeem($pdo, $lim, $o2, '01722222222', 100);
$r = cp_evaluate($pdo, 'ZTLIM', 1000, '01733333333');
chk(!$r['ok'] && strpos($r['msg'], 'সীমা শেষ') !== false, 'মোট সীমা (২) শেষ → নতুন মোবাইলেও চলে না');
chk(cp_used_count($pdo, $lim) === 2 && cp_used_count($pdo, $lim, '01711111111') === 1, 'গণনা: মোট ২, ওই মোবাইলে ১');
$pdo->exec("UPDATE orders SET status='cancelled' WHERE id=$o1");
chk(cp_used_count($pdo, $lim) === 1 && cp_evaluate($pdo, 'ZTLIM', 1000, '01711111111')['ok'], 'অর্ডার বাতিল হলে ব্যবহার ফাঁকা (আবার চলে)');
$pdo->exec("UPDATE orders SET status='pending' WHERE id=$o1");

echo "\n=== তালিকা ও মোছা ===\n";
$rows = array_values(array_filter(cp_list($pdo), fn($c) => $c['code'] === 'ZTLIM'));
chk(count($rows) === 1 && (int)$rows[0]['used'] === 2 && eqf($rows[0]['given'], 200), 'তালিকায় ব্যবহার ২, মোট ছাড় ২০০');
chk(cp_status($rows[0])[0] === 'Used up', 'স্ট্যাটাস Used up');
chk(cp_status(['active' => 1, 'ends_on' => '2020-01-01', 'starts_on' => null, 'usage_limit' => null])[0] === 'Expired' && cp_status(['active' => 0, 'ends_on' => null, 'starts_on' => null, 'usage_limit' => null])[0] === 'Off', 'স্ট্যাটাস Expired / Off');
[$ok, $msg] = cp_delete($pdo, $lim);
chk(!$ok && cp_find($pdo, 'ZTLIM') !== null, 'ব্যবহার-হওয়া কুপন মোছা যায় না');
[$ok] = cp_delete($pdo, $id2);
chk($ok && cp_find($pdo, 'ZTFIX') === null, 'অব্যবহৃত কুপন মোছা যায়');
[$ok] = cp_delete($pdo, 999999);
chk(!$ok, 'অজানা id মোছা যায় না');

cleanup($pdo);
chk((int)$pdo->query("SELECT COUNT(*) FROM coupons WHERE code LIKE 'ZT%'")->fetchColumn() === 0 && (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE order_code LIKE 'ORD9982%'")->fetchColumn() === 0, 'শেষে ফিক্সচার মুছেছে');
echo ($fail ? "$fail FAILED" : 'ALL PASS') . " ($pass passed)\n";
exit($fail ? 1 : 0);

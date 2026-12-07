<?php
/**
 * tools/test_reviews.php — রিভিউ লজিক (rv_*): নাম ঢাকা, রেটিং/লেখা/ছবির যেকোনো একটি, ছবির যাচাই, অটো-অনুমোদন, ছবির ঠিকানা
 * node tools/run_suite.js test_reviews.php
 * "[T] RVT" পণ্য/গ্রাহক নিজে বানায়-মোছে; settings.review_auto_approve শেষে আগের মানে ফেরায়।
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/reviews.php';

$pdo = get_pdo();
$pass = 0; $fail = 0;
function chk($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$origAuto = $pdo->query("SELECT `value` FROM settings WHERE `key`='review_auto_approve'")->fetchColumn();
$tmpDir = sys_get_temp_dir() . '/rvtest_' . bin2hex(random_bytes(3));
function cleanup(PDO $pdo, $origAuto, string $tmpDir) {
  $pdo->exec("DELETE FROM product_reviews WHERE product_id IN (SELECT id FROM products WHERE name LIKE '[T] RVT%')");
  $pdo->exec("DELETE FROM products WHERE name LIKE '[T] RVT%'");
  $pdo->exec("DELETE FROM customers WHERE name LIKE '[T] RVT%' OR mobile IN ('01733355511','01733355512','01733355513')");
  if ($origAuto === false) $pdo->exec("DELETE FROM settings WHERE `key`='review_auto_approve'");
  else $pdo->prepare("UPDATE settings SET `value`=? WHERE `key`='review_auto_approve'")->execute([$origAuto]);
  if (is_dir($tmpDir)) { foreach (glob($tmpDir . '/uploads/reviews/*') ?: [] as $f) @unlink($f); @rmdir($tmpDir . '/uploads/reviews'); @rmdir($tmpDir . '/uploads'); foreach (glob($tmpDir . '/*') ?: [] as $f) @unlink($f); @rmdir($tmpDir); }
}
cleanup($pdo, $origAuto, $tmpDir);
mkdir($tmpDir, 0777, true);

echo "\n=== নাম ঢাকা ===\n";
foreach ([['Rahim', 'R***'], ['রহিম', 'র***'], ['  Ali Khan ', 'A***'], ['ক্রিস্টিনা', 'ক***'], ['', 'গ***'], ['   ', 'গ***'], ['01711111111', 'গ***'], ['+880 1711-111111', 'গ***'], [null, 'গ***'], [['x'], 'গ***'], ['Z', 'Z***']] as [$in, $out]) {
  chk(rv_mask_name($in) === $out, 'rv_mask_name(' . json_encode($in, JSON_UNESCAPED_UNICODE) . ') = ' . $out);
}
chk(strpos(rv_mask_name('Rahim Uddin'), 'ahim') === false && strpos(rv_mask_name('Rahim Uddin'), 'Uddin') === false, 'বাকি অক্ষর কোথাও থাকে না');

echo "\n=== রেটিং ইনপুট ===\n";
foreach ([[1, 1], [5, 5], ['3', 3], [' 4 ', 4], [0, 0], ['0', 0], ['6', 0], [6, 0], [-1, 0], ['abc', 0], ['5.5', 0], ['', 0], [null, 0], [[5], 0], ['٣', 0]] as [$in, $out]) {
  chk(rv_rating($in) === $out, 'rv_rating(' . json_encode($in, JSON_UNESCAPED_UNICODE) . ') = ' . $out);
}

echo "\n=== ছবির ঠিকানা ===\n";
chk(rv_image_url('uploads/reviews/a.jpg') === BASE_URL . '/uploads/reviews/a.jpg', 'uploads/… → বেস-সহ পূর্ণ পথ (অ্যাডমিন ও পাবলিক দুই জায়গায় চলে)');
chk(rv_image_url('/uploads/reviews/a.jpg') === BASE_URL . '/uploads/reviews/a.jpg', 'শুরুতে / থাকলেও একই');
chk(rv_image_url('https://x.test/a.jpg') === 'https://x.test/a.jpg' && rv_image_url('') === '' && rv_image_url(null) === '', 'পূর্ণ URL অপরিবর্তিত; ফাঁকা → ফাঁকা');

echo "\n=== ফিক্সচার ===\n";
$pdo->exec("INSERT INTO products (name, price, stock, active) VALUES ('[T] RVT P', 100, 10, 1)");
$P = (int)$pdo->query("SELECT id FROM products WHERE name='[T] RVT P'")->fetchColumn();
$pdo->exec("INSERT INTO customers (mobile, name, password_hash, active) VALUES ('01733355511','[T] RVT Rahim','x',1), ('01733355512',NULL,'x',1), ('01733355513','01733355513','x',1)");
$cust = function ($m) use ($pdo) { return $pdo->query("SELECT id, name, mobile FROM customers WHERE mobile='$m'")->fetch(PDO::FETCH_ASSOC); };
$c1 = $cust('01733355511'); $c2 = $cust('01733355512'); $c3 = $cust('01733355513');
$png = function ($w = 40, $h = 40) use ($tmpDir) {
  $f = $tmpDir . '/' . bin2hex(random_bytes(3)) . '.png'; $im = imagecreatetruecolor($w, $h); imagepng($im, $f); imagedestroy($im);
  return ['name' => 'photo.png', 'type' => 'image/png', 'tmp_name' => $f, 'error' => 0, 'size' => filesize($f)];
};
$row = function ($cid) use ($pdo, $P) { return $pdo->query("SELECT * FROM product_reviews WHERE product_id=$P AND customer_id=$cid ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC); };
$count = function () use ($pdo, $P) { return (int)$pdo->query("SELECT COUNT(*) FROM product_reviews WHERE product_id=$P")->fetchColumn(); };
rv_set_auto_approve($pdo, false);

echo "\n=== যেকোনো একটি দিলেই রিভিউ (অটো-অনুমোদন বন্ধ) ===\n";
[$ok, $msg, $st] = rv_create($pdo, $c1, $P, '4', '', null, $tmpDir);
$r = $row($c1['id']);
chk($ok && $st === 'pending' && (int)$r['rating'] === 4 && $r['comment'] === '' && $r['image'] === null && $r['name'] === '[T] RVT Rahim' && strpos($msg, 'পর্যালোচনার পর') !== false, 'শুধু রেটিং: সফল, pending, লেখা ফাঁকা, ছবি নেই, নাম = অ্যাকাউন্টের নাম');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");
[$ok, $msg, $st] = rv_create($pdo, $c1, $P, '', 'খুব ভালো পণ্য', null, $tmpDir);
$r = $row($c1['id']);
chk($ok && (int)$r['rating'] === 0 && $r['comment'] === 'খুব ভালো পণ্য' && $r['image'] === null, 'শুধু লেখা: সফল, রেটিং ০ ("রেটিং নেই")');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");
$f = $png();
[$ok, $msg, $st] = rv_create($pdo, $c1, $P, '', '', $f, $tmpDir, 'copy');
$r = $row($c1['id']);
chk($ok && (int)$r['rating'] === 0 && $r['comment'] === '' && preg_match('~^uploads/reviews/rv_\d{14}_[0-9a-f]{6}\.png$~', (string)$r['image']) && is_file($tmpDir . '/' . basename($r['image'])), 'শুধু ছবি: সফল; ছবির পথ uploads/reviews/rv_….png; ফাইল সংরক্ষিত');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");
[$ok] = rv_create($pdo, $c1, $P, '5', 'চমৎকার', $png(), $tmpDir, 'copy');
$r = $row($c1['id']);
chk($ok && (int)$r['rating'] === 5 && $r['comment'] === 'চমৎকার' && $r['image'] !== null, 'তিনটিই দিলে: সব সংরক্ষিত');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");

echo "\n=== কিছুই না দিলে বাতিল ===\n";
foreach ([['', '', null], ['', '   ', null], ['0', "\n\t", null], ['9', '', null], ['abc', '', null], [null, null, null], ['', '', ['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]]] as [$rt, $cm, $fl]) {
  [$ok, $msg] = rv_create($pdo, $c1, $P, $rt, $cm, $fl, $tmpDir);
  chk(!$ok && strpos($msg, 'অন্তত একটি') !== false, 'বাতিল: রেটিং=' . json_encode($rt) . ' লেখা=' . json_encode($cm) . ' ফাইল=' . ($fl ? 'নেই' : 'null'));
}
chk($count() === 0, 'কোনো সারি তৈরি হয়নি');

echo "\n=== ছবির যাচাই ===\n";
$txt = $tmpDir . '/fake.png'; file_put_contents($txt, 'not an image at all');
[$ok, $msg] = rv_create($pdo, $c1, $P, '5', 'লেখা আছে', ['name' => 'fake.png', 'tmp_name' => $txt, 'error' => 0, 'size' => filesize($txt)], $tmpDir, 'copy');
chk(!$ok && strpos($msg, 'ছবি') !== false && $count() === 0, 'নকল ছবি → বাতিল (লেখা থাকলেও পুরো রিভিউ হয় না, গ্রাহক ঠিক করে আবার দেবে)');
$big = $png(); $big['size'] = 1024 * 1024 + 1;
[$ok, $msg] = rv_create($pdo, $c1, $P, '5', '', $big, $tmpDir, 'copy');
chk(!$ok && strpos($msg, '1MB') !== false && $count() === 0, '1MB-এর বেশি → বাতিল');
$gif = $tmpDir . '/a.gif'; $im = imagecreatetruecolor(10, 10); imagegif($im, $gif); imagedestroy($im);
[$ok] = rv_create($pdo, $c1, $P, '5', '', ['name' => 'a.gif', 'tmp_name' => $gif, 'error' => 0, 'size' => filesize($gif)], $tmpDir, 'copy');
chk(!$ok && $count() === 0, 'GIF (অনুমোদিত নয়) → বাতিল');
foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_TMP_DIR] as $code) {
  [$ok] = rv_create($pdo, $c1, $P, '5', 'লেখা', ['name' => 'x.png', 'tmp_name' => '', 'error' => $code, 'size' => 0], $tmpDir);
  chk(!$ok && $count() === 0, 'আপলোড ত্রুটি কোড ' . $code . ' → বাতিল');
}
[$ok] = rv_create($pdo, $c1, $P, '5', 'লেখা', ['name' => ['a'], 'tmp_name' => ['b'], 'error' => [0], 'size' => [1]], $tmpDir);
chk(!$ok && $count() === 0, 'অদ্ভুত ফাইল-অ্যারে (ভুয়া ফাইল): ক্র্যাশ নেই, বাতিল');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");
chk(count(glob($tmpDir . '/rv_*')) === 2, 'ব্যর্থ ক্ষেত্রে কোনো ছবি-ফাইল রয়ে যায়নি (শুধু আগের ২টি সফলের)');

echo "\n=== নাম ===\n";
[$ok] = rv_create($pdo, $c2, $P, '3', '', null, $tmpDir);
chk($row($c2['id'])['name'] === 'গ্রাহক', 'অ্যাকাউন্টে নাম না থাকলে "গ্রাহক"');
[$ok] = rv_create($pdo, $c3, $P, '3', '', null, $tmpDir);
chk($row($c3['id'])['name'] === 'গ্রাহক', 'নাম হিসেবে মোবাইল নম্বর থাকলে "গ্রাহক" (নম্বর সংরক্ষিত হয় না)');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");
$long = str_repeat('ক', 2500);
[$ok] = rv_create($pdo, $c1, $P, '', $long, null, $tmpDir);
chk(mb_strlen($row($c1['id'])['comment']) === 2000, 'লেখা সর্বোচ্চ ২০০০ অক্ষরে কাটা');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");

echo "\n=== অটো-অনুমোদন ===\n";
chk(rv_auto_approve($pdo) === false, 'শুরুতে বন্ধ (আমরা বন্ধ করেছি)');
chk(rv_set_auto_approve($pdo, true) && rv_auto_approve($pdo) === true, 'চালু করা যায়');
[$ok, $msg, $st] = rv_create($pdo, $c1, $P, '5', '', null, $tmpDir);
chk($ok && $st === 'approved' && $row($c1['id'])['status'] === 'approved' && strpos($msg, 'প্রকাশিত হয়েছে') !== false, 'চালু: সরাসরি approved, বার্তা "প্রকাশিত হয়েছে"');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");
chk(rv_set_auto_approve($pdo, false) && rv_auto_approve($pdo) === false, 'বন্ধ করা যায়');
[$ok, $msg, $st] = rv_create($pdo, $c1, $P, '5', '', null, $tmpDir);
chk($ok && $st === 'pending', 'বন্ধ: আবার pending');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");

echo "
=== একাধিক ছবি (সর্বোচ্চ ৩) ===
";
$multi = function (array $fs) { $o = ['name' => [], 'type' => [], 'tmp_name' => [], 'error' => [], 'size' => []]; foreach ($fs as $f) foreach ($o as $k => $_) $o[$k][] = $f[$k]; return $o; };
$before = count(glob($tmpDir . '/rv_*'));
[$ok, $msg] = rv_create($pdo, $c1, $P, '', '', $multi([$png(), $png(), $png()]), $tmpDir, 'copy');
$r = $row($c1['id']);
chk($ok && count(rv_images($r['image'])) === 3 && count(glob($tmpDir . '/rv_*')) === $before + 3, '৩টি ছবি: সব সংরক্ষিত, ৩টি পথ আলাদা করে রাখা');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");
$before = count(glob($tmpDir . '/rv_*'));
[$ok, $msg] = rv_create($pdo, $c1, $P, '5', 'লেখা', $multi([$png(), $png(), $png(), $png()]), $tmpDir, 'copy');
chk(!$ok && strpos($msg, '3টি') !== false && $count() === 0 && count(glob($tmpDir . '/rv_*')) === $before, '৪টি ছবি → বাতিল, কোনো ফাইল রয়ে যায়নি');
$bad = $png(); $bad['size'] = 1024 * 1024 + 1;
$before = count(glob($tmpDir . '/rv_*'));
[$ok, $msg] = rv_create($pdo, $c1, $P, '5', '', $multi([$png(), $bad]), $tmpDir, 'copy');
chk(!$ok && $count() === 0 && count(glob($tmpDir . '/rv_*')) === $before, 'একটি ছবি বড় হলে পুরোটা বাতিল, আগে সরানো ছবিও মুছে যায়');
chk(rv_images('') === [] && rv_images(null) === [] && rv_images('a|b|') === ['a', 'b'] && rv_images('uploads/reviews/x.png') === ['uploads/reviews/x.png'], 'rv_images: ফাঁকা, একক ও "|" দিয়ে আলাদা মান');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");

echo "
=== মোছার সময় ছবি মোছা ===
";
@mkdir($tmpDir . '/uploads/reviews', 0777, true);
$fx = $tmpDir . '/uploads/reviews/rv_99999999999999_abcdef.png';
file_put_contents($fx, 'x');
$ins = $pdo->prepare("INSERT INTO product_reviews(product_id, customer_id, name, rating, comment, image, status) VALUES (?,?,?,?,?,?,?)");
$ins->execute([$P, $c1['id'], 'X', 4, '', 'uploads/reviews/rv_99999999999999_abcdef.png', 'approved']);
$rid = (int)$pdo->lastInsertId();
chk(rv_delete($pdo, $rid, $tmpDir) === true && !is_file($fx) && !$pdo->query("SELECT 1 FROM product_reviews WHERE id=$rid")->fetchColumn(), 'রিভিউ মুছলে সারি ও ছবির ফাইল দুটোই যায়');
$keep = $tmpDir . '/keep.png';
file_put_contents($keep, 'x');
$ins->execute([$P, $c1['id'], 'X', 4, '', '../keep.png', 'approved']);
$rid = (int)$pdo->lastInsertId();
chk(rv_delete($pdo, $rid, $tmpDir . '/uploads') === true && is_file($keep), 'অবৈধ/বাইরের পথ থাকলে ফাইল মোছে না, সারি মোছে');
@mkdir($tmpDir . '/uploads/reviews', 0777, true);
$fa = $tmpDir . '/uploads/reviews/rv_11111111111111_aaaaaa.png'; $fb = $tmpDir . '/uploads/reviews/rv_22222222222222_bbbbbb.jpg';
file_put_contents($fa, 'x'); file_put_contents($fb, 'x');
$ins->execute([$P, $c1['id'], 'X', 4, '', 'uploads/reviews/rv_11111111111111_aaaaaa.png|uploads/reviews/rv_22222222222222_bbbbbb.jpg', 'approved']);
$rid = (int)$pdo->lastInsertId();
chk(rv_delete($pdo, $rid, $tmpDir) === true && !is_file($fa) && !is_file($fb), 'একাধিক ছবির রিভিউ মুছলে সব ছবি মোছে');
chk(rv_delete($pdo, 999999999, $tmpDir) === false, 'নেই এমন আইডি → false');
$pdo->exec("DELETE FROM product_reviews WHERE product_id=$P");

cleanup($pdo, $origAuto, $tmpDir);
chk((int)$pdo->query("SELECT COUNT(*) FROM products WHERE name LIKE '[T] RVT%'")->fetchColumn() === 0 && !is_dir($tmpDir)
  && (string)$pdo->query("SELECT `value` FROM settings WHERE `key`='review_auto_approve'")->fetchColumn() === (string)($origAuto === false ? '' : $origAuto), 'শেষে ফিক্সচার মুছেছে, অটো-অনুমোদনের সেটিং আগের মানে');
echo ($fail ? "$fail FAILED" : 'ALL PASS') . " ($pass passed)\n";
exit($fail ? 1 : 0);

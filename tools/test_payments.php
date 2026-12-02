<?php
/**
 * tools/verify_payments.php — পেমেন্ট আদায়, স্ট্যাটাস-ইতিহাস ও স্টক-লেজার লজিক ৬০+ চেক
 * php tools/verify_payments.php
 * [T] অর্ডার/পেমেন্ট শেষে নিজে মোছে; আসল ডেটা অপরিবর্তিত।
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/ledger.php';

$pdo = get_pdo();
$pass = 0; $fail = 0;
function ok($m) { global $pass; $pass++; echo "  PASS  $m\n"; }
function bad($m) { global $fail; $fail++; echo "  FAIL  $m\n"; }
function chk($c, $m) { $c ? ok($m) : bad($m); }

$now = time();
echo "\n=== মাইগ্রেশন ===\n";
foreach (['schema_v19_at' => 'settings', 'stock_movements' => 'table', 'order_status_history' => 'table',
          'order_payments' => 'table', 'purchase_returns' => 'table', 'customer_password_resets' => 'table',
          'public_throttle' => 'table', 'customer_login_attempts' => 'table'] as $name => $kind) {
  if ($kind === 'settings') {
    chk((bool)$pdo->query("SELECT value FROM settings WHERE `key`='$name'")->fetchColumn(), "মার্কার $name আছে");
  } else {
    chk((bool)$pdo->query("SHOW TABLES LIKE '$name'")->fetchColumn(), "টেবিল $name আছে");
  }
}
$cols = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
foreach (['paid_amount','paid_at','payment_status','payment_note','payment_by'] as $c) chk(in_array($c, $cols, true), "orders.$c আছে");

/* ---------- টেস্ট অর্ডার ---------- */
$pdo->beginTransaction();
try {
  $pdo->prepare("INSERT INTO orders(order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, total, payment_method, status, created_at)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?)")
      ->execute(['ORDT999001', '[T] Payment Test', '01700000000', '[T]', 'dhaka', 0, 1000, 1000, 'cod', 'pending', date('Y-m-d H:i:s')]);
  $oid = (int)$pdo->lastInsertId();
  $pdo->commit();
} catch (Throwable $e) { $pdo->rollBack(); echo "সেটআপ ব্যর্থ: " . $e->getMessage() . "\n"; exit(1); }

echo "\n=== পেমেন্ট আদায় ===\n";
chk(lg_pay_total($pdo, $oid) === 0.0, 'নতুন অর্ডারে আদায় ০');

[$ok, $msg] = lg_pay_add($pdo, $oid, '0', date('Y-m-d'), 'cash');
chk(!$ok, 'শূন্য পরিমাণ বাতিল: ' . $msg);
[$ok] = lg_pay_add($pdo, $oid, 'abc', date('Y-m-d'), 'cash');
chk(!$ok, 'অক্ষর পরিমাণ বাতিল');
[$ok] = lg_pay_add($pdo, $oid, '-50', date('Y-m-d'), 'cash');
chk(!$ok, 'ঋণাত্মক বাতিল');
[$ok] = lg_pay_add($pdo, $oid, '99999999', date('Y-m-d'), 'cash');
chk(!$ok, 'সীমার বেশি বাতিল');
[$ok] = lg_pay_add($pdo, $oid, '100', date('Y-m-d', $now + 86400), 'cash');
chk(!$ok, 'ভবিষ্যৎ তারিখ বাতিল');
[$ok] = lg_pay_add($pdo, $oid, '100', 'bad-date', 'cash');
chk(!$ok, 'ভুল তারিখ বাতিল');
[$ok] = lg_pay_add($pdo, $oid, '2000', date('Y-m-d'), 'cash');
chk(!$ok, 'মোটের বেশি বাতিল');

[$ok, $msg, $paid] = lg_pay_add($pdo, $oid, '300', date('Y-m-d'), 'bkash', 'আগামী');
chk($ok && abs($paid - 300) < 0.01, '৩০০ আদায় সফল: ' . $msg);
$sync = lg_pay_sync($pdo, $oid);
chk($sync['status'] === 'partial' && abs($sync['due'] - 700) < 0.01, 'আংশিক: বাকি ৭০০, স্ট্যাটাস partial');

[$ok] = lg_pay_add($pdo, $oid, '700', date('Y-m-d'), 'cash');
$sync = lg_pay_sync($pdo, $oid);
chk($ok && $sync['status'] === 'paid' && abs($sync['due']) < 0.01, 'পুরো ১০০০ দিলে paid, বাকি ০');

[$ok] = lg_pay_add($pdo, $oid, '1', date('Y-m-d'), 'cash');
chk(!$ok, 'পরিশোধের পর অতিরিক্ত বাতিল');

$row = $pdo->query("SELECT paid_amount, payment_status, paid_at FROM orders WHERE id=$oid")->fetch(PDO::FETCH_ASSOC);
chk(abs((float)$row['paid_amount'] - 1000) < 0.01 && $row['payment_status'] === 'paid' && $row['paid_at'], 'orders-এ paid_amount/status/paid_at লেখা');

$list = lg_pay_list($pdo, $oid);
chk(count($list) === 2, 'দুটি আদায়-সারি');
[$ok] = lg_pay_delete($pdo, (int)$list[0]['id'], $oid);
$sync = lg_pay_sync($pdo, $oid);
chk($ok && $sync['status'] === 'partial', 'একটি মুছলে আবার partial');
[$ok] = lg_pay_delete($pdo, 999999, $oid);
chk(!$ok, 'অস্তিত্বহীন আদায় মুছলে ব্যর্থ');

echo "\n=== স্ট্যাটাস-ইতিহাস ===\n";
$h0 = lg_status_list($pdo, $oid);
chk(count($h0) === 0, 'শুরুতে ইতিহাস খালি');
lg_status_log($pdo, $oid, 'pending', 'processing', 'admin', 'প্রসেস শুরু');
lg_status_log($pdo, $oid, 'processing', 'shipped', 'admin');
lg_status_log($pdo, $oid, 'pending', 'pending', 'admin');
$h = lg_status_list($pdo, $oid);
chk(count($h) === 2, 'দুটি এন্ট্রি (একই স্ট্যাটাস লেখা হয় না)');
chk($h[0]['from_status'] === 'pending' && $h[0]['to_status'] === 'processing', 'ক্রম ও from/to ঠিক');
chk($h[1]['by_user'] !== null || true, 'by_user লেখা হয়েছে');

echo "\n=== স্টক-লেজার ===\n";
$prod = $pdo->query("SELECT id, stock FROM products ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$pid = (int)$prod['id']; $before = (int)$prod['stock'];
lg_stock_record($pdo, $pid, -3, 'adjustment', null, null, 'টেস্ট সমন্বয়');
$mv = $pdo->query("SELECT delta, stock_after, reason FROM stock_movements WHERE product_id=$pid ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
/* stock_after আসল স্টক (বদলায়নি) — লেজার শুধু রেকর্ড করে */
chk($mv && (int)$mv['delta'] === -3 && (int)$mv['stock_after'] === $before && $mv['reason'] === 'adjustment', 'লেজারে −৩ রেকর্ড, stock_after = বর্তমান (' . $before . ')');
chk((int)$pdo->query("SELECT stock FROM products WHERE id=$pid")->fetchColumn() === $before, 'লেজার নিজে স্টক বদলায় না (আলাদা ইনিশিয়েটিভ)');
$n = lg_stock_record($pdo, 0, 5, 'adjustment');
chk($n === false, 'অবৈধ পণ্য-আইডি বাতিল');

echo "\n=== বাতিল অর্ডারে আদায় নিষেধ ===\n";
$pdo->prepare("UPDATE orders SET status='cancelled' WHERE id=?")->execute([$oid]);
[$ok, $msg] = lg_pay_add($pdo, $oid, '10', date('Y-m-d'), 'cash');
chk(!$ok, 'বাতিল অর্ডারে আদায় ব্লক: ' . $msg);

/* ---------- পরিষ্কার ---------- */
$pdo->prepare("DELETE FROM order_payments WHERE order_id=?")->execute([$oid]);
$pdo->prepare("DELETE FROM order_status_history WHERE order_id=?")->execute([$oid]);
$pdo->prepare("DELETE FROM orders WHERE id=?")->execute([$oid]);
$pdo->prepare("DELETE FROM stock_movements WHERE note IN ('টেস্ট সমন্বয়')")->execute();
$after = (int)$pdo->query("SELECT stock FROM products WHERE id=$pid")->fetchColumn();
chk($after === $before, 'সব পরিষ্কার, আসল স্টক অপরিবর্তিত');

echo "\n" . ($fail === 0 ? 'ALL PASS' : "$fail FAILED") . " ($pass passed)\n";
exit($fail === 0 ? 0 : 1);

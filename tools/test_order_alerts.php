<?php
/**
 * tools/test_order_alerts.php — নতুন অর্ডারের নোটিফিকেশন লজিক (na_*): মাইগ্রেশন, গণনা, তালিকা, দেখা-চিহ্ন
 * node tools/run_suite.js test_order_alerts.php
 * ORD9983xxxx অর্ডার নিজে বানায়-মোছে; আসল অর্ডারের "দেখা" অবস্থা শেষে আগের মতো ফেরায়।
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/order_alerts.php';

$pdo = get_pdo();
$pass = 0; $fail = 0;
function chk($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$realUnseen = $pdo->query("SELECT id FROM orders WHERE admin_seen_at IS NULL AND order_code NOT LIKE 'ORD9983%'")->fetchAll(PDO::FETCH_COLUMN);
function cleanup(PDO $pdo, array $realUnseen) {
  $pdo->exec("DELETE FROM orders WHERE order_code LIKE 'ORD9983%'");
  $pdo->exec("UPDATE orders SET admin_seen_at = created_at WHERE admin_seen_at IS NULL");
  if ($realUnseen) $pdo->exec("UPDATE orders SET admin_seen_at = NULL WHERE id IN (" . implode(',', array_map('intval', $realUnseen)) . ")");
}
cleanup($pdo, $realUnseen);

echo "\n=== মাইগ্রেশন ===\n";
chk((bool)$pdo->query("SELECT value FROM settings WHERE `key`='schema_v22_at'")->fetchColumn(), 'মার্কার schema_v22_at');
chk((bool)$pdo->query("SHOW COLUMNS FROM orders LIKE 'admin_seen_at'")->fetchColumn(), 'orders.admin_seen_at আছে');
chk((bool)$pdo->query("SHOW INDEX FROM orders WHERE Key_name='idx_orders_unseen'")->fetch(), 'ইনডেক্স idx_orders_unseen আছে');
$beforeSeen = $pdo->query("SELECT admin_seen_at FROM orders ORDER BY id LIMIT 1")->fetchColumn();
chk(ensure_estore_schema_v22($pdo, true) && na_ready($pdo), 'মাইগ্রেশন আবার চালালে ত্রুটি নেই');
chk($pdo->query("SELECT admin_seen_at FROM orders ORDER BY id LIMIT 1")->fetchColumn() === $beforeSeen, 'আবার চালালে আগের "দেখা" অবস্থা বদলায় না');

echo "\n=== গণনা ও তালিকা ===\n";
$base = na_unseen_count($pdo);
$latestBefore = na_latest_id($pdo);
$mk = function ($code, $name, $total) use ($pdo) {
  $pdo->prepare("INSERT INTO orders (order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, total, payment_method, status) VALUES (?,?,'01700000000','[T]','dhaka',0,?,?,'COD','pending')")->execute([$code, $name, $total, $total]);
  return (int)$pdo->lastInsertId();
};
$ids = [];
for ($i = 1; $i <= 10; $i++) $ids[$i] = $mk(sprintf('ORD99830%03d', $i), '[T] Alert ' . $i, 100 * $i);
chk(na_unseen_count($pdo) === $base + 10, 'নতুন ১০টি অর্ডারে গণনা +১০ (নতুন অর্ডার ডিফল্টে "না-দেখা")');
chk(na_latest_id($pdo) === $ids[10] && $ids[10] > $latestBefore, 'latest_id = সবচেয়ে নতুন অর্ডারের id');
$l = na_latest($pdo, 8);
chk(count($l) === 8 && $l[0]['id'] === $ids[10] && $l[0]['code'] === 'ORD99830010' && $l[0]['name'] === '[T] Alert 10' && abs($l[0]['total'] - 1000) < 0.01, 'সর্বশেষ ৮টি, সবচেয়ে নতুন আগে, কোড/নাম/টাকা ঠিক');
chk(count(na_latest($pdo, 3)) === 3 && count(na_latest($pdo, 0)) === 1 && count(na_latest($pdo, 999)) <= 30, 'limit সীমার ভেতরে (৩ → ৩; ০ → ১; অনেক বড় → ≤৩০)');

echo "\n=== দেখা-চিহ্ন ===\n";
na_mark_seen($pdo, $ids[10]);
chk(na_unseen_count($pdo) === $base + 9 && na_latest($pdo, 1)[0]['id'] === $ids[9], 'একটি দেখলে গণনা −১ ও তালিকা থেকে বাদ');
na_mark_seen($pdo, $ids[10]);
chk(na_unseen_count($pdo) === $base + 9, 'একই অর্ডার আবার খুললে গণনা বদলায় না');
$firstSeen = $pdo->query("SELECT admin_seen_at FROM orders WHERE id=" . $ids[10])->fetchColumn();
usleep(1100000); na_mark_seen($pdo, $ids[10]);
chk($pdo->query("SELECT admin_seen_at FROM orders WHERE id=" . $ids[10])->fetchColumn() === $firstSeen, 'দেখার সময় প্রথমবারেরটাই থাকে');
na_mark_seen($pdo, 0); na_mark_seen($pdo, -5); na_mark_seen($pdo, 99999999);
chk(na_unseen_count($pdo) === $base + 9, 'অবৈধ/অজানা id-তে ক্ষতি নেই');
$n = na_mark_all($pdo);
chk($n === $base + 9 && na_unseen_count($pdo) === 0 && na_latest($pdo) === [], 'Mark all: সব দেখা (' . $n . 'টি), গণনা ০, তালিকা ফাঁকা');
chk(na_mark_all($pdo) === 0, 'আবার Mark all-এ কিছু বদলায় না');
chk(na_latest_id($pdo) === $ids[10], 'দেখা হলেও latest_id একই (শব্দ-সংকেত শুধু নতুন অর্ডারে বাড়ে)');
$new = $mk('ORD99830011', '[T] Alert 11', 50);
chk(na_unseen_count($pdo) === 1 && na_latest_id($pdo) === $new && na_latest($pdo, 5)[0]['id'] === $new, 'এরপর নতুন অর্ডার এলে গণনা ১, latest_id বাড়ে');
$pdo->exec("UPDATE orders SET status='cancelled' WHERE id=$new");
chk(na_unseen_count($pdo) === 1, 'বাতিল হলেও না-দেখা থাকে (অ্যাডমিনকে জানা দরকার)');

cleanup($pdo, $realUnseen);
chk((int)$pdo->query("SELECT COUNT(*) FROM orders WHERE order_code LIKE 'ORD9983%'")->fetchColumn() === 0 && na_unseen_count($pdo) === count($realUnseen), 'শেষে ফিক্সচার মুছেছে, আসল অর্ডারের "দেখা" অবস্থা আগের মতো');
echo ($fail ? "$fail FAILED" : 'ALL PASS') . " ($pass passed)\n";
exit($fail ? 1 : 0);

<?php
/**
 * tools/test_returns.php — গ্রাহক ফেরত/রিফান্ড লজিক (cr_*): যাচাই, স্টক, ডিসকাউন্টের আনুপাতিক ভাগ, রিফান্ড, বাতিল, রিপোর্টে প্রভাব
 * node tools/run_suite.js test_returns.php
 * [T] পণ্য ও ORD9980xxxx অর্ডার (২০১৯ সাল) নিজে বানায়-মোছে; আসল ডেটা অপরিবর্তিত।
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/returns.php';
require_once __DIR__ . '/../includes/finance.php';

$pdo = get_pdo();
$pass = 0; $fail = 0;
function chk($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }
function eqf($a, $b) { return abs((float)$a - (float)$b) < 0.005; }

function cleanup(PDO $pdo) {
  $ids = $pdo->query("SELECT id FROM orders WHERE order_code LIKE 'ORD9980%'")->fetchAll(PDO::FETCH_COLUMN);
  $pids = $pdo->query("SELECT id FROM products WHERE name LIKE '[T] RT%'")->fetchAll(PDO::FETCH_COLUMN);
  if ($ids) {
    $in = implode(',', array_map('intval', $ids));
    $pdo->exec("DELETE FROM customer_return_items WHERE return_id IN (SELECT id FROM customer_returns WHERE order_id IN ($in))");
    $pdo->exec("DELETE FROM customer_returns WHERE order_id IN ($in)");
    $pdo->exec("DELETE FROM order_payments WHERE order_id IN ($in)");
    $pdo->exec("DELETE FROM order_status_history WHERE order_id IN ($in)");
    $pdo->exec("DELETE FROM order_items WHERE order_id IN ($in)");
    $pdo->exec("DELETE FROM orders WHERE id IN ($in)");
  }
  if ($pids) {
    $in = implode(',', array_map('intval', $pids));
    $pdo->exec("DELETE FROM stock_movements WHERE product_id IN ($in)");
    $pdo->exec("DELETE FROM products WHERE id IN ($in)");
  }
}
cleanup($pdo);

echo "\n=== মাইগ্রেশন ===\n";
chk((bool)$pdo->query("SELECT value FROM settings WHERE `key`='schema_v20_at'")->fetchColumn(), 'মার্কার schema_v20_at আছে');
chk((bool)$pdo->query("SHOW TABLES LIKE 'customer_returns'")->fetchColumn() && (bool)$pdo->query("SHOW TABLES LIKE 'customer_return_items'")->fetchColumn(), 'দুটি টেবিল আছে');
$cols = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
chk(in_array('returned_amount', $cols, true) && in_array('refunded_amount', $cols, true), 'orders.returned_amount/refunded_amount আছে');
chk(ensure_estore_schema_v20($pdo, true), 'মাইগ্রেশন আবার চালালে ত্রুটি নেই (idempotent)');
chk(cr_ready($pdo), 'cr_ready() সত্য');

/* ---------- ফিক্সচার ---------- */
$pdo->exec("INSERT INTO products (name, price, stock, active, cost_price) VALUES ('[T] RT P1', 100, 10, 1, 40), ('[T] RT P2', 200, 10, 1, NULL)");
$P1 = (int)$pdo->query("SELECT id FROM products WHERE name='[T] RT P1'")->fetchColumn();
$P2 = (int)$pdo->query("SELECT id FROM products WHERE name='[T] RT P2'")->fetchColumn();
$mkOrder = function ($code, $sub, $disc, $ship, $status, $when) use ($pdo) {
  $total = $sub - $disc + $ship;
  $pdo->prepare("INSERT INTO orders (order_code, customer_name, mobile, address, shipping_area, shipping_fee, subtotal, discount, total, payment_method, status, created_at)
                 VALUES (?,'[T] Return','01700000000','[T]','dhaka',?,?,?,?,'COD',?,?)")->execute([$code, $ship, $sub, $disc, $total, $status, $when]);
  return (int)$pdo->lastInsertId();
};
$mkItem = function ($oid, $pid, $qty, $price, $cost) use ($pdo) {
  $pdo->prepare("INSERT INTO order_items (order_id, product_id, qty, price, cost) VALUES (?,?,?,?,?)")->execute([$oid, $pid, $qty, $price, $cost]);
  return (int)$pdo->lastInsertId();
};
$stock = function ($pid) use ($pdo) { return (int)$pdo->query("SELECT stock FROM products WHERE id=" . (int)$pid)->fetchColumn(); };
$ord = function ($oid) use ($pdo) { return $pdo->query("SELECT * FROM orders WHERE id=" . (int)$oid)->fetch(PDO::FETCH_ASSOC); };

/* A: P1×4 + P2×3 = ১০০০, ডিসকাউন্ট ১০০ (১০%), ডেলিভারি ৫০ → মোট ৯৫০, পূর্ণ আদায় */
$A = $mkOrder('ORD99800001', 1000, 100, 50, 'delivered', '2019-04-05 10:00:00');
$A1 = $mkItem($A, $P1, 4, 100, 40);
$A2 = $mkItem($A, $P2, 3, 200, null);
lg_pay_add($pdo, $A, 950, '2019-04-06', 'cash');
$pending = $mkOrder('ORD99800002', 200, 0, 0, 'pending', '2019-04-05 11:00:00');
$P0 = $mkItem($pending, $P1, 2, 100, 40);
$cancelled = $mkOrder('ORD99800003', 200, 0, 0, 'cancelled', '2019-04-05 12:00:00');
$C0 = $mkItem($cancelled, $P1, 2, 100, 40);
$B = $mkOrder('ORD99800004', 200, 0, 0, 'delivered', '2019-04-07 10:00:00');
$B1 = $mkItem($B, $P1, 2, 100, 40);
lg_pay_add($pdo, $B, 200, '2019-04-08', 'bkash');

echo "\n=== ফেরতযোগ্য পরিমাণ ও ডিসকাউন্ট-বাদ দাম ===\n";
$items = cr_items($pdo, $A);
chk($items[$A1]['remaining'] === 4 && $items[$A2]['remaining'] === 3, 'শুরুতে বাকি ৪ ও ৩');
chk(eqf($items[$A1]['unit_net'], 90) && eqf($items[$A2]['unit_net'], 180), '১০% ডিসকাউন্ট বাদে একক দাম ৯০ ও ১৮০');
chk(cr_items($pdo, 999999) === [], 'অজানা অর্ডারে খালি');

echo "\n=== যাচাই (কিছুই সংরক্ষণ হয় না) ===\n";
$s0 = $stock($P1);
foreach (['', '   ', 'ক'] as $badReason) {
  [$ok, $msg] = cr_create($pdo, $A, [$A1 => ['qty' => 1, 'restock' => true]], $badReason);
  chk(!$ok && strpos($msg, 'কারণ') !== false, 'কারণ ছাড়া/১ অক্ষরের কারণে ফেরত বাতিল: ' . json_encode($badReason));
}
[$ok, $msg] = cr_create($pdo, $pending, [$P0 => ['qty' => 1, 'restock' => true]], 'কারণ');
chk(!$ok && strpos($msg, 'Delivered') !== false, 'pending অর্ডারে ফেরত নয়');
[$ok] = cr_create($pdo, $cancelled, [$C0 => ['qty' => 1, 'restock' => true]], 'কারণ');
chk(!$ok, 'cancelled অর্ডারে ফেরত নয়');
[$ok] = cr_create($pdo, $A, [], 'কারণ');
chk(!$ok, 'কোনো পণ্য না বাছলে বাতিল');
[$ok] = cr_create($pdo, $A, [$A1 => ['qty' => 0, 'restock' => true]], 'কারণ');
chk(!$ok, 'পরিমাণ ০ হলে বাতিল');
foreach (['-1', 'abc', '1.5', [1], ''] as $bad) {
  [$ok] = cr_create($pdo, $A, [$A1 => ['qty' => $bad, 'restock' => true]], 'কারণ');
  chk(!$ok, 'অবৈধ পরিমাণ বাতিল: ' . json_encode($bad));
}
[$ok, $msg] = cr_create($pdo, $A, [$A1 => ['qty' => 5, 'restock' => true]], 'কারণ');
chk(!$ok && strpos($msg, '4') !== false, 'বাকির (৪) বেশি বাতিল: ' . $msg);
[$ok] = cr_create($pdo, $A, [$P0 => ['qty' => 1, 'restock' => true]], 'কারণ');
chk(!$ok, 'অন্য অর্ডারের আইটেম বাতিল');
[$ok] = cr_create($pdo, $A, [$A1 => ['qty' => 1, 'restock' => true]], 'কারণ', '99999');
chk(!$ok, 'আদায়ের (৯৫০) বেশি রিফান্ড বাতিল');
[$ok, $msg] = cr_create($pdo, $A, [$A1 => ['qty' => 1, 'restock' => true]], 'কারণ', '91');
chk(!$ok && strpos($msg, '90') !== false, 'ফেরত-মূল্যের (৯০) চেয়ে বেশি রিফান্ড বাতিল: ' . $msg);
[$ok] = cr_create($pdo, $A, [$A1 => ['qty' => 1, 'restock' => true]], 'কারণ', '-5');
chk(!$ok, 'ঋণাত্মক রিফান্ড বাতিল');
[$ok] = cr_create($pdo, $A, [$A1 => ['qty' => 1, 'restock' => true]], 'কারণ', 'abc');
chk(!$ok, 'লেখা রিফান্ড বাতিল');
[$ok] = cr_create($pdo, $A, [$A1 => ['qty' => 1, 'restock' => true]], 'কারণ', '10', 'hack');
chk(!$ok, 'অজানা মাধ্যম বাতিল');
[$ok] = cr_create($pdo, $A, [$A1 => ['qty' => 1, 'restock' => true]], 'কারণ', '10', 'cash', '', '2999-01-01');
chk(!$ok, 'ভবিষ্যতের তারিখ বাতিল');
[$ok] = cr_create($pdo, $A, [$A1 => ['qty' => 1, 'restock' => true]], 'কারণ', '10', 'cash', '', 'bad');
chk(!$ok, 'ভুল তারিখ বাতিল');
chk(!cr_has_returns($pdo, $A) && $stock($P1) === $s0 && eqf($ord($A)['returned_amount'], 0), 'এত বাতিলের পরও কিছু বদলায়নি');

echo "\n=== আংশিক ফেরত (ভালো অবস্থা → স্টকে ফেরে) ===\n";
[$ok, $msg, $r1] = cr_create($pdo, $A, [(string)$A1 => ['qty' => '1', 'restock' => true]], 'ছোট হয়েছে', '90', 'cash', 'নগদ ফেরত', '2019-04-10', strtotime('2019-04-10 12:00:00'));
chk($ok && $r1 > 0, 'P1 ×১ ফেরত সংরক্ষণ (স্ট্রিং কী/পরিমাণও চলে): ' . $msg);
$o = $ord($A);
chk($stock($P1) === $s0 + 1, 'স্টক +১');
chk(eqf($o['returned_amount'], 90) && eqf($o['refunded_amount'], 90), 'orders.returned=৯০, refunded=৯০');
chk(eqf($o['paid_amount'], 950), 'paid_amount (মোট আদায়) ৯৫০ অপরিবর্তিত');
$m = lg_order_money($pdo, $A);
chk(eqf($m['net_total'], 860) && eqf($m['net_paid'], 860) && eqf($m['due'], 0) && $o['payment_status'] === 'paid', 'নিট মোট ৮৬০, নিট আদায় ৮৬০, বাকি ০, স্ট্যাটাস paid');
chk(eqf($o['total'], 950), 'orders.total (মূল) বদলায়নি');
$row = $pdo->query("SELECT * FROM customer_return_items WHERE return_id=$r1")->fetch(PDO::FETCH_ASSOC);
chk((int)$row['qty'] === 1 && eqf($row['line_gross'], 100) && eqf($row['line_total'], 90) && eqf($row['unit_cost'], 40) && (int)$row['restock'] === 1, 'ফেরত-আইটেম: গ্রস ১০০, নিট ৯০, ক্রয়মূল্য ৪০ snapshot, restock');
chk((int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE ref_type='customer_return' AND ref_id=$r1 AND reason='return_customer' AND delta=1")->fetchColumn() === 1, 'স্টক-লেজারে return_customer সারি');
chk(cr_items($pdo, $A)[$A1]['remaining'] === 3, 'P1-এর বাকি এখন ৩');

echo "\n=== নষ্ট পণ্য (স্টকে ফেরে না), রিফান্ড বাকি ===\n";
$s2 = $stock($P2);
[$ok, $msg, $r2] = cr_create($pdo, $A, [$A2 => ['qty' => 1, 'restock' => false]], 'নষ্ট', '0', '', '', '2019-04-11', strtotime('2019-04-11 12:00:00'));
chk($ok, 'P2 ×১ নষ্ট ফেরত: ' . $msg);
$o = $ord($A);
chk($stock($P2) === $s2, 'নষ্ট পণ্যে স্টক বদলায়নি');
chk(eqf($o['returned_amount'], 270) && eqf($o['refunded_amount'], 90), 'ফেরত মোট ২৭০ (৯০+১৮০), রিফান্ড ৯০');
$m = lg_order_money($pdo, $A);
chk(eqf($m['net_total'], 680) && eqf($m['net_paid'], 860) && eqf($m['due'], 0), 'নিট মোট ৬৮০, নিট আদায় ৮৬০ → রিফান্ড বাকি ১৮০, বাকি ০');
chk((int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE ref_type='customer_return' AND ref_id=$r2")->fetchColumn() === 0, 'নষ্ট পণ্যে স্টক-লেজার সারি নেই');
chk(eqf($m['net_paid'] - $m['net_total'], 180), 'রিফান্ড বাকি (বেশি আদায়) ১৮০');

echo "\n=== পরে রিফান্ড যোগ ===\n";
[$ok, $msg] = cr_add_refund($pdo, $r2, '0');
chk(!$ok, 'শূন্য রিফান্ড-যোগ বাতিল');
[$ok, $msg] = cr_add_refund($pdo, $r2, '181');
chk(!$ok && strpos($msg, '180') !== false, 'বাকির (১৮০) বেশি রিফান্ড-যোগ বাতিল: ' . $msg);
[$ok, $msg] = cr_add_refund($pdo, $r2, '180', 'bkash', 'পরে পাঠানো', strtotime('2019-04-12 10:00:00'));
chk($ok, 'পরে ১৮০ রিফান্ড যোগ: ' . $msg);
$o = $ord($A); $m = lg_order_money($pdo, $A);
chk(eqf($o['refunded_amount'], 270) && eqf($m['net_paid'], 680) && eqf($m['due'], 0) && $o['payment_status'] === 'paid', 'রিফান্ড ২৭০, নিট আদায় ৬৮০, স্ট্যাটাস paid');
chk($pdo->query("SELECT refund_method FROM customer_returns WHERE id=$r2")->fetchColumn() === 'bkash', 'ফেরতে মাধ্যম বসেছে');

echo "\n=== পেমেন্ট-যোগে নিট বাকি ধরা হয় ===\n";
[$ok, $msg] = lg_pay_add($pdo, $A, 1, '2019-04-13', 'cash');
chk(!$ok, 'বাকি নেই (নিট) — আরও আদায় নেওয়া যায় না: ' . $msg);

echo "\n=== সবটা ফেরত (ডেলিভারি চার্জ বাদ) ===\n";
[$ok, $msg, $r3] = cr_create($pdo, $B, [$B1 => ['qty' => 2, 'restock' => true]], 'কারণ', '200', 'cash', '', '2019-04-12', strtotime('2019-04-12 12:00:00'));
$o = $ord($B);
chk($ok && eqf($o['returned_amount'], 200) && eqf($o['refunded_amount'], 200) && $o['payment_status'] === 'refunded', 'সব ফেরত + পূর্ণ রিফান্ড → স্ট্যাটাস refunded');
[$ok] = cr_create($pdo, $B, [$B1 => ['qty' => 1, 'restock' => true]], 'কারণ');
chk(!$ok, 'সব ফেরত হয়ে গেলে আর ফেরত নয়');

echo "\n=== ফেরত বাতিল ===\n";
$sb = $stock($P1);
[$ok, $msg] = cr_delete($pdo, $r3);
$o = $ord($B);
chk($ok && $stock($P1) === $sb - 2, 'ফেরত বাতিলে স্টক −২');
chk(eqf($o['returned_amount'], 0) && eqf($o['refunded_amount'], 0) && $o['payment_status'] === 'paid', 'অর্ডারের ফেরত/রিফান্ড ০ ও স্ট্যাটাস paid');
chk(cr_items($pdo, $B)[$B1]['remaining'] === 2 && !cr_has_returns($pdo, $B), 'আবার ফেরতযোগ্য ২');
chk((int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE ref_type='customer_return' AND ref_id=$r3 AND reason='return_customer_undo' AND delta=-2")->fetchColumn() === 1, 'স্টক-লেজারে undo সারি');
chk((int)$pdo->query("SELECT COUNT(*) FROM customer_return_items WHERE return_id=$r3")->fetchColumn() === 0, 'ফেরত-আইটেম সারি মুছেছে');
[$ok] = cr_delete($pdo, $r3);
chk(!$ok, 'মুছে ফেলা ফেরত আবার মোছা যায় না');
$pdo->exec("UPDATE products SET stock=0 WHERE id=$P1");
[$ok, $msg, $r4] = cr_create($pdo, $B, [$B1 => ['qty' => 2, 'restock' => true]], 'কারণ', '0', '', '', '2019-04-13', strtotime('2019-04-13 12:00:00'));
$pdo->exec("UPDATE products SET stock=1 WHERE id=$P1");
cr_delete($pdo, $r4);
chk($stock($P1) === 0, 'স্টক কম থাকলে বাতিলে স্টক ০-এর নিচে নামে না');

echo "\n=== তালিকা ও রিপোর্ট-তালিকা ===\n";
$lst = cr_list_for_order($pdo, $A);
chk(count($lst) === 2 && count($lst[0]['items']) === 1 && $lst[0]['items'][0]['product_name'] === '[T] RT P1', 'অর্ডারের ফেরত-তালিকা ও আইটেম');
$rep = cr_report($pdo, ['from' => '2019-04-01', 'to' => '2019-04-30']);
chk($rep['count'] === 2 && eqf($rep['items_total'], 270) && eqf($rep['refund_total'], 270), 'রিপোর্ট: ২টি ফেরত, মূল্য ২৭০, রিফান্ড ২৭০');
chk(strpos($rep['rows'][0]['items_text'] . $rep['rows'][1]['items_text'], '(damaged)') !== false, 'নষ্ট চিহ্ন আছে');
chk(cr_report($pdo, ['from' => '2019-05-01', 'to' => '2019-05-31'])['count'] === 0, 'অন্য মাসে শূন্য');

echo "
=== রিপোর্টে প্রভাব (এপ্রিল ২০১৯) ===
";
$range = ['from' => '2019-04-01', 'to' => '2019-04-30', 'type' => 'custom', 'label' => 'x', 'year' => 2019, 'month' => 4];
$sum = rp_summary($pdo, $range);
chk($sum['orders'] === 4 && $sum['valid'] === 3 && eqf($sum['revenue'], 1080) && eqf($sum['returns'], 270), 'বিক্রয় সারাংশ: ৩ বৈধ অর্ডার, রাজস্ব ১০৮০ (৯৫০+২০০+২০০ − ফেরত ২৭০), ফেরত ২৭০');
chk(eqf($sum['avg'], 360), 'গড় অর্ডার = ১০৮০ ÷ ৩ = ৩৬০');
$pl = fi_pnl($pdo, $range, 'all');
chk(eqf($pl['revenue'], 1080) && eqf($pl['returns'], 270), 'P&L রাজস্ব ১০৮০, ফেরত ২৭০');
chk(eqf($pl['cogs'], 280), 'COGS ২৮০ (১৬০+৮০+৮০ − স্টকে-ফেরা ৪০; নষ্টটির ক্রয়মূল্য অজানা বলে বাইরে)');
chk(eqf($pl['gross'], 800) && eqf($pl['net_sales'], 1030), 'মোট লাভ ৮০০, নিট বিক্রয় ১০৩০ (১৪০০ − ১০০ − ২৭০)');
chk(eqf($pl['unknown_sales'], 400) && $pl['unknown_lines'] === 1, 'ক্রয়মূল্য-অজানা বিক্রি ৪০০ (৬০০ − ফেরত ২০০)');
chk(eqf($pl['known_sales'], 700) && eqf($pl['known_margin'], 420), 'জানা-ক্রয়মূল্যের বিক্রি ৭০০, মার্জিন ৪২০');
$pd = fi_pnl($pdo, $range, 'delivered');
chk(eqf($pd['revenue'], 880) && eqf($pd['cogs'], 200), 'delivered ভিত্তিতে রাজস্ব ৮৮০, COGS ২০০');
$mo = fi_pnl_months($pdo, $range, 'all');
chk(count($mo) === 1 && eqf($mo[0]['revenue'], 1080) && eqf($mo[0]['cogs'], 280), 'মাসিক সারণি: রাজস্ব ১০৮০, COGS ২৮০');
$pp = fi_order_profits($pdo, [['id' => $A, 'total' => 950], ['id' => $B, 'total' => 200]]);
chk($pp[$A]['profit'] === null && eqf($pp[$A]['returned'], 270) && eqf($pp[$A]['cost'], 120), 'অর্ডার A: ক্রয়মূল্য ১২০ (১৬০ − ৪০), ফেরত ২৭০, লাভ অজানা');
chk(eqf($pp[$B]['profit'], 120) && eqf($pp[$B]['returned'], 0), 'অর্ডার B: লাভ ১২০ (২০০ − ৮০)');
$bp = fi_profit_by_product($pdo, $range, 'all', 5);
chk(count($bp) === 1 && $bp[0]['qty'] === 7 && eqf($bp[0]['sales'], 700) && eqf($bp[0]['cost'], 280) && eqf($bp[0]['profit'], 420), 'পণ্য-ভিত্তিক লাভ: P1 পরিমাণ ৭, বিক্রি ৭০০, ক্রয় ২৮০, লাভ ৪২০');
$bc = fi_profit_by_category($pdo, $range, 'all');
chk(count($bc) === 1 && $bc[0]['qty'] === 7 && eqf($bc[0]['profit'], 420), 'ক্যাটেগরি-ভিত্তিক লাভ একই');
$sc = rp_sales_by_category($pdo, $range);
chk(count($sc) === 1 && eqf($sc[0]['amount'], 1100) && $sc[0]['qty'] === 9, 'ক্যাটেগরি বিক্রি ১১০০, পরিমাণ ৯ (বাতিল বাদ, ফেরত বাদ)');
$rc = rp_receivable($pdo, $range);
chk($rc['delivered'] === 2 && eqf($rc['due'], 0) && eqf($rc['collected'], 880) && $rc['orders'] === 0, 'বাকি-রিপোর্ট: ডেলিভারড ২, বাকি ০, আদায় ৮৮০ (নিট)');
$C = $mkOrder('ORD99800005', 300, 0, 0, 'delivered', '2019-04-15 10:00:00');
$C1 = $mkItem($C, $P1, 3, 100, 40);
[$ok] = cr_create($pdo, $C, [$C1 => ['qty' => 1, 'restock' => true]], 'কারণ', '', '', '', '2019-04-16', strtotime('2019-04-16 12:00:00'));
$rc = rp_receivable($pdo, $range);
chk($ok && $rc['delivered'] === 3 && eqf($rc['due'], 200) && $rc['orders'] === 1, 'অনাদায়ী অর্ডার C (৩০০, ফেরত ১০০, আদায় ০): বাকি ২০০ (ফেরত বাদে)');
chk($ord($C)['payment_status'] === 'unpaid', 'C-এর স্ট্যাটাস unpaid');
$empty = rp_summary($pdo, ['from' => '2019-06-01', 'to' => '2019-06-30', 'type' => 'custom', 'label' => 'x', 'year' => 2019, 'month' => 6]);
chk($empty['orders'] === 0 && eqf($empty['returns'], 0) && eqf($empty['revenue'], 0), 'ফেরত নেই এমন মাসে সব শূন্য');

cleanup($pdo);
chk((int)$pdo->query("SELECT COUNT(*) FROM orders WHERE order_code LIKE 'ORD9980%'")->fetchColumn() === 0
  && (int)$pdo->query("SELECT COUNT(*) FROM products WHERE name LIKE '[T] RT%'")->fetchColumn() === 0
  && (int)$pdo->query("SELECT COUNT(*) FROM customer_returns r LEFT JOIN orders o ON o.id=r.order_id WHERE o.id IS NULL")->fetchColumn() === 0, 'শেষে ফিক্সচার মুছেছে, এতিম ফেরত-সারি নেই');
echo ($fail ? "$fail FAILED" : 'ALL PASS') . " ($pass passed)\n";
exit($fail ? 1 : 0);

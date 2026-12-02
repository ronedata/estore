<?php
// tools/test_receivable.php — ডেলিভারড অর্ডারের অনাদায়ী টাকা (rp_receivable); ২০১৯ সালের [T] ডেটা, নিজে মোছে
require __DIR__.'/../includes/config.php';
require __DIR__.'/../includes/reports.php';
require __DIR__.'/../includes/ledger.php';
$pdo=get_pdo(); $pass=0;$fail=0;
function t($n,$c){global $pass,$fail; if($c){$pass++;echo "  PASS  $n\n";}else{$fail++;echo "  FAIL  $n\n";}}
$pdo->exec("DELETE FROM order_payments WHERE order_id IN (SELECT id FROM orders WHERE order_code LIKE 'ORD9970%')");
$pdo->exec("DELETE FROM orders WHERE order_code LIKE 'ORD9970%'");
$mk=function($code,$total,$status,$when) use($pdo){$pdo->prepare("INSERT INTO orders (order_code,customer_name,mobile,address,shipping_area,shipping_fee,subtotal,total,payment_method,status,created_at) VALUES (?,'[T] R','01700000000','[T]','dhaka',0,?,?,'COD',?,?)")->execute([$code,$total,$total,$status,$when]);return (int)$pdo->lastInsertId();};
$range=['from'=>'2019-03-01','to'=>'2019-03-31','type'=>'custom','label'=>'x','year'=>2019,'month'=>3];
$a=$mk('ORD99700001',1000,'delivered','2019-03-05 10:00:00');
$b=$mk('ORD99700002',500,'delivered','2019-03-06 10:00:00');
$c=$mk('ORD99700003',700,'delivered','2019-03-07 10:00:00');
$d=$mk('ORD99700004',900,'pending','2019-03-08 10:00:00');
$e=$mk('ORD99700005',300,'cancelled','2019-03-09 10:00:00');
$r=rp_receivable($pdo,$range);
t('কোনো আদায় নেই: ডেলিভারড ৩, বাকি ২২০০, আদায় ০', $r['delivered']===3 && $r['due']==2200.0 && $r['collected']==0.0 && $r['orders']===3);
lg_pay_add($pdo,$b,500,'2019-03-10','ক্যাশ');
lg_pay_add($pdo,$c,200,'2019-03-10','bKash');
$r=rp_receivable($pdo,$range);
t('একটি পূর্ণ (৫০০), একটি আংশিক (২০০): বাকি ১০০০+৫০০=১৫০০, আদায় ৭০০, বাকি-অর্ডার ২', $r['due']==1500.0 && $r['collected']==700.0 && $r['orders']===2);
t('pending/cancelled অর্ডার ধরা হয়নি', $r['delivered']===3);
$r2=rp_receivable($pdo,['from'=>'2019-04-01','to'=>'2019-04-30']);
t('অন্য মাসে শূন্য', $r2['delivered']===0 && $r2['due']==0.0);
$pdo->exec("DELETE FROM order_payments WHERE order_id IN ($a,$b,$c,$d,$e)");
$pdo->exec("DELETE FROM orders WHERE order_code LIKE 'ORD9970%'");
echo ($fail?"$fail FAILED":"ALL PASS")." ($pass passed)\n";

<?php
// coupon_check.php — চেকআউটে কুপন যাচাই (AJAX, JSON)। ছাড়ের হিসাব সার্ভারে, কার্ট সেশন থেকে; ক্লায়েন্টের সংখ্যা বিশ্বাস করা হয় না।
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/customer_guard.php';
require_once __DIR__.'/includes/coupons.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function cc_out(array $a, int $status = 200): void { http_response_code($status); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
  cc_out(['ok' => false, 'msg' => 'নিরাপত্তা টোকেন অবৈধ। পেজ রিফ্রেশ করুন।'], 403);
}
if (!th_hit('coupon', 30, 10)) {
  cc_out(['ok' => false, 'msg' => 'অনেকবার চেষ্টা হয়েছে। কিছুক্ষণ পর আবার চেষ্টা করুন।'], 429);
}

$pdo = get_pdo();
$mobile = null;
if (is_string($_POST['mobile'] ?? null)) {
  $d = preg_replace('/\D+/', '', $_POST['mobile']);
  if (strlen($d) === 13 && strpos($d, '880') === 0) $d = '0' . substr($d, 3);
  if (preg_match('/^01[3-9]\d{8}$/', $d)) $mobile = $d;
}

$subtotal = cp_cart_subtotal($pdo, is_array($_SESSION['cart'] ?? null) ? $_SESSION['cart'] : []);
if ($subtotal <= 0) cc_out(['ok' => false, 'msg' => 'কার্ট খালি।']);

$r = cp_evaluate($pdo, $_POST['code'] ?? '', $subtotal, $mobile);
cc_out(['ok' => $r['ok'], 'msg' => $r['msg'], 'discount' => $r['ok'] ? $r['discount'] : 0, 'code' => $r['ok'] ? $r['coupon']['code'] : '']);

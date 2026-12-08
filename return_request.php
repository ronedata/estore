<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/order_access.php';
require_once __DIR__.'/includes/return_requests.php';
require_once __DIR__.'/includes/customer_guard.php';
require_once __DIR__.'/includes/customer_auth.php';
$customer = require_customer();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: track_orders.php'); exit; }
if (!csrf_verify()) { http_response_code(403); exit('অনুরোধটি যাচাই করা যায়নি। পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।'); }

$pdo = get_pdo();
$oid = safe_int($_POST['order_id'] ?? null, 0);
$order = oa_load_for_customer($pdo, ['id' => (string)$oid], $customer);
if (!$order) { header('Location: track_orders.php'); exit; }

if (!th_hit('return_request', 15, 10)) {
  [$ok, $msg] = [false, 'অনেকবার চেষ্টা হয়েছে। কিছুক্ষণ পর আবার চেষ্টা করুন।'];
} elseif (ps('action') === 'cancel') {
  [$ok, $msg] = rq_cancel($pdo, safe_int($_POST['request_id'] ?? null, 0), (int)$order['id']);
} else {
  $qty = is_array($_POST['qty'] ?? null) ? $_POST['qty'] : [];
  [$ok, $msg] = rq_create($pdo, $order, (int)$customer['id'], $qty, ps('reason'), ps('details'));
}

$_SESSION['rq_flash'] = ['ok' => $ok, 'msg' => $msg];
header('Location: single_order_details.php?id=' . (int)$order['id'] . '#odRequest'); exit;

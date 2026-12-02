<?php
// admin/order_payment.php — অর্ডারের পেমেন্ট আদায় (POST handler, redirect)
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/ledger.php';
require_once __DIR__.'/auth.php';
gate('manage_orders');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
  header('Location: orders.php'); exit;
}

$pdo = get_pdo();
$oid = safe_int($_POST['order_id'] ?? null, 0);
if ($oid <= 0) { header('Location: orders.php'); exit; }

$action = is_scalar($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
$back = 'order_view.php?id=' . $oid;

try {
  if ($action === 'add') {
    [$ok, $msg] = lg_pay_add(
      $pdo, $oid,
      $_POST['amount'] ?? '',
      $_POST['received_at'] ?? '',
      ps('method'),
      ps('note')
    );
    $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
  } elseif ($action === 'delete') {
    $pid = safe_int($_POST['payment_id'] ?? null, 0);
    [$ok, $msg] = lg_pay_delete($pdo, $pid, $oid);
    $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
  } else {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'অজানা অনুরোধ।'];
  }
} catch (Throwable $e) {
  $_SESSION['flash'] = ['ok' => false, 'msg' => 'কাজটি সম্পন্ন করা যায়নি।'];
}

header('Location: ' . $back); exit;

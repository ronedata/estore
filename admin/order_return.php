<?php
// admin/order_return.php — গ্রাহক ফেরত/রিফান্ড (POST handler, redirect)
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/return_requests.php';
require_once __DIR__.'/auth.php';
gate('manage_orders');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
  header('Location: orders.php'); exit;
}

$pdo = get_pdo();
$oid = safe_int($_POST['order_id'] ?? null, 0);
if ($oid <= 0) { header('Location: orders.php'); exit; }

$action = is_scalar($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
$back = 'order_view.php?id=' . $oid . '#retCard';

try {
  if ($action === 'create') {
    $qty = is_array($_POST['qty'] ?? null) ? $_POST['qty'] : [];
    $restock = is_array($_POST['restock'] ?? null) ? $_POST['restock'] : [];
    $lines = [];
    foreach ($qty as $oiId => $q) {
      $lines[$oiId] = ['qty' => $q, 'restock' => isset($restock[$oiId])];
    }
    [$ok, $msg] = cr_create($pdo, $oid, $lines, ps('reason'), $_POST['refund'] ?? '', ps('method'), ps('note'), $_POST['return_date'] ?? null);
    $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
  } elseif ($action === 'refund' || $action === 'delete') {
    $rid = safe_int($_POST['return_id'] ?? null, 0);
    $own = $pdo->prepare("SELECT 1 FROM customer_returns WHERE id=? AND order_id=?");
    $own->execute([$rid, $oid]);
    if (!$own->fetchColumn()) {
      $_SESSION['flash'] = ['ok' => false, 'msg' => 'ফেরত পাওয়া যায়নি।'];
    } elseif ($action === 'refund') {
      [$ok, $msg] = cr_add_refund($pdo, $rid, $_POST['amount'] ?? '', ps('method'), ps('note'));
      $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
    } else {
      [$ok, $msg] = cr_delete($pdo, $rid);
      $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
    }
  } elseif ($action === 'note') {
    [$ok, $msg] = rq_set_note($pdo, safe_int($_POST['request_id'] ?? null, 0), $oid, ps('admin_note'));
    $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
  } elseif ($action === 'approve' || $action === 'reject') {
    [$ok, $msg] = rq_decide($pdo, safe_int($_POST['request_id'] ?? null, 0), $oid, $action === 'approve' ? 'approved' : 'rejected', ps('admin_note'));
    $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
  } else {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'অজানা অনুরোধ।'];
  }
} catch (Throwable $e) {
  error_log('[order_return] ' . $e->getMessage());
  $_SESSION['flash'] = ['ok' => false, 'msg' => 'কাজটি সম্পন্ন করা যায়নি।'];
}

header('Location: ' . $back); exit;

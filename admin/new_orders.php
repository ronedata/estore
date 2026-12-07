<?php
// admin/new_orders.php — নতুন অর্ডারের নোটিফিকেশন (JSON)। GET = সর্বশেষ অবস্থা; POST action=mark_all (CSRF) = সব "দেখা"।
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/order_alerts.php';
require_once __DIR__.'/auth_functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function na_out(array $a, int $status = 200): void { http_response_code($status); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }

if (empty($_SESSION['admin_id'])) na_out(['ok' => false, 'msg' => 'login'], 401);
if (!can('manage_orders')) na_out(['ok' => false, 'msg' => 'forbidden'], 403);

$pdo = get_pdo();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_verify()) na_out(['ok' => false, 'msg' => 'csrf'], 403);
  if (($_POST['action'] ?? '') !== 'mark_all') na_out(['ok' => false, 'msg' => 'action'], 400);
  na_out(['ok' => true, 'marked' => na_mark_all($pdo), 'count' => na_unseen_count($pdo)]);
}

$items = array_map(function ($r) {
  return ['id' => $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'total' => '৳' . number_format($r['total'], 0, '.', ','),
          'at' => date('d M, g:i A', strtotime($r['at'])), 'url' => BASE_URL . '/admin/order_view.php?id=' . $r['id']];
}, na_latest($pdo, 8));
na_out(['ok' => true, 'count' => na_unseen_count($pdo), 'latest_id' => na_latest_id($pdo), 'items' => $items]);

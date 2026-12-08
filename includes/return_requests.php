<?php

require_once __DIR__ . '/returns.php';

if (!function_exists('rq_create')) {

  function rq_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $ready = cr_ready($pdo) && (bool)$pdo->query("SHOW TABLES LIKE 'return_requests'")->fetchColumn(); }
    catch (Throwable $e) { $ready = false; }
    return $ready;
  }

  function rq_reasons(): array {
    return ['পণ্য নষ্ট / ত্রুটিপূর্ণ', 'ভুল পণ্য এসেছে', 'সাইজ মেলেনি', 'বর্ণনা বা ছবির সাথে মেলেনি', 'রং / ডিজাইন পছন্দ হয়নি', 'অন্য কারণ'];
  }

  function rq_status_label(string $s): string {
    return ['pending' => 'অপেক্ষমাণ', 'approved' => 'অনুমোদিত', 'rejected' => 'বাতিল করা হয়েছে', 'completed' => 'সম্পন্ন', 'cancelled' => 'আপনি প্রত্যাহার করেছেন'][$s] ?? $s;
  }

  function rq_days(PDO $pdo): int {
    try {
      $v = $pdo->query("SELECT value FROM settings WHERE `key`='return_request_days'")->fetchColumn();
    } catch (Throwable $e) { return 0; }
    return $v === false ? 7 : max(0, min(365, (int)$v));
  }

  function rq_set_days(PDO $pdo, $raw): bool {
    $v = is_scalar($raw) ? trim((string)$raw) : '';
    if (!ctype_digit($v) || (int)$v > 365) return false;
    $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('return_request_days',?) ON DUPLICATE KEY UPDATE value=VALUES(value)")->execute([(string)(int)$v]);
    return true;
  }

  function rq_delivered_at(PDO $pdo, array $order): ?int {
    try {
      $st = $pdo->prepare("SELECT MAX(created_at) FROM order_status_history WHERE order_id=? AND LOWER(to_status)='delivered'");
      $st->execute([(int)$order['id']]);
      $at = $st->fetchColumn();
    } catch (Throwable $e) { $at = null; }
    $ts = strtotime((string)($at ?: ($order['created_at'] ?? '')));
    return $ts ?: null;
  }

  function rq_list_for_order(PDO $pdo, int $orderId): array {
    try {
      $st = $pdo->prepare("SELECT * FROM return_requests WHERE order_id=? ORDER BY id DESC");
      $st->execute([$orderId]);
      $rows = $st->fetchAll(PDO::FETCH_ASSOC);
      $it = $pdo->prepare("SELECT * FROM return_request_items WHERE request_id=? ORDER BY id");
      foreach ($rows as &$r) { $it->execute([(int)$r['id']]); $r['items'] = $it->fetchAll(PDO::FETCH_ASSOC); }
      unset($r);
      return $rows;
    } catch (Throwable $e) { return []; }
  }

  /** @return array{0:bool,1:string} [আবেদন করা যাবে?, কেন নয়] */
  function rq_eligible(PDO $pdo, array $order, ?int $now = null): array {
    $now = $now ?? time();
    if (!rq_ready($pdo)) return [false, 'ফেরত-আবেদন এখন চালু নেই।'];
    $days = rq_days($pdo);
    if ($days <= 0) return [false, 'ফেরত-আবেদন এখন চালু নেই।'];
    if (strtolower((string)($order['status'] ?? '')) !== 'delivered') return [false, 'পণ্য ডেলিভারি হওয়ার পর ফেরতের আবেদন করা যায়।'];
    $at = rq_delivered_at($pdo, $order);
    if ($at === null || $now > $at + $days * 86400) return [false, 'ডেলিভারির ' . $days . ' দিন পার হয়ে গেছে, তাই আর আবেদন করা যাবে না।'];
    $total = 0;
    foreach (rq_list_for_order($pdo, (int)$order['id']) as $r) {
      $total++;
      if (in_array($r['status'], ['pending', 'approved'], true)) return [false, 'আপনার একটি আবেদন ইতিমধ্যে চলমান আছে।'];
    }
    if ($total >= 3) return [false, 'এই অর্ডারে আর আবেদন করা যাবে না। আমাদের সাথে যোগাযোগ করুন।'];
    foreach (cr_items($pdo, (int)$order['id']) as $it) if ($it['remaining'] > 0) return [true, ''];
    return [false, 'এই অর্ডারের সব পণ্য ইতিমধ্যে ফেরত নেওয়া হয়েছে।'];
  }

  /**
   * $order আগে থেকেই মালিকানা যাচাই করা হতে হবে (oa_load_for_customer)। $qty = [order_item_id => সংখ্যা]
   * @return array{0:bool,1:string}
   */
  function rq_create(PDO $pdo, array $order, int $customerId, array $qty, string $reason, string $details = '', ?int $now = null): array {
    $now = $now ?? time();
    if (!in_array($reason, rq_reasons(), true)) return [false, 'ফেরতের কারণ বাছুন।'];
    $details = mb_substr(trim($details), 0, 500);
    $oid = (int)($order['id'] ?? 0);

    $want = [];
    foreach ($qty as $oiId => $q) {
      $q = is_scalar($q) ? trim((string)$q) : 'x';
      if ($q === '' || $q === '0') continue;
      if (!ctype_digit($q) || !ctype_digit((string)$oiId)) return [false, 'ফেরতের পরিমাণ সঠিক নয়।'];
      if ((int)$q > 0) $want[(int)$oiId] = (int)$q;
    }
    if (!$want) return [false, 'অন্তত একটি পণ্যের পরিমাণ দিন।'];

    try {
      $pdo->beginTransaction();
      $st = $pdo->prepare("SELECT * FROM orders WHERE id=? FOR UPDATE");
      $st->execute([$oid]);
      $o = $st->fetch(PDO::FETCH_ASSOC);
      [$ok, $why] = $o ? rq_eligible($pdo, $o, $now) : [false, 'অর্ডার পাওয়া যায়নি।'];
      if (!$ok) { $pdo->rollBack(); return [false, $why]; }
      $items = cr_items($pdo, $oid);
      foreach ($want as $oiId => $q) {
        if (!isset($items[$oiId]) || $q > $items[$oiId]['remaining']) { $pdo->rollBack(); return [false, 'ফেরতের পরিমাণ সঠিক নয়।']; }
      }
      $pdo->prepare("INSERT INTO return_requests(order_id, customer_id, reason, details, status, created_at) VALUES(?,?,?,?,'pending',?)")
          ->execute([$oid, $customerId, $reason, $details !== '' ? $details : null, date('Y-m-d H:i:s', $now)]);
      $rid = (int)$pdo->lastInsertId();
      $ins = $pdo->prepare("INSERT INTO return_request_items(request_id, order_item_id, product_name, qty) VALUES(?,?,?,?)");
      foreach ($want as $oiId => $q) $ins->execute([$rid, $oiId, mb_substr($items[$oiId]['name'], 0, 191), $q]);
      $pdo->commit();
      return [true, 'আপনার ফেরতের আবেদন জমা হয়েছে।'];
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      error_log('[return request create] ' . $e->getMessage());
      return [false, 'আবেদন জমা করা যায়নি।'];
    }
  }

  function rq_cancel(PDO $pdo, int $requestId, int $orderId, ?int $now = null): array {
    $st = $pdo->prepare("UPDATE return_requests SET status='cancelled', decided_at=? WHERE id=? AND order_id=? AND status='pending'");
    $st->execute([date('Y-m-d H:i:s', $now ?? time()), $requestId, $orderId]);
    return $st->rowCount() ? [true, 'আবেদনটি প্রত্যাহার করা হয়েছে।'] : [false, 'আবেদনটি আর প্রত্যাহার করা যাবে না।'];
  }

  /** approve: pending/rejected → approved; reject: pending/approved → rejected (কারণ বাধ্যতামূলক) */
  function rq_decide(PDO $pdo, int $requestId, int $orderId, string $to, string $note = '', ?int $now = null): array {
    $note = mb_substr(trim($note), 0, 255);
    if (!in_array($to, ['approved', 'rejected'], true)) return [false, 'অজানা অনুরোধ।'];
    if ($to === 'rejected' && mb_strlen($note) < 2) return [false, 'বাতিল করার কারণ লিখুন।'];
    if ($to === 'approved') {
      $os = $pdo->prepare("SELECT status FROM orders WHERE id=?");
      $os->execute([$orderId]);
      if (strtolower((string)$os->fetchColumn()) !== 'delivered') return [false, 'অর্ডারটি এখন Delivered নয়, তাই Approve করা যাবে না।'];
      $other = $pdo->prepare("SELECT 1 FROM return_requests WHERE order_id=? AND id<>? AND status IN ('pending','approved') LIMIT 1");
      $other->execute([$orderId, $requestId]);
      if ($other->fetchColumn()) return [false, 'এই অর্ডারে আরেকটি আবেদন চলমান আছে।'];
    }
    $from = $to === 'approved' ? "'pending','rejected'" : "'pending','approved'";
    $st = $pdo->prepare("UPDATE return_requests SET admin_note=IF(status='rejected', ?, COALESCE(?, admin_note)), status=?, decided_at=?, decided_by=? WHERE id=? AND order_id=? AND status IN ($from)");
    $st->execute([$note !== '' ? $note : null, $note !== '' ? $note : null, $to, date('Y-m-d H:i:s', $now ?? time()), cr_admin(), $requestId, $orderId]);
    if (!$st->rowCount()) return [false, 'আবেদনটি আর এই অবস্থায় নেই।'];
    return [true, $to === 'approved' ? 'আবেদন অনুমোদিত। পণ্য হাতে পেলে নিচের ফর্মে ফেরত সংরক্ষণ করুন।' : 'আবেদন বাতিল করা হয়েছে।'];
  }

  function rq_set_note(PDO $pdo, int $requestId, int $orderId, string $note): array {
    $note = mb_substr(trim($note), 0, 255);
    $st = $pdo->prepare("SELECT status FROM return_requests WHERE id=? AND order_id=?");
    $st->execute([$requestId, $orderId]);
    $status = $st->fetchColumn();
    if ($status === false || $status === 'cancelled') return [false, 'এই আবেদনের বার্তা বদলানো যাবে না।'];
    if ($status === 'rejected' && mb_strlen($note) < 2) return [false, 'বাতিল করার কারণ ফাঁকা রাখা যাবে না।'];
    $pdo->prepare("UPDATE return_requests SET admin_note=? WHERE id=?")->execute([$note !== '' ? $note : null, $requestId]);
    return [true, 'দোকানের বার্তা সংরক্ষণ হয়েছে।'];
  }

  function rq_pending_count(PDO $pdo): int {
    try { return (int)$pdo->query("SELECT COUNT(*) FROM return_requests WHERE status='pending'")->fetchColumn(); }
    catch (Throwable $e) { return 0; }
  }

  function rq_open_list(PDO $pdo): array {
    try {
      return $pdo->query("SELECT q.*, o.order_code, o.customer_name, o.mobile,
                                 (SELECT GROUP_CONCAT(CONCAT(i.product_name, ' ×', i.qty) SEPARATOR ', ') FROM return_request_items i WHERE i.request_id=q.id) AS items_text
                          FROM return_requests q JOIN orders o ON o.id=q.order_id
                          WHERE q.status IN ('pending','approved') ORDER BY q.status='approved', q.id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
  }
}

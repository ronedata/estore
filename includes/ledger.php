<?php
// includes/ledger.php — স্টক লেজার, অর্ডার-স্ট্যাটাস ইতিহাস, পেমেন্ট আদায় ও ক্রয়-ফেরত
// সব ফাংশন fail-safe: টেবিল না থাকলেও অ্যাপ চলবে (কিছুই লেখা হবে না, কিন্তু আটকাবে না)।

/* ===================== স্টক লেজার ===================== */

if (!function_exists('lg_stock_record')) {
  /**
   * স্টক বদলের এক লাইন লিখে রাখে (বদলানোর *পরে* ডাকা উচিত)।
   * @param int    $delta      +n যোগ / -n কাটা
   * @param string $reason     order|order_cancel|purchase|purchase_cancel|return_supplier|adjustment|restore
   */
  function lg_stock_record(PDO $pdo, int $productId, int $delta, string $reason,
                           ?string $refType = null, ?int $refId = null,
                           ?string $note = null, ?int $now = null): bool {
    if ($productId <= 0 || $delta === 0) return false;
    try {
      $st = $pdo->prepare("SELECT stock FROM products WHERE id=? LIMIT 1");
      $st->execute([$productId]);
      $after = $st->fetchColumn();
      if ($after === false) return false;

      $by = null;
      if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['admin_username'])) {
        $by = mb_substr((string)$_SESSION['admin_username'], 0, 60);
      }
      $pdo->prepare("INSERT INTO stock_movements
          (product_id, delta, stock_after, reason, ref_type, ref_id, note, by_user, created_at)
          VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$productId, $delta, (int)$after, mb_substr($reason, 0, 30),
                   $refType !== null ? mb_substr($refType, 0, 20) : null,
                   $refId, $note !== null ? mb_substr($note, 0, 255) : null,
                   $by, date('Y-m-d H:i:s', $now ?? time())]);
      return true;
    } catch (Throwable $e) {
      error_log('[ledger stock] ' . $e->getMessage());
      return false;
    }
  }
}

if (!function_exists('lg_stock_record_order')) {
  /** অর্ডারের সব আইটেমের স্টক বদল লিখে রাখে ($sign = -1 কাটা, +1 ফেরত) */
  function lg_stock_record_order(PDO $pdo, int $orderId, int $sign, string $reason, ?int $now = null): int {
    $n = 0;
    try {
      $st = $pdo->prepare("SELECT oi.product_id, oi.qty, o.order_code
                           FROM order_items oi JOIN orders o ON o.id=oi.order_id
                           WHERE oi.order_id=?");
      $st->execute([$orderId]);
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $qty = (int)$r['qty'];
        if ($qty <= 0) continue;
        if (lg_stock_record($pdo, (int)$r['product_id'], $sign * $qty, $reason, 'order', $orderId,
                            'অর্ডার #' . $r['order_code'], $now)) $n++;
      }
    } catch (Throwable $e) {}
    return $n;
  }
}

/* ===================== অর্ডার-স্ট্যাটাস ইতিহাস ===================== */

if (!function_exists('lg_status_log')) {
  function lg_status_log(PDO $pdo, int $orderId, ?string $from, string $to,
                         string $source = 'admin', ?string $note = null, ?int $now = null): bool {
    if ($orderId <= 0 || $to === '') return false;
    if ($from !== null && strtolower($from) === strtolower($to)) return false;
    try {
      $by = null;
      if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['admin_username'])) {
        $by = mb_substr((string)$_SESSION['admin_username'], 0, 60);
      }
      $pdo->prepare("INSERT INTO order_status_history
          (order_id, from_status, to_status, source, by_user, note, created_at)
          VALUES (?,?,?,?,?,?,?)")
        ->execute([$orderId, $from !== null ? mb_substr($from, 0, 20) : null, mb_substr($to, 0, 20),
                   mb_substr($source, 0, 20), $by, $note !== null ? mb_substr($note, 0, 255) : null,
                   date('Y-m-d H:i:s', $now ?? time())]);
      return true;
    } catch (Throwable $e) {
      error_log('[ledger status] ' . $e->getMessage());
      return false;
    }
  }
}

if (!function_exists('lg_status_list')) {
  function lg_status_list(PDO $pdo, int $orderId): array {
    try {
      $st = $pdo->prepare("SELECT * FROM order_status_history WHERE order_id=? ORDER BY created_at, id");
      $st->execute([$orderId]);
      return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
  }
}

/* ===================== পেমেন্ট আদায় ===================== */

if (!function_exists('lg_pay_total')) {
  function lg_pay_total(PDO $pdo, int $orderId): float {
    try {
      $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM order_payments WHERE order_id=?");
      $st->execute([$orderId]);
      return round((float)$st->fetchColumn(), 2);
    } catch (Throwable $e) { return 0.0; }
  }
}

if (!function_exists('lg_order_money')) {
  /**
   * অর্ডারের টাকার চিত্র (ফেরতসহ)। net_total = total − ফেরত-পণ্যের মূল্য; net_paid = আদায় − রিফান্ড।
   * ফেরতের কলাম না থাকলে (পুরোনো ডাটাবেস) ফেরত ০ ধরা হয়।
   * @return ?array{total:float,returned:float,refunded:float,paid:float,net_total:float,net_paid:float,due:float,status:string}
   */
  function lg_order_money(PDO $pdo, int $orderId, bool $lock = false): ?array {
    $row = null;
    try {
      $st = $pdo->prepare("SELECT total, status, returned_amount, refunded_amount FROM orders WHERE id=? LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
      $st->execute([$orderId]);
      $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
      try {
        $st = $pdo->prepare("SELECT total, status FROM orders WHERE id=? LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
        $st->execute([$orderId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
      } catch (Throwable $e2) { return null; }
    }
    if (!$row) return null;
    $total = round((float)$row['total'], 2);
    $ret = round((float)($row['returned_amount'] ?? 0), 2);
    $ref = round((float)($row['refunded_amount'] ?? 0), 2);
    $paid = lg_pay_total($pdo, $orderId);
    $netTotal = max(0.0, round($total - $ret, 2));
    $netPaid = round($paid - $ref, 2);
    return ['total' => $total, 'returned' => $ret, 'refunded' => $ref, 'paid' => $paid, 'net_total' => $netTotal, 'net_paid' => $netPaid,
            'due' => max(0.0, round($netTotal - $netPaid, 2)), 'status' => (string)$row['status']];
  }
}

if (!function_exists('lg_pay_sync')) {
  /**
   * order_payments থেকে orders.paid_amount/payment_status/payment_note/payment_by হালনাগাদ।
   * payment_status: unpaid (০) | partial (আংশিক) | paid (পূর্ণ বা বেশি) | refunded (সব পণ্য ফেরত, হিসাব মিটে গেছে)
   * 'paid' (ফেরত বাদে আদায়) = আদায় − রিফান্ড; 'total' = মোট − ফেরত-পণ্যের মূল্য
   */
  function lg_pay_sync(PDO $pdo, int $orderId, ?int $now = null): array {
    $now = $now ?? time();
    $m = lg_order_money($pdo, $orderId);
    $paidGross = $m ? $m['paid'] : lg_pay_total($pdo, $orderId);
    $total = $m ? $m['net_total'] : 0.0;
    $paid = $m ? $m['net_paid'] : $paidGross;

    if ($m && $m['returned'] > 0 && $total <= 0.005) $status = 'refunded';
    elseif ($paid <= 0.0)           $status = 'unpaid';
    elseif ($paid + 0.005 < $total) $status = 'partial';
    else                            $status = 'paid';

    try {
      $pdo->prepare("UPDATE orders SET paid_amount=?, payment_status=?, paid_at=? WHERE id=?")
          ->execute([$paidGross, $status, $paidGross > 0 ? date('Y-m-d H:i:s', $now) : null, $orderId]);
    } catch (Throwable $e) {
      error_log('[ledger pay sync] ' . $e->getMessage());
    }
    return ['paid' => $paid, 'total' => $total, 'status' => $status, 'due' => max(0.0, round($total - $paid, 2))];
  }
}

if (!function_exists('lg_pay_add')) {
  /**
   * আদায় যোগ। ফেরত: [সফল?, বার্তা, নতুন paid]
   * পরিমাণ ০-এর বেশি, ভবিষ্যৎ তারিখ নয়, মোটের বেশি নয় (bKash/COD ভুল এড়াতে)।
   */
  function lg_pay_add(PDO $pdo, int $orderId, $amount, $date, string $method = '', string $note = '', ?int $now = null): array {
    $now = $now ?? time();
    $raw = is_scalar($amount) ? trim(str_replace([',', ' '], '', (string)$amount)) : '';
    if ($raw === '' || !is_numeric($raw) || (float)$raw <= 0) return [false, 'আদায়ের পরিমাণ ০-এর বেশি সংখ্যা হতে হবে।', 0.0];
    $amt = round((float)$raw, 2);
    if ($amt > 10000000) return [false, 'পরিমাণ অনেক বড়।', 0.0];

    $d = is_scalar($date) ? trim((string)$date) : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d,5,2), (int)substr($d,8,2), (int)substr($d,0,4))) {
      return [false, 'তারিখ সঠিক নয়।', 0.0];
    }
    if ($d > date('Y-m-d', $now)) return [false, 'ভবিষ্যতের তারিখ দেওয়া যাবে না।', 0.0];

    $method = mb_substr(trim($method), 0, 30);
    $note   = mb_substr(trim($note), 0, 255);

    try {
      $pdo->beginTransaction();
      $o = lg_order_money($pdo, $orderId, true);
      if (!$o) { $pdo->rollBack(); return [false, 'অর্ডার পাওয়া যায়নি।', 0.0]; }
      if (strtolower($o['status']) === 'cancelled') { $pdo->rollBack(); return [false, 'বাতিল অর্ডারে আদায় যোগ করা যায় না।', 0.0]; }

      $paid  = $o['net_paid'];
      $total = $o['net_total'];
      if ($paid + $amt > $total + 0.01) {
        $pdo->rollBack();
        return [false, 'বাকি ৳' . number_format(max(0, $total - $paid), 0) . ' — এর বেশি নেওয়া যাবে না।', $paid];
      }

      $by = null;
      if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['admin_username'])) {
        $by = mb_substr((string)$_SESSION['admin_username'], 0, 60);
      }
      $pdo->prepare("INSERT INTO order_payments(order_id, amount, method, note, received_at, by_user, created_at)
                     VALUES (?,?,?,?,?,?,?)")
          ->execute([$orderId, $amt, $method !== '' ? $method : null, $note !== '' ? $note : null,
                     $d, $by, date('Y-m-d H:i:s', $now)]);
      $res = lg_pay_sync($pdo, $orderId, $now);
      $pdo->commit();
      return [true, 'আদায় যোগ হয়েছে।', $res['paid']];
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      error_log('[ledger pay add] ' . $e->getMessage());
      return [false, 'আদায় যোগ করা যায়নি।', 0.0];
    }
  }
}

if (!function_exists('lg_pay_list')) {
  function lg_pay_list(PDO $pdo, int $orderId): array {
    try {
      $st = $pdo->prepare("SELECT * FROM order_payments WHERE order_id=? ORDER BY received_at, id");
      $st->execute([$orderId]);
      return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
  }
}

if (!function_exists('lg_pay_delete')) {
  function lg_pay_delete(PDO $pdo, int $paymentId, int $orderId, ?int $now = null): array {
    try {
      $pdo->beginTransaction();
      $st = $pdo->prepare("DELETE FROM order_payments WHERE id=? AND order_id=?");
      $st->execute([$paymentId, $orderId]);
      if ($st->rowCount() === 0) { $pdo->rollBack(); return [false, 'আদায় পাওয়া যায়নি।']; }
      lg_pay_sync($pdo, $orderId, $now);
      $pdo->commit();
      return [true, 'আদায় মোছা হয়েছে।'];
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      return [false, 'মোছা যায়নি।'];
    }
  }
}

if (!function_exists('lg_pay_status_label')) {
  function lg_pay_status_label(string $s): string {
    return ['unpaid' => 'বাকি', 'partial' => 'আংশিক', 'paid' => 'পরিশোধিত', 'refunded' => 'ফেরত'][$s] ?? $s;
  }
}

/* ===================== ক্রয়-ফেরত (সরবরাহকারীকে) ===================== */

if (!function_exists('lg_return_create')) {
  /**
   * ক্রয়ের একটি আইটেম সরবরাহকারীকে ফেরত — স্টক কমে, ফেরত-মূল্য যোগ হয়।
   * @param array $items [['product_id'=>int,'qty'=>int,'unit_cost'=>float], ...]
   * @return array{0:bool,1:string,2:int}
   */
  function lg_return_create(PDO $pdo, int $purchaseId, array $items, string $reason = '', ?string $date = null, ?int $now = null): array {
    $now = $now ?? time();
    $d = $date ?? date('Y-m-d', $now);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return [false, 'তারিখ সঠিক নয়।', 0];
    if ($d > date('Y-m-d', $now)) return [false, 'ভবিষ্যতের তারিখ দেওয়া যাবে না।', 0];
    $reason = mb_substr(trim($reason), 0, 255);

    $clean = [];
    foreach ($items as $it) {
      $pid = safe_int($it['product_id'] ?? null, 0);
      $qty = safe_int($it['qty'] ?? null, 0);
      $cost = round((float)($it['unit_cost'] ?? 0), 2);
      if ($pid <= 0 || $qty <= 0) continue;
      $clean[] = [$pid, $qty, max(0.0, $cost)];
    }
    if (!$clean) return [false, 'কোনো আইটেম বাছা হয়নি।', 0];

    try {
      $pdo->beginTransaction();
      $st = $pdo->prepare("SELECT supplier_id, status FROM purchases WHERE id=? FOR UPDATE");
      $st->execute([$purchaseId]);
      $pu = $st->fetch(PDO::FETCH_ASSOC);
      if (!$pu) { $pdo->rollBack(); return [false, 'ক্রয় পাওয়া যায়নি।', 0]; }
      if (strtolower((string)$pu['status']) === 'cancelled') { $pdo->rollBack(); return [false, 'বাতিল ক্রয়ে ফেরত দেওয়া যায় না।', 0]; }

      /* গড়ে রাখা হয় না — ফেরত আগে socioeconomic; শুধু স্টক কমে */
      $total = 0.0;
      $by = null;
      if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['admin_username'])) {
        $by = mb_substr((string)$_SESSION['admin_username'], 0, 60);
      }
      $pdo->prepare("INSERT INTO purchase_returns(purchase_id, supplier_id, total, reason, return_date, by_user, created_at)
                     VALUES (?,?,?,?,?,?,?)")
          ->execute([$purchaseId, $pu['supplier_id'] !== null ? (int)$pu['supplier_id'] : null, 0,
                     $reason !== '' ? $reason : null, $d, $by, date('Y-m-d H:i:s', $now)]);
      $rid = (int)$pdo->lastInsertId();

      $ins = $pdo->prepare("INSERT INTO purchase_return_items(return_id, product_id, product_name, qty, unit_cost, line_total)
                            VALUES (?,?,?,?,?,?)");
      $upd = $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE id=?");
      $name = $pdo->prepare("SELECT name FROM products WHERE id=? LIMIT 1");

      foreach ($clean as [$pid, $qty, $cost]) {
        $name->execute([$pid]);
        $pname = (string)($name->fetchColumn() ?: '');
        $line = round($qty * $cost, 2);
        $ins->execute([$rid, $pid, mb_substr($pname, 0, 191), $qty, $cost, $line]);
        $upd->execute([$qty, $pid]);
        $total += $line;
        lg_stock_record($pdo, $pid, -$qty, 'return_supplier', 'purchase_return', $rid,
                        'ক্রয় #' . $purchaseId . ' ফেরত', $now);
      }

      $pdo->prepare("UPDATE purchase_returns SET total=? WHERE id=?")->execute([round($total, 2), $rid]);
      $pdo->commit();
      return [true, 'ফেরত সংরক্ষণ হয়েছে।', $rid];
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      error_log('[ledger return] ' . $e->getMessage());
      return [false, 'ফেরত সংরক্ষণ করা যায়নি।', 0];
    }
  }
}

if (!function_exists('lg_return_list')) {
  function lg_return_list(PDO $pdo, ?int $purchaseId = null, int $limit = 100): array {
    try {
      $sql = "SELECT r.*, s.name AS supplier_name FROM purchase_returns r
              LEFT JOIN suppliers s ON s.id=r.supplier_id";
      $p = [];
      if ($purchaseId !== null) { $sql .= " WHERE r.purchase_id=?"; $p[] = $purchaseId; }
      $sql .= " ORDER BY r.return_date DESC, r.id DESC LIMIT " . max(1, min(500, $limit));
      $st = $pdo->prepare($sql);
      $st->execute($p);
      return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
  }
}

if (!function_exists('lg_return_items')) {
  function lg_return_items(PDO $pdo, int $returnId): array {
    try {
      $st = $pdo->prepare("SELECT * FROM purchase_return_items WHERE return_id=? ORDER BY id");
      $st->execute([$returnId]);
      return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
  }
}

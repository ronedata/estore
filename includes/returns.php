<?php
// includes/returns.php — গ্রাহক ফেরত/রিফান্ড (cr_*)
// নিয়ম: শুধু Delivered অর্ডারে ফেরত; অর্ডারের মূল total বদলায় না — orders.returned_amount (ফেরত-পণ্যের মূল্য) ও
//        orders.refunded_amount (গ্রাহককে ফেরত দেওয়া টাকা) জমা হয়। ফেরত-মূল্য = পণ্যের দাম − ডিসকাউন্টের আনুপাতিক অংশ।
//        ভালো অবস্থার পণ্য স্টকে ফেরে (restock=1); নষ্ট হলে ফেরে না এবং ক্রয়মূল্য লোকসান হিসেবেই থাকে।

require_once __DIR__ . '/ledger.php';

if (!function_exists('cr_create')) {

  function cr_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
      $ready = (bool)$pdo->query("SHOW TABLES LIKE 'customer_returns'")->fetchColumn()
            && (bool)$pdo->query("SHOW COLUMNS FROM orders LIKE 'returned_amount'")->fetchColumn();
    } catch (Throwable $e) { $ready = false; }
    return $ready;
  }

  function cr_methods(): array {
    return ['cash' => 'নগদ', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket', 'bank' => 'ব্যাংক', 'adjust' => 'পরের অর্ডারে সমন্বয়'];
  }

  function cr_valid_date($v, ?int $now = null): ?string {
    $now = $now ?? time();
    $d = is_scalar($v) ? trim((string)$v) : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))) return null;
    return $d > date('Y-m-d', $now) ? null : $d;
  }

  /** টাকার ইনপুট → float (≥০) বা null (অবৈধ); ফাঁকা = ০ */
  function cr_money($v): ?float {
    if ($v === null) return 0.0;
    if (!is_scalar($v)) return null;
    $raw = trim(str_replace([',', ' '], '', (string)$v));
    if ($raw === '') return 0.0;
    if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 10000000) return null;
    return round((float)$raw, 2);
  }

  /**
   * অর্ডারের আইটেম: ফেরত-হয়েছে, বাকি (ফেরতযোগ্য) ও ডিসকাউন্ট-বাদ একক দামসহ।
   * @return array<int,array{id:int,product_id:int,name:string,qty:int,price:float,cost:?float,returned:int,remaining:int,unit_net:float}>
   */
  function cr_items(PDO $pdo, int $orderId): array {
    try {
      $o = $pdo->prepare("SELECT subtotal, discount FROM orders WHERE id=? LIMIT 1");
      $o->execute([$orderId]);
      $ord = $o->fetch(PDO::FETCH_ASSOC);
      if (!$ord) return [];
      $st = $pdo->prepare("SELECT oi.id, oi.product_id, oi.qty, oi.price, oi.cost, COALESCE(p.name, CONCAT('#', oi.product_id)) AS pname,
                                  COALESCE(r.q, 0) AS returned
                           FROM order_items oi
                           LEFT JOIN products p ON p.id = oi.product_id
                           LEFT JOIN (SELECT order_item_id, SUM(qty) q FROM customer_return_items GROUP BY order_item_id) r ON r.order_item_id = oi.id
                           WHERE oi.order_id = ? ORDER BY oi.id");
      $st->execute([$orderId]);
      $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }

    $sub = (float)($ord['subtotal'] ?? 0);
    if ($sub <= 0) { foreach ($rows as $r) $sub += (float)$r['price'] * (int)$r['qty']; }
    $disc = (float)($ord['discount'] ?? 0);
    $ratio = ($sub > 0 && $disc > 0) ? min(1.0, $disc / $sub) : 0.0;

    $out = [];
    foreach ($rows as $r) {
      $qty = (int)$r['qty']; $ret = (int)$r['returned'];
      $out[(int)$r['id']] = [
        'id' => (int)$r['id'], 'product_id' => (int)$r['product_id'], 'name' => (string)$r['pname'], 'qty' => $qty,
        'price' => round((float)$r['price'], 2), 'cost' => $r['cost'] !== null ? round((float)$r['cost'], 2) : null,
        'returned' => $ret, 'remaining' => max(0, $qty - $ret), 'ratio' => $ratio,
        'unit_net' => round((float)$r['price'] * (1 - $ratio), 2),
      ];
    }
    return $out;
  }

  /** ফেরতের অবস্থা: null (ফেরত নেই) | 'partial' (কিছু পণ্য ফেরত) | 'full' (সব পণ্য ফেরত) */
  function cr_return_state(PDO $pdo, int $orderId): ?string {
    if (!cr_has_returns($pdo, $orderId)) return null;
    $items = cr_items($pdo, $orderId);
    if (!$items) return 'partial';
    foreach ($items as $it) if ($it['remaining'] > 0) return 'partial';
    return 'full';
  }

  function cr_has_returns(PDO $pdo, int $orderId): bool {
    try {
      $st = $pdo->prepare("SELECT 1 FROM customer_returns WHERE order_id=? LIMIT 1");
      $st->execute([$orderId]);
      return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
  }

  function cr_link_request(PDO $pdo, string $sql, array $args): void {
    try { $pdo->prepare($sql)->execute($args); }
    catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }
  }

  function cr_admin(): ?string {
    return (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['admin_username'])) ? mb_substr((string)$_SESSION['admin_username'], 0, 60) : null;
  }

  /** orders.returned_amount/refunded_amount-কে ফেরত-সারি থেকে নতুন করে হিসাব করে বসায় */
  function cr_resync(PDO $pdo, int $orderId, ?int $now = null): void {
    $st = $pdo->prepare("SELECT COALESCE(SUM(items_total),0), COALESCE(SUM(refund_amount),0) FROM customer_returns WHERE order_id=?");
    $st->execute([$orderId]);
    [$ret, $ref] = $st->fetch(PDO::FETCH_NUM);
    $pdo->prepare("UPDATE orders SET returned_amount=?, refunded_amount=? WHERE id=?")->execute([round((float)$ret, 2), round((float)$ref, 2), $orderId]);
    lg_pay_sync($pdo, $orderId, $now);
  }

  /**
   * ফেরত তৈরি। $lines = [order_item_id => ['qty'=>int, 'restock'=>bool]]
   * @return array{0:bool,1:string,2:int} [সফল?, বার্তা, ফেরত-id]
   */
  function cr_create(PDO $pdo, int $orderId, array $lines, string $reason = '', $refund = '', string $method = '', string $note = '', $date = null, ?int $now = null): array {
    $now = $now ?? time();
    if (!cr_ready($pdo)) return [false, 'ফেরতের টেবিল তৈরি হয়নি।', 0];
    $d = $date === null ? date('Y-m-d', $now) : cr_valid_date($date, $now);
    if ($d === null) return [false, 'তারিখ সঠিক নয় বা ভবিষ্যতের।', 0];
    $refundAmt = cr_money($refund);
    if ($refundAmt === null) return [false, 'রিফান্ডের পরিমাণ সঠিক নয়।', 0];
    $method = mb_substr(trim($method), 0, 30);
    if ($method !== '' && !isset(cr_methods()[$method])) return [false, 'রিফান্ডের মাধ্যম সঠিক নয়।', 0];
    $reason = mb_substr(trim($reason), 0, 255);
    if (mb_strlen($reason) < 2) return [false, 'ফেরতের কারণ লিখতে হবে (কমপক্ষে ২ অক্ষর)।', 0];
    $note = mb_substr(trim($note), 0, 255);

    $want = [];
    foreach ($lines as $oiId => $ln) {
      $oiId = is_int($oiId) || (is_string($oiId) && ctype_digit($oiId)) ? (int)$oiId : 0;
      if ($oiId <= 0 || !is_array($ln)) continue;
      $q = $ln['qty'] ?? 0;
      $q = (is_int($q) || (is_string($q) && ctype_digit(trim($q)))) ? (int)$q : -1;
      if ($q < 0) return [false, 'ফেরতের পরিমাণ সঠিক নয়।', 0];
      if ($q === 0) continue;
      $want[$oiId] = ['qty' => $q, 'restock' => !empty($ln['restock'])];
    }
    if (!$want) return [false, 'কোনো পণ্য বাছা হয়নি।', 0];

    try {
      $pdo->beginTransaction();
      $m = lg_order_money($pdo, $orderId, true);
      if (!$m) { $pdo->rollBack(); return [false, 'অর্ডার পাওয়া যায়নি।', 0]; }
      if (strtolower($m['status']) !== 'delivered') { $pdo->rollBack(); return [false, 'শুধু Delivered অর্ডারে ফেরত নেওয়া যায়।', 0]; }

      $items = cr_items($pdo, $orderId);
      $itemsTotal = 0.0; $rows = [];
      foreach ($want as $oiId => $w) {
        if (!isset($items[$oiId])) { $pdo->rollBack(); return [false, 'পণ্যটি এই অর্ডারের নয়।', 0]; }
        $it = $items[$oiId];
        if ($w['qty'] > $it['remaining']) {
          $pdo->rollBack();
          return [false, '“' . $it['name'] . '” আর সর্বোচ্চ ' . $it['remaining'] . 'টি ফেরত নেওয়া যাবে।', 0];
        }
        $gross = round($w['qty'] * $it['price'], 2);
        $net = round($gross * (1 - $it['ratio']), 2);
        $itemsTotal += $net;
        $rows[] = [$oiId, $it, $w, $gross, $net];
      }
      $itemsTotal = round($itemsTotal, 2);

      $maxRefund = max(0.0, round($m['net_paid'] - ($m['net_total'] - $itemsTotal), 2));
      if ($refundAmt > $maxRefund + 0.004) {
        $pdo->rollBack();
        return [false, 'রিফান্ড সর্বোচ্চ ৳' . number_format($maxRefund, 0) . ' হতে পারে (ফেরতের পর যতটা বেশি আদায় হয়ে থাকে)।', 0];
      }

      $pdo->prepare("INSERT INTO customer_returns(order_id, return_date, items_total, refund_amount, refund_method, refund_note, reason, by_user, created_at)
                     VALUES (?,?,?,?,?,?,?,?,?)")
          ->execute([$orderId, $d, $itemsTotal, $refundAmt, $method !== '' ? $method : null, $note !== '' ? $note : null,
                     $reason !== '' ? $reason : null, cr_admin(), date('Y-m-d H:i:s', $now)]);
      $rid = (int)$pdo->lastInsertId();

      $ins = $pdo->prepare("INSERT INTO customer_return_items(return_id, order_item_id, product_id, product_name, qty, unit_price, line_gross, line_total, unit_cost, restock)
                            VALUES (?,?,?,?,?,?,?,?,?,?)");
      $code = (string)($pdo->query("SELECT order_code FROM orders WHERE id=" . (int)$orderId)->fetchColumn() ?: $orderId);
      foreach ($rows as [$oiId, $it, $w, $gross, $net]) {
        $ins->execute([$rid, $oiId, $it['product_id'], mb_substr($it['name'], 0, 191), $w['qty'], $it['price'], $gross, $net, $it['cost'], $w['restock'] ? 1 : 0]);
        if ($w['restock']) {
          $pdo->prepare("UPDATE products SET stock = stock + ? WHERE id=?")->execute([$w['qty'], $it['product_id']]);
          lg_stock_record($pdo, $it['product_id'], $w['qty'], 'return_customer', 'customer_return', $rid, 'অর্ডার #' . $code . ' ফেরত', $now);
        }
      }
      cr_resync($pdo, $orderId, $now);
      cr_link_request($pdo, "UPDATE return_requests SET status='completed', return_id=? WHERE order_id=? AND status IN ('pending','approved')", [$rid, $orderId]);
      $pdo->commit();
      return [true, 'ফেরত সংরক্ষণ হয়েছে।', $rid];
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      error_log('[returns create] ' . $e->getMessage());
      return [false, 'ফেরত সংরক্ষণ করা যায়নি।', 0];
    }
  }

  /** পরে রিফান্ড দিলে: আগের ফেরতে রিফান্ডের টাকা যোগ। @return array{0:bool,1:string} */
  function cr_add_refund(PDO $pdo, int $returnId, $amount, string $method = '', string $note = '', ?int $now = null): array {
    $amt = cr_money($amount);
    if ($amt === null || $amt <= 0) return [false, 'রিফান্ডের পরিমাণ ০-এর বেশি হতে হবে।'];
    $method = mb_substr(trim($method), 0, 30);
    if ($method !== '' && !isset(cr_methods()[$method])) return [false, 'রিফান্ডের মাধ্যম সঠিক নয়।'];
    try {
      $pdo->beginTransaction();
      $st = $pdo->prepare("SELECT order_id, refund_amount FROM customer_returns WHERE id=? FOR UPDATE");
      $st->execute([$returnId]);
      $r = $st->fetch(PDO::FETCH_ASSOC);
      if (!$r) { $pdo->rollBack(); return [false, 'ফেরত পাওয়া যায়নি।']; }
      $m = lg_order_money($pdo, (int)$r['order_id'], true);
      $maxRefund = $m ? max(0.0, round($m['net_paid'] - $m['net_total'], 2)) : 0.0;
      if (!$m || $amt > $maxRefund + 0.004) {
        $pdo->rollBack();
        return [false, 'রিফান্ড সর্বোচ্চ ৳' . number_format($maxRefund, 0) . ' হতে পারে (ফেরতের পর যতটা বেশি আদায় হয়ে থাকে)।'];
      }
      $pdo->prepare("UPDATE customer_returns SET refund_amount = refund_amount + ?, refund_method = COALESCE(NULLIF(?, ''), refund_method),
                     refund_note = COALESCE(NULLIF(?, ''), refund_note) WHERE id=?")
          ->execute([$amt, $method, mb_substr(trim($note), 0, 255), $returnId]);
      cr_resync($pdo, (int)$r['order_id'], $now);
      $pdo->commit();
      return [true, 'রিফান্ড যোগ হয়েছে।'];
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      error_log('[returns refund] ' . $e->getMessage());
      return [false, 'রিফান্ড যোগ করা যায়নি।'];
    }
  }

  /** ফেরত বাতিল: স্টকে ফেরানো পণ্য আবার কমে (স্টক ০-এর নিচে নামে না), অর্ডারের ফেরত/রিফান্ড কমে। @return array{0:bool,1:string} */
  function cr_delete(PDO $pdo, int $returnId, ?int $now = null): array {
    try {
      $pdo->beginTransaction();
      $st = $pdo->prepare("SELECT order_id FROM customer_returns WHERE id=? FOR UPDATE");
      $st->execute([$returnId]);
      $oid = $st->fetchColumn();
      if ($oid === false) { $pdo->rollBack(); return [false, 'ফেরত পাওয়া যায়নি।']; }
      $oid = (int)$oid;
      lg_order_money($pdo, $oid, true);
      $code = (string)($pdo->query("SELECT order_code FROM orders WHERE id=" . $oid)->fetchColumn() ?: $oid);
      $its = $pdo->prepare("SELECT product_id, qty FROM customer_return_items WHERE return_id=? AND restock=1");
      $its->execute([$returnId]);
      foreach ($its->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = $pdo->prepare("SELECT stock FROM products WHERE id=? FOR UPDATE");
        $s->execute([(int)$r['product_id']]);
        $have = (int)$s->fetchColumn();
        $take = min($have, (int)$r['qty']);
        if ($take > 0) {
          $pdo->prepare("UPDATE products SET stock = stock - ? WHERE id=?")->execute([$take, (int)$r['product_id']]);
          lg_stock_record($pdo, (int)$r['product_id'], -$take, 'return_customer_undo', 'customer_return', $returnId, 'অর্ডার #' . $code . ' ফেরত বাতিল', $now);
        }
      }
      $pdo->prepare("DELETE FROM customer_return_items WHERE return_id=?")->execute([$returnId]);
      $pdo->prepare("DELETE FROM customer_returns WHERE id=?")->execute([$returnId]);
      cr_resync($pdo, $oid, $now);
      cr_link_request($pdo, "UPDATE return_requests SET status='approved', return_id=NULL WHERE return_id=?", [$returnId]);
      $pdo->commit();
      return [true, 'ফেরত বাতিল হয়েছে।'];
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      error_log('[returns delete] ' . $e->getMessage());
      return [false, 'ফেরত বাতিল করা যায়নি।'];
    }
  }

  /** একটি অর্ডারের ফেরতগুলো (প্রতিটিতে 'items')। */
  function cr_list_for_order(PDO $pdo, int $orderId): array {
    try {
      $st = $pdo->prepare("SELECT * FROM customer_returns WHERE order_id=? ORDER BY return_date, id");
      $st->execute([$orderId]);
      $rows = $st->fetchAll(PDO::FETCH_ASSOC);
      $it = $pdo->prepare("SELECT * FROM customer_return_items WHERE return_id=? ORDER BY id");
      foreach ($rows as &$r) { $it->execute([(int)$r['id']]); $r['items'] = $it->fetchAll(PDO::FETCH_ASSOC); }
      unset($r);
      return $rows;
    } catch (Throwable $e) { return []; }
  }

  /** তারিখ-সীমার ফেরত (ফেরতের তারিখ ধরে) অর্ডারের তথ্যসহ। @return array{rows:array,items_total:float,refund_total:float,count:int} */
  function cr_report(PDO $pdo, array $range): array {
    $out = ['rows' => [], 'items_total' => 0.0, 'refund_total' => 0.0, 'count' => 0];
    try {
      $st = $pdo->prepare("SELECT r.*, o.order_code, o.customer_name, o.mobile,
                                  (SELECT GROUP_CONCAT(CONCAT(i.product_name, ' ×', i.qty, IF(i.restock=1, '', ' (damaged)')) SEPARATOR ', ')
                                   FROM customer_return_items i WHERE i.return_id = r.id) AS items_text
                           FROM customer_returns r LEFT JOIN orders o ON o.id = r.order_id
                           WHERE r.return_date >= ? AND r.return_date <= ? ORDER BY r.return_date DESC, r.id DESC LIMIT 500");
      $st->execute([$range['from'], $range['to']]);
      $out['rows'] = $st->fetchAll(PDO::FETCH_ASSOC);
      $t = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(items_total),0), COALESCE(SUM(refund_amount),0) FROM customer_returns WHERE return_date >= ? AND return_date <= ?");
      $t->execute([$range['from'], $range['to']]);
      [$c, $i, $f] = $t->fetch(PDO::FETCH_NUM);
      $out['count'] = (int)$c; $out['items_total'] = round((float)$i, 2); $out['refund_total'] = round((float)$f, 2);
    } catch (Throwable $e) {}
    return $out;
  }
}

<?php
// includes/coupons.php — কুপন কোড (cp_*)
// নিয়ম: কুপনের ছাড় সাবটোটালের ওপর (ডেলিভারি চার্জে নয়) এবং orders.discount-এ বসে — তাই মোট, ফেরত ও রিপোর্ট আলাদা কিছু ছাড়াই ঠিক থাকে।
//        ব্যবহার-গণনায় বাতিল (cancelled) অর্ডার ধরা হয় না — বাতিল হলে সেই ব্যবহার আবার ফাঁকা হয়।

if (!defined('CP_MAX_FIXED')) define('CP_MAX_FIXED', 1000000);

if (!function_exists('cp_evaluate')) {


  function cp_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
      $ready = (bool)$pdo->query("SHOW TABLES LIKE 'coupons'")->fetchColumn()
            && (bool)$pdo->query("SHOW COLUMNS FROM orders LIKE 'coupon_code'")->fetchColumn();
    } catch (Throwable $e) { $ready = false; }
    if (!$ready) { $r = $ready; $ready = null; return $r; }
    return $ready;
  }

  /** বড় হাতের A-Z, 0-9, _ - (৩–৪০ অক্ষর); অবৈধ হলে '' */
  function cp_normalize($code): string {
    if (!is_scalar($code)) return '';
    $c = strtoupper(preg_replace('/\s+/', '', (string)$code));
    return preg_match('/^[A-Z0-9_-]{3,40}$/', $c) ? $c : '';
  }

  function cp_find(PDO $pdo, string $code, bool $lock = false): ?array {
    if ($code === '') return null;
    try {
      $st = $pdo->prepare("SELECT * FROM coupons WHERE code=? LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
      $st->execute([$code]);
      return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) { return null; }
  }

  /** বাতিল-বাদে ব্যবহারের সংখ্যা (মোবাইল দিলে শুধু ওই মোবাইলের) */
  function cp_used_count(PDO $pdo, int $couponId, ?string $mobile = null): int {
    try {
      $sql = "SELECT COUNT(*) FROM coupon_redemptions r JOIN orders o ON o.id = r.order_id WHERE r.coupon_id = ? AND o.status <> 'cancelled'";
      $p = [$couponId];
      if ($mobile !== null) { $sql .= " AND r.mobile = ?"; $p[] = $mobile; }
      $st = $pdo->prepare($sql);
      $st->execute($p);
      return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
  }

  function cp_amount(array $c, float $subtotal): float {
    $v = (float)$c['value'];
    if ($c['type'] === 'percent') {
      $amt = round($subtotal * $v / 100, 2);
      if ($c['max_discount'] !== null && (float)$c['max_discount'] > 0) $amt = min($amt, (float)$c['max_discount']);
    } else {
      $amt = $v;
    }
    return round(max(0.0, min($amt, $subtotal)), 2);
  }

  /**
   * কুপন যাচাই ও ছাড়ের হিসাব।
   * @return array{ok:bool,msg:string,coupon:?array,discount:float}
   */
  function cp_evaluate(PDO $pdo, $rawCode, float $subtotal, ?string $mobile = null, ?int $now = null, bool $lock = false): array {
    $now = $now ?? time();
    $fail = fn(string $m, ?array $c = null) => ['ok' => false, 'msg' => $m, 'coupon' => $c, 'discount' => 0.0];
    if (!cp_ready($pdo)) return $fail('কুপন এখন চালু নেই।');
    $code = cp_normalize($rawCode);
    if ($code === '') return $fail('কুপন কোড সঠিক নয়।');
    $c = cp_find($pdo, $code, $lock);
    if (!$c) return $fail('কুপন কোড সঠিক নয়।');

    $today = date('Y-m-d', $now);
    if (!(int)$c['active']) return $fail('কুপনটি এখন বন্ধ আছে।', $c);
    if ($c['starts_on'] !== null && $today < $c['starts_on']) return $fail('কুপনটি এখনো চালু হয়নি।', $c);
    if ($c['ends_on'] !== null && $today > $c['ends_on']) return $fail('কুপনটির মেয়াদ শেষ।', $c);
    if ($c['usage_limit'] !== null && cp_used_count($pdo, (int)$c['id']) >= (int)$c['usage_limit']) return $fail('কুপনটির ব্যবহারের সীমা শেষ।', $c);
    if ($mobile !== null && $mobile !== '' && $c['per_mobile_limit'] !== null && cp_used_count($pdo, (int)$c['id'], $mobile) >= (int)$c['per_mobile_limit']) {
      return $fail('এই মোবাইল নম্বরে কুপনটি আগেই ব্যবহার হয়েছে।', $c);
    }
    if ((float)$c['min_order'] > 0 && $subtotal + 0.004 < (float)$c['min_order']) {
      return $fail('এই কুপনের জন্য সর্বনিম্ন অর্ডার ৳' . number_format((float)$c['min_order'], 0) . '।', $c);
    }
    $amt = cp_amount($c, $subtotal);
    if ($amt <= 0) return $fail('এই অর্ডারে কুপনে কোনো ছাড় হয় না।', $c);
    return ['ok' => true, 'msg' => 'কুপন প্রযোজ্য হয়েছে।', 'coupon' => $c, 'discount' => $amt];
  }

  /** অর্ডার তৈরির ট্রানজ্যাকশনের ভেতরে ডাকুন (আগে cp_evaluate(..., lock: true)) */
  function cp_redeem(PDO $pdo, int $couponId, int $orderId, string $mobile, float $amount, ?int $now = null): bool {
    try {
      $pdo->prepare("INSERT INTO coupon_redemptions(coupon_id, order_id, mobile, amount, created_at) VALUES (?,?,?,?,?)")
          ->execute([$couponId, $orderId, mb_substr($mobile, 0, 20), round($amount, 2), date('Y-m-d H:i:s', $now ?? time())]);
      return true;
    } catch (Throwable $e) {
      error_log('[coupon redeem] ' . $e->getMessage());
      return false;
    }
  }

  /** কার্ট (product_id => qty) থেকে সাবটোটাল: শুধু সক্রিয় ও স্টকে-থাকা পণ্য, পরিমাণ স্টকের বেশি নয় (checkout.php-র নিয়ম) */
  function cp_cart_subtotal(PDO $pdo, array $cart): float {
    $ids = array_values(array_filter(array_map('intval', array_keys($cart)), fn($i) => $i > 0));
    if (!$ids) return 0.0;
    try {
      $st = $pdo->prepare("SELECT id, price, stock FROM products WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND active=1");
      $st->execute($ids);
      $sum = 0.0;
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $stock = max(0, (int)$r['stock']);
        if ($stock === 0) continue;
        $q = min($stock, max(1, (int)($cart[(int)$r['id']] ?? 1)));
        $sum += $q * (float)$r['price'];
      }
      return round($sum, 2);
    } catch (Throwable $e) { return 0.0; }
  }

  function cp_describe(array $c): string {
    if ($c['type'] === 'percent') {
      $t = rtrim(rtrim(number_format((float)$c['value'], 2, '.', ''), '0'), '.') . '%';
      if ($c['max_discount'] !== null && (float)$c['max_discount'] > 0) $t .= ' (max ৳' . number_format((float)$c['max_discount'], 0) . ')';
      return $t;
    }
    return '৳' . number_format((float)$c['value'], 0);
  }

  /* ===================== অ্যাডমিন ===================== */

  function cp_valid_date($v): ?string {
    $d = is_scalar($v) ? trim((string)$v) : '';
    if ($d === '') return '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 2000 || (int)$m[1] > 2100) return null;
    return $d;
  }

  function cp_int_or_null($v, string &$err, string $label): ?int {
    if ($v === null || (is_string($v) && trim($v) === '')) return null;
    if (!is_scalar($v) || !preg_match('/^\d{1,9}$/', trim((string)$v)) || (int)trim((string)$v) < 1) { $err = $label . ' ১ বা তার বেশি পূর্ণসংখ্যা হতে হবে।'; return null; }
    return (int)trim((string)$v);
  }

  /** @return array{0:?array,1:string} [পরিষ্কার ডেটা|null, ত্রুটি] */
  function cp_clean_input(array $in): array {
    $code = cp_normalize($in['code'] ?? '');
    if ($code === '') return [null, 'কুপন কোড ৩–৪০ অক্ষরের হতে হবে (ইংরেজি অক্ষর, সংখ্যা, - বা _)।'];
    $type = ($in['type'] ?? '') === 'fixed' ? 'fixed' : (($in['type'] ?? '') === 'percent' ? 'percent' : '');
    if ($type === '') return [null, 'ছাড়ের ধরন বাছুন।'];
    $vRaw = is_scalar($in['value'] ?? null) ? trim(str_replace(',', '', (string)$in['value'])) : '';
    if ($vRaw === '' || !is_numeric($vRaw) || (float)$vRaw <= 0) return [null, 'ছাড়ের পরিমাণ ০-এর বেশি সংখ্যা হতে হবে।'];
    $value = round((float)$vRaw, 2);
    if ($type === 'percent' && $value > 100) return [null, 'শতাংশ ১০০-এর বেশি হতে পারে না।'];
    if ($type === 'fixed' && $value > CP_MAX_FIXED) return [null, 'ছাড়ের পরিমাণ অনেক বড়।'];

    $max = null;
    $mRaw = is_scalar($in['max_discount'] ?? null) ? trim(str_replace(',', '', (string)$in['max_discount'])) : '';
    if ($mRaw !== '') {
      if (!is_numeric($mRaw) || (float)$mRaw <= 0 || (float)$mRaw > CP_MAX_FIXED) return [null, 'সর্বোচ্চ ছাড় ০-এর বেশি সংখ্যা হতে হবে।'];
      $max = $type === 'percent' ? round((float)$mRaw, 2) : null;
    }
    $minRaw = is_scalar($in['min_order'] ?? null) ? trim(str_replace(',', '', (string)$in['min_order'])) : '';
    if ($minRaw === '') $minRaw = '0';
    if (!is_numeric($minRaw) || (float)$minRaw < 0 || (float)$minRaw > 100000000) return [null, 'সর্বনিম্ন অর্ডার ০ বা ধনাত্মক সংখ্যা হতে হবে।'];

    $from = cp_valid_date($in['starts_on'] ?? ''); $to = cp_valid_date($in['ends_on'] ?? '');
    if ($from === null || $to === null) return [null, 'তারিখ সঠিক নয়।'];
    if ($from !== '' && $to !== '' && $from > $to) return [null, 'শুরুর তারিখ শেষের তারিখের পরে হতে পারে না।'];

    $err = '';
    $limit = cp_int_or_null($in['usage_limit'] ?? null, $err, 'মোট ব্যবহারের সীমা');
    if ($err !== '') return [null, $err];
    $perMobile = cp_int_or_null($in['per_mobile_limit'] ?? null, $err, 'প্রতি মোবাইলে সীমা');
    if ($err !== '') return [null, $err];

    $note = is_scalar($in['note'] ?? null) ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$in['note'])), 0, 160) : '';
    return [[
      'code' => $code, 'type' => $type, 'value' => $value, 'max_discount' => $max, 'min_order' => round((float)$minRaw, 2),
      'starts_on' => $from !== '' ? $from : null, 'ends_on' => $to !== '' ? $to : null,
      'usage_limit' => $limit, 'per_mobile_limit' => $perMobile, 'active' => !empty($in['active']) ? 1 : 0, 'note' => $note !== '' ? $note : null,
    ], ''];
  }

  /** @return array{0:bool,1:string,2:int} */
  function cp_save(PDO $pdo, array $in, int $id = 0, ?int $now = null): array {
    [$d, $err] = cp_clean_input($in);
    if ($d === null) return [false, $err, 0];
    try {
      $dup = $pdo->prepare("SELECT id FROM coupons WHERE code=? AND id<>? LIMIT 1");
      $dup->execute([$d['code'], $id]);
      if ($dup->fetchColumn()) return [false, 'এই কোড আগে থেকেই আছে।', 0];
      if ($id > 0) {
        $st = $pdo->prepare("UPDATE coupons SET code=?, type=?, value=?, max_discount=?, min_order=?, starts_on=?, ends_on=?, usage_limit=?, per_mobile_limit=?, active=?, note=? WHERE id=?");
        $st->execute([$d['code'], $d['type'], $d['value'], $d['max_discount'], $d['min_order'], $d['starts_on'], $d['ends_on'], $d['usage_limit'], $d['per_mobile_limit'], $d['active'], $d['note'], $id]);
        return [true, 'কুপন আপডেট হয়েছে।', $id];
      }
      $st = $pdo->prepare("INSERT INTO coupons(code, type, value, max_discount, min_order, starts_on, ends_on, usage_limit, per_mobile_limit, active, note, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
      $st->execute([$d['code'], $d['type'], $d['value'], $d['max_discount'], $d['min_order'], $d['starts_on'], $d['ends_on'], $d['usage_limit'], $d['per_mobile_limit'], $d['active'], $d['note'], date('Y-m-d H:i:s', $now ?? time())]);
      return [true, 'কুপন তৈরি হয়েছে।', (int)$pdo->lastInsertId()];
    } catch (Throwable $e) {
      error_log('[coupon save] ' . $e->getMessage());
      return [false, 'কুপন সংরক্ষণ করা যায়নি।', 0];
    }
  }

  function cp_toggle(PDO $pdo, int $id): bool {
    try { return $pdo->prepare("UPDATE coupons SET active = 1 - active WHERE id=?")->execute([$id]); } catch (Throwable $e) { return false; }
  }

  /** একবারও ব্যবহার না হলে মোছে; ব্যবহার হলে মোছে না (হিসাব ঠিক রাখতে) @return array{0:bool,1:string} */
  function cp_delete(PDO $pdo, int $id): array {
    try {
      $u = $pdo->prepare("SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id=?");
      $u->execute([$id]);
      if ((int)$u->fetchColumn() > 0) return [false, 'কুপনটি আগে ব্যবহার হয়েছে, তাই মোছা যাবে না। বন্ধ করে রাখুন।'];
      $st = $pdo->prepare("DELETE FROM coupons WHERE id=?");
      $st->execute([$id]);
      return $st->rowCount() ? [true, 'কুপন মোছা হয়েছে।'] : [false, 'কুপন পাওয়া যায়নি।'];
    } catch (Throwable $e) { return [false, 'মোছা যায়নি।']; }
  }

  /** তালিকা: প্রতিটিতে used (বাতিল-বাদে ব্যবহার) ও given (মোট ছাড়) */
  function cp_list(PDO $pdo): array {
    try {
      return $pdo->query("SELECT c.*, COALESCE(u.n,0) AS used, COALESCE(u.amt,0) AS given
        FROM coupons c LEFT JOIN (SELECT r.coupon_id, COUNT(*) n, SUM(r.amount) amt FROM coupon_redemptions r JOIN orders o ON o.id=r.order_id WHERE o.status<>'cancelled' GROUP BY r.coupon_id) u ON u.coupon_id = c.id
        ORDER BY c.active DESC, c.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
  }

  function cp_status(array $c, ?int $now = null): array {
    $today = date('Y-m-d', $now ?? time());
    if (!(int)$c['active']) return ['Off', 'bg-secondary'];
    if ($c['ends_on'] !== null && $today > $c['ends_on']) return ['Expired', 'bg-dark'];
    if ($c['starts_on'] !== null && $today < $c['starts_on']) return ['Scheduled', 'bg-info text-dark'];
    if ($c['usage_limit'] !== null && isset($c['used']) && (int)$c['used'] >= (int)$c['usage_limit']) return ['Used up', 'bg-warning text-dark'];
    return ['Active', 'bg-success'];
  }
}

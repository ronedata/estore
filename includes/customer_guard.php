<?php
// includes/customer_guard.php — গ্রাহক লগইন/রিসেট ও public ফর্মের রেট-লিমিট
// নীতি: ডাটাবেস সমস্যায় আটকায় না (fail-open); IP ls_client_ip() দিয়ে (প্রক্সি-নিরাপদ)

if (!function_exists('cg_setting')) {
  function cg_setting(string $key, int $default): int {
    try {
      $st = get_pdo()->prepare("SELECT `value` FROM settings WHERE `key`=? LIMIT 1");
      $st->execute([$key]);
      $v = $st->fetchColumn();
      return ($v !== false && $v !== null && trim((string)$v) !== '') ? (int)$v : $default;
    } catch (Throwable $e) { return $default; }
  }
}

if (!function_exists('cg_ip')) {
  function cg_ip(): string {
    try {
      require_once __DIR__ . '/login_security.php';
      return ls_client_ip('auto');
    } catch (Throwable $e) {
      return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }
  }
}

/* ===================== গ্রাহক লগইন ===================== */

if (!function_exists('cg_login_enabled')) {
  function cg_login_enabled(): bool { return cg_setting('customer_login_enabled', 1) === 1; }
}

if (!function_exists('cg_login_window')) {
  /** IP-ভিত্তিক ব্যর্থ চেষ্টার সংখ্যা ও কত সেকেন্ড বাকি */
  function cg_login_state(?int $now = null): array {
    $now = $now ?? time();
    $max = max(1, cg_setting('customer_login_max', 5));
    $mins = max(1, cg_setting('customer_login_minutes', 15));
    $ip = cg_ip();
    $count = 0; $oldest = null;
    try {
      $st = get_pdo()->prepare("SELECT COUNT(*), MIN(created_at) FROM customer_login_attempts
                                WHERE ip=? AND success=0 AND created_at >= ?");
      $st->execute([$ip, date('Y-m-d H:i:s', $now - $mins * 60)]);
      [$count, $oldest] = $st->fetch(PDO::FETCH_NUM);
    } catch (Throwable $e) {}
    $count = (int)$count;
    $wait = 0;
    if ($count >= $max && $oldest) {
      $wait = max(0, strtotime($oldest) + $mins * 60 - $now);
    }
    return ['locked' => $wait > 0, 'count' => $count, 'max' => $max, 'wait' => $wait, 'ip' => $ip];
  }
}

if (!function_exists('cg_login_fail')) {
  function cg_login_fail(string $mobile): void {
    try {
      get_pdo()->prepare("INSERT INTO customer_login_attempts(ip, mobile, success, created_at) VALUES(?,?,0,?)")
        ->execute([cg_ip(), mb_substr($mobile, 0, 20), date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {}
  }
}

if (!function_exists('cg_login_success')) {
  /** সফল লগইনে শুধু এই IP-র ব্যর্থ চেষ্টা মুছে ফেলা হয় (অন্য কারও নয়) */
  function cg_login_success(string $mobile): void {
    try {
      $ip = cg_ip();
      $pdo = get_pdo();
      $pdo->prepare("DELETE FROM customer_login_attempts WHERE ip=? AND success=0")->execute([$ip]);
      $pdo->prepare("INSERT INTO customer_login_attempts(ip, mobile, success, created_at) VALUES(?,?,1,?)")
        ->execute([$ip, mb_substr($mobile, 0, 20), date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {}
  }
}

if (!function_exists('cg_wait_text')) {
  function cg_wait_text(int $sec): string {
    if ($sec <= 0) return '';
    if ($sec < 60) return $sec . ' সেকেন্ড';
    return (int)ceil($sec / 60) . ' মিনিট';
  }
}

/* ===================== পাসওয়ার্ড রিসেট ===================== */

if (!function_exists('cg_reset_create')) {
  /** @return ?string প্লেইন টোকেন (ডাটাবেসে শুধু hash); ব্যর্থ হলে null */
  function cg_reset_create(int $customerId, ?int $now = null): ?string {
    $now = $now ?? time();
    $ttl = max(5, cg_setting('reset_ttl_minutes', 30));
    try {
      $pdo = get_pdo();
      $token = bin2hex(random_bytes(32));
      $hash = hash('sha256', $token);
      /* পুরোনো অ-ব্যবহৃত টোকেন বাতিল */
      $pdo->prepare("UPDATE customer_password_resets SET used_at=? WHERE customer_id=? AND used_at IS NULL")
          ->execute([date('Y-m-d H:i:s', $now), $customerId]);
      $pdo->prepare("INSERT INTO customer_password_resets(customer_id, token_hash, expires_at, created_at) VALUES(?,?,?,?)")
          ->execute([$customerId, $hash, date('Y-m-d H:i:s', $now + $ttl * 60), date('Y-m-d H:i:s', $now)]);
      return $token;
    } catch (Throwable $e) { return null; }
  }
}

if (!function_exists('cg_reset_find')) {
  /** @return ?array{id:int,customer_id:int,expires_at:string} */
  function cg_reset_find(string $token, ?int $now = null): ?array {
    $now = $now ?? time();
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    try {
      $st = get_pdo()->prepare("SELECT id, customer_id, expires_at FROM customer_password_resets
                                WHERE token_hash=? AND used_at IS NULL AND expires_at > ? LIMIT 1");
      $st->execute([hash('sha256', $token), date('Y-m-d H:i:s', $now)]);
      $r = $st->fetch(PDO::FETCH_ASSOC);
      return $r ?: null;
    } catch (Throwable $e) { return null; }
  }
}

if (!function_exists('cg_reset_consume')) {
  function cg_reset_consume(int $id, ?int $now = null): void {
    try {
      get_pdo()->prepare("UPDATE customer_password_resets SET used_at=? WHERE id=?")
        ->execute([date('Y-m-d H:i:s', $now ?? time()), $id]);
    } catch (Throwable $e) {}
  }
}

if (!function_exists('cg_reset_purge')) {
  function cg_reset_purge(?int $now = null): void {
    try {
      get_pdo()->prepare("DELETE FROM customer_password_resets WHERE expires_at < ? OR used_at IS NOT NULL")
        ->execute([date('Y-m-d H:i:s', ($now ?? time()) - 86400)]);
    } catch (Throwable $e) {}
  }
}

/* ===================== public ফর্ম-থ্রটল ===================== */

if (!function_exists('th_hit')) {
  /**
   * $bucket-এ এই IP-র সর্বশেষ $minutes-এ কতবার হয়েছে তা গুনে
   * $max ছাড়ালে false ফেরায় (আটকাও), নইলে true (চালাও)।
   */
  function th_hit(string $bucket, int $max, int $minutes, ?int $now = null): bool {
    $now = $now ?? time();
    $ip = cg_ip();
    $since = date('Y-m-d H:i:s', $now - max(1, $minutes) * 60);
    try {
      $pdo = get_pdo();
      $st = $pdo->prepare("SELECT COUNT(*) FROM public_throttle WHERE bucket=? AND ip=? AND created_at >= ?");
      $st->execute([$bucket, $ip, $since]);
      $count = (int)$st->fetchColumn();
      if ($count >= $max) return false;
      $pdo->prepare("INSERT INTO public_throttle(bucket, ip, created_at) VALUES(?,?,?)")
          ->execute([$bucket, $ip, date('Y-m-d H:i:s', $now)]);
      return true;
    } catch (Throwable $e) {
      return true; /* fail-open */
    }
  }
}

if (!function_exists('th_setting')) {
  function th_setting(string $name, int $default): int { return cg_setting($name, $default); }
}

if (!function_exists('th_purge')) {
  function th_purge(?int $now = null): void {
    try {
      get_pdo()->prepare("DELETE FROM public_throttle WHERE created_at < ?")
        ->execute([date('Y-m-d H:i:s', ($now ?? time()) - 86400)]);
    } catch (Throwable $e) {}
  }
}

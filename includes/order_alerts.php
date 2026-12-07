<?php
// includes/order_alerts.php — নতুন অর্ডারের নোটিফিকেশন (na_*)
// "নতুন" = orders.admin_seen_at IS NULL; কোনো অ্যাডমিন অর্ডার খুললে বা "Mark all seen" দিলে দেখা হিসেবে চিহ্নিত হয় (সব অ্যাডমিনের জন্য এক)।
// সব ফাংশন fail-safe: কলাম না থাকলে ০/ফাঁকা ফেরায়, অ্যাডমিন পেজ আটকায় না।

if (!function_exists('na_unseen_count')) {

  function na_ready(PDO $pdo): bool {
    static $r = null;
    if ($r !== null) return $r;
    try { $r = (bool)$pdo->query("SHOW COLUMNS FROM orders LIKE 'admin_seen_at'")->fetchColumn(); } catch (Throwable $e) { $r = false; }
    return $r;
  }

  function na_unseen_count(PDO $pdo): int {
    if (!na_ready($pdo)) return 0;
    try { return (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE admin_seen_at IS NULL")->fetchColumn(); } catch (Throwable $e) { return 0; }
  }

  /** সবচেয়ে বড় অর্ডার-id (নতুন অর্ডার এলে বাড়ে) */
  function na_latest_id(PDO $pdo): int {
    try { return (int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM orders")->fetchColumn(); } catch (Throwable $e) { return 0; }
  }

  /** সর্বশেষ না-দেখা অর্ডার @return array<int,array{id:int,code:string,name:string,total:float,at:string}> */
  function na_latest(PDO $pdo, int $limit = 8): array {
    if (!na_ready($pdo)) return [];
    try {
      $st = $pdo->query("SELECT id, order_code, customer_name, total, created_at FROM orders WHERE admin_seen_at IS NULL ORDER BY id DESC LIMIT " . max(1, min(30, $limit)));
      $out = [];
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (int)$r['id'], 'code' => (string)($r['order_code'] ?: ('#' . $r['id'])), 'name' => (string)$r['customer_name'], 'total' => (float)$r['total'], 'at' => (string)$r['created_at']];
      }
      return $out;
    } catch (Throwable $e) { return []; }
  }

  function na_mark_seen(PDO $pdo, int $orderId): void {
    if ($orderId <= 0 || !na_ready($pdo)) return;
    try { $pdo->prepare("UPDATE orders SET admin_seen_at = NOW() WHERE id=? AND admin_seen_at IS NULL")->execute([$orderId]); } catch (Throwable $e) {}
  }

  function na_mark_all(PDO $pdo): int {
    if (!na_ready($pdo)) return 0;
    try { $st = $pdo->prepare("UPDATE orders SET admin_seen_at = NOW() WHERE admin_seen_at IS NULL"); $st->execute(); return $st->rowCount(); } catch (Throwable $e) { return 0; }
  }
}

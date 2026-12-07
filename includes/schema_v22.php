<?php
// includes/schema_v22.php — নতুন অর্ডারের নোটিফিকেশন: orders.admin_seen_at (NULL = অ্যাডমিন এখনো দেখেনি)
// marker: settings.schema_v22_at

if (!function_exists('ensure_estore_schema_v22')) {

  function ensure_estore_schema_v22(PDO $pdo, bool $force = false): bool {
    static $done = false;
    if ($done && !$force) return true;

    try {
      $stm = $pdo->prepare("SELECT value FROM settings WHERE `key`='schema_v22_at' LIMIT 1");
      $stm->execute();
      if ($stm->fetchColumn() && !$force) { $done = true; return true; }
    } catch (Throwable $e) {}

    try {
      $had = (bool)$pdo->query("SHOW COLUMNS FROM orders LIKE 'admin_seen_at'")->fetchColumn();
      if (!$had) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN admin_seen_at DATETIME NULL AFTER created_at");
        /* আগের সব অর্ডার "দেখা" ধরা হয় — নইলে মাইগ্রেশনের পর পুরোনো অর্ডার নতুন হয়ে ব্যাজ ভরে যেত */
        $pdo->exec("UPDATE orders SET admin_seen_at = created_at WHERE admin_seen_at IS NULL");
      }
      if (!$pdo->query("SHOW INDEX FROM orders WHERE Key_name='idx_orders_unseen'")->fetch()) {
        $pdo->exec("ALTER TABLE orders ADD KEY idx_orders_unseen (admin_seen_at)");
      }
      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('schema_v22_at',?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)")
          ->execute([date('Y-m-d H:i:s')]);
      $done = true;
      return true;
    } catch (Throwable $e) {
      error_log('[estore schema v22] ' . $e->getMessage());
      return false;
    }
  }
}

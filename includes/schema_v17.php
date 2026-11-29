<?php
// includes/schema_v17.php — orders টেবিলে তারিখ/মোবাইল/স্ট্যাটাস ইনডেক্স (রিপোর্ট, ট্র্যাকিং ও অর্ডার-তালিকা দ্রুত)
// additive only; marker: settings.schema_v17_at

if (!function_exists('ensure_estore_schema_v17')) {

  function ensure_estore_schema_v17(PDO $pdo, bool $force = false): bool {
    static $done = false;
    if ($done && !$force) return true;

    try {
      $stm = $pdo->prepare("SELECT value FROM settings WHERE `key`='schema_v17_at' LIMIT 1");
      $stm->execute();
      if ($stm->fetchColumn() && !$force) { $done = true; return true; }
    } catch (Throwable $e) {}

    try {
      $need = [
        'idx_orders_created' => "ALTER TABLE orders ADD KEY idx_orders_created (created_at)",
        'idx_orders_mobile'  => "ALTER TABLE orders ADD KEY idx_orders_mobile (mobile)",
        'idx_orders_status'  => "ALTER TABLE orders ADD KEY idx_orders_status (status)",
      ];
      foreach ($need as $key => $sql) {
        $has = $pdo->query("SHOW INDEX FROM orders WHERE Key_name=" . $pdo->quote($key))->fetch();
        if (!$has) $pdo->exec($sql);
      }

      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('schema_v17_at',?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)")
          ->execute([date('Y-m-d H:i:s')]);

      $done = true;
      return true;
    } catch (Throwable $e) {
      error_log('[estore schema v17] ' . $e->getMessage());
      return false;
    }
  }
}

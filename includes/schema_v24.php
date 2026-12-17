<?php
// includes/schema_v24.php — products.archived (1 = past-order product removed from admin lists, files purged)
// marker: settings.schema_v24_at

if (!function_exists('ensure_estore_schema_v24')) {

  function ensure_estore_schema_v24(PDO $pdo, bool $force = false): bool {
    static $done = false;
    if ($done && !$force) return true;

    try {
      $stm = $pdo->prepare("SELECT value FROM settings WHERE `key`='schema_v24_at' LIMIT 1");
      $stm->execute();
      if ($stm->fetchColumn() && !$force) { $done = true; return true; }
    } catch (Throwable $e) {}

    try {
      $has = $pdo->query("SHOW COLUMNS FROM products LIKE 'archived'")->fetch();
      if (!$has) $pdo->exec("ALTER TABLE products ADD COLUMN archived TINYINT(1) NOT NULL DEFAULT 0, ADD KEY idx_products_archived (archived)");

      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('schema_v24_at',?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)")
          ->execute([date('Y-m-d H:i:s')]);
      $done = true;
      return true;
    } catch (Throwable $e) {
      error_log('[estore schema v24] ' . $e->getMessage());
      return false;
    }
  }
}

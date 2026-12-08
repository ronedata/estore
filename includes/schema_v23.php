<?php
// includes/schema_v23.php — গ্রাহকের ফেরত-আবেদন: return_requests, return_request_items, settings.return_request_days
// marker: settings.schema_v23_at

if (!function_exists('ensure_estore_schema_v23')) {

  function ensure_estore_schema_v23(PDO $pdo, bool $force = false): bool {
    static $done = false;
    if ($done && !$force) return true;

    try {
      $stm = $pdo->prepare("SELECT value FROM settings WHERE `key`='schema_v23_at' LIMIT 1");
      $stm->execute();
      if ($stm->fetchColumn() && !$force) { $done = true; return true; }
    } catch (Throwable $e) {}

    try {
      $pdo->exec("CREATE TABLE IF NOT EXISTS return_requests (
        id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        order_id    INT UNSIGNED NOT NULL,
        customer_id INT UNSIGNED NOT NULL,
        reason      VARCHAR(100) NOT NULL,
        details     VARCHAR(500) NULL,
        status      VARCHAR(12) NOT NULL DEFAULT 'pending',
        admin_note  VARCHAR(255) NULL,
        return_id   BIGINT UNSIGNED NULL,
        created_at  DATETIME NOT NULL,
        decided_at  DATETIME NULL,
        decided_by  VARCHAR(60) NULL,
        PRIMARY KEY (id),
        KEY idx_order (order_id),
        KEY idx_status (status),
        KEY idx_return (return_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      $pdo->exec("CREATE TABLE IF NOT EXISTS return_request_items (
        id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        request_id    BIGINT UNSIGNED NOT NULL,
        order_item_id INT UNSIGNED NOT NULL,
        product_name  VARCHAR(191) NULL,
        qty           INT NOT NULL,
        PRIMARY KEY (id),
        KEY idx_request (request_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      $pdo->exec("INSERT IGNORE INTO settings(`key`,`value`) VALUES('return_request_days','7')");

      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('schema_v23_at',?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)")
          ->execute([date('Y-m-d H:i:s')]);
      $done = true;
      return true;
    } catch (Throwable $e) {
      error_log('[estore schema v23] ' . $e->getMessage());
      return false;
    }
  }
}

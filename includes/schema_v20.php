<?php
// includes/schema_v20.php — গ্রাহক ফেরত/রিফান্ড: customer_returns, customer_return_items, orders.returned_amount/refunded_amount
// marker: settings.schema_v20_at

if (!function_exists('ensure_estore_schema_v20')) {

  function ensure_estore_schema_v20(PDO $pdo, bool $force = false): bool {
    static $done = false;
    if ($done && !$force) return true;

    try {
      $stm = $pdo->prepare("SELECT value FROM settings WHERE `key`='schema_v20_at' LIMIT 1");
      $stm->execute();
      if ($stm->fetchColumn() && !$force) { $done = true; return true; }
    } catch (Throwable $e) {}

    try {
      $pdo->exec("CREATE TABLE IF NOT EXISTS customer_returns (
        id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        order_id      INT UNSIGNED NOT NULL,
        return_date   DATE NOT NULL,
        items_total   DECIMAL(12,2) NOT NULL DEFAULT 0,
        refund_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        refund_method VARCHAR(30) NULL,
        refund_note   VARCHAR(255) NULL,
        reason        VARCHAR(255) NULL,
        by_user       VARCHAR(60) NULL,
        created_at    DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_order (order_id),
        KEY idx_date (return_date)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      $pdo->exec("CREATE TABLE IF NOT EXISTS customer_return_items (
        id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        return_id     BIGINT UNSIGNED NOT NULL,
        order_item_id INT UNSIGNED NOT NULL,
        product_id    INT UNSIGNED NOT NULL,
        product_name  VARCHAR(191) NULL,
        qty           INT NOT NULL,
        unit_price    DECIMAL(12,2) NOT NULL DEFAULT 0,
        line_gross    DECIMAL(12,2) NOT NULL DEFAULT 0,
        line_total    DECIMAL(12,2) NOT NULL DEFAULT 0,
        unit_cost     DECIMAL(12,2) NULL,
        restock       TINYINT(1) NOT NULL DEFAULT 1,
        PRIMARY KEY (id),
        KEY idx_return (return_id),
        KEY idx_order_item (order_item_id),
        KEY idx_product (product_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      if (function_exists('estore_add_column')) {
        estore_add_column($pdo, 'orders', 'returned_amount', "DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER paid_amount");
        estore_add_column($pdo, 'orders', 'refunded_amount', "DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER returned_amount");
      }

      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('schema_v20_at',?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)")
          ->execute([date('Y-m-d H:i:s')]);
      $done = true;
      return true;
    } catch (Throwable $e) {
      error_log('[estore schema v20] ' . $e->getMessage());
      return false;
    }
  }
}

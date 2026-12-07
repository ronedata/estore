<?php
// includes/schema_v21.php — কুপন: coupons, coupon_redemptions, orders.coupon_code
// marker: settings.schema_v21_at

if (!function_exists('ensure_estore_schema_v21')) {

  function ensure_estore_schema_v21(PDO $pdo, bool $force = false): bool {
    static $done = false;
    if ($done && !$force) return true;

    try {
      $stm = $pdo->prepare("SELECT value FROM settings WHERE `key`='schema_v21_at' LIMIT 1");
      $stm->execute();
      if ($stm->fetchColumn() && !$force) { $done = true; return true; }
    } catch (Throwable $e) {}

    try {
      $pdo->exec("CREATE TABLE IF NOT EXISTS coupons (
        id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
        code             VARCHAR(40) NOT NULL,
        type             VARCHAR(10) NOT NULL DEFAULT 'percent',
        value            DECIMAL(10,2) NOT NULL DEFAULT 0,
        max_discount     DECIMAL(10,2) NULL,
        min_order        DECIMAL(10,2) NOT NULL DEFAULT 0,
        starts_on        DATE NULL,
        ends_on          DATE NULL,
        usage_limit      INT UNSIGNED NULL,
        per_mobile_limit INT UNSIGNED NULL,
        active           TINYINT(1) NOT NULL DEFAULT 1,
        note             VARCHAR(160) NULL,
        created_at       DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_code (code)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      $pdo->exec("CREATE TABLE IF NOT EXISTS coupon_redemptions (
        id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        coupon_id  INT UNSIGNED NOT NULL,
        order_id   INT UNSIGNED NOT NULL,
        mobile     VARCHAR(20) NOT NULL,
        amount     DECIMAL(10,2) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_order (order_id),
        KEY idx_coupon (coupon_id),
        KEY idx_coupon_mobile (coupon_id, mobile)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      if (function_exists('estore_add_column')) {
        estore_add_column($pdo, 'orders', 'coupon_code', "VARCHAR(40) NULL AFTER discount_by");
      }

      if (!(bool)$pdo->query("SHOW COLUMNS FROM orders LIKE 'coupon_code'")->fetchColumn()) {
        try { $pdo->exec("ALTER TABLE orders ADD COLUMN coupon_code VARCHAR(40) NULL"); } catch (Throwable $e) { error_log('[estore schema v21] ' . $e->getMessage()); }
        if (!(bool)$pdo->query("SHOW COLUMNS FROM orders LIKE 'coupon_code'")->fetchColumn()) return false;
      }

      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('schema_v21_at',?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)")
          ->execute([date('Y-m-d H:i:s')]);
      $done = true;
      return true;
    } catch (Throwable $e) {
      error_log('[estore schema v21] ' . $e->getMessage());
      return false;
    }
  }
}

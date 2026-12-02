<?php
// includes/schema_v19.php — গ্রাহক লগইন সুরক্ষা (রেট-লিমিট), পাসওয়ার্ড রিসেট টোকেন,
// public ফর্মের throttle, স্টক-লেজার, অর্ডার-স্ট্যাটাস-ইতিহাস, পেমেন্ট-আদায় ও ক্রয়-ফেরত।
// marker: settings.schema_v19_at

if (!function_exists('ensure_estore_schema_v19')) {

  function ensure_estore_schema_v19(PDO $pdo, bool $force = false): bool {
    static $done = false;
    if ($done && !$force) return true;

    try {
      $stm = $pdo->prepare("SELECT value FROM settings WHERE `key`='schema_v19_at' LIMIT 1");
      $stm->execute();
      if ($stm->fetchColumn() && !$force) { $done = true; return true; }
    } catch (Throwable $e) {}

    try {
      $pdo->beginTransaction();

      /* ---------- ১) গ্রাহক লগইন চেষ্টা (রেট-লিমিট) ---------- */
      $pdo->exec("CREATE TABLE IF NOT EXISTS customer_login_attempts (
        id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        ip         VARCHAR(45) NOT NULL,
        mobile     VARCHAR(20) NULL,
        success    TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_ip_time (ip, created_at),
        KEY idx_mobile_time (mobile, created_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      /* ---------- ২) পাসওয়ার্ড রিসেট টোকেন ---------- */
      $pdo->exec("CREATE TABLE IF NOT EXISTS customer_password_resets (
        id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        customer_id INT UNSIGNED NOT NULL,
        token_hash  CHAR(64) NOT NULL,
        expires_at  DATETIME NOT NULL,
        used_at     DATETIME NULL,
        created_at  DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_token (token_hash),
        KEY idx_customer (customer_id),
        KEY idx_expires (expires_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      /* ---------- ৩) public ফর্ম-থ্রটল (contact, review, search) ---------- */
      $pdo->exec("CREATE TABLE IF NOT EXISTS public_throttle (
        id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        bucket     VARCHAR(30) NOT NULL,
        ip         VARCHAR(45) NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_bucket_ip_time (bucket, ip, created_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      /* ---------- ৪) স্টক লেজার ---------- */
      $pdo->exec("CREATE TABLE IF NOT EXISTS stock_movements (
        id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        product_id  INT UNSIGNED NOT NULL,
        delta       INT NOT NULL,
        stock_after INT NOT NULL,
        reason      VARCHAR(30) NOT NULL,
        ref_type    VARCHAR(20) NULL,
        ref_id      INT UNSIGNED NULL,
        note        VARCHAR(255) NULL,
        by_user     VARCHAR(60) NULL,
        created_at  DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_product_time (product_id, created_at),
        KEY idx_reason (reason),
        KEY idx_ref (ref_type, ref_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      /* ---------- ৫) অর্ডার-স্ট্যাটাস ইতিহাস ---------- */
      $pdo->exec("CREATE TABLE IF NOT EXISTS order_status_history (
        id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        order_id   INT UNSIGNED NOT NULL,
        from_status VARCHAR(20) NULL,
        to_status   VARCHAR(20) NOT NULL,
        source      VARCHAR(20) NOT NULL DEFAULT 'admin',
        by_user     VARCHAR(60) NULL,
        note        VARCHAR(255) NULL,
        created_at  DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_order_time (order_id, created_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      /* ---------- ৬) পেমেন্ট আদায় ---------- */
      if (function_exists('estore_add_column')) {
        estore_add_column($pdo, 'orders', 'paid_amount', "DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total");
        estore_add_column($pdo, 'orders', 'paid_at', "DATETIME NULL AFTER paid_amount");
        estore_add_column($pdo, 'orders', 'payment_status', "VARCHAR(20) NOT NULL DEFAULT 'unpaid' AFTER paid_at");
        estore_add_column($pdo, 'orders', 'payment_note', "VARCHAR(255) NULL AFTER payment_status");
        estore_add_column($pdo, 'orders', 'payment_by', "VARCHAR(60) NULL AFTER payment_note");
      }

      $pdo->exec("CREATE TABLE IF NOT EXISTS order_payments (
        id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        order_id     INT UNSIGNED NOT NULL,
        amount       DECIMAL(12,2) NOT NULL,
        method       VARCHAR(30) NULL,
        note         VARCHAR(255) NULL,
        received_at  DATE NOT NULL,
        by_user      VARCHAR(60) NULL,
        created_at   DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_order_time (order_id, received_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      /* ---------- ৭) ক্রয়-ফেরত (সরবরাহকারীকে ফেরত) ---------- */
      $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_returns (
        id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        purchase_id  INT UNSIGNED NOT NULL,
        supplier_id  INT UNSIGNED NULL,
        total        DECIMAL(12,2) NOT NULL DEFAULT 0,
        reason       VARCHAR(255) NULL,
        return_date  DATE NOT NULL,
        by_user      VARCHAR(60) NULL,
        created_at   DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_purchase (purchase_id),
        KEY idx_supplier (supplier_id),
        KEY idx_date (return_date)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_return_items (
        id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        return_id    BIGINT UNSIGNED NOT NULL,
        product_id   INT UNSIGNED NOT NULL,
        product_name VARCHAR(191) NULL,
        qty          INT NOT NULL,
        unit_cost    DECIMAL(12,2) NOT NULL DEFAULT 0,
        line_total   DECIMAL(12,2) NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        KEY idx_return (return_id),
        KEY idx_product (product_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

      /* ---------- ৮) স্টক সমন্বয়ের কারণ-তালিকা (settings-এ) ---------- */
      $pdo->prepare("INSERT IGNORE INTO settings(`key`,`value`) VALUES
        ('customer_login_max', '5'),
        ('customer_login_minutes', '15'),
        ('customer_login_enabled', '1'),
        ('contact_throttle_max', '5'),
        ('contact_throttle_minutes', '15'),
        ('review_throttle_max', '5'),
        ('review_throttle_minutes', '60'),
        ('search_throttle_max', '40'),
        ('search_throttle_minutes', '1'),
        ('reset_ttl_minutes', '30')")->execute();

      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('schema_v19_at',?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)")
          ->execute([date('Y-m-d H:i:s')]);

      $pdo->commit();
      $done = true;
      return true;
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      error_log('[estore schema v19] ' . $e->getMessage());
      return false;
    }
  }
}

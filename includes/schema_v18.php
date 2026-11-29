<?php
// includes/schema_v18.php — contact-মেসেজের নিজস্ব পারমিশন (manage_messages)
// আগে মেসেজ মেনু manage_pages-এ চলত: শুধু পেজ এডিট করার অধিকার থাকলেই গ্রাহকের
// মেসেজ পড়া যেত, আর পেজ-সম্পাদক মেসেজ না দেখেও পেজ মেনু পেত। এখন আলাদা।
// marker: settings.schema_v18_at

if (!function_exists('ensure_estore_schema_v18')) {

  function ensure_estore_schema_v18(PDO $pdo, bool $force = false): bool {
    static $done = false;
    if ($done && !$force) return true;

    try {
      $stm = $pdo->prepare("SELECT value FROM settings WHERE `key`='schema_v18_at' LIMIT 1");
      $stm->execute();
      if ($stm->fetchColumn() && !$force) { $done = true; return true; }
    } catch (Throwable $e) {}

    try {
      $pdo->prepare("INSERT INTO permissions(name, description) VALUES(?,?)
                     ON DUPLICATE KEY UPDATE description=VALUES(description)")
          ->execute(['manage_messages', 'Can read and reply to customer contact messages']);

      /* Super Admin আগে থেকেই সব পারে; নতুন পারমিশনটি তার রোলেও যোগ করি
         (role_permissions থাকলে); fungsi can() Super Admin-কে বাইপাস করে, তবু
         role_form-এ টিক দেখানোর জন্য দরকার। */
      if ($pdo->query("SHOW TABLES LIKE 'role_permissions'")->fetchColumn()) {
        $pdo->exec("INSERT IGNORE INTO role_permissions(role_id, permission_id)
                    SELECT r.id, p.id
                      FROM roles r
                      JOIN permissions p ON p.name='manage_messages'
                     WHERE r.name='Super Admin'");
      }

      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('schema_v18_at',?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value)")
          ->execute([date('Y-m-d H:i:s')]);

      $done = true;
      return true;
    } catch (Throwable $e) {
      error_log('[estore schema v18] ' . $e->getMessage());
      return false;
    }
  }
}

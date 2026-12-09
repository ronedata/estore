<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/seo.php';

$pdo = get_pdo();
$base = seo_origin() . BASE_URL . '/';
$urls = [['', null], ['shop.php', null], ['deals.php', null], ['about.php', null], ['contact.php', null], ['privacy_policy.php', null], ['terms.php', null]];

try {
  foreach ($pdo->query("SELECT id FROM categories WHERE active=1 ORDER BY id") as $r) $urls[] = ['category_products.php?id=' . (int)$r['id'], null];
  foreach ($pdo->query("SELECT id, created_at FROM products WHERE active=1 ORDER BY id DESC LIMIT 45000") as $r) {
    $urls[] = ['product_details.php?id=' . (int)$r['id'], substr((string)$r['created_at'], 0, 10)];
  }
} catch (Throwable $e) { error_log('[sitemap] ' . $e->getMessage()); }

header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as [$path, $date]) {
  echo '<url><loc>' . htmlspecialchars($base . $path, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>'
     . ($date && $date[0] !== '0' ? '<lastmod>' . $date . '</lastmod>' : '') . "</url>\n";
}
echo "</urlset>\n";

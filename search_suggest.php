<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/image_processor.php';
require_once __DIR__.'/includes/customer_guard.php';
header('Content-Type: application/json; charset=UTF-8');

/* সার্চ সাজেশন অসীমভাবে কল করা যাবে না — IP-ভিত্তিক সীমা (১ মিনিটে ৪০) */
if (!th_hit('search', th_setting('search_throttle_max', 40), th_setting('search_throttle_minutes', 1))) {
  http_response_code(429);
  echo json_encode([]);
  exit;
}

$q = trim(qs('q'));
if (mb_strlen($q) < 2) { echo json_encode([]); exit; }

$pdo = get_pdo();
/* LIKE সার্চ (প্রয়োজনে FULLTEXT ব্যবহার করতে পারেন) */
$sql = "SELECT id, name, price, image
        FROM products
        WHERE active=1 AND (name LIKE ? OR description LIKE ?)
        ORDER BY id DESC LIMIT 8";
$like = '%'.$q.'%';
$stm  = $pdo->prepare($sql);
$stm->execute([$like, $like]);
$rows = $stm->fetchAll();

echo json_encode(array_map(function($r){
  return [
    'id'    => (int)$r['id'],
    'name'  => $r['name'],
    'price' => (float)$r['price'],
    'image' => img_thumb_url($r['image'] ?? ''),
  ];
}, $rows));

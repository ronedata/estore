<?php
require_once __DIR__.'/includes/config.php';
$id = safe_int($_GET['id'] ?? null, 0);
header('Location: '.BASE_URL.($id > 0 ? '/product_details.php?id='.$id : '/shop.php'), true, 301);
exit;

<?php
// includes/asset_url.php — CSS/JS লিংকে ফাইল-পরিবর্তনের সময় দিয়ে ?v= (আপলোডের পর ব্রাউজার পুরোনো ক্যাশ ধরে না রাখে)

if (!function_exists('asset_url')) {
  function asset_url(string $path): string {
    $t = @filemtime(dirname(__DIR__) . $path);
    return BASE_URL . $path . ($t ? '?v=' . $t : '');
  }
}

<?php

if (!function_exists('seo_head')) {

  function seo_private_pages(): array {
    return ['cart.php', 'checkout.php', 'place_order.php', 'success.php', 'account.php', 'account_dashboard.php',
            'single_order_details.php', 'track_orders.php', 'wishlist.php', 'forgot_password.php'];
  }

  function seo_origin(): string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/', $host)) $host = 'localhost';
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
          || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    return ($https ? 'https://' : 'http://') . $host;
  }

  function seo_abs(string $url): string {
    if ($url === '' || stripos($url, 'data:') === 0) return '';
    $url = str_replace(' ', '%20', $url);
    if (preg_match('~^https?://~i', $url)) return $url;
    if (strpos($url, '//') === 0) return 'https:' . $url;
    return seo_origin() . '/' . ltrim($url, '/');
  }

  function seo_text($raw, int $max = 160): string {
    $t = preg_replace('/<[^>]*>/', ' ', (string)$raw);
    $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = trim((string)preg_replace('/\s+/u', ' ', $t));
    return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t;
  }

  function seo_canonical(string $page, array $get): string {
    $keys = ['product_details.php' => ['id'], 'category_products.php' => ['id', 'page'], 'shop.php' => ['cat', 'section', 'filter', 'page']][$page] ?? [];
    $q = [];
    foreach ($keys as $k) {
      $v = is_scalar($get[$k] ?? null) ? (string)$get[$k] : '';
      if ($v === '' || ($k === 'page' && (int)$v <= 1)) continue;
      $q[$k] = $k === 'filter' ? $v : (int)$v;
    }
    $path = BASE_URL . '/' . ($page === 'index.php' ? '' : $page);
    return seo_origin() . $path . ($q ? '?' . http_build_query($q) : '');
  }

  /** $seo: description, image (URL), type, price, in_stock, jsonld (array) */
  function seo_head(string $page, string $title, string $siteName, array $seo = [], string $defaultImage = '', string $defaultDescription = '', string $verify = ''): string {
    if (in_array($page, seo_private_pages(), true) || http_response_code() === 404) {
      return '<meta name="robots" content="noindex, nofollow">' . "\n";
    }
    $search = $page === 'shop.php' && is_scalar($_GET['q'] ?? null) && trim((string)$_GET['q']) !== '';
    $desc = seo_text($seo['description'] ?? '') ?: (seo_text($defaultDescription) ?: seo_text($title . ' — ' . $siteName));
    $image = seo_abs((string)($seo['image'] ?? '') ?: $defaultImage);
    $url = seo_canonical($page, $_GET);

    $out = $search ? '<meta name="robots" content="noindex, follow">' . "\n" : '<link rel="canonical" href="' . h($url) . '">' . "\n";
    $out .= '<meta name="description" content="' . h($desc) . '">' . "\n";
    if (preg_match('/^[A-Za-z0-9_-]{10,100}$/', $verify)) $out .= '<meta name="google-site-verification" content="' . $verify . '">' . "\n";
    $tags = ['og:site_name' => $siteName, 'og:locale' => 'bn_BD', 'og:type' => $seo['type'] ?? 'website',
             'og:title' => $title, 'og:description' => $desc, 'og:url' => $url, 'og:image' => $image];
    if (isset($seo['price'])) {
      $tags['product:price:amount'] = number_format((float)$seo['price'], 2, '.', '');
      $tags['product:price:currency'] = 'BDT';
      $tags['product:availability'] = !empty($seo['in_stock']) ? 'in stock' : 'out of stock';
    }
    foreach ($tags as $k => $v) {
      if ((string)$v !== '') $out .= '<meta property="' . $k . '" content="' . h($v) . '">' . "\n";
    }
    $out .= '<meta name="twitter:card" content="' . (isset($seo['image']) && $image !== '' ? 'summary_large_image' : 'summary') . '">' . "\n";
    if (!empty($seo['jsonld'])) {
      $out .= '<script type="application/ld+json">' . json_encode($seo['jsonld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) . '</script>' . "\n";
    }
    return $out;
  }
}

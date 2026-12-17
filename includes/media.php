<?php
// includes/media.php — Media Manager: uploads/ ফোল্ডারের সব ফাইল দেখা (শুধু পড়া; মোছা/সরানো unused_files.php-এর ট্র্যাশ পদ্ধতিতে)
require_once __DIR__ . '/unused_files.php';
require_once __DIR__ . '/image_processor.php';

if (!function_exists('mm_files')) {

  define('MM_PER_PAGE', 48);
  define('MM_IMG_EXT', 'jpg|jpeg|png|webp|gif|heic|heif|ico|svg');
  define('MM_VID_EXT', 'mp4|webm|ogg|ogv|mov|m4v');

  function mm_type(string $rel): string {
    $e = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    if (preg_match('~^(' . MM_IMG_EXT . ')$~', $e)) return 'image';
    if (preg_match('~^(' . MM_VID_EXT . ')$~', $e)) return 'video';
    return 'other';
  }

  function mm_folder(string $rel): string {
    $p = strpos($rel, '/');
    return $p === false ? '(root)' : substr($rel, 0, $p);
  }

  /** @return array<string,array{size:int,mtime:int,type:string,folder:string,name:string}> কী = uploads/-এর ভেতরের আপেক্ষিক পথ */
  function mm_files(): array {
    $out = [];
    foreach (uf_walk(uf_base()) as $rel => $i) {
      $out[$rel] = ['size' => $i['size'], 'mtime' => $i['mtime'], 'type' => mm_type($rel), 'folder' => mm_folder($rel), 'name' => basename($rel)];
    }
    return $out;
  }

  function mm_url(string $rel): string {
    return rtrim(UPLOAD_URL, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
  }

  /** তালিকায় দেখানোর ছোট ছবি: ছোট কপি থাকলে সেটি, নইলে আসল */
  function mm_preview_url(string $rel): string {
    $t = estore_thumb_abs(basename($rel));
    return (strpos($rel, 'thumbs/') !== 0 && strpos($rel, '_trash/') !== 0 && is_file($t))
      ? rtrim(UPLOAD_URL, '/') . '/thumbs/' . rawurlencode(basename($rel)) . '.webp' : mm_url($rel);
  }

  /** @return array<string,array{count:int,size:int,images:int,videos:int,other:int}> */
  function mm_folder_stats(array $files): array {
    $s = [];
    foreach ($files as $f) {
      $k = $f['folder'];
      if (!isset($s[$k])) $s[$k] = ['count' => 0, 'size' => 0, 'images' => 0, 'videos' => 0, 'other' => 0];
      $s[$k]['count']++; $s[$k]['size'] += $f['size'];
      $s[$k][$f['type'] === 'image' ? 'images' : ($f['type'] === 'video' ? 'videos' : 'other')]++;
    }
    uasort($s, function ($a, $b) { return $b['size'] <=> $a['size']; });
    return $s;
  }

  /**
   * ফিল্টার ও সাজানো। $o: dir, type (all|image|video), q, sort (name|size|new|old)
   * @return array<string,array>
   */
  function mm_filter(array $files, array $o): array {
    $dir = (string)($o['dir'] ?? ''); $type = (string)($o['type'] ?? 'all'); $q = mb_strtolower(trim((string)($o['q'] ?? '')), 'UTF-8');
    $out = [];
    foreach ($files as $rel => $f) {
      if ($dir !== '' && $f['folder'] !== $dir) continue;
      if ($type !== 'all' && $f['type'] !== $type) continue;
      if ($q !== '' && mb_strpos(mb_strtolower($rel, 'UTF-8'), $q) === false) continue;
      $out[$rel] = $f;
    }
    switch ((string)($o['sort'] ?? 'name')) {
      case 'size': uasort($out, function ($a, $b) { return $b['size'] <=> $a['size']; }); break;
      case 'new':  uasort($out, function ($a, $b) { return $b['mtime'] <=> $a['mtime']; }); break;
      case 'old':  uasort($out, function ($a, $b) { return $a['mtime'] <=> $b['mtime']; }); break;
      default:     ksort($out);
    }
    return $out;
  }

  function mm_tabs(string $active): void {
    $tabs = ['media.php' => ['overview', 'Overview', 'fa-chart-pie'], 'media.php?tab=folders' => ['folders', 'Folders', 'fa-folder-open'],
             'unused_files.php' => ['unused', 'Unused Files', 'fa-broom'], 'thumbs.php' => ['thumbs', 'Image Thumbs', 'fa-images']];
    echo '<ul class="nav nav-pills flex-wrap gap-1 mb-3" id="mmTabs">';
    foreach ($tabs as $href => [$k, $label, $icon]) {
      echo '<li class="nav-item"><a class="nav-link py-1 px-3' . ($k === $active ? ' active' : '') . '" href="' . htmlspecialchars($href, ENT_QUOTES) . '"><i class="fa-solid ' . $icon . '"></i> ' . $label . '</a></li>';
    }
    echo '</ul>';
  }

  /* ---- ছোট (WebP) কপির হিসাব — Image Thumbs ট্যাব ও Overview ---- */
  function mm_thumb_sources(PDO $pdo): array {
    $names = [];
    foreach (['SELECT image FROM product_images', 'SELECT image FROM products'] as $q) {
      try {
        foreach ($pdo->query($q)->fetchAll(PDO::FETCH_COLUMN) as $v) {
          $v = trim((string)$v);
          if ($v === '' || preg_match('~^(https?:)?//~i', $v)) continue;
          $n = basename(parse_url($v, PHP_URL_PATH) ?: '');
          if ($n !== '') $names[rawurldecode($n)] = true;
        }
      } catch (Throwable $e) {}
    }
    $out = [];
    foreach (array_keys($names) as $n) {
      if (stripos($n, 'default.') === 0 || !in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) continue;
      foreach ([PRODUCT_UPLOAD_DIR, UPLOAD_DIR] as $d) {
        if (is_file($d . '/' . $n)) { $out[$n] = $d . '/' . $n; break; }
      }
    }
    ksort($out);
    return $out;
  }

  function mm_thumb_state(array $src): array {
    $s = ['total' => count($src), 'done' => 0, 'missing' => [], 'orig' => 0, 'thumb' => 0];
    foreach ($src as $n => $abs) {
      $t = estore_thumb_abs($n);
      if (is_file($t) && filemtime($t) >= filemtime($abs)) { $s['done']++; $s['orig'] += filesize($abs); $s['thumb'] += filesize($t); }
      else $s['missing'][$n] = $abs;
    }
    return $s;
  }
}

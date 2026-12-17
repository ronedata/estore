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
             'media.php?tab=products' => ['products', 'By Product', 'fa-box-open'],
             'media.php?tab=compare' => ['compare', 'Compare', 'fa-code-compare'],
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

  /* ---- ডাটাবেসে কোন ফাইল কোথায় ব্যবহার হচ্ছে ---- */
  function mm_name($v): string {
    $v = trim((string)$v);
    if ($v === '' || preg_match('~^(https?:)?//~i', $v)) return '';
    return rawurldecode(basename(parse_url($v, PHP_URL_PATH) ?: ''));
  }

  /** @return array<string,array<int,array{kind:string,id:int,label:string,role:string}>> কী = ফাইলের নাম (basename) */
  function mm_usage(PDO $pdo): array {
    $u = [];
    $add = function ($file, string $kind, int $id, string $label, string $role) use (&$u) {
      $n = mm_name($file);
      if ($n === '') return;
      foreach ($u[$n] ?? [] as $x) if ($x['kind'] === $kind && $x['id'] === $id && $x['role'] === $role) return;
      $u[$n][] = ['kind' => $kind, 'id' => $id, 'label' => $label, 'role' => $role];
    };
    $q = function (string $sql, callable $row) use ($pdo) { try { foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) $row($r); } catch (Throwable $e) {} };
    $q("SELECT id, name, image FROM products", function ($r) use ($add) { $add($r['image'], 'product', (int)$r['id'], (string)$r['name'], 'main'); });
    $q("SELECT pi.product_id id, p.name, pi.image FROM product_images pi LEFT JOIN products p ON p.id=pi.product_id", function ($r) use ($add) { $add($r['image'], 'product', (int)$r['id'], (string)$r['name'], 'gallery'); });
    $q("SELECT pv.product_id id, p.name, pv.url FROM product_videos pv LEFT JOIN products p ON p.id=pv.product_id WHERE pv.type='file'", function ($r) use ($add) { $add($r['url'], 'product', (int)$r['id'], (string)$r['name'], 'video'); });
    $q("SELECT id, name, image FROM categories", function ($r) use ($add) { $add($r['image'], 'category', (int)$r['id'], (string)$r['name'], 'category'); });
    $q("SELECT id, title, image FROM sliders", function ($r) use ($add) { $add($r['image'], 'slider', (int)$r['id'], (string)($r['title'] ?: 'Slider #' . $r['id']), 'slider'); });
    $q("SELECT id, title, image FROM announcements", function ($r) use ($add) { $add($r['image'], 'announcement', (int)$r['id'], (string)($r['title'] ?: 'Announcement #' . $r['id']), 'announcement'); });
    $q("SELECT id, product_id, image FROM product_reviews WHERE image IS NOT NULL AND image<>''", function ($r) use ($add) { foreach (explode('|', (string)$r['image']) as $x) $add($x, 'review', (int)$r['id'], 'Review #' . $r['id'], 'review'); });
    $q("SELECT `key` k, value FROM settings WHERE value LIKE '%uploads/%'", function ($r) use ($add) { $add($r['value'], 'setting', 0, (string)$r['k'], 'setting'); });
    return $u;
  }

  function mm_use_label(array $x): string {
    $role = ['main' => 'প্রধান ছবি', 'gallery' => 'গ্যালারি', 'video' => 'ভিডিও', 'category' => 'ক্যাটাগরি', 'slider' => 'স্লাইডার', 'announcement' => 'ঘোষণা', 'review' => 'রিভিউ', 'setting' => 'সেটিং'][$x['role']] ?? $x['role'];
    return $role . ': ' . $x['label'];
  }

  /** ফাইলের নাম → আপেক্ষিক পথ (ট্র্যাশ ও thumbs বাদে; products_image আগে) */
  function mm_index(array $files): array {
    $idx = [];
    foreach ($files as $rel => $f) {
      if (strpos($rel, '_trash/') === 0 || strpos($rel, 'thumbs/') === 0 || strpos($rel, 'opt/') === 0) continue;
      $n = $f['name'];
      if (!isset($idx[$n]) || strpos($rel, 'products_image/') === 0) $idx[$n] = $rel;
    }
    return $idx;
  }

  /**
   * প্রতি পণ্যের ছবি/ভিডিওর সারাংশ।
   * @return array<int,array{id:int,name:string,active:int,images:array,videos:array,found:int,missing:array,size:int,thumbs:int,real:int,tsize:int}>
   */
  function mm_products(PDO $pdo, array $files): array {
    $idx = mm_index($files);
    $P = [];
    try {
      foreach ($pdo->query("SELECT id, name, active, image FROM products ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $P[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'active' => (int)$r['active'], 'images' => [], 'videos' => [], 'main' => mm_name($r['image'])];
      }
      foreach ($pdo->query("SELECT product_id, image FROM product_images ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $n = mm_name($r['image']); $pid = (int)$r['product_id'];
        if ($n !== '' && isset($P[$pid]) && !in_array($n, $P[$pid]['images'], true)) $P[$pid]['images'][] = $n;
      }
      foreach ($pdo->query("SELECT product_id, type, url FROM product_videos ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (isset($P[(int)$r['product_id']])) $P[(int)$r['product_id']]['videos'][] = ['type' => (string)$r['type'], 'url' => (string)$r['url'], 'name' => $r['type'] === 'file' ? mm_name($r['url']) : ''];
      }
    } catch (Throwable $e) { return []; }
    foreach ($P as $id => &$p) {
      if ($p['main'] !== '' && !in_array($p['main'], $p['images'], true)) array_unshift($p['images'], $p['main']);
      $p['found'] = 0; $p['missing'] = []; $p['size'] = 0; $p['thumbs'] = 0; $p['real'] = 0; $p['tsize'] = 0;
      foreach ($p['images'] as $n) {
        if (stripos($n, 'default.') === 0) continue;
        $p['real']++;
        if (isset($idx[$n])) {
          $p['found']++; $p['size'] += $files[$idx[$n]]['size'];
          $t = estore_thumb_abs($n);
          if (is_file($t)) { $p['thumbs']++; $p['tsize'] += filesize($t); }
        } else $p['missing'][] = $n;
      }
      foreach ($p['videos'] as $v) {
        if ($v['type'] !== 'file' || $v['name'] === '') continue;
        if (isset($idx[$v['name']])) $p['size'] += $files[$idx[$v['name']]]['size']; else $p['missing'][] = $v['name'];
      }
    }
    unset($p);
    return $P;
  }

  /** স্লাইডার, সাইড-কার্ড, ঘোষণা ও ক্যাটাগরির ছবি + হালকা কপির অবস্থা */
  function mm_banner_rows(PDO $pdo): array {
    $items = [];
    try {
      foreach ($pdo->query("SELECT id, placement, title, image, active FROM sliders ORDER BY placement, sort_order, id DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[] = ['kind' => $r['placement'] === 'side' ? 'Side-card' : 'Hero', 'dir' => 'sliders', 'id' => (int)$r['id'], 'image' => $r['image'], 'active' => (int)$r['active']];
      }
    } catch (Throwable $e) {}
    try {
      foreach ($pdo->query("SELECT id, image, active FROM categories WHERE image IS NOT NULL AND image<>'' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[] = ['kind' => 'Category', 'dir' => 'categories', 'id' => (int)$r['id'], 'image' => $r['image'], 'active' => (int)$r['active']];
      }
    } catch (Throwable $e) {}
    try {
      foreach ($pdo->query("SELECT id, image, active FROM announcements WHERE image IS NOT NULL AND image<>'' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[] = ['kind' => 'Announcement', 'dir' => 'announcements', 'id' => (int)$r['id'], 'image' => $r['image'], 'active' => (int)$r['active']];
      }
    } catch (Throwable $e) {}
    $rows = [];
    foreach ($items as $it) {
      $n = mm_name($it['image']);
      if ($n === '') continue;
      $abs = null;
      foreach ([UPLOAD_DIR . '/' . $it['dir'] . '/' . $n, UPLOAD_DIR . '/' . $n] as $c) if (is_file($c)) { $abs = $c; break; }
      $size = $abs ? (int)filesize($abs) : 0;
      $ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
      $opt = estore_opt_abs($n);
      $has = $abs && is_file($opt) && filemtime($opt) >= filemtime($abs);
      $skip = $abs && !$has && is_file($opt . '.skip') && filemtime($opt . '.skip') >= filemtime($abs);
      $candidate = $abs && ($ext === 'png' || (($ext === 'jpg' || $ext === 'jpeg') && $size > 100 * 1024));
      $rows[] = ['id' => $it['id'], 'kind' => $it['kind'], 'active' => $it['active'], 'name' => $n, 'abs' => $abs, 'size' => $size, 'ext' => $ext,
                 'opt' => $has ? (int)filesize($opt) : 0, 'has' => (bool)$has, 'skip' => (bool)$skip, 'todo' => (bool)($candidate && !$has && !$skip), 'missing' => !$abs];
    }
    return $rows;
  }
}

<?php
// includes/unused_files.php — uploads/ ফোল্ডারের অব্যবহৃত ছবি/ভিডিও খোঁজা, ট্র্যাশে সরানো, ফেরত আনা ও মুছা
// নীতি: সন্দেহ থাকলে ফাইল "ব্যবহৃত"; ডাটাবেস পড়তে না পারলে exception (কিছুই সরে না)

if (!function_exists('uf_scan')) {

  define('UF_TRASH', '_trash');
  define('UF_MIN_AGE', 86400);
  define('UF_EXT', 'jpg|jpeg|png|webp|gif|heic|heif|mp4|webm|ogg|ogv|mov|m4v|ico|svg');

  function uf_base(): string {
    $r = realpath(UPLOAD_DIR);
    if ($r === false) throw new RuntimeException('uploads ফোল্ডার পাওয়া যায়নি।');
    return str_replace(DIRECTORY_SEPARATOR, '/', $r);
  }

  /** @return array<string,array{size:int,mtime:int}> কী = $dir-এর ভেতরের আপেক্ষিক পথ */
  function uf_walk(string $dir): array {
    $out = [];
    if (!is_dir($dir)) return $out;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
      if ($f->isLink() || !$f->isFile() || !preg_match('~\.(' . UF_EXT . ')$~i', $f->getFilename())) continue;
      $rel = ltrim(str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($dir))), '/');
      $out[$rel] = ['size' => (int)$f->getSize(), 'mtime' => (int)$f->getMTime()];
    }
    ksort($out);
    return $out;
  }

  function uf_protected(string $rel): bool {
    return strpos($rel, 'payment_logos/') === 0 || stripos(basename($rel), 'default.') === 0;
  }

  /** ডাটাবেসের সব টেক্সট-ঘরে থাকা মিডিয়া ফাইলের উল্লেখ */
  function uf_db_text(PDO $pdo): string {
    $text = '';
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $t) {
      $table = str_replace('`', '``', $t[0]);
      foreach ($pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (!preg_match('~char|text|json|blob|enum~i', $c['Type'])) continue;
        $col = str_replace('`', '``', $c['Field']);
        $like = implode(' OR ', array_map(function ($e) use ($col) { return "`$col` LIKE '%.$e%'"; }, explode('|', UF_EXT)));
        $st = $pdo->query("SELECT `$col` FROM `$table` WHERE $like");
        while (($v = $st->fetchColumn()) !== false) $text .= "\n" . $v . "\n" . rawurldecode((string)$v);
      }
    }
    return mb_strtolower($text, 'UTF-8');
  }

  /** কোডে সরাসরি লেখা ফাইলের নাম */
  function uf_code_text(): string {
    $root = dirname(__DIR__);
    $list = array_merge(glob($root . '/*.php') ?: [], glob($root . '/includes/*.php') ?: [], glob($root . '/admin/*.php') ?: [],
      glob($root . '/assets/*.{css,js}', GLOB_BRACE) ?: [], glob($root . '/assets/*/*.{css,js}', GLOB_BRACE) ?: []);
    $text = '';
    foreach ($list as $f) $text .= "\n" . (string)@file_get_contents($f);
    return mb_strtolower($text, 'UTF-8');
  }

  function uf_mentioned(string $rel, string $text): bool {
    $name = mb_strtolower(basename($rel), 'UTF-8');
    if (strpos($text, $name) !== false) return true;
    return preg_match('~^(.+)[_-](?:sm|md|lg)(\.[a-z0-9]+)$~', $name, $m) && strpos($text, $m[1] . $m[2]) !== false;
  }

  /** @return array{total:int,used:int,recent:int,unused:array,blocked:bool} */
  function uf_scan(PDO $pdo, ?int $now = null): array {
    $now = $now ?? time();
    $db = uf_db_text($pdo);
    $code = uf_code_text();
    $res = ['total' => 0, 'used' => 0, 'recent' => 0, 'unused' => [], 'blocked' => false];
    $dbHits = 0;
    foreach (uf_walk(uf_base()) as $rel => $info) {
      if (strpos($rel, UF_TRASH . '/') === 0 || strpos($rel, 'thumbs/') === 0 || strpos($rel, 'opt/') === 0) continue;
      $res['total']++;
      $inDb = uf_mentioned($rel, $db);
      if ($inDb) $dbHits++;
      if ($inDb || uf_protected($rel) || uf_mentioned($rel, $code)) { $res['used']++; continue; }
      if ($now - $info['mtime'] < UF_MIN_AGE) { $res['recent']++; continue; }
      $res['unused'][$rel] = $info;
    }
    /* ডাটাবেসে একটি ফাইলেরও উল্লেখ নেই = সম্ভবত ভুল/ফাঁকা ডাটাবেস */
    if ($res['total'] > 0 && $dbHits === 0) { $res['blocked'] = true; $res['unused'] = []; }
    return $res;
  }

  /** @return array<string,array{size:int,mtime:int,used:bool}> */
  function uf_trash_list(PDO $pdo): array {
    $list = uf_walk(uf_base() . '/' . UF_TRASH);
    if (!$list) return [];
    $text = uf_db_text($pdo) . uf_code_text();
    foreach ($list as $rel => $info) $list[$rel]['used'] = uf_mentioned($rel, $text);
    return $list;
  }

  function uf_move(string $from, string $to): bool {
    if (!is_file($from) || file_exists($to)) return false;
    $dir = dirname($to);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    return @rename($from, $to);
  }

  /** শুধু বর্তমান স্ক্যানে অব্যবহৃত ফাইলই সরে। @return array{0:int,1:int} [সফল, বাদ] */
  function uf_to_trash(PDO $pdo, array $rels, ?int $now = null): array {
    $unused = uf_scan($pdo, $now)['unused'];
    $base = uf_base(); $ok = 0; $skip = 0;
    foreach ($rels as $rel) {
      if (is_string($rel) && isset($unused[$rel]) && uf_move("$base/$rel", "$base/" . UF_TRASH . "/$rel")) { @unlink("$base/thumbs/" . basename($rel) . '.webp'); @unlink("$base/opt/" . basename($rel) . '.webp'); @unlink("$base/opt/" . basename($rel) . '.webp.skip'); $ok++; } else $skip++;
    }
    return [$ok, $skip];
  }

  function uf_restore(PDO $pdo, array $rels): array {
    $trash = uf_trash_list($pdo);
    $base = uf_base(); $ok = 0; $skip = 0;
    foreach ($rels as $rel) {
      if (is_string($rel) && isset($trash[$rel]) && uf_move("$base/" . UF_TRASH . "/$rel", "$base/$rel")) $ok++; else $skip++;
    }
    return [$ok, $skip];
  }

  /** স্থায়ী মুছা: শুধু ট্র্যাশের ফাইল, এবং যেটি এখন আর কোথাও ব্যবহার হচ্ছে না */
  function uf_purge(PDO $pdo, array $rels): array {
    $trash = uf_trash_list($pdo);
    $base = uf_base(); $ok = 0; $skip = 0;
    foreach ($rels as $rel) {
      if (is_string($rel) && isset($trash[$rel]) && !$trash[$rel]['used'] && @unlink("$base/" . UF_TRASH . "/$rel")) { unset($trash[$rel]); $ok++; } else $skip++;
    }
    return [$ok, $skip];
  }

  function uf_size(int $bytes): string {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1) . ' MB';
    return number_format(max($bytes > 0 ? 1 : 0, $bytes / 1024), 0) . ' KB';
  }
}

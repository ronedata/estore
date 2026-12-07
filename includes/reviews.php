<?php
// includes/reviews.php — পণ্যের রিভিউ (rv_*)
// নিয়ম: রেটিং, লেখা বা ছবি — যেকোনো একটি থাকলেই রিভিউ হয়। রেটিং না দিলে product_reviews.rating = 0 ("রেটিং নেই"), গড়ে ধরা হয় না।
//        গ্রাহকের নাম ফর্মে নেওয়া হয় না — অ্যাকাউন্টের নাম রাখা হয়; সাইটে দেখায় প্রথম অক্ষর + *** (যেমন R***)। অ্যাডমিন পুরো নাম দেখে।
//        settings.review_auto_approve = 1 হলে নতুন রিভিউ সরাসরি প্রকাশিত হয়।

if (!defined('RV_IMG_MAX')) define('RV_IMG_MAX', 1048576);
if (!defined('RV_IMG_COUNT')) define('RV_IMG_COUNT', 3);
if (!defined('RV_COMMENT_MAX')) define('RV_COMMENT_MAX', 2000);

if (!function_exists('rv_create')) {

  /** সাইটে দেখানোর নাম: প্রথম অক্ষর + *** (নাম না থাকলে বা শুধু সংখ্যা হলে "গ***") */
  function rv_mask_name($name): string {
    $n = is_scalar($name) ? trim((string)$name) : '';
    if ($n === '' || preg_match('/^[\d\s+\-]+$/u', $n)) $n = 'গ্রাহক';
    return mb_substr($n, 0, 1, 'UTF-8') . '***';
  }

  function rv_auto_approve(PDO $pdo): bool {
    try {
      $st = $pdo->prepare("SELECT `value` FROM settings WHERE `key`='review_auto_approve' LIMIT 1");
      $st->execute();
      return (string)$st->fetchColumn() === '1';
    } catch (Throwable $e) { return false; }
  }

  function rv_set_auto_approve(PDO $pdo, bool $on): bool {
    try {
      $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES('review_auto_approve',?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)")->execute([$on ? '1' : '0']);
      return true;
    } catch (Throwable $e) { return false; }
  }

  /** জমা-দেওয়া ছবির পথ (uploads/reviews/…) → ব্রাউজারের ঠিকানা (অ্যাডমিন ও পাবলিক দুই জায়গায় কাজ করে) */
  function rv_image_url($path): string {
    $p = is_scalar($path) ? trim((string)$path) : '';
    if ($p === '') return '';
    if (preg_match('~^(https?:)?//~i', $p)) return $p;
    return BASE_URL . '/' . ltrim($p, '/');
  }

  /** রিভিউ মোছা + তার ছবির ফাইল (শুধু uploads/reviews/rv_* পথ) মোছা */
  function rv_delete(PDO $pdo, int $id, ?string $root = null): bool {
    $st = $pdo->prepare("SELECT image FROM product_reviews WHERE id=? LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    $pdo->prepare("DELETE FROM product_reviews WHERE id=?")->execute([$id]);
    foreach (rv_images($row['image'] ?? '') as $img) {
      if (preg_match('~^uploads/reviews/rv_[A-Za-z0-9_]+\.(jpg|png|webp)$~', $img)) {
        $p = rtrim($root ?? dirname(__DIR__), '/\\') . '/' . $img;
        if (is_file($p)) @unlink($p);
      }
    }
    return true;
  }

  /** সংরক্ষিত মান ("a|b|c") → ছবির পথের তালিকা (আগের একক পথও চলে) */
  function rv_images($stored): array {
    $p = is_scalar($stored) ? trim((string)$stored) : '';
    if ($p === '') return [];
    return array_values(array_filter(array_map('trim', explode('|', $p)), function ($x) { return $x !== ''; }));
  }

  /** $_FILES-এর একক বা একাধিক (name="images[]") কাঠামো → একক ফাইলের তালিকা; খালি ঘর বাদ */
  function rv_files_list($files): array {
    if (!is_array($files) || !isset($files['name'], $files['error'])) return [];
    $out = [];
    if (is_array($files['name'])) {
      foreach ($files['name'] as $i => $n) {
        $out[] = ['name' => $n, 'type' => $files['type'][$i] ?? '', 'tmp_name' => $files['tmp_name'][$i] ?? '', 'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE, 'size' => $files['size'][$i] ?? 0];
      }
    } else {
      $out[] = $files;
    }
    return array_values(array_filter($out, function ($x) {
      return !((int)($x['error'] ?? 0) === UPLOAD_ERR_NO_FILE || (($x['name'] ?? '') === '' && (int)($x['error'] ?? 0) === UPLOAD_ERR_OK));
    }));
  }

  /** @return array{0:string[],1:?string} [সংরক্ষিত পথগুলো, ত্রুটি]; ত্রুটি হলে নতুন সংরক্ষিত ফাইলও মুছে যায় */
  function rv_save_images($files, string $dir, ?callable $mover = null): array {
    $list = rv_files_list($files);
    if (count($list) > RV_IMG_COUNT) return [[], 'সর্বোচ্চ ' . RV_IMG_COUNT . 'টি ছবি দেওয়া যাবে।'];
    $saved = [];
    foreach ($list as $one) {
      [$path, $err] = rv_save_image($one, $dir, $mover);
      if ($err !== null) {
        foreach ($saved as $p) @unlink(rtrim($dir, '/\\') . '/' . basename($p));
        return [[], $err];
      }
      if ($path !== null) $saved[] = $path;
    }
    return [$saved, null];
  }

  /** রেটিং ইনপুট → ১–৫ বা ০ (রেটিং দেওয়া হয়নি) */
  function rv_rating($raw): int {
    if (is_int($raw)) return ($raw >= 1 && $raw <= 5) ? $raw : 0;
    if (is_string($raw) && preg_match('/^[1-5]$/', trim($raw))) return (int)trim($raw);
    return 0;
  }

  /** @return array{0:?string,1:?string} [সংরক্ষিত পথ, ত্রুটি]; কোনো ফাইল না বাছলে [null, null] */
  function rv_save_image($file, string $dir, ?callable $mover = null): array {
    if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) return [null, null];
    if ((int)$file['error'] === UPLOAD_ERR_NO_FILE || (($file['name'] ?? '') === '' && (int)$file['error'] === UPLOAD_ERR_OK)) return [null, null];
    $msg = 'প্রতিটি ছবি সর্বোচ্চ 1MB এবং JPG, PNG বা WEBP হতে হবে।';
    if ((int)$file['error'] !== UPLOAD_ERR_OK) return [null, $msg];
    if ((int)($file['size'] ?? 0) > RV_IMG_MAX || (int)($file['size'] ?? 0) <= 0) return [null, $msg];
    $info = @getimagesize((string)$file['tmp_name']);
    $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($allowed[$info[2]])) return [null, $msg];
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) return [null, 'ছবি সংরক্ষণ করা যায়নি।'];
    $fname = 'rv_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.' . $allowed[$info[2]];
    $mover = $mover ?: 'move_uploaded_file';
    if (!@$mover((string)$file['tmp_name'], rtrim($dir, '/\\') . '/' . $fname)) return [null, 'ছবি সংরক্ষণ করা যায়নি।'];
    return ['uploads/reviews/' . $fname, null];
  }

  /**
   * রিভিউ তৈরি (ক্রয়/ডুপ্লিকেট/থ্রটল যাচাই review_submit.php-তে)।
   * @param array $customer ['id','name','mobile']
   * @return array{0:bool,1:string,2:string} [সফল?, বার্তা, status]
   */
  function rv_create(PDO $pdo, array $customer, int $productId, $ratingRaw, $comment, $file = null, ?string $dir = null, ?callable $mover = null): array {
    $rating = rv_rating($ratingRaw);
    $text = is_scalar($comment) ? trim((string)$comment) : '';
    $text = mb_substr($text, 0, RV_COMMENT_MAX, 'UTF-8');
    [$imgs, $imgErr] = rv_save_images($file, $dir ?? (dirname(__DIR__) . '/uploads/reviews'), $mover);
    if ($imgErr !== null) return [false, $imgErr, ''];
    $img = $imgs ? implode('|', $imgs) : null;
    if ($rating === 0 && $text === '' && $img === null) return [false, 'রেটিং, লেখা বা ছবি — অন্তত একটি দিন।', ''];

    $name = trim((string)($customer['name'] ?? ''));
    if ($name === '' || preg_match('/^[\d\s+\-]+$/u', $name)) $name = 'গ্রাহক';
    $name = mb_substr($name, 0, 120, 'UTF-8');
    $status = rv_auto_approve($pdo) ? 'approved' : 'pending';
    try {
      $pdo->prepare("INSERT INTO product_reviews(product_id, customer_id, name, rating, comment, image, status) VALUES (?,?,?,?,?,?,?)")
          ->execute([$productId, (int)$customer['id'], $name, $rating, $text, $img, $status]);
    } catch (Throwable $e) {
      foreach ($imgs as $p) @unlink(dirname(__DIR__) . '/' . $p);
      error_log('[review create] ' . $e->getMessage());
      return [false, 'রিভিউ সংরক্ষণ করা যায়নি।', ''];
    }
    return [true, $status === 'approved' ? 'ধন্যবাদ! আপনার রিভিউ প্রকাশিত হয়েছে।' : 'ধন্যবাদ! আপনার রিভিউ পর্যালোচনার পর প্রকাশিত হবে।', $status];
  }
}

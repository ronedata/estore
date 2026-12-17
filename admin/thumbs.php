<?php
// admin/thumbs.php — পণ্যের ছবির ছোট (WebP) কপি বানানো (শুধু Super Admin)
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/image_processor.php';
require_once __DIR__.'/auth.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
gate('settings');

if (($_SESSION['admin_role_name'] ?? '') !== 'Super Admin') {
  http_response_code(403);
  require_once __DIR__.'/header.php';
  echo '<div class="alert alert-danger">এই পেজ শুধুমাত্র Super Admin-এর জন্য।</div>';
  require_once __DIR__.'/footer.php';
  exit;
}

$pdo = get_pdo();

function th_sources(PDO $pdo): array {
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

function th_state(array $src): array {
  $s = ['total' => count($src), 'done' => 0, 'missing' => [], 'orig' => 0, 'thumb' => 0];
  foreach ($src as $n => $abs) {
    $t = estore_thumb_abs($n);
    if (is_file($t) && filemtime($t) >= filemtime($abs)) { $s['done']++; $s['orig'] += filesize($abs); $s['thumb'] += filesize($t); }
    else $s['missing'][$n] = $abs;
  }
  return $s;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_verify()) { http_response_code(403); exit('সিকিউরিটি টোকেন মিলেনি'); }
  if (!estore_thumb_supported()) {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'এই সার্ভারে WebP লেখা চালু নেই।'];
  } else {
    $st = th_state(th_sources($pdo));
    $ok = 0; $fail = 0; $t0 = microtime(true);
    foreach ($st['missing'] as $n => $abs) {
      if (microtime(true) - $t0 > 15 || $ok + $fail >= 40) break;
      estore_make_thumb($abs) ? $ok++ : $fail++;
    }
    $_SESSION['flash'] = ['ok' => $fail === 0, 'msg' => $ok . 'টি ছোট ছবি বানানো হয়েছে' . ($fail ? '; ' . $fail . 'টি বানানো যায়নি' : '') . '।'];
  }
  header('Location: thumbs.php'); exit;
}

$st = th_state(th_sources($pdo));
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$supported = estore_thumb_supported();
$kb = function ($b) { return number_format($b / 1024, 0) . ' KB'; };
require_once __DIR__.'/header.php';
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h5 class="m-0">Image Thumbs</h5>
</div>

<?php if ($flash): ?><div class="alert alert-<?php echo $flash['ok'] ? 'success' : 'warning'; ?>" id="thFlash"><?php echo h($flash['msg']); ?></div><?php endif; ?>
<?php if (!$supported): ?><div class="alert alert-danger">এই সার্ভারে GD/WebP চালু নেই, তাই ছোট ছবি বানানো যাবে না। সাইট আসল ছবিই দেখাবে।</div><?php endif; ?>

<div class="row row-cols-2 row-cols-lg-4 g-2 mb-3" id="thStats">
  <?php foreach ([['পণ্যের ছবি', $st['total']], ['ছোট কপি আছে', $st['done']], ['বাকি', count($st['missing'])], ['আসল → ছোট', $kb($st['orig']) . ' → ' . $kb($st['thumb'])]] as [$k, $v]): ?>
    <div class="col"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted"><?php echo h($k); ?></div><div class="fw-bold"><?php echo h($v); ?></div></div></div></div>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="card-body">
    <p class="small text-muted mb-2">শপ, হোম, ক্যাটাগরি, কার্ট ও সার্চে ছোট (<?php echo (int)estore_thumb_size(); ?>px WebP) ছবি দেখানো হয়। নতুন আপলোডে এটা নিজে নিজে বানায়। পুরোনো ছবির জন্য এখানে বানান। আসল ছবি কখনো বদলায় বা মোছে না; ছোট কপি না থাকলে সাইট আসল ছবিই দেখায়।</p>
    <?php if (!$st['missing']): ?>
      <div class="text-success" id="thDone"><i class="fa-solid fa-circle-check"></i> সব ছবির ছোট কপি আছে।</div>
    <?php else: ?>
      <form method="post">
        <?php echo csrf_field(); ?>
        <button type="submit" class="btn btn-primary" id="thBuild" <?php echo $supported ? '' : 'disabled'; ?>><i class="fa-solid fa-images"></i> Build Thumbs (<?php echo min(40, count($st['missing'])); ?> / <?php echo count($st['missing']); ?>)</button>
        <div class="small text-muted mt-2">একবারে সর্বোচ্চ ৪০টি। বাকি থাকলে আবার চাপুন।</div>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__.'/footer.php'; ?>

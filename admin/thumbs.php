<?php
// admin/thumbs.php — পণ্যের ছবির ছোট (WebP) কপি বানানো (শুধু Super Admin)
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/media.php';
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_verify()) { http_response_code(403); exit('সিকিউরিটি টোকেন মিলেনি'); }
  if (!estore_thumb_supported()) {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'এই সার্ভারে WebP লেখা চালু নেই।'];
  } else {
    $st = mm_thumb_state(mm_thumb_sources($pdo));
    $ok = 0; $fail = 0; $t0 = microtime(true);
    foreach ($st['missing'] as $n => $abs) {
      if (microtime(true) - $t0 > 15 || $ok + $fail >= 40) break;
      estore_make_thumb($abs) ? $ok++ : $fail++;
    }
    $_SESSION['flash'] = ['ok' => $fail === 0, 'msg' => $ok . 'টি ছোট ছবি বানানো হয়েছে' . ($fail ? '; ' . $fail . 'টি বানানো যায়নি' : '') . '।'];
  }
  header('Location: thumbs.php'); exit;
}

$st = mm_thumb_state(mm_thumb_sources($pdo));
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$supported = estore_thumb_supported();
$kb = function ($b) { return number_format($b / 1024, 0) . ' KB'; };
require_once __DIR__.'/header.php';
?>
<h5 class="mb-2">Media Manager</h5>
<?php mm_tabs('thumbs'); ?>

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

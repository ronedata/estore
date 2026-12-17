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
  } elseif (ps('action') === 'opt') {
    $made = 0; $skip = 0; $fail = 0; $t0 = microtime(true);
    foreach (mm_banner_rows($pdo) as $r) {
      if (!$r['todo']) continue;
      if (microtime(true) - $t0 > 15 || $made + $skip + $fail >= 20) break;
      $res = estore_make_opt($r['abs']);
      if ($res === 'made') $made++; elseif ($res === 'skip') $skip++; else $fail++;
    }
    $_SESSION['flash'] = ['ok' => $fail === 0, 'msg' => $made . 'টি ছবির হালকা কপি বানানো হয়েছে' . ($skip ? '; ' . $skip . 'টিতে লাভ নেই (আগেই হালকা)' : '') . ($fail ? '; ' . $fail . 'টি বানানো যায়নি' : '') . '।'];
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

<?php
$sl = mm_banner_rows($pdo);
$slTodo = count(array_filter($sl, function ($r) { return $r['todo']; }));
$slO = 0; $slN = 0;
foreach ($sl as $r) if ($r['has']) { $slO += $r['size']; $slN += $r['opt']; }
?>
<div class="card mt-3" id="thSliders">
  <div class="card-body">
    <h6>Slider, Side-card, Announcement ও Category ছবি</h6>
    <p class="small text-muted mb-2">নতুন আপলোড নিজে থেকেই WebP হয়ে সংরক্ষণ হয় (সমর্থন না থাকলে JPEG; অ্যানিমেটেড GIF যেমন আছে তেমন)। পুরোনো PNG বা ভারী JPG ছবির জন্য এখানে হালকা WebP কপি বানান। আসল ছবি অপরিবর্তিত থাকে; হোম পেজ, ক্যাটাগরি পেজ ও ঘোষণা হালকা কপি দেখায়, না থাকলে আসল ছবি।</p>
    <?php if (!$sl): ?><div class="text-muted small">কোনো স্লাইডার, ঘোষণা বা ক্যাটাগরির ছবি নেই।</div><?php else: ?>
      <div class="table-responsive"><table class="table table-sm align-middle" id="thSlTable">
        <thead><tr><th>#</th><th>ধরন</th><th>ফাইল</th><th>আসল</th><th>হালকা কপি</th><th>অবস্থা</th></tr></thead>
        <tbody>
        <?php foreach ($sl as $r): ?>
          <tr<?php echo $r['missing'] ? ' class="table-danger"' : ''; ?>>
            <td><?php echo (int)$r['id']; ?></td>
            <td class="small"><?php echo h($r['kind']); ?><?php echo $r['active'] ? '' : ' (বন্ধ)'; ?></td>
            <td class="small text-break"><?php echo h($r['name']); ?></td>
            <td class="small"><?php echo $r['missing'] ? '—' : h(uf_size($r['size'])); ?></td>
            <td class="small"><?php echo $r['has'] ? h(uf_size($r['opt'])) . ' <span class="badge text-bg-success">−' . (int)round(100 - $r['opt'] * 100 / max(1, $r['size'])) . '%</span>' : '—'; ?></td>
            <td class="small"><?php echo $r['missing'] ? '<span class="text-danger">ফাইল নেই</span>' : ($r['has'] ? 'হালকা কপি আছে' : ($r['skip'] ? 'লাভ নেই (আগেই হালকা)' : ($r['todo'] ? '<span class="text-warning">বাকি</span>' : 'ঠিক আছে'))); ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <div class="small text-muted mb-2" id="thSlSum"><?php echo $slTodo; ?>টি বাকি<?php echo $slO > 0 ? ' · ' . h(uf_size($slO)) . ' → ' . h(uf_size($slN)) : ''; ?></div>
      <?php if ($slTodo): ?>
        <form method="post">
          <?php echo csrf_field(); ?><input type="hidden" name="action" value="opt">
          <button type="submit" class="btn btn-primary" id="thOptBuild" <?php echo $supported ? '' : 'disabled'; ?>><i class="fa-solid fa-wand-magic-sparkles"></i> Optimize Images (<?php echo min(20, $slTodo); ?> / <?php echo $slTodo; ?>)</button>
        </form>
      <?php else: ?><div class="text-success" id="thOptDone"><i class="fa-solid fa-circle-check"></i> বাকি কিছু নেই।</div><?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__.'/footer.php'; ?>

<?php
// admin/unused_files.php — অব্যবহৃত ছবি/ভিডিও পরিষ্কার (শুধু Super Admin)
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/unused_files.php';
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
  if (!csrf_verify()) {
    http_response_code(403);
    exit('সিকিউরিটি টোকেন মিলেনি');
  }
  $action = ps('action');
  $files = is_array($_POST['files'] ?? null) ? array_values(array_filter($_POST['files'], 'is_string')) : [];
  $done = ['trash' => 'ট্র্যাশে সরানো হয়েছে', 'restore' => 'ফেরত আনা হয়েছে', 'purge' => 'স্থায়ীভাবে মুছে ফেলা হয়েছে'];
  if (!isset($done[$action])) {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'অজানা অ্যাকশন।'];
  } elseif (!$files) {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'কোনো ফাইল বাছাই করা হয়নি।'];
  } else {
    try {
      [$ok, $skip] = $action === 'trash' ? uf_to_trash($pdo, $files) : ($action === 'restore' ? uf_restore($pdo, $files) : uf_purge($pdo, $files));
      $_SESSION['flash'] = ['ok' => $skip === 0, 'msg' => $ok . 'টি ফাইল ' . $done[$action] . ($skip ? '। ' . $skip . 'টি বাদ পড়েছে।' : '।')];
    } catch (Throwable $e) {
      error_log('unused_files: ' . $e->getMessage());
      $_SESSION['flash'] = ['ok' => false, 'msg' => 'কাজটি করা যায়নি। কোনো ফাইল স্থায়ীভাবে মোছা হয়নি।'];
    }
  }
  header('Location: unused_files.php'); exit;
}

$scan = null; $trash = []; $error = '';
try {
  $scan = uf_scan($pdo);
  $trash = uf_trash_list($pdo);
} catch (Throwable $e) {
  error_log('unused_files: ' . $e->getMessage());
  $error = 'স্ক্যান করা যায়নি। নিরাপত্তার জন্য কোনো ফাইল দেখানো বা সরানো হচ্ছে না।';
}
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
const UF_SHOW = 200;

function uf_cards(array $list, string $prefix): void {
  foreach (array_slice($list, 0, UF_SHOW, true) as $rel => $info) {
    $url = UPLOAD_URL . '/' . $prefix . implode('/', array_map('rawurlencode', explode('/', $rel)));
    $isImg = preg_match('~\.(jpe?g|png|webp|gif|ico|svg)$~i', $rel);
    $used = !empty($info['used']);
    ?>
    <div class="col">
      <label class="uf-card">
        <input type="checkbox" class="form-check-input uf-check" name="files[]" value="<?php echo h($rel); ?>">
        <span class="uf-thumb">
          <?php if ($isImg): ?><img src="<?php echo h($url); ?>" alt="" loading="lazy">
          <?php else: ?><i class="fa-solid <?php echo preg_match('~\.hei[cf]$~i', $rel) ? 'fa-file-image' : 'fa-film'; ?>"></i><?php endif; ?>
        </span>
        <span class="uf-name"><?php echo h($rel); ?></span>
        <span class="uf-meta"><?php echo h(uf_size($info['size'])); ?> · <?php echo h(date('d M Y', $info['mtime'])); ?></span>
        <?php if ($used): ?><span class="badge text-bg-warning">এখন ব্যবহার হচ্ছে — ফেরত আনুন</span><?php endif; ?>
      </label>
      <a class="small" href="<?php echo h($url); ?>" target="_blank" rel="noopener">ফাইল দেখুন</a>
    </div>
    <?php
  }
}

require_once __DIR__.'/header.php';
?>
<style>
  .uf-card{position:relative;display:flex;flex-direction:column;gap:4px;height:calc(100% - 22px);padding:8px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;cursor:pointer}
  .uf-card:has(.uf-check:checked){border-color:#2563eb;box-shadow:0 0 0 2px rgba(37,99,235,.25)}
  .uf-card .uf-check{position:absolute;top:14px;left:14px;width:22px;height:22px;z-index:1}
  .uf-thumb{display:flex;align-items:center;justify-content:center;aspect-ratio:1/1;background:#f1f5f9;border-radius:8px;overflow:hidden;font-size:2rem;color:#64748b}
  .uf-thumb img{width:100%;height:100%;object-fit:contain}
  .uf-name{font-size:.75rem;overflow-wrap:anywhere}
  .uf-meta{font-size:.72rem;color:#64748b}
</style>

<h5 class="mb-2">Media Manager</h5>
<?php mm_tabs('unused'); ?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h6 class="m-0">Unused Files</h6>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-sm btn-primary" href="unused_files.php?scan=1" id="ufRescan"><i class="fa-solid fa-rotate"></i> Scan Again</a>
    <a class="btn btn-sm btn-outline-secondary" href="backup.php"><i class="fa-solid fa-cloud-arrow-down"></i> Back Up First</a>
  </div>
</div>
<?php if ($scan): ?><div class="small text-muted mb-2" id="ufScanned">শেষ স্ক্যান: <?php echo h(date('d M Y, g:i:s A')); ?></div><?php endif; ?>

<?php if ($flash): ?><div class="alert alert-<?php echo $flash['ok'] ? 'success' : 'warning'; ?>" id="ufFlash"><?php echo h($flash['msg']); ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?php echo h($error); ?></div><?php endif; ?>

<?php if ($scan): $unusedSize = array_sum(array_column($scan['unused'], 'size')); $trashSize = array_sum(array_column($trash, 'size')); ?>
  <div class="row row-cols-2 row-cols-lg-4 g-2 mb-3" id="ufStats">
    <?php foreach ([['মোট ফাইল', $scan['total']], ['ব্যবহার হচ্ছে', $scan['used']], ['অব্যবহৃত', count($scan['unused']) . ' (' . uf_size($unusedSize) . ')'], ['ট্র্যাশে', count($trash) . ' (' . uf_size($trashSize) . ')']] as [$k, $v]): ?>
      <div class="col"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted"><?php echo h($k); ?></div><div class="fw-bold"><?php echo h($v); ?></div></div></div></div>
    <?php endforeach; ?>
  </div>

  <?php if ($scan['blocked']): ?>
    <div class="alert alert-danger">ডাটাবেসে কোনো ফাইলের উল্লেখ পাওয়া যায়নি। ডাটাবেস ফাঁকা বা ভুল হতে পারে, তাই কিছুই সরানো যাবে না।</div>
  <?php endif; ?>

  <form method="post" class="card mb-3" id="ufUnused" onsubmit="return confirm('বাছাই করা ফাইল ট্র্যাশে সরাবেন?');">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="trash">
    <div class="card-body">
      <h6>অব্যবহৃত ছবি ও ভিডিও</h6>
      <div class="small text-muted mb-2">
        ডাটাবেস বা কোডে যে ফাইলের নাম কোথাও নেই। গত ২৪ ঘণ্টার ফাইল (<?php echo (int)$scan['recent']; ?>টি), ডিফল্ট ছবি ও পেমেন্ট লোগো ধরা হয় না।
      </div>
      <?php if (!$scan['unused']): ?>
        <div class="text-muted py-3 text-center">কোনো অব্যবহৃত ফাইল নেই।</div>
      <?php else: ?>
        <div class="d-flex flex-wrap gap-2 mb-3">
          <button type="button" class="btn btn-sm btn-outline-primary uf-all">Select / Clear All</button>
          <button type="submit" class="btn btn-sm btn-warning uf-act" disabled><i class="fa-solid fa-trash-can"></i> Move to Trash (<span class="uf-n">0</span>)</button>
        </div>
        <?php if (count($scan['unused']) > UF_SHOW): ?><div class="alert alert-info py-2">একবারে প্রথম <?php echo UF_SHOW; ?>টি দেখানো হচ্ছে।</div><?php endif; ?>
        <div class="row row-cols-2 row-cols-md-4 row-cols-xl-6 g-2"><?php uf_cards($scan['unused'], ''); ?></div>
      <?php endif; ?>
    </div>
  </form>

  <form method="post" class="card" id="ufTrash">
    <?php echo csrf_field(); ?>
    <div class="card-body">
      <h6>ট্র্যাশ</h6>
      <div class="small text-muted mb-2">সাইট কয়েক দিন ঠিকঠাক চলছে দেখে তারপর স্থায়ীভাবে মুছুন। ট্র্যাশে থাকা ছবি সাইটে দেখায় না।</div>
      <?php if (!$trash): ?>
        <div class="text-muted py-3 text-center">ট্র্যাশ খালি।</div>
      <?php else: ?>
        <div class="d-flex flex-wrap gap-2 mb-3">
          <button type="button" class="btn btn-sm btn-outline-primary uf-all">Select / Clear All</button>
          <button type="submit" name="action" value="restore" class="btn btn-sm btn-success uf-act" disabled><i class="fa-solid fa-rotate-left"></i> Restore (<span class="uf-n">0</span>)</button>
          <button type="submit" name="action" value="purge" class="btn btn-sm btn-danger uf-act" disabled onclick="return confirm('বাছাই করা ফাইল স্থায়ীভাবে মুছবেন? আর ফেরত আনা যাবে না।');"><i class="fa-solid fa-xmark"></i> Delete Permanently (<span class="uf-n">0</span>)</button>
        </div>
        <div class="row row-cols-2 row-cols-md-4 row-cols-xl-6 g-2"><?php uf_cards($trash, UF_TRASH . '/'); ?></div>
      <?php endif; ?>
    </div>
  </form>
<?php endif; ?>

<script>
document.querySelectorAll('#ufUnused, #ufTrash').forEach(function(form){
  var boxes = form.querySelectorAll('.uf-check');
  function update(){
    var n = form.querySelectorAll('.uf-check:checked').length;
    form.querySelectorAll('.uf-n').forEach(function(s){ s.textContent = n; });
    form.querySelectorAll('.uf-act').forEach(function(b){ b.disabled = n === 0; });
  }
  boxes.forEach(function(b){ b.addEventListener('change', update); });
  var all = form.querySelector('.uf-all');
  if (all) all.addEventListener('click', function(){
    var on = form.querySelectorAll('.uf-check:checked').length < boxes.length;
    boxes.forEach(function(b){ b.checked = on; });
    update();
  });
  update();
});
</script>

<?php require __DIR__.'/footer.php'; ?>

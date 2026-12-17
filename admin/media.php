<?php
// admin/media.php — Media Manager: Overview ও Folders (শুধু Super Admin; এখানে কিছু মোছা/সরানো হয় না)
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

function ps_get_val(string $k): string { return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : ''; }

$pdo = get_pdo();
$tab = ps_get_val('tab') === 'folders' ? 'folders' : 'overview';
$error = '';
try { $files = mm_files(); } catch (Throwable $e) { error_log('media: ' . $e->getMessage()); $files = []; $error = 'uploads ফোল্ডার পড়া যায়নি।'; }
$stats = mm_folder_stats($files);
$totalSize = array_sum(array_column($files, 'size'));

function mm_size_s(int $b): string { return uf_size($b); }

require_once __DIR__.'/header.php';
?>
<style>
  .mm-card{position:relative;display:flex;flex-direction:column;gap:4px;height:100%;padding:8px;background:#fff;border:1px solid #e2e8f0;border-radius:12px}
  .mm-thumb{display:flex;align-items:center;justify-content:center;aspect-ratio:1/1;background:#f1f5f9;border-radius:8px;overflow:hidden;font-size:2rem;color:#64748b}
  .mm-thumb img{width:100%;height:100%;object-fit:contain}
  .mm-name{font-size:.75rem;overflow-wrap:anywhere}
  .mm-meta{font-size:.72rem;color:#64748b}
  .mm-bar{height:8px;border-radius:99px;background:#e2e8f0;overflow:hidden}
  .mm-bar>i{display:block;height:100%;background:#6366f1}
  .mm-fold{display:block;padding:10px 12px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;color:inherit;text-decoration:none}
  .mm-fold:hover{border-color:#6366f1}
</style>

<h5 class="mb-2">Media Manager</h5>
<?php mm_tabs($tab); ?>
<?php if ($error): ?><div class="alert alert-danger"><?php echo h($error); ?></div><?php endif; ?>

<?php if ($tab === 'overview'):
  $img = count(array_filter($files, function ($f) { return $f['type'] === 'image'; }));
  $vid = count(array_filter($files, function ($f) { return $f['type'] === 'video'; }));
  $trashN = $stats['_trash']['count'] ?? 0; $trashS = $stats['_trash']['size'] ?? 0;
  $unused = null; $thumbSt = null;
  try { $sc = uf_scan($pdo); $unused = $sc['blocked'] ? null : $sc['unused']; } catch (Throwable $e) {}
  try { $thumbSt = mm_thumb_state(mm_thumb_sources($pdo)); } catch (Throwable $e) {}
  $big = array_slice(mm_filter($files, ['sort' => 'size']), 0, 8, true);
  $new = array_slice(mm_filter($files, ['sort' => 'new']), 0, 8, true);
?>
  <div class="row row-cols-2 row-cols-lg-4 g-2 mb-3" id="mmStats">
    <?php foreach ([['মোট ফাইল', count($files)], ['মোট সাইজ', mm_size_s($totalSize)], ['ছবি / ভিডিও', $img . ' / ' . $vid], ['ট্র্যাশে', $trashN . ' (' . mm_size_s($trashS) . ')']] as [$k, $v]): ?>
      <div class="col"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted"><?php echo h($k); ?></div><div class="fw-bold"><?php echo h($v); ?></div></div></div></div>
    <?php endforeach; ?>
  </div>

  <div class="row g-2 mb-3" id="mmLinks">
    <div class="col-md-6"><a class="mm-fold" href="unused_files.php"><div class="small text-muted">Unused Files</div>
      <div class="fw-bold"><?php echo $unused === null ? 'স্ক্যান করা যায়নি' : count($unused) . 'টি অব্যবহৃত (' . mm_size_s((int)array_sum(array_column($unused, 'size'))) . ')'; ?></div></a></div>
    <div class="col-md-6"><a class="mm-fold" href="thumbs.php"><div class="small text-muted">Image Thumbs</div>
      <div class="fw-bold"><?php echo $thumbSt === null ? '—' : $thumbSt['done'] . ' / ' . $thumbSt['total'] . ' টির ছোট কপি আছে' . ($thumbSt['missing'] ? ' (বাকি ' . count($thumbSt['missing']) . ')' : ''); ?></div></a></div>
  </div>

  <div class="card mb-3" id="mmByFolder"><div class="card-body">
    <h6>ফোল্ডার অনুযায়ী</h6>
    <?php if (!$stats): ?><div class="text-muted">কোনো ফাইল নেই।</div><?php endif; ?>
    <?php foreach ($stats as $name => $s): $pct = $totalSize > 0 ? max(1, (int)round($s['size'] * 100 / $totalSize)) : 0; ?>
      <div class="mb-2">
        <div class="d-flex justify-content-between flex-wrap gap-1 small">
          <a href="media.php?tab=folders&amp;dir=<?php echo rawurlencode($name); ?>"><i class="fa-solid fa-folder"></i> <?php echo h($name); ?></a>
          <span class="text-muted"><?php echo (int)$s['count']; ?> ফাইল · <?php echo h(mm_size_s($s['size'])); ?> · <?php echo $pct; ?>%</span>
        </div>
        <div class="mm-bar"><i style="width:<?php echo $pct; ?>%"></i></div>
      </div>
    <?php endforeach; ?>
  </div></div>

  <div class="row g-2">
    <?php foreach ([['সবচেয়ে বড় ফাইল', $big, 'mmBig'], ['সবচেয়ে নতুন ফাইল', $new, 'mmNew']] as [$title, $list, $id]): ?>
      <div class="col-lg-6"><div class="card h-100" id="<?php echo $id; ?>"><div class="card-body">
        <h6><?php echo h($title); ?></h6>
        <?php if (!$list): ?><div class="text-muted small">কোনো ফাইল নেই।</div><?php endif; ?>
        <?php foreach ($list as $rel => $f): ?>
          <div class="d-flex justify-content-between gap-2 small border-bottom py-1">
            <a href="<?php echo h(mm_url($rel)); ?>" target="_blank" rel="noopener" class="text-break"><?php echo h($rel); ?></a>
            <span class="text-muted text-nowrap"><?php echo h(mm_size_s($f['size'])); ?> · <?php echo h(date('d M Y', $f['mtime'])); ?></span>
          </div>
        <?php endforeach; ?>
      </div></div></div>
    <?php endforeach; ?>
  </div>

<?php else:
  $dir = ps_get_val('dir'); if ($dir !== '' && !isset($stats[$dir])) $dir = '';
  $type = in_array(ps_get_val('type'), ['image', 'video'], true) ? ps_get_val('type') : 'all';
  $sort = in_array(ps_get_val('sort'), ['name', 'size', 'new', 'old'], true) ? ps_get_val('sort') : 'name';
  $q = mb_substr(trim(ps_get_val('q')), 0, 80);
  $list = mm_filter($files, ['dir' => $dir, 'type' => $type, 'q' => $q, 'sort' => $sort]);
  $total = count($list); $pages = max(1, (int)ceil($total / MM_PER_PAGE));
  $page = min($pages, max(1, (int)ps_get_val('page')));
  $slice = array_slice($list, ($page - 1) * MM_PER_PAGE, MM_PER_PAGE, true);
  $qs = function (array $o) use ($dir, $type, $sort, $q) { return 'media.php?' . http_build_query(array_filter(array_merge(['tab' => 'folders', 'dir' => $dir, 'type' => $type === 'all' ? '' : $type, 'sort' => $sort === 'name' ? '' : $sort, 'q' => $q], $o), function ($v) { return $v !== '' && $v !== null; })); };
?>
  <div class="row g-2 mb-3" id="mmFolders">
    <div class="col-6 col-md-3 col-xl-2"><a class="mm-fold<?php echo $dir === '' ? ' border-primary' : ''; ?>" href="<?php echo h($qs(['dir' => '', 'page' => ''])); ?>"><div class="fw-bold small"><i class="fa-solid fa-folder-tree"></i> সব ফোল্ডার</div><div class="mm-meta"><?php echo count($files); ?> ফাইল · <?php echo h(mm_size_s($totalSize)); ?></div></a></div>
    <?php foreach ($stats as $name => $s): ?>
      <div class="col-6 col-md-3 col-xl-2"><a class="mm-fold<?php echo $dir === $name ? ' border-primary' : ''; ?>" href="<?php echo h($qs(['dir' => $name, 'page' => ''])); ?>"><div class="fw-bold small text-break"><i class="fa-solid fa-folder"></i> <?php echo h($name); ?></div><div class="mm-meta"><?php echo (int)$s['count']; ?> ফাইল · <?php echo h(mm_size_s($s['size'])); ?></div></a></div>
    <?php endforeach; ?>
  </div>

  <form method="get" class="row g-2 mb-3" id="mmFilter">
    <input type="hidden" name="tab" value="folders"><input type="hidden" name="dir" value="<?php echo h($dir); ?>">
    <div class="col-12 col-md-4"><input type="search" class="form-control form-control-sm" name="q" value="<?php echo h($q); ?>" placeholder="ফাইলের নাম খুঁজুন" maxlength="80"></div>
    <div class="col-6 col-md-2"><select name="type" class="form-select form-select-sm"><?php foreach (['all' => 'সব ধরন', 'image' => 'শুধু ছবি', 'video' => 'শুধু ভিডিও'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $type === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-3"><select name="sort" class="form-select form-select-sm"><?php foreach (['name' => 'নাম অনুযায়ী', 'size' => 'বড় সাইজ আগে', 'new' => 'নতুন আগে', 'old' => 'পুরোনো আগে'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $sort === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
    <div class="col-12 col-md-3"><button class="btn btn-sm btn-primary" type="submit"><i class="fa-solid fa-filter"></i> Filter</button> <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($qs(['type' => '', 'sort' => '', 'q' => '', 'page' => ''])); ?>">Reset</a></div>
  </form>

  <div class="small text-muted mb-2" id="mmCount"><?php echo $total; ?>টি ফাইল<?php echo $dir !== '' ? ' · ' . h($dir) : ''; ?> · পাতা <?php echo $page; ?>/<?php echo $pages; ?></div>
  <?php if (!$slice): ?><div class="text-muted py-4 text-center">কোনো ফাইল নেই।</div><?php endif; ?>
  <div class="row row-cols-2 row-cols-md-4 row-cols-xl-6 g-2" id="mmGrid">
    <?php foreach ($slice as $rel => $f): ?>
      <div class="col"><div class="mm-card">
        <a class="mm-thumb" href="<?php echo h(mm_url($rel)); ?>" target="_blank" rel="noopener">
          <?php if ($f['type'] === 'image' && !preg_match('~\.hei[cf]$~i', $rel)): ?><img src="<?php echo h(mm_preview_url($rel)); ?>" alt="" loading="lazy">
          <?php else: ?><i class="fa-solid <?php echo $f['type'] === 'video' ? 'fa-film' : 'fa-file'; ?>"></i><?php endif; ?>
        </a>
        <span class="mm-name"><?php echo h($rel); ?></span>
        <span class="mm-meta"><?php echo h(mm_size_s($f['size'])); ?> · <?php echo h(date('d M Y', $f['mtime'])); ?></span>
      </div></div>
    <?php endforeach; ?>
  </div>
  <?php if ($pages > 1): ?>
    <nav class="mt-3" id="mmPager"><ul class="pagination pagination-sm flex-wrap">
      <?php for ($i = 1; $i <= $pages; $i++): ?><li class="page-item<?php echo $i === $page ? ' active' : ''; ?>"><a class="page-link" href="<?php echo h($qs(['page' => $i > 1 ? $i : ''])); ?>"><?php echo $i; ?></a></li><?php endfor; ?>
    </ul></nav>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__.'/footer.php'; ?>

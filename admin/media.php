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
$tab = in_array(ps_get_val('tab'), ['folders', 'products'], true) ? ps_get_val('tab') : 'overview';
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
  .mm-use{display:inline-block;max-width:100%;font-size:.68rem;padding:1px 7px;border-radius:99px;background:#e0e7ff;color:#3730a3;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mm-strip{display:flex;gap:4px;flex:0 0 auto}
  .mm-strip img,.mm-strip span{width:52px;height:52px;border-radius:8px;object-fit:cover;background:#f1f5f9;display:flex;align-items:center;justify-content:center;color:#94a3b8}
  .mm-prow{display:flex;gap:12px;align-items:center;padding:10px 12px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;margin-bottom:8px}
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

<?php elseif ($tab === 'products'):
  $P = mm_products($pdo, $files); $idx = mm_index($files);
  $pid = (int)ps_get_val('pid');
  if ($pid > 0 && isset($P[$pid])):
    $p = $P[$pid];
?>
  <div class="mb-2"><a href="media.php?tab=products" class="small"><i class="fa-solid fa-arrow-left"></i> সব পণ্য</a></div>
  <div class="card mb-3" id="mmProduct"><div class="card-body">
    <div class="d-flex justify-content-between flex-wrap gap-2">
      <div><h6 class="mb-0"><?php echo h($p['name']); ?> <span class="text-muted">#<?php echo (int)$p['id']; ?></span></h6>
        <div class="small text-muted"><?php echo $p['active'] ? 'সক্রিয়' : 'নিষ্ক্রিয়'; ?> · ছবি <?php echo (int)$p['real']; ?> · ভিডিও <?php echo count($p['videos']); ?> · মোট <?php echo h(mm_size_s($p['size'])); ?></div></div>
      <div class="d-flex gap-2 align-items-start"><a class="btn btn-sm btn-outline-primary" href="product_form.php?id=<?php echo (int)$p['id']; ?>">Edit Product</a></div>
    </div>
  </div></div>
  <div class="card mb-3"><div class="card-body">
    <h6>ছবি</h6>
    <?php if (!$p['images']): ?><div class="text-muted small">এই পণ্যের কোনো ছবি নেই।</div><?php endif; ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0" id="mmImgTable">
      <?php if ($p['images']): ?><thead><tr><th></th><th>ফাইল</th><th>ভূমিকা</th><th>মাপ</th><th>সাইজ</th><th>ছোট কপি</th><th>অবস্থা</th></tr></thead><?php endif; ?>
      <tbody>
      <?php foreach ($p['images'] as $n):
        $isDef = stripos($n, 'default.') === 0; $rel = $idx[$n] ?? ($isDef ? $n : null); $f = $rel ? ($files[$rel] ?? null) : null;
        $dim = ($f && $f['type'] === 'image') ? @getimagesize(uf_base() . '/' . $rel) : null;
        $tp = estore_thumb_abs($n); $hasT = !$isDef && is_file($tp);
      ?>
        <tr<?php echo (!$f && !$isDef) ? ' class="table-danger"' : ''; ?>>
          <td style="width:60px"><?php if ($f): ?><a href="<?php echo h(mm_url($rel)); ?>" target="_blank" rel="noopener"><img src="<?php echo h(mm_preview_url($rel)); ?>" alt="" style="width:52px;height:52px;object-fit:cover;border-radius:8px"></a><?php endif; ?></td>
          <td class="text-break small"><?php echo h($rel ?: $n); ?></td>
          <td class="small"><?php echo $n === ($p['main'] ?? '') ? 'প্রধান' : 'গ্যালারি'; ?></td>
          <td class="small"><?php echo $dim ? (int)$dim[0] . '×' . (int)$dim[1] : '—'; ?></td>
          <td class="small"><?php echo $f ? h(mm_size_s($f['size'])) : '—'; ?></td>
          <td class="small"><?php echo $hasT ? h(mm_size_s((int)filesize($tp))) : '—'; ?></td>
          <td class="small"><?php echo $isDef ? 'ডিফল্ট ছবি' : (!$f ? '<span class="text-danger">ফাইল নেই</span>' : 'ঠিক আছে'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div></div>
  <div class="card"><div class="card-body">
    <h6>ভিডিও</h6>
    <?php if (!$p['videos']): ?><div class="text-muted small">কোনো ভিডিও নেই।</div><?php endif; ?>
    <?php foreach ($p['videos'] as $v): $rel = $v['name'] !== '' ? ($idx[$v['name']] ?? null) : null; ?>
      <div class="d-flex justify-content-between gap-2 small border-bottom py-1">
        <?php if ($v['type'] === 'file'): ?>
          <span class="text-break"><?php echo $rel ? '<a href="' . h(mm_url($rel)) . '" target="_blank" rel="noopener">' . h($rel) . '</a>' : h($v['name']) . ' <span class="text-danger">(ফাইল নেই)</span>'; ?></span>
          <span class="text-muted text-nowrap"><?php echo $rel ? h(mm_size_s($files[$rel]['size'])) : '—'; ?></span>
        <?php else: ?>
          <span class="text-break">YouTube: <?php echo h($v['url']); ?></span><span class="text-muted">লিংক</span>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div></div>
<?php else:
  $pf = in_array(ps_get_val('f'), ['noimg', 'missing', 'nothumb', 'video'], true) ? ps_get_val('f') : 'all';
  $q = mb_substr(trim(ps_get_val('q')), 0, 80);
  $rows = array_filter($P, function ($p) use ($pf, $q) {
    if ($q !== '' && !(mb_stripos($p['name'], $q) !== false || (ctype_digit($q) && (int)$q === $p['id']))) return false;
    switch ($pf) {
      case 'noimg':   return $p['real'] === 0;
      case 'missing': return (bool)$p['missing'];
      case 'nothumb': return $p['found'] > $p['thumbs'];
      case 'video':   return (bool)$p['videos'];
    }
    return true;
  });
  $per = 20; $total = count($rows); $pages = max(1, (int)ceil($total / $per));
  $page = min($pages, max(1, (int)ps_get_val('page')));
  $slice = array_slice($rows, ($page - 1) * $per, $per, true);
  $cnt = ['noimg' => 0, 'missing' => 0, 'nothumb' => 0, 'video' => 0];
  foreach ($P as $x) { if ($x['real'] === 0) $cnt['noimg']++; if ($x['missing']) $cnt['missing']++; if ($x['found'] > $x['thumbs']) $cnt['nothumb']++; if ($x['videos']) $cnt['video']++; }
  $pq = function (array $o) use ($pf, $q) { return 'media.php?' . http_build_query(array_filter(array_merge(['tab' => 'products', 'f' => $pf === 'all' ? '' : $pf, 'q' => $q], $o), function ($v) { return $v !== '' && $v !== null; })); };
?>
  <div class="d-flex flex-wrap gap-1 mb-2" id="mmPFilters">
    <?php foreach (['all' => ['সব পণ্য', count($P)], 'noimg' => ['ছবি নেই', $cnt['noimg']], 'missing' => ['ফাইল নেই (ভাঙা)', $cnt['missing']], 'nothumb' => ['ছোট কপি নেই', $cnt['nothumb']], 'video' => ['ভিডিও আছে', $cnt['video']]] as $k => [$l, $n]): ?>
      <a class="btn btn-sm <?php echo $pf === $k ? 'btn-primary' : 'btn-outline-secondary'; ?>" href="<?php echo h($pq(['f' => $k === 'all' ? '' : $k, 'page' => ''])); ?>"><?php echo h($l); ?> (<?php echo (int)$n; ?>)</a>
    <?php endforeach; ?>
  </div>
  <form method="get" class="row g-2 mb-3" id="mmPSearch">
    <input type="hidden" name="tab" value="products"><input type="hidden" name="f" value="<?php echo h($pf === 'all' ? '' : $pf); ?>">
    <div class="col-12 col-md-5"><input type="search" class="form-control form-control-sm" name="q" value="<?php echo h($q); ?>" placeholder="পণ্যের নাম বা ID" maxlength="80"></div>
    <div class="col-12 col-md-3"><button class="btn btn-sm btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Search</button> <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($pq(['q' => '', 'page' => ''])); ?>">Reset</a></div>
  </form>
  <div class="small text-muted mb-2" id="mmPCount"><?php echo $total; ?>টি পণ্য · পাতা <?php echo $page; ?>/<?php echo $pages; ?></div>
  <?php if (!$slice): ?><div class="text-muted py-4 text-center">কোনো পণ্য নেই।</div><?php endif; ?>
  <div id="mmPList">
  <?php foreach ($slice as $p): ?>
    <div class="mm-prow">
      <div class="mm-strip">
        <?php $shown = 0; foreach ($p['images'] as $n) { if ($shown >= 3) break; if (stripos($n, 'default.') === 0 || !isset($idx[$n])) continue; $shown++; ?><img src="<?php echo h(mm_preview_url($idx[$n])); ?>" alt="" loading="lazy"><?php } ?>
        <?php if ($shown === 0): ?><span><i class="fa-regular fa-image"></i></span><?php endif; ?>
      </div>
      <div class="flex-grow-1" style="min-width:0">
        <a class="fw-bold text-break" href="media.php?tab=products&amp;pid=<?php echo (int)$p['id']; ?>"><?php echo h($p['name']); ?></a> <span class="text-muted small">#<?php echo (int)$p['id']; ?></span><?php if (!$p['active']): ?> <span class="badge text-bg-secondary">নিষ্ক্রিয়</span><?php endif; ?>
        <div class="small text-muted">ছবি <?php echo (int)$p['real']; ?> · ভিডিও <?php echo count($p['videos']); ?> · <?php echo h(mm_size_s($p['size'])); ?>
          <?php if ($p['real'] === 0): ?> · <span class="text-warning">ছবি নেই</span><?php endif; ?>
          <?php if ($p['missing']): ?> · <span class="text-danger">ফাইল নেই <?php echo count($p['missing']); ?>টি</span><?php endif; ?>
          <?php if ($p['found'] > $p['thumbs']): ?> · <span class="text-warning">ছোট কপি নেই <?php echo (int)($p['found'] - $p['thumbs']); ?>টি</span><?php endif; ?></div>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
  <?php if ($pages > 1): ?>
    <nav class="mt-3" id="mmPPager"><ul class="pagination pagination-sm flex-wrap">
      <?php for ($i = 1; $i <= $pages; $i++): ?><li class="page-item<?php echo $i === $page ? ' active' : ''; ?>"><a class="page-link" href="<?php echo h($pq(['page' => $i > 1 ? $i : ''])); ?>"><?php echo $i; ?></a></li><?php endfor; ?>
    </ul></nav>
  <?php endif; ?>
  <?php endif; ?>

<?php else:
  $dir = ps_get_val('dir'); if ($dir !== '' && !isset($stats[$dir])) $dir = '';
  $type = in_array(ps_get_val('type'), ['image', 'video'], true) ? ps_get_val('type') : 'all';
  $sort = in_array(ps_get_val('sort'), ['name', 'size', 'new', 'old'], true) ? ps_get_val('sort') : 'name';
  $q = mb_substr(trim(ps_get_val('q')), 0, 80);
  $use = in_array(ps_get_val('use'), ['used', 'none'], true) ? ps_get_val('use') : 'all';
  $usage = mm_usage($pdo);
  $list = mm_filter($files, ['dir' => $dir, 'type' => $type, 'q' => $q, 'sort' => $sort]);
  if ($use !== 'all') $list = array_filter($list, function ($f) use ($usage, $use) { return ($use === 'used') === isset($usage[$f['name']]); });
  $total = count($list); $pages = max(1, (int)ceil($total / MM_PER_PAGE));
  $page = min($pages, max(1, (int)ps_get_val('page')));
  $slice = array_slice($list, ($page - 1) * MM_PER_PAGE, MM_PER_PAGE, true);
  $qs = function (array $o) use ($dir, $type, $sort, $q, $use) { return 'media.php?' . http_build_query(array_filter(array_merge(['tab' => 'folders', 'dir' => $dir, 'type' => $type === 'all' ? '' : $type, 'sort' => $sort === 'name' ? '' : $sort, 'use' => $use === 'all' ? '' : $use, 'q' => $q], $o), function ($v) { return $v !== '' && $v !== null; })); };
?>
  <div class="row g-2 mb-3" id="mmFolders">
    <div class="col-6 col-md-3 col-xl-2"><a class="mm-fold<?php echo $dir === '' ? ' border-primary' : ''; ?>" href="<?php echo h($qs(['dir' => '', 'page' => ''])); ?>"><div class="fw-bold small"><i class="fa-solid fa-folder-tree"></i> সব ফোল্ডার</div><div class="mm-meta"><?php echo count($files); ?> ফাইল · <?php echo h(mm_size_s($totalSize)); ?></div></a></div>
    <?php foreach ($stats as $name => $s): ?>
      <div class="col-6 col-md-3 col-xl-2"><a class="mm-fold<?php echo $dir === $name ? ' border-primary' : ''; ?>" href="<?php echo h($qs(['dir' => $name, 'page' => ''])); ?>"><div class="fw-bold small text-break"><i class="fa-solid fa-folder"></i> <?php echo h($name); ?></div><div class="mm-meta"><?php echo (int)$s['count']; ?> ফাইল · <?php echo h(mm_size_s($s['size'])); ?></div></a></div>
    <?php endforeach; ?>
  </div>

  <form method="get" class="row g-2 mb-3" id="mmFilter">
    <input type="hidden" name="tab" value="folders"><input type="hidden" name="dir" value="<?php echo h($dir); ?>">
    <div class="col-12 col-md-3"><input type="search" class="form-control form-control-sm" name="q" value="<?php echo h($q); ?>" placeholder="ফাইলের নাম খুঁজুন" maxlength="80"></div>
    <div class="col-6 col-md-2"><select name="type" class="form-select form-select-sm"><?php foreach (['all' => 'সব ধরন', 'image' => 'শুধু ছবি', 'video' => 'শুধু ভিডিও'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $type === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-3"><select name="sort" class="form-select form-select-sm"><?php foreach (['name' => 'নাম অনুযায়ী', 'size' => 'বড় সাইজ আগে', 'new' => 'নতুন আগে', 'old' => 'পুরোনো আগে'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $sort === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-3"><select name="use" class="form-select form-select-sm"><?php foreach (['all' => 'ব্যবহার: সব', 'used' => 'ডাটাবেসে ব্যবহৃত', 'none' => 'ডাটাবেসে নেই'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $use === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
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
        <?php $uu = $usage[$f['name']] ?? []; if ($f['folder'] !== 'thumbs' && $f['folder'] !== '_trash'): ?>
          <?php foreach (array_slice($uu, 0, 2) as $x): ?><span class="mm-use" title="<?php echo h(mm_use_label($x)); ?>"><?php echo h(mm_use_label($x)); ?></span><?php endforeach; ?>
          <?php if (count($uu) > 2): ?><span class="mm-use">+<?php echo count($uu) - 2; ?></span><?php endif; ?>
        <?php endif; ?>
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

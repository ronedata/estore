<?php
// admin/coupons.php — কুপন তৈরি/সম্পাদনা/বন্ধ/মোছা
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/coupons.php';
require_once __DIR__.'/auth.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
gate('manage_orders');

$pdo = get_pdo();
if (!cp_ready($pdo)) { require_once __DIR__.'/../includes/schema_v21.php'; ensure_estore_schema_v21($pdo, true); }
if (!function_exists('h')) { function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_verify()) {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'সিকিউরিটি টোকেন মিলেনি।'];
    header('Location: coupons.php'); exit;
  }
  $action = is_scalar($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
  $id = safe_int($_POST['id'] ?? null, 0);
  $goto = 'coupons.php';
  if (!cp_ready($pdo)) {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'কুপনের টেবিল তৈরি হয়নি।'];
  } elseif ($action === 'save') {
    [$ok, $msg, $newId] = cp_save($pdo, $_POST, $id);
    $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
    if (!$ok) { $_SESSION['coupon_old'] = ['id' => $id, 'data' => $_POST]; $goto = 'coupons.php?' . ($id > 0 ? 'edit=' . $id : 'new=1'); }
  } elseif ($action === 'toggle' && $id > 0) {
    cp_toggle($pdo, $id);
    $_SESSION['flash'] = ['ok' => true, 'msg' => 'স্ট্যাটাস বদলেছে।'];
  } elseif ($action === 'delete' && $id > 0) {
    [$ok, $msg] = cp_delete($pdo, $id);
    $_SESSION['flash'] = ['ok' => $ok, 'msg' => $msg];
  } else {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'অজানা অনুরোধ।'];
  }
  header('Location: ' . $goto); exit;
}

$ready = cp_ready($pdo);
$rows = $ready ? cp_list($pdo) : [];
$editId = safe_int($_GET['edit'] ?? null, 0);
$showForm = $ready && ($editId > 0 || isset($_GET['new']));
$cur = null;
if ($editId > 0) { foreach ($rows as $r) if ((int)$r['id'] === $editId) { $cur = $r; break; } if (!$cur) $showForm = false; }
$oldSess = $_SESSION['coupon_old'] ?? null; unset($_SESSION['coupon_old']);
$old = (is_array($oldSess) && (int)($oldSess['id'] ?? -1) === $editId && is_array($oldSess['data'] ?? null)) ? $oldSess['data'] : null;
$f = is_array($old) ? $old : ($cur ?: ['code' => '', 'type' => 'percent', 'value' => '', 'max_discount' => '', 'min_order' => '', 'starts_on' => '', 'ends_on' => '', 'usage_limit' => '', 'per_mobile_limit' => '1', 'active' => 1, 'note' => '']);
$fv = fn($k) => h((string)($f[$k] ?? ''));
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

require_once __DIR__.'/header.php';
?>
<style>
  @media (max-width: 576px){
    .table-responsive{border:0}
    table.cpt{display:block}
    table.cpt thead{display:none}
    table.cpt tbody{display:block}
    table.cpt tr{display:block;background:#fff;border:1px solid #e9ecef;border-radius:12px;padding:10px;margin-bottom:10px;box-shadow:0 6px 16px rgba(2,8,23,.04)}
    table.cpt td{display:flex;justify-content:space-between;gap:12px;padding:6px 0 !important;border:0 !important}
    table.cpt td::before{content:attr(data-label);font-weight:600;color:#64748b;min-width:90px;text-align:left}
    table.cpt td > div{text-align:right}
  }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h5 class="m-0">Coupons</h5>
  <?php if ($ready && !$showForm): ?><a class="btn btn-primary btn-sm" href="coupons.php?new=1" id="cpNew"><i class="fa-solid fa-plus"></i> New Coupon</a><?php endif; ?>
</div>

<?php if ($flash): ?><div class="alert alert-<?php echo !empty($flash['ok']) ? 'success' : 'danger'; ?> py-2" id="cpFlash"><?php echo h($flash['msg']); ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="alert alert-warning">কুপনের টেবিল তৈরি হয়নি। কয়েক সেকেন্ড পর পেজ রিফ্রেশ করুন।</div><?php endif; ?>

<?php if ($showForm): ?>
<form method="post" class="card card-body mb-3" id="cpForm">
  <?php echo csrf_field(); ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?php echo (int)$editId; ?>">
  <div class="fw-semibold mb-2"><?php echo $editId > 0 ? 'কুপন সম্পাদনা' : 'নতুন কুপন'; ?></div>
  <div class="row g-2">
    <div class="col-12 col-md-4"><label class="form-label small mb-1" for="cpCode">কুপন কোড *</label>
      <input class="form-control" id="cpCode" name="code" value="<?php echo $fv('code'); ?>" maxlength="40" required style="text-transform:uppercase" placeholder="যেমন: EID10" autocomplete="off">
      <div class="form-text">ইংরেজি অক্ষর, সংখ্যা, - বা _ (৩–৪০ অক্ষর)</div></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="cpType">ধরন *</label>
      <select class="form-select" id="cpType" name="type"><option value="percent" <?php echo ($f['type'] ?? '') === 'percent' ? 'selected' : ''; ?>>Percent (%)</option><option value="fixed" <?php echo ($f['type'] ?? '') === 'fixed' ? 'selected' : ''; ?>>Fixed (৳)</option></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="cpValue">ছাড়ের পরিমাণ *</label>
      <input class="form-control" id="cpValue" name="value" value="<?php echo $fv('value'); ?>" inputmode="decimal" required></div>
    <div class="col-6 col-md-2" id="cpMaxWrap"><label class="form-label small mb-1" for="cpMax">সর্বোচ্চ ছাড় (৳)</label>
      <input class="form-control" id="cpMax" name="max_discount" value="<?php echo $fv('max_discount'); ?>" inputmode="decimal" placeholder="ঐচ্ছিক"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="cpMin">সর্বনিম্ন অর্ডার (৳)</label>
      <input class="form-control" id="cpMin" name="min_order" value="<?php echo $fv('min_order'); ?>" inputmode="decimal" placeholder="০"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="cpFrom">শুরুর তারিখ</label>
      <input class="form-control" id="cpFrom" type="date" name="starts_on" value="<?php echo $fv('starts_on'); ?>"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="cpTo">শেষের তারিখ</label>
      <input class="form-control" id="cpTo" type="date" name="ends_on" value="<?php echo $fv('ends_on'); ?>"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="cpLimit">মোট কতবার ব্যবহার হবে</label>
      <input class="form-control" id="cpLimit" name="usage_limit" value="<?php echo $fv('usage_limit'); ?>" inputmode="numeric" placeholder="সীমাহীন"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="cpPer">প্রতি মোবাইলে কতবার</label>
      <input class="form-control" id="cpPer" name="per_mobile_limit" value="<?php echo $fv('per_mobile_limit'); ?>" inputmode="numeric" placeholder="সীমাহীন"></div>
    <div class="col-12 col-md-9"><label class="form-label small mb-1" for="cpNote">নোট (শুধু আপনার জন্য)</label>
      <input class="form-control" id="cpNote" name="note" value="<?php echo $fv('note'); ?>" maxlength="160"></div>
    <div class="col-12 col-md-3 d-flex align-items-end"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="cpActive" name="active" value="1" <?php echo !empty($f['active']) ? 'checked' : ''; ?>><label class="form-check-label" for="cpActive">চালু</label></div></div>
  </div>
  <div class="d-flex gap-2 mt-3">
    <button class="btn btn-primary btn-sm" type="submit" id="cpSave">Save</button>
    <a class="btn btn-outline-secondary btn-sm" href="coupons.php">Cancel</a>
  </div>
</form>
<script>
(function(){
  var t = document.getElementById('cpType'), w = document.getElementById('cpMaxWrap');
  function sync(){ w.style.display = t.value === 'percent' ? '' : 'none'; }
  t.addEventListener('change', sync); sync();
})();
</script>
<?php endif; ?>

<div class="card"><div class="card-body p-0">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 cpt" id="cpTable">
      <thead class="table-light"><tr><th>Code</th><th>Discount</th><th class="text-end">Min Order</th><th>Validity</th><th class="text-end">Used</th><th class="text-end">Given</th><th>Status</th><th class="text-end">Action</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $c): [$stLabel, $stClass] = cp_status($c); ?>
        <tr data-code="<?php echo h($c['code']); ?>">
          <td data-label="Code"><div><span class="fw-bold"><?php echo h($c['code']); ?></span><?php if (!empty($c['note'])): ?><div class="small text-muted"><?php echo h($c['note']); ?></div><?php endif; ?></div></td>
          <td data-label="Discount"><?php echo h(cp_describe($c)); ?></td>
          <td data-label="Min Order" class="text-end"><?php echo (float)$c['min_order'] > 0 ? '৳' . number_format((float)$c['min_order'], 0) : '—'; ?></td>
          <td data-label="Validity" class="small"><div><?php echo h(($c['starts_on'] ?: '…') . ' → ' . ($c['ends_on'] ?: '…')); ?></div></td>
          <td data-label="Used" class="text-end"><?php echo (int)$c['used']; ?><?php echo $c['usage_limit'] !== null ? ' / ' . (int)$c['usage_limit'] : ''; ?><?php echo $c['per_mobile_limit'] !== null ? '<div class="small text-muted">প্রতি মোবাইলে ' . (int)$c['per_mobile_limit'] . '</div>' : ''; ?></td>
          <td data-label="Given" class="text-end">৳<?php echo number_format((float)$c['given'], 0); ?></td>
          <td data-label="Status"><span class="badge <?php echo h($stClass); ?>"><?php echo h($stLabel); ?></span></td>
          <td data-label="Action" class="text-end">
            <div class="d-flex gap-1 justify-content-end flex-wrap">
              <a class="btn btn-sm btn-outline-primary" href="coupons.php?edit=<?php echo (int)$c['id']; ?>">Edit</a>
              <form method="post" class="d-inline"><?php echo csrf_field(); ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?php echo (int)$c['id']; ?>"><button class="btn btn-sm btn-outline-warning" type="submit"><?php echo (int)$c['active'] ? 'Deactivate' : 'Activate'; ?></button></form>
              <form method="post" class="d-inline" onsubmit="return confirm('কুপনটি মুছবেন?');"><?php echo csrf_field(); ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo (int)$c['id']; ?>"><button class="btn btn-sm btn-outline-danger" type="submit">Delete</button></form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if ($ready && !$rows): ?><tr><td colspan="8" class="text-center text-muted py-4" id="cpEmpty">এখনো কোনো কুপন নেই। "New Coupon" চেপে প্রথমটি বানান।</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div></div>

<?php require __DIR__.'/footer.php'; ?>

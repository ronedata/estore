<?php
// admin/stock_ledger.php — স্টক লেজার দেখা + সমন্বয় (কারণসহ)
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/ledger.php';
require_once __DIR__.'/auth.php';
gate('view_stock_report');

$pdo = get_pdo();

/* ---------- সমন্বয় (POST) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do_adjust'])) {
  if (!csrf_verify()) {
    $_SESSION['flash'] = ['ok' => false, 'msg' => 'CSRF টোকেন মেলেনি।'];
  } else {
    $pid    = safe_int($_POST['product_id'] ?? null, 0);
    $mode   = is_scalar($_POST['mode'] ?? null) ? (string)$_POST['mode'] : 'set';
    $qty    = safe_int($_POST['qty'] ?? null, 0);
    $note   = mb_substr(trim(ps('note')), 0, 255);

    if ($pid <= 0) {
      $_SESSION['flash'] = ['ok' => false, 'msg' => 'পণ্য বাছুন।'];
    } elseif ($qty < 0) {
      $_SESSION['flash'] = ['ok' => false, 'msg' => 'সংখ্যা ঋণাত্মক হতে পারে না।'];
    } elseif ($note === '') {
      $_SESSION['flash'] = ['ok' => false, 'msg' => 'সমন্বয়ের কারণ লিখুন (যেমন নষ্ট, চুরি, গণনা-মিল)।'];
    } else {
      try {
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT name, stock FROM products WHERE id=? FOR UPDATE");
        $st->execute([$pid]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) { $pdo->rollBack(); throw new RuntimeException('পণ্য নেই।'); }

        $before = (int)$p['stock'];
        $after  = $mode === 'add' ? $before + $qty : ($mode === 'sub' ? max(0, $before - $qty) : $qty);
        $delta  = $after - $before;
        if ($delta === 0) { $pdo->rollBack(); throw new RuntimeException('স্টক বদলায়নি।'); }

        $pdo->prepare("UPDATE products SET stock=? WHERE id=?")->execute([$after, $pid]);
        lg_stock_record($pdo, $pid, $delta, 'adjustment', null, null, $note);
        $pdo->commit();
        $_SESSION['flash'] = ['ok' => true, 'msg' => 'সমন্বয় সংরক্ষণ: ' . $p['name'] . ' — ' . $before . ' → ' . $after];
      } catch (Throwable $e) {
        try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
        $_SESSION['flash'] = ['ok' => false, 'msg' => $e->getMessage() ?: 'সমন্বয় ব্যর্থ।'];
      }
    }
  }
  header('Location: stock_ledger.php'); exit;
}

/* ---------- ফিল্টার ---------- */
$fpid    = safe_int($_GET['product'] ?? null, 0);
$freason = is_scalar($_GET['reason'] ?? null) ? trim((string)$_GET['reason']) : '';
$REASONS = ['order' => 'বিক্রয়', 'order_cancel' => 'অর্ডার বাতিল', 'restore' => 'স্টক ফেরত',
            'purchase' => 'ক্রয়', 'purchase_cancel' => 'ক্রয় বাতিল', 'return_supplier' => 'সরবরাহকারীকে ফেরত', 'return_customer' => 'গ্রাহকের ফেরত', 'return_customer_undo' => 'গ্রাহক ফেরত বাতিল',
            'adjustment' => 'সমন্বয়'];

$where = []; $params = [];
if ($fpid > 0) { $where[] = 'm.product_id=?'; $params[] = $fpid; }
if ($freason !== '' && isset($REASONS[$freason])) { $where[] = 'm.reason=?'; $params[] = $freason; }
$w = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$per = 50;
$page = max(1, safe_int($_GET['page'] ?? null, 1));
$cnt = $pdo->prepare("SELECT COUNT(*) FROM stock_movements m $w");
$cnt->execute($params);
$total = (int)$cnt->fetchColumn();
$page = min($page, max(1, (int)ceil($total / $per)));
$off = ($page - 1) * $per;

$st = $pdo->prepare("SELECT m.*, p.name, p.sku FROM stock_movements m
                     LEFT JOIN products p ON p.id=m.product_id $w
                     ORDER BY m.id DESC LIMIT $per OFFSET $off");
$st->execute($params);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$products = $pdo->query("SELECT id, name, stock FROM products ORDER BY name LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
$pages = max(1, (int)ceil($total / $per));
?>
<?php require_once __DIR__.'/header.php'; ?>
<style>
  .lg-in{background:#dcfce7;color:#166534}.lg-out{background:#fee2e2;color:#b91c1c}
  .lg-delta{font-weight:800;font-variant-numeric:tabular-nums}
</style>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div>
    <h5 class="m-0">স্টক লেজার</h5>
    <div class="small text-muted">প্রতিটি স্টক বদলের রেকর্ড — কে, কখন, কেন। মোট <?php echo (int)$total; ?>টি এন্ট্রি</div>
  </div>
  <a class="btn btn-outline-secondary btn-sm" href="stock_report.php">Stock Report</a>
</div>

<?php if (!empty($_SESSION['flash']) && isset($_SESSION['flash']['msg'])): $fl = $_SESSION['flash']; unset($_SESSION['flash']); ?>
  <div class="alert <?php echo !empty($fl['ok']) ? 'alert-success' : 'alert-danger'; ?> py-2"><?php echo h($fl['msg']); ?></div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-12 col-lg-4">
    <div class="card"><div class="card-body">
      <h6 class="fw-bold mb-3">স্টক সমন্বয়</h6>
      <form method="post" id="adjForm">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="do_adjust" value="1">
        <div class="mb-2">
          <label class="form-label small mb-1">পণ্য</label>
          <select class="form-select form-select-sm" name="product_id" required>
            <option value="">— বাছুন —</option>
            <?php foreach ($products as $pr): ?>
              <option value="<?php echo (int)$pr['id']; ?>"><?php echo h($pr['name']); ?> (<?php echo (int)$pr['stock']; ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="row g-2 mb-2">
          <div class="col-7">
            <label class="form-label small mb-1">ধরন</label>
            <select class="form-select form-select-sm" name="mode">
              <option value="set">নতুন স্টক = সংখ্যা</option>
              <option value="add">যোগ করুন (+)</option>
              <option value="sub">কমান (-)</option>
            </select>
          </div>
          <div class="col-5">
            <label class="form-label small mb-1">সংখ্যা</label>
            <input class="form-control form-control-sm" type="number" name="qty" min="0" value="0" required>
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label small mb-1">কারণ (আবশ্যক)</label>
          <input class="form-control form-control-sm" name="note" maxlength="255" placeholder="যেমন: নষ্ট ৩ পিস, গণনা-মিল" required>
        </div>
        <button class="btn btn-primary btn-sm w-100" type="submit">Save Adjustment</button>
      </form>
    </div></div>
  </div>

  <div class="col-12 col-lg-8">
    <div class="card"><div class="card-body">
      <form class="row g-2 mb-3" method="get">
        <div class="col-6 col-md-5">
          <select class="form-select form-select-sm" name="product">
            <option value="">সব পণ্য</option>
            <?php foreach ($products as $pr): ?>
              <option value="<?php echo (int)$pr['id']; ?>" <?php echo $fpid === (int)$pr['id'] ? 'selected' : ''; ?>><?php echo h($pr['name']); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-6 col-md-4">
          <select class="form-select form-select-sm" name="reason">
            <option value="">সব কারণ</option>
            <?php foreach ($REASONS as $k => $v): ?>
              <option value="<?php echo h($k); ?>" <?php echo $freason === $k ? 'selected' : ''; ?>><?php echo h($v); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12 col-md-3"><button class="btn btn-outline-secondary btn-sm w-100">Filter</button></div>
      </form>

      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0" id="lgTable">
          <thead><tr><th>Time</th><th>Product</th><th class="text-end">Change</th><th class="text-end">Balance</th><th>Reason</th><th>Reference</th><th>By</th></tr></thead>
          <tbody>
          <?php foreach ($rows as $r): ?>
            <tr>
              <td class="small"><?php echo h(date('d M Y, g:i A', strtotime($r['created_at']))); ?></td>
              <td class="small"><?php echo h($r['name'] ?: ('#' . $r['product_id'])); ?></td>
              <td class="text-end <?php echo $r['delta'] > 0 ? 'text-success' : 'text-danger'; ?> lg-delta"><?php echo ($r['delta'] > 0 ? '+' : '') . (int)$r['delta']; ?></td>
              <td class="text-end"><?php echo (int)$r['stock_after']; ?></td>
              <td class="small"><span class="badge <?php echo $r['delta'] > 0 ? 'lg-in' : 'lg-out'; ?>"><?php echo h($REASONS[$r['reason']] ?? $r['reason']); ?></span></td>
              <td class="small text-muted"><?php echo $r['ref_id'] ? h($r['ref_type'] . ' #' . $r['ref_id']) : '—'; ?></td>
              <td class="small text-muted"><?php echo h($r['by_user'] ?: 'সিস্টেম'); ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$rows): ?>
            <tr><td colspan="7" class="text-center text-muted py-4" id="lgEmpty">কোনো এন্ট্রি নেই</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>

      <?php if ($pages > 1): ?>
      <nav class="mt-3"><ul class="pagination pagination-sm mb-0 flex-wrap">
        <?php for ($i = 1; $i <= min($pages, 20); $i++): $qs = http_build_query(['product' => $fpid, 'reason' => $freason, 'page' => $i]); ?>
          <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>"><a class="page-link" href="?<?php echo h($qs); ?>"><?php echo $i; ?></a></li>
        <?php endfor; ?>
      </ul></nav>
      <?php endif; ?>
    </div></div>
  </div>
</div>

<?php require __DIR__.'/footer.php'; ?>

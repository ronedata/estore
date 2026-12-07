<?php
// admin/orders.php — Status dropdown works (auto-submit), mobile+PC friendly
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/ledger.php';
require_once __DIR__ . '/auth.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
gate('manage_orders');

$pdo = get_pdo();

/* ---------- Helpers (fallback, to avoid redeclare) ---------- */
if (!function_exists('h')) {
  function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('money_bd')) {
  function money_bd($n){ $n=(float)$n; $n=round($n); return '৳'.number_format($n,0,'',','); }
}
if (!function_exists('today')) {
  function today(){ return date('Y-m-d'); }
}
function dateBD($ts){
  /* ইংরেজি অঙ্ক — সাইট ও ইনভয়েসের সাথে মিল; বাংলা অঙ্ক ছোট আকারে ১/৬, ৪/৮ গুলিয়ে যায় */
  return date('d M, Y, g:i A', is_numeric($ts)? (int)$ts : strtotime((string)$ts));
}
/* ---------- Allowed statuses ---------- */
$STATUSES = ['pending','processing','shipped','delivered','cancelled'];

/* ---------- Handle Status Update (POST before any HTML) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
  if (!csrf_verify()) {
    $_SESSION['flash'] = ['ok' => false, 'message' => 'CSRF token mismatch'];
    header('Location: orders.php'); exit;
  }
  $oid    = safe_int($_POST['order_id'] ?? null, 0);
  $status = $_POST['status'] ?? '';
  $return = $_POST['return'] ?? ''; // keep filters via querystring

  if ($oid > 0 && in_array($status, $STATUSES, true)) {
    try {
      $pdo->beginTransaction();
      ensure_stock_tracking($pdo);

      $stm = $pdo->prepare("SELECT * FROM orders WHERE id=? FOR UPDATE");
      $stm->execute([$oid]);
      $order = $stm->fetch(PDO::FETCH_ASSOC);

      if ($order) {
        // cancelled → স্টক ফেরত; cancelled থেকে ফিরলে আবার কাটা
        sync_order_stock_status($pdo, $order, $status);
        $pdo->prepare("UPDATE orders SET status=? WHERE id=?")->execute([$status, $oid]);
        $__from = strtolower((string)($order['status'] ?? $o['status'] ?? ''));
        lg_status_log($pdo, $oid, $__from ?: null, $status, 'admin');
        if ($__from !== $status) {
          if ($status === 'cancelled') lg_stock_record_order($pdo, $oid, +1, 'order_cancel', null);
          elseif ($__from === 'cancelled') lg_stock_record_order($pdo, $oid, -1, 'order', null);
        }
        $_SESSION['flash'] = ['ok'=>true, 'message'=>'স্ট্যাটাস ও স্টক আপডেট হয়েছে।'];
      } else {
        $_SESSION['flash'] = ['ok'=>false, 'message'=>'অর্ডার পাওয়া যায়নি।'];
      }

      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      $_SESSION['flash'] = ['ok'=>false, 'message'=>'স্টক সমন্বয় ব্যর্থ: '.$e->getMessage()];
    }
  } else {
    $_SESSION['flash'] = ['ok'=>false, 'message'=>'স্ট্যাটাস আপডেট ব্যর্থ।'];
  }
  header('Location: orders.php'.($return ? ('?'.$return) : ''));
  exit;
}

/* ---------- Filters (GET) ---------- */
/* তারিখ: ভুল/অনুপস্থিত হলে শেষ ৩০ দিন (আগে শুধু আজকের ছিল — পুরোনো অর্ডার খুঁজতে গিয়ে বিভ্রান্তি) */
$valid_date = static function ($v): ?string {
  if (!is_string($v)) return null;
  $v = trim($v);
  if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return null;
  return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : null;
};
$q      = trim(qs('q'));
$from   = $valid_date($_GET['from'] ?? null) ?? date('Y-m-d', strtotime('-29 days'));
$to     = $valid_date($_GET['to'] ?? null)   ?? today();
if ($from > $to) { [$from, $to] = [$to, $from]; }
$fstat  = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all';
$page   = max(1, safe_int($_GET['page'] ?? null, 1));
$per_page = 10; // প্রতি পৃষ্ঠায় আইটেম সংখ্যা
$offset = ($page - 1) * $per_page;
$current_url_params = ['q' => $q, 'from' => $from, 'to' => $to, 'status' => in_array($fstat, $STATUSES, true) ? $fstat : 'all'];

/* ইনডেক্স ব্যবহারযোগ্য রেঞ্জ (DATE() ফাংশন কল নেই) — schema_v17 */
$where  = "created_at >= ? AND created_at < ?";
$params = [$from . ' 00:00:00', date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'];

if ($q !== '') {
  $where .= " AND (order_code LIKE ? OR customer_name LIKE ? OR mobile LIKE ?)";
  $params[] = "%$q%"; $params[] = "%$q%"; $params[] = "%$q%";
}
if ($fstat !== 'all' && in_array($fstat, $STATUSES, true)) {
  $where .= " AND status = ?";
  $params[] = $fstat;
}

/* ---------- Count total rows for pagination ---------- */
$count_sql = "SELECT COUNT(*) FROM orders WHERE $where";
$count_stm = $pdo->prepare($count_sql);
$count_stm->execute($params);
$total_rows = (int)$count_stm->fetchColumn();
$total_pages = ceil($total_rows / $per_page);

/* ---------- Fetch paginated rows ---------- */
$sql = "SELECT o.*, COALESCE(SUM(oi.qty), 0) AS item_count
        FROM orders o
        LEFT JOIN order_items oi ON o.id = oi.order_id
        WHERE $where
        GROUP BY o.id
        ORDER BY o.created_at DESC LIMIT ? OFFSET ?";
$stm = $pdo->prepare($sql);

// Bind all parameters positionally with correct types
foreach ($params as $key => $val) $stm->bindValue($key + 1, $val);
$stm->bindValue(count($params) + 1, $per_page, PDO::PARAM_INT);
$stm->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
$stm->execute();
$rows = $stm->fetchAll(PDO::FETCH_ASSOC);

/* ---------- Badge & dropdown class helpers ---------- */
/* ---------- স্ট্যাটাসের নাম ---------- */
$STATUS_LABELS = [
  'pending' => 'Pending', 'processing' => 'Processing', 'shipped' => 'Shipped',
  'delivered' => 'Delivered', 'cancelled' => 'Cancelled',
];

/* ---------- Now render page ---------- */
require_once __DIR__ . '/header.php';
?>
<style>
  /* Mobile card view */
  @media (max-width:576px){
    .table-responsive{border:0}
    table.table{display:block}
    table.table thead{display:none}
    table.table tbody{display:block}
    table.table tr{
      display:block; background:#fff; border:1px solid #e9ecef; border-radius:12px;
      padding:12px; margin-bottom:10px; box-shadow:0 6px 16px rgba(2,8,23,.04);
    }
    table.table td{
      display:flex; justify-content:space-between; gap:12px;
      padding:6px 0 !important; border:0 !important;
    }
    table.table td::before{
      content:attr(data-label);
      font-weight:600; color:#64748b; min-width:120px; text-align:left;
    }
    .td-actions{ display:flex; flex-direction:column; gap:8px; }
    .td-actions .btn{ width:100%; }
    .status-form{ min-width:0; }
  /* স্ট্যাটাস-সিলেক্ট: রঙই অবস্থা বোঝায় — আলাদা ব্যাজের দরকার নেই, তাই চাপাচাপি নেই */
  .st-select{
    min-width:138px; font-weight:700; border-radius:999px;
    padding:.3rem 1.9rem .3rem .85rem; cursor:pointer;
    border-width:1.5px; transition:box-shadow .15s, background-color .15s;
  }
  .st-select:focus{ box-shadow:0 0 0 3px rgba(2,132,199,.18); }
  .st-pending{    background-color:#fef3c7; border-color:#f59e0b; color:#92400e; }
  .st-processing{ background-color:#cffafe; border-color:#06b6d4; color:#155e75; }
  .st-shipped{    background-color:#dbeafe; border-color:#3b82f6; color:#1e40af; }
  .st-delivered{  background-color:#dcfce7; border-color:#16a34a; color:#166534; }
  .st-cancelled{  background-color:#e2e8f0; border-color:#94a3b8; color:#475569; }
</style>

<?php if(!empty($_SESSION['flash'])): $f=$_SESSION['flash']; unset($_SESSION['flash']); ?>
  <div class="alert alert-<?php echo $f['ok']?'success':'danger'; ?> alert-dismissible fade show" role="alert">
    <?php echo h($f['message']); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
  </div>
<?php endif; ?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div>
    <h5 class="m-0">অর্ডার ব্যবস্থাপনা</h5>
    <div class="small text-muted" id="ordRangeHint"><?php
      $rangeGiven = $valid_date($_GET['from'] ?? null) !== null || $valid_date($_GET['to'] ?? null) !== null;
      echo $rangeGiven
        ? h(date('d M Y', strtotime($from)) . ' — ' . date('d M Y', strtotime($to)) . ' (' . (int)$total_rows . 'টি)')
        : 'শেষ ৩০ দিনের অর্ডার দেখানো হচ্ছে — নির্দিষ্ট সময় চাইলে তারিখ বদলান';
    ?></div>
  </div>
  <a class="btn btn-outline-secondary btn-sm flex-shrink-0" href="orders.php?from=<?php echo h(today()); ?>&to=<?php echo h(today()); ?>&status=all">
    Today's Orders
  </a>
</div>

<form class="row g-2 mb-3" method="get">
  <div class="col-12 col-md-3">
    <input class="form-control" name="q" placeholder="Order # / Customer / Mobile" value="<?php echo h($q); ?>">
  </div>
  <div class="col-6 col-md-2">
    <input type="date" class="form-control" name="from" value="<?php echo h($from); ?>">
  </div>
  <div class="col-6 col-md-2">
    <input type="date" class="form-control" name="to" value="<?php echo h($to); ?>">
  </div>
  <div class="col-6 col-md-2">
    <select class="form-select" name="status">
      <option value="all" <?php echo $fstat==='all'?'selected':''; ?>>সব স্ট্যাটাস</option>
      <?php foreach($STATUSES as $s): ?>
        <option value="<?php echo h($s); ?>" <?php echo $fstat===$s?'selected':''; ?>>
          <?php echo ucfirst($s); ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="col-6 col-md-3 d-grid">
    <button class="btn btn-outline-secondary">Filter</button>
  </div>
</form>

<div class="card"><div class="card-body p-0">
  <div class="table-responsive">
    <table class="table table-striped align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>#</th>
          <th>Customer</th>
          <th>Mobile</th>
          <th class="text-center">Items</th>
          <th class="text-end">Total</th>
          <th style="min-width:150px">Status</th>
          <th>Date</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
      <?php $returnQS = h($_SERVER['QUERY_STRING'] ?? ''); ?>
      <?php foreach($rows as $o): ?>
        <tr>
          <td data-label="Order">#<?php echo h($o['order_code']); ?><?php if (array_key_exists('admin_seen_at', $o) && $o['admin_seen_at'] === null): ?> <span class="badge bg-danger ms-1 na-new-badge">New</span><?php endif; ?></td>
          <td data-label="Customer" class="fw-semibold"><?php echo h($o['customer_name']); ?></td>
          <td data-label="Mobile"><?php echo h($o['mobile']); ?></td>
          <td data-label="Items" class="text-center"><?php echo h((int)($o['item_count'] ?? 0)); ?></td>
          <td data-label="Total" class="text-end"><?php echo money_bd($o['total']); ?></td>

          <td data-label="Status">
            <!-- একটাই নিয়ন্ত্রণ: রঙিন স্ট্যাটাস-সিলেক্ট; বদলালে নিজে সেভ হয় -->
            <form method="post" class="status-form m-0">
              <?php echo csrf_field(); ?>
              <input type="hidden" name="order_id" value="<?php echo (int)$o['id']; ?>">
              <input type="hidden" name="return"   value="<?php echo $returnQS; ?>">
              <input type="hidden" name="update_status" value="1">
              <select name="status"
                      class="form-select form-select-sm st-select st-<?php echo h($o['status']); ?>"
                      aria-label="অর্ডার স্ট্যাটাস"
                      onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit();">
                <?php foreach($STATUSES as $st): ?>
                  <option value="<?php echo h($st); ?>" <?php echo $o['status']===$st?'selected':''; ?>>
                    <?php echo h($STATUS_LABELS[$st] ?? $st); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </form>
            <?php if ((float)($o['returned_amount'] ?? 0) > 0): ?><span class="badge bg-danger mt-1 ret-badge"><?php echo (float)$o['returned_amount'] >= (float)$o['subtotal'] - (float)$o['discount'] - 0.01 ? 'Returned' : 'Partly returned'; ?></span><?php endif; ?>
          </td>

          <td data-label="Date"><?php echo dateBD(h($o['created_at'])); ?></td>
          <td data-label="Action" class="text-end td-actions">
			<a class="btn btn-sm btn-outline-warning"
			   href="order_edit.php?id=<?php echo (int)$o['id']; ?>&return=<?php echo urlencode($_SERVER['QUERY_STRING'] ?? ''); ?>">
			  Edit
			</a>
            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="order_print.php?id=<?php echo (int)$o['id']; ?>">Print</a>
            <a class="btn btn-sm btn-outline-primary" href="order_view.php?id=<?php echo (int)$o['id']; ?>">View</a>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if(!$rows): ?>
        <tr><td colspan="7" class="text-center text-muted">কোন অর্ডার পাওয়া যায়নি</td></tr>
        <tr><td colspan="8" class="text-center text-muted">কোন অর্ডার পাওয়া যায়নি</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($total_pages > 1): ?>
    <div class="card-footer">
      <?php render_pagination($page, $total_pages, $current_url_params); ?>
    </div>
  <?php endif; ?>
</div></div>

<script>
// সেফ: কিছু ব্রাউজারে requestSubmit না থাকলে submit ব্যবহার
document.querySelectorAll('form select[name="status"]').forEach(function(sel){
  sel.addEventListener('change', function(){
    var f = sel.form;
    if (!f) return;
    // hidden input ensure (older Safari ইত্যাদি)
    if (!f.querySelector('input[name="update_status"]')) {
      var h = document.createElement('input');
      h.type='hidden'; h.name='update_status'; h.value='1';
      f.appendChild(h);
    }
    if (f.requestSubmit) f.requestSubmit();
    else f.submit();
  });
});
</script>

<?php require __DIR__ . '/footer.php'; ?>

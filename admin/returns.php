<?php
// admin/returns.php — গ্রাহক ফেরত/রিফান্ডের তালিকা (ফেরতের তারিখ ধরে)
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/finance.php';
require_once __DIR__.'/../includes/return_requests.php';
require_once __DIR__.'/auth.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
gate('manage_orders');

$pdo = get_pdo();
if (!function_exists('h')) { function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_verify()) { http_response_code(403); exit('CSRF'); }
  $ok = rq_ready($pdo) && rq_set_days($pdo, $_POST['days'] ?? null);
  $_SESSION['flash'] = ['ok' => $ok, 'msg' => $ok ? 'সংরক্ষণ হয়েছে।' : '0 থেকে 365-এর মধ্যে একটি সংখ্যা দিন।'];
  header('Location: returns.php'); exit;
}

$findMsg = '';
$findRaw = is_string($_GET['find'] ?? null) ? trim($_GET['find']) : '';
if ($findRaw !== '') {
  $fo = null;
  try {
    $st = $pdo->prepare("SELECT id, order_code, status FROM orders WHERE order_code = ? LIMIT 1");
    $st->execute([$findRaw]);
    $fo = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$fo && preg_match('/(\d{1,9})$/', $findRaw, $fm)) {
      $st = $pdo->prepare("SELECT id, order_code, status FROM orders WHERE id = ? LIMIT 1");
      $st->execute([(int)$fm[1]]);
      $fo = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
  } catch (Throwable $e) {}
  if (!$fo) $findMsg = 'এই নম্বরে কোনো অর্ডার পাওয়া যায়নি।';
  elseif (strtolower((string)$fo['status']) !== 'delivered') $findMsg = 'অর্ডার ' . $fo['order_code'] . ' এখন ' . ucfirst((string)$fo['status']) . ' অবস্থায় আছে। ফেরত নেওয়ার আগে স্ট্যাটাস Delivered করতে হবে।';
  else { header('Location: order_view.php?id=' . (int)$fo['id'] . '#retCard'); exit; }
}

$range = rp_parse_range($_GET);
$rep = cr_ready($pdo) ? cr_report($pdo, $range) : ['rows' => [], 'items_total' => 0.0, 'refund_total' => 0.0, 'count' => 0];
$years = range((int)date('Y'), (int)date('Y') - 5);
if (!in_array($range['year'], $years, true)) array_unshift($years, $range['year']);
$monthNames = [1=>'জানুয়ারি',2=>'ফেব্রুয়ারি',3=>'মার্চ',4=>'এপ্রিল',5=>'মে',6=>'জুন',7=>'জুলাই',8=>'আগস্ট',9=>'সেপ্টেম্বর',10=>'অক্টোবর',11=>'নভেম্বর',12=>'ডিসেম্বর'];

require_once __DIR__.'/header.php';
?>
<style>
  .kpi-card{border:1px solid #e5e7eb;border-radius:14px}
  .kpi-value{font-weight:800;font-size:1.25rem}
  @media (max-width: 576px){
    .table-responsive{border:0}
    table.rt{display:block}
    table.rt thead{display:none}
    table.rt tbody{display:block}
    table.rt tr{display:block;background:#fff;border:1px solid #e9ecef;border-radius:12px;padding:10px;margin-bottom:10px;box-shadow:0 6px 16px rgba(2,8,23,.04)}
    table.rt td{display:flex;justify-content:space-between;gap:12px;padding:6px 0 !important;border:0 !important}
    table.rt td::before{content:attr(data-label);font-weight:600;color:#64748b;min-width:90px;text-align:left}
    table.rt td > div{text-align:right}
  }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
  <div><h5 class="m-0">Customer Returns</h5><div class="text-muted small" id="crLabel"><?php echo h($range['label']); ?></div></div>
  <a class="btn btn-outline-secondary btn-sm" href="orders.php">All Orders</a>
</div>
<?php if ($range['error']): ?><div class="alert alert-warning py-2"><?php echo h($range['error']); ?></div><?php endif; ?>

<?php if (!empty($_SESSION['flash']['msg'])): $fl = $_SESSION['flash']; unset($_SESSION['flash']); ?>
  <div class="alert <?php echo !empty($fl['ok']) ? 'alert-success' : 'alert-danger'; ?> py-2" id="crFlash"><?php echo h($fl['msg']); ?></div>
<?php endif; ?>

<?php if (rq_ready($pdo)): $rqOpen = rq_open_list($pdo); ?>
<div class="card mb-3" id="rqCard"><div class="card-body">
  <div class="fw-semibold mb-2">গ্রাহকের ফেরত-আবেদন</div>
  <?php if ($rqOpen): ?>
  <div class="table-responsive mb-3">
    <table class="table table-sm align-middle mb-0 rt" id="rqTable">
      <thead class="table-light"><tr><th>Date</th><th>Order</th><th>Customer</th><th>Items</th><th>Reason</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($rqOpen as $q): ?>
        <tr>
          <td data-label="Date"><?php echo h(substr($q['created_at'], 0, 10)); ?></td>
          <td data-label="Order"><a href="order_view.php?id=<?php echo (int)$q['order_id']; ?>#retCard"><?php echo h($q['order_code']); ?></a></td>
          <td data-label="Customer"><div><?php echo h($q['customer_name']); ?><div class="small text-muted"><?php echo h($q['mobile']); ?></div></div></td>
          <td data-label="Items" class="small"><div><?php echo h($q['items_text']); ?></div></td>
          <td data-label="Reason"><div><div class="fw-semibold"><?php echo h($q['reason']); ?></div><?php if (!empty($q['details'])): ?><div class="small text-muted text-break"><?php echo h($q['details']); ?></div><?php endif; ?></div></td>
          <td data-label="Status"><span class="badge <?php echo $q['status'] === 'pending' ? 'bg-warning text-dark' : 'bg-primary'; ?>"><?php echo h(ucfirst($q['status'])); ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?><div class="text-muted small mb-3" id="rqEmpty">কোনো অপেক্ষমাণ আবেদন নেই।</div><?php endif; ?>
  <form method="post" class="d-flex flex-wrap align-items-center gap-2" id="rqDaysForm">
    <?php echo csrf_field(); ?>
    <label class="small" for="rqDays">ডেলিভারির কত দিন পর্যন্ত আবেদন করা যাবে (0 = বন্ধ)</label>
    <input class="form-control form-control-sm" style="width:90px" type="number" min="0" max="365" name="days" id="rqDays" value="<?php echo rq_days($pdo); ?>" required>
    <button class="btn btn-outline-primary btn-sm" type="submit">Save</button>
  </form>
</div></div>
<?php endif; ?>

<form method="get" class="card card-body mb-3" id="crFind">
  <div class="fw-semibold mb-2">নতুন ফেরত যোগ করুন</div>
  <div class="row g-2 align-items-end">
    <div class="col-12 col-md-6"><label class="form-label small mb-1" for="crFindInput">অর্ডার নম্বর (যেমন ORD0000002 বা 2)</label>
      <input class="form-control" id="crFindInput" name="find" value="<?php echo h($findRaw); ?>" maxlength="30" autocomplete="off" required></div>
    <div class="col-6 col-md-3 d-grid"><button class="btn btn-primary" type="submit" id="crFindBtn"><i class="fa-solid fa-plus"></i> Add Return</button></div>
  </div>
  <div class="small text-muted mt-2">অর্ডারটি Delivered হলে তার ফেরত-ফর্ম খুলবে। অর্ডার-তালিকা থেকেও অর্ডার খুলে নিচে "Customer Returns" অংশে ফেরত নেওয়া যায়।</div>
  <?php if ($findMsg !== ''): ?><div class="alert alert-warning py-2 mt-2 mb-0" id="crFindMsg"><?php echo h($findMsg); ?></div><?php endif; ?>
</form>

<form method="get" class="card card-body mb-3" id="crForm">
  <div class="row g-2 align-items-end">
    <div class="col-6 col-md-2"><label class="form-label small mb-1">সময়</label>
      <select name="type" id="crType" class="form-select">
        <option value="today" <?php echo $range['type']==='today'?'selected':''; ?>>আজ</option>
        <option value="monthly" <?php echo $range['type']==='monthly'?'selected':''; ?>>মাসিক</option>
        <option value="yearly" <?php echo $range['type']==='yearly'?'selected':''; ?>>বার্ষিক</option>
        <option value="custom" <?php echo $range['type']==='custom'?'selected':''; ?>>কাস্টম</option>
      </select></div>
    <div class="col-6 col-md-2 cr-f cr-monthly cr-yearly"><label class="form-label small mb-1">সাল</label><select name="year" class="form-select"><?php foreach ($years as $y): ?><option value="<?php echo $y; ?>" <?php echo $range['year']===$y?'selected':''; ?>><?php echo $y; ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2 cr-f cr-monthly"><label class="form-label small mb-1">মাস</label><select name="month" class="form-select"><?php foreach ($monthNames as $n => $nm): ?><option value="<?php echo $n; ?>" <?php echo $range['month']===$n?'selected':''; ?>><?php echo h($nm); ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2 cr-f cr-custom"><label class="form-label small mb-1">শুরু</label><input type="date" name="from" class="form-control" value="<?php echo h($range['from']); ?>"></div>
    <div class="col-6 col-md-2 cr-f cr-custom"><label class="form-label small mb-1">শেষ</label><input type="date" name="to" class="form-control" value="<?php echo h($range['to']); ?>"></div>
    <div class="col-6 col-md-1 d-grid"><button class="btn btn-primary">View</button></div>
  </div>
</form>

<div class="row g-3 mb-3" id="crKpis">
  <div class="col-12 col-sm-4"><div class="card kpi-card"><div class="card-body py-3"><div class="text-muted small">ফেরতের সংখ্যা</div><div class="kpi-value" id="kCount"><?php echo (int)$rep['count']; ?></div></div></div></div>
  <div class="col-6 col-sm-4"><div class="card kpi-card"><div class="card-body py-3"><div class="text-muted small">ফেরত-পণ্যের মূল্য</div><div class="kpi-value" id="kValue"><?php echo money_bd($rep['items_total']); ?></div></div></div></div>
  <div class="col-6 col-sm-4"><div class="card kpi-card"><div class="card-body py-3"><div class="text-muted small">রিফান্ড দেওয়া</div><div class="kpi-value" id="kRefund"><?php echo money_bd($rep['refund_total']); ?></div></div></div></div>
</div>

<div class="card"><div class="card-body p-0">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 rt" id="crTable">
      <thead class="table-light"><tr><th>Date</th><th>Order</th><th>Customer</th><th>Items</th><th class="text-end">Value</th><th class="text-end">Refund</th><th>Method</th><th>Reason</th><th>By</th></tr></thead>
      <tbody>
      <?php foreach ($rep['rows'] as $r): ?>
        <tr>
          <td data-label="Date"><?php echo h($r['return_date']); ?></td>
          <td data-label="Order"><a href="order_view.php?id=<?php echo (int)$r['order_id']; ?>#retCard"><?php echo h($r['order_code'] ?: ('#' . $r['order_id'])); ?></a></td>
          <td data-label="Customer"><div><?php echo h($r['customer_name'] ?? '—'); ?></div><div class="small text-muted"><?php echo h($r['mobile'] ?? ''); ?></div></td>
          <td data-label="Items" class="small"><div><?php echo h($r['items_text']); ?></div></td>
          <td data-label="Value" class="text-end fw-semibold"><?php echo money_bd($r['items_total']); ?></td>
          <td data-label="Refund" class="text-end"><?php echo money_bd($r['refund_amount']); ?></td>
          <td data-label="Method"><?php echo h(cr_methods()[$r['refund_method']] ?? ($r['refund_method'] ?: '—')); ?></td>
          <td data-label="Reason" class="small text-muted"><div><?php echo h($r['reason'] ?: '—'); ?></div></td>
          <td data-label="By" class="small text-muted"><?php echo h($r['by_user'] ?: '—'); ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$rep['rows']): ?>
        <tr><td colspan="9" class="text-center text-muted py-4" id="crEmpty">এই সময়ে কোনো ফেরত নেই।</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div></div>

<script>
(function(){
  var t = document.getElementById('crType');
  function sync(){ document.querySelectorAll('.cr-f').forEach(function(e){ e.style.display = e.classList.contains('cr-' + t.value) ? '' : 'none'; }); }
  t.addEventListener('change', sync); sync();
})();
</script>

<?php require __DIR__.'/footer.php'; ?>

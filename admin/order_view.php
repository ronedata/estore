<?php
// admin/order_view.php
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/order_alerts.php';
require_once __DIR__.'/auth_functions.php';
if (!empty($_SESSION['admin_id']) && can('manage_orders')) na_mark_seen(get_pdo(), safe_int($_GET['id'] ?? null, 0));
require_once __DIR__.'/auth.php';
gate('manage_orders');
require_once __DIR__.'/header.php';
require_once __DIR__.'/../includes/delivery.php';
require_once __DIR__.'/../includes/steadfast.php';
require_once __DIR__.'/../includes/ledger.php';
require_once __DIR__.'/../includes/returns.php';
require_once __DIR__.'/../includes/return_requests.php';
$pdo = get_pdo();

/* ---------- Helpers (fallback) ---------- */
if (!function_exists('h')) {
  function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('money_bd')) {
  function money_bd($n){ $n=(float)$n; $n=round($n); return '৳'.number_format($n,0,'',','); }
}
function dateBD($ts){
  /* ইংরেজি অঙ্ক — সাইটের বাকি অংশের সাথে মিল; বাংলা অঙ্ক ছোট আকারে ১/৬, ৪/৮ গুলিয়ে যায় */
  return date('d M, Y, g:i A', is_numeric($ts)? (int)$ts : strtotime((string)$ts));
}
function status_badge_class($s){
  switch ($s) {
    case 'pending':    return 'bg-warning text-dark';
    case 'processing': return 'bg-info text-dark';
    case 'shipped':    return 'bg-primary';
    case 'delivered':  return 'bg-success';
    case 'cancelled':  return 'bg-secondary';
  }
  return 'bg-light text-dark';
}

/* ---------- Load order ---------- */
$id = safe_int($_GET['id'] ?? null, 0);
$stm = $pdo->prepare("SELECT * FROM orders WHERE id=?");
$stm->execute([$id]);
$o = $stm->fetch(PDO::FETCH_ASSOC);

if (!$o) {
  echo '<div class="alert alert-warning">অর্ডার পাওয়া যায়নি</div>';
  require __DIR__.'/footer.php'; exit;
}

/* ---------- পেমেন্ট আদায় ও স্ট্যাটাস-ইতিহাস (লেজার) ---------- */
$ovPaid = 0.0; $ovPayStatus = 'unpaid'; $ovDue = 0.0; $ovPayments = []; $ovHistory = [];
$ovMoney = ['total' => (float)$o['total'], 'returned' => 0.0, 'refunded' => 0.0, 'paid' => 0.0, 'net_total' => (float)$o['total'], 'net_paid' => 0.0, 'due' => (float)$o['total']];
$crOn = false; $crList = []; $crItems = [];
try {
  $ovMoney = lg_order_money($pdo, (int)$o['id']) ?: $ovMoney;
  $ovPaid  = $ovMoney['net_paid'];
  $ovDue   = $ovMoney['due'];
  if ($ovMoney['returned'] > 0 && $ovMoney['net_total'] <= 0.005) $ovPayStatus = 'refunded';
  else $ovPayStatus = $ovPaid <= 0 ? 'unpaid' : ($ovPaid + 0.005 < $ovMoney['net_total'] ? 'partial' : 'paid');
  $crOn = cr_ready($pdo);
  if ($crOn) { $crList = cr_list_for_order($pdo, (int)$o['id']); $crItems = cr_items($pdo, (int)$o['id']); }
  $ovPayments = lg_pay_list($pdo, (int)$o['id']);
  $ovHistory  = lg_status_list($pdo, (int)$o['id']);
} catch (Throwable $e) {}

/* ---------- Load items ---------- */
$it = $pdo->prepare("
  SELECT oi.*, COALESCE(p.name, CONCAT('#', oi.product_id)) AS pname
  FROM order_items oi
  LEFT JOIN products p ON p.id = oi.product_id
  WHERE oi.order_id=?
  ORDER BY oi.id
");
$it->execute([$id]);
$items = $it->fetchAll(PDO::FETCH_ASSOC);

/* ---------- Totals (fallback if missing) ---------- */
require_once __DIR__.'/../includes/finance.php';
$calcSub = 0;
foreach ($items as $r) { $calcSub += ((float)$r['price']) * ((int)$r['qty']); }
$subtotal = isset($o['subtotal']) && $o['subtotal']!==null ? (float)$o['subtotal'] : $calcSub;
$shipping = isset($o['shipping_fee']) ? (float)$o['shipping_fee'] : 0;
$discount = (float)($o['discount'] ?? 0);
$total    = isset($o['total']) ? (float)$o['total'] : ($subtotal + $shipping);

/* ---------- Date nice format ---------- */
$created = $o['created_at'] ?? '';
if ($created) { $ts = strtotime($created); if ($ts) $created = date('Y-m-d H:i', $ts); }
?>
<style>
  /* ===== Mobile-friendly table ===== */
  @media (max-width: 576px){
    .table-responsive{border:0}
    table.table{display:block}
    table.table thead{display:none}
    table.table tbody{display:block}
    table.table tr{
      display:block; background:#fff; border:1px solid #e9ecef; border-radius:12px;
      padding:10px; margin-bottom:10px; box-shadow:0 6px 16px rgba(2,8,23,.04);
    }
    table.table td{
      display:flex; justify-content:space-between; gap:12px;
      padding:6px 0 !important; border:0 !important;
    }
    table.table td::before{
      content:attr(data-label);
      font-weight:600; color:#64748b; min-width:120px; text-align:left;
    }
  }
  .mini dt{color:#64748b}
  .mini dd{margin-bottom:.5rem}
</style>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h5 class="m-0">অর্ডার #<?php echo h($o['order_code'] ?? $o['id']); ?></h5>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary btn-sm" href="orders.php">All Orders</a>
    <a class="btn btn-primary btn-sm" target="_blank" href="order_print.php?id=<?php echo (int)$o['id']; ?>">Print</a>
  </div>
</div>

<?php if (!empty($_SESSION['flash']) && isset($_SESSION['flash']['msg'])): $fl = $_SESSION['flash']; unset($_SESSION['flash']); ?>
  <div class="alert <?php echo !empty($fl['ok']) ? 'alert-success' : 'alert-danger'; ?> py-2" id="ovFlash"><?php echo h($fl['msg']); ?></div>
<?php endif; ?>

<div class="row g-3">
  <!-- Customer -->
  <div class="col-12 col-lg-6">
    <div class="card h-100">
      <div class="card-body">
        <h6 class="fw-bold mb-2">কাস্টমার তথ্য</h6>
        <dl class="row mini mb-0">
          <dt class="col-4 col-sm-3">নাম</dt><dd class="col-8 col-sm-9"><?php echo h($o['customer_name']); ?></dd>
          <dt class="col-4 col-sm-3">মোবাইল</dt><dd class="col-8 col-sm-9"><?php echo h($o['mobile']); ?></dd>
          <dt class="col-4 col-sm-3">ঠিকানা</dt><dd class="col-8 col-sm-9"><?php echo nl2br(h($o['address'])); ?></dd>
          <?php if(!empty($o['note'])): ?>
            <dt class="col-4 col-sm-3">নোট</dt><dd class="col-8 col-sm-9 text-muted"><?php echo nl2br(h($o['note'])); ?></dd>
          <?php endif; ?>
        </dl>
      </div>
    </div>
  </div>

  <!-- Order summary -->
  <div class="col-12 col-lg-6">
    <div class="card h-100">
      <div class="card-body">
        <h6 class="fw-bold mb-2">অর্ডার সারসংক্ষেপ</h6>
        <dl class="row mini mb-0">
          <dt class="col-5 col-sm-4">স্ট্যাটাস</dt>
          <dd class="col-7 col-sm-8">
            <span class="badge <?php echo status_badge_class($o['status'] ?? ''); ?>">
              <?php echo ucfirst(h($o['status'] ?? '')); ?>
            </span>
            <?php $ovRetState = $crOn ? cr_return_state($pdo, (int)$o['id']) : null; if ($ovRetState): ?><span class="badge bg-danger ms-1" id="ovReturnState"><?php echo $ovRetState === 'full' ? 'Returned' : 'Partly returned'; ?></span><?php endif; ?>
          </dd>

          <dt class="col-5 col-sm-4">শিপিং এরিয়া</dt>
          <dd class="col-7 col-sm-8"><?php echo h(dl_order_area_label($o)); ?></dd>

          <dt class="col-5 col-sm-4">ডেলিভারি চার্জ</dt>
          <dd class="col-7 col-sm-8"><?php echo money_bd($shipping); ?></dd>
<?php if ($discount > 0): ?>
          <dt class="col-5 col-sm-4">ডিসকাউন্ট</dt>
          <dd class="col-7 col-sm-8 text-success"><?php echo '&minus;'.money_bd($discount); ?>
            <?php if (!empty($o['discount_note'])): ?><div class="small text-muted"><?php echo h($o['discount_note']); ?></div><?php endif; ?>
            <?php if (!empty($o['discount_by'])): ?><div class="small text-muted">দিয়েছেন: <?php echo h($o['discount_by']); ?></div><?php endif; ?></dd>
<?php endif; ?>

          <dt class="col-5 col-sm-4">সাবটোটাল</dt>
          <dd class="col-7 col-sm-8"><?php echo money_bd($subtotal); ?></dd>

          <dt class="col-5 col-sm-4">মোট</dt>
          <dd class="col-7 col-sm-8 fw-bold"><?php echo money_bd($total); ?></dd>

<?php if ($ovMoney['returned'] > 0): ?>
          <dt class="col-5 col-sm-4">ফেরত</dt>
          <dd class="col-7 col-sm-8 text-danger" id="ovReturned"><?php echo '&minus;'.money_bd($ovMoney['returned']); ?> <span class="small text-muted">(নিট মোট <?php echo money_bd($ovMoney['net_total']); ?>)</span></dd>
          <dt class="col-5 col-sm-4">রিফান্ড দেওয়া</dt>
          <dd class="col-7 col-sm-8" id="ovRefunded"><?php echo money_bd($ovMoney['refunded']); ?>
            <?php $ovPendingRefund = max(0.0, round($ovMoney['net_paid'] - $ovMoney['net_total'], 2)); if ($ovPendingRefund > 0): ?><span class="badge bg-warning text-dark ms-1" id="ovPendingRefund">রিফান্ড বাকি <?php echo money_bd($ovPendingRefund); ?></span><?php endif; ?></dd>
<?php endif; ?>
          <dt class="col-5 col-sm-4">আদায়</dt>
          <dd class="col-7 col-sm-8">
            <span class="badge <?php echo in_array($ovPayStatus, ['paid', 'refunded'], true) ? 'bg-success' : ($ovPayStatus === 'partial' ? 'bg-warning text-dark' : 'bg-secondary'); ?>" id="ovPayState"><?php echo h(lg_pay_status_label($ovPayStatus)); ?></span>
            <span id="ovPaid" class="ms-1"><?php echo money_bd($ovPaid); ?></span>
          </dd>

          <dt class="col-5 col-sm-4">বাকি</dt>
          <dd class="col-7 col-sm-8 fw-bold <?php echo $ovDue > 0 ? 'text-danger' : 'text-success'; ?>" id="ovDue"><?php echo money_bd($ovDue); ?></dd>
<?php if (function_exists('can') && can('view_reports')): $ofit = fi_order_profits($pdo, [['id' => (int)$o['id'], 'total' => $total]])[(int)$o['id']] ?? null; ?>
          <dt class="col-5 col-sm-4">লাভ</dt>
          <dd class="col-7 col-sm-8" id="ovProfit"><?php if ($ofit && $ofit['profit'] !== null): ?><span class="fw-bold <?php echo $ofit['profit'] < 0 ? 'text-danger' : 'text-success'; ?>"><?php echo ($ofit['profit'] < 0 ? '&minus;' : '') . money_bd(abs($ofit['profit'])); ?></span> <span class="small text-muted">(মোট − ক্রয়মূল্য <?php echo money_bd($ofit['cost']); ?>)</span><?php else: ?><span class="text-muted">অজানা</span> <span class="small text-muted">(<?php echo (int)($ofit['unknown'] ?? 0); ?>টি আইটেমের ক্রয়মূল্য নেই)</span><?php endif; ?></dd>
<?php endif; ?>

          <dt class="col-5 col-sm-4">পেমেন্ট</dt>
          <dd class="col-7 col-sm-8"><?php echo h(payment_method_label($o['payment_method'] ?? '')); ?></dd>
          <dt class="col-5 col-sm-4">তারিখ</dt>
          <dd class="col-7 col-sm-8"><?php echo dateBD(h($created)); ?></dd>
        </dl>
      </div>
    </div>
  </div>
</div>

<?php
$cSent = sf_order_sent($o);
$cReady = function_exists('can') && can('manage_courier') && sf_ready($pdo);
if ($cSent || $cReady):
  $cTrack = sf_tracking_url($o['courier_tracking_code'] ?? '');
?>
<div class="card mt-3" id="courierCard"><div class="card-body">
  <h6 class="fw-bold mb-2">কুরিয়ার (Steadfast)</h6>
  <?php if ($cSent): ?>
  <dl class="row mini mb-2">
    <dt class="col-5 col-sm-3">স্ট্যাটাস</dt><dd class="col-7 col-sm-9"><span class="badge <?php echo h(sf_status_class($o['courier_status'] ?? '')); ?>" id="courierStatus"><?php echo h(sf_status_label($o['courier_status'] ?? '')); ?></span></dd>
    <dt class="col-5 col-sm-3">কনসাইনমেন্ট</dt><dd class="col-7 col-sm-9" id="courierCid"><?php echo h($o['courier_consignment_id']); ?></dd>
    <dt class="col-5 col-sm-3">ট্র্যাকিং কোড</dt><dd class="col-7 col-sm-9" id="courierTrack"><?php if ($cTrack !== ''): ?><a href="<?php echo h($cTrack); ?>" target="_blank" rel="noopener"><?php echo h($o['courier_tracking_code']); ?></a><?php else: ?>—<?php endif; ?></dd>
    <dt class="col-5 col-sm-3">পাঠানো</dt><dd class="col-7 col-sm-9"><?php echo h($o['courier_sent_at'] ?? '—'); ?></dd>
    <dt class="col-5 col-sm-3">শেষ সিঙ্ক</dt><dd class="col-7 col-sm-9"><?php echo h($o['courier_synced_at'] ?? '—'); ?></dd>
  </dl>
  <?php if ($cReady): ?>
  <form method="post" action="courier_action.php" class="d-inline"><?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo (int)$o['id']; ?>"><input type="hidden" name="action" value="sync">
    <button class="btn btn-outline-primary btn-sm" id="courierSync" type="submit"><i class="fa-solid fa-rotate"></i> Sync Status</button></form>
  <?php endif; ?>
  <?php else: ?>
  <p class="text-muted small mb-2">এই অর্ডার এখনো কুরিয়ারে পাঠানো হয়নি।<?php echo (strtoupper(trim((string)($o['payment_method'] ?? ''))) === 'COD') ? ' কুরিয়ার আদায় করবে: ' . money_bd($total) : ' অনলাইন পেমেন্ট — আদায় ৳0'; ?></p>
  <form method="post" action="courier_action.php"><?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo (int)$o['id']; ?>"><input type="hidden" name="action" value="send">
    <button class="btn btn-success btn-sm" id="courierSend" type="submit" onclick="return confirm('অর্ডারটি এখন কুরিয়ারে পাঠানো হবে। নিশ্চিত?')"><i class="fa-solid fa-truck-fast"></i> Send to Courier</button></form>
  <?php endif; ?>
</div></div>
<?php endif; ?>

<!-- Items -->
<div class="card mt-3">
  <div class="card-body">
    <h6 class="fw-bold mb-2">পণ্য তালিকা</h6>
    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th>Product</th>
            <th class="text-center">Qty</th>
            <th class="text-end">Price</th>
            <th class="text-end">Line Total</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach($items as $r): 
            $qty   = (int)$r['qty'];
            $price = (float)$r['price'];
            $line  = $price * $qty;
          ?>
          <tr>
            <td data-label="Product"><?php echo h($r['pname']); ?></td>
            <td data-label="Qty" class="text-center"><?php echo $qty; ?></td>
            <td data-label="Price" class="text-end"><?php echo money_bd($price); ?></td>
            <td data-label="Line Total" class="text-end"><?php echo money_bd($line); ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if(!$items): ?>
            <tr><td colspan="4" class="text-center text-muted">কোনো আইটেম নেই</td></tr>
          <?php endif; ?>
        </tbody>
        <tfoot class="table-light">
          <tr>
            <th colspan="3" class="text-end">সাবটোটাল</th>
            <th class="text-end"><?php echo money_bd($subtotal); ?></th>
          </tr>
          <tr>
            <th colspan="3" class="text-end">ডেলিভারি</th>
            <th class="text-end"><?php echo money_bd($shipping); ?></th>
          </tr>
<?php if ($discount > 0): ?>
          <tr>
            <th colspan="3" class="text-end text-success">ডিসকাউন্ট</th>
            <th class="text-end text-success"><?php echo '&minus;'.money_bd($discount); ?></th>
          </tr>
<?php endif; ?>
          <tr>
            <th colspan="3" class="text-end">মোট</th>
            <th class="text-end"><?php echo money_bd($total); ?></th>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>
</div>

<!-- পেমেন্ট আদায় -->
<div class="card mt-3" id="payCard"><div class="card-body">
  <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
    <h6 class="fw-bold m-0">পেমেন্ট আদায়</h6>
    <span class="small text-muted">মোট <?php echo money_bd($ovMoney['net_total']); ?><?php echo $ovMoney['returned'] > 0 ? ' (ফেরতের পর)' : ''; ?> · আদায় <?php echo money_bd($ovPaid); ?> · বাকি <span class="fw-bold"><?php echo money_bd($ovDue); ?></span></span>
  </div>

  <?php if ($ovPayments): ?>
  <div class="table-responsive mb-3">
    <table class="table table-sm align-middle mb-0" id="payTable">
      <thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Note</th><th>Entry By</th><th class="text-end">Action</th></tr></thead>
      <tbody>
      <?php foreach ($ovPayments as $pm): ?>
        <tr>
          <td><?php echo h($pm['received_at']); ?></td>
          <td class="fw-semibold"><?php echo money_bd($pm['amount']); ?></td>
          <td><?php echo h($pm['method'] ?: '—'); ?></td>
          <td class="small text-muted"><?php echo h($pm['note'] ?: ''); ?></td>
          <td class="small text-muted"><?php echo h($pm['by_user'] ?: '—'); ?></td>
          <td class="text-end">
            <form method="post" action="order_payment.php" class="d-inline" onsubmit="return confirm('এই আদায়-সারিটি মুছবেন?');">
              <?php echo csrf_field(); ?>
              <input type="hidden" name="order_id" value="<?php echo (int)$o['id']; ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="payment_id" value="<?php echo (int)$pm['id']; ?>">
              <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div class="text-muted small mb-3" id="payNone">এখনো কোনো আদায় যোগ হয়নি।</div>
  <?php endif; ?>

  <?php if (strtolower((string)$o['status']) !== 'cancelled' && $ovDue > 0): ?>
  <form method="post" action="order_payment.php" class="row g-2 align-items-end" id="payForm">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="order_id" value="<?php echo (int)$o['id']; ?>">
    <input type="hidden" name="action" value="add">
    <div class="col-6 col-md-3">
      <label class="form-label mb-1 small">পরিমাণ</label>
      <input class="form-control form-control-sm" name="amount" inputmode="decimal" value="<?php echo h(number_format($ovDue, 2, '.', '')); ?>" required>
    </div>
    <div class="col-6 col-md-3">
      <label class="form-label mb-1 small">তারিখ</label>
      <input class="form-control form-control-sm" type="date" name="received_at" max="<?php echo h(today()); ?>" value="<?php echo h(today()); ?>" required>
    </div>
    <div class="col-6 col-md-2">
      <label class="form-label mb-1 small">মাধ্যম</label>
      <select class="form-select form-select-sm" name="method">
        <?php foreach (['cash' => 'নগদ', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket', 'bank' => 'ব্যাংক', 'cod' => 'COD'] as $kv => $lv): ?>
          <option value="<?php echo h($kv); ?>" <?php echo ($o['payment_method'] ?? '') === $kv ? 'selected' : ''; ?>><?php echo h($lv); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-6 col-md-2">
      <label class="form-label mb-1 small">নোট</label>
      <input class="form-control form-control-sm" name="note" maxlength="255">
    </div>
    <div class="col-12 col-md-2">
      <button class="btn btn-primary btn-sm w-100" type="submit">Add Payment</button>
    </div>
  </form>
  <?php endif; ?>
</div></div>

<?php if ($crOn): $crDelivered = strtolower((string)$o['status']) === 'delivered'; $crAny = array_sum(array_column($crItems, 'remaining')) > 0; $crMaxBase = max(0.0, round($ovMoney['net_paid'] - $ovMoney['net_total'], 2)); ?>
<!-- গ্রাহক ফেরত -->
<div class="card mt-3" id="retCard"><div class="card-body">
  <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
    <h6 class="fw-bold m-0">Customer Returns</h6>
    <span class="small text-muted">ফেরত <?php echo money_bd($ovMoney['returned']); ?> · রিফান্ড <?php echo money_bd($ovMoney['refunded']); ?></span>
  </div>

  <?php $rqAll = rq_ready($pdo) ? rq_list_for_order($pdo, (int)$o['id']) : []; $rqApproved = null; ?>
  <?php foreach ($rqAll as $q): if ($q['status'] === 'approved') $rqApproved = $q; $rqOpen = in_array($q['status'], ['pending','approved'], true); ?>
  <div class="border rounded p-2 mb-2 rq-admin<?php echo $rqOpen ? ' border-warning' : ''; ?>">
    <div class="small"><span class="badge <?php echo ['pending'=>'bg-warning text-dark','approved'=>'bg-primary','completed'=>'bg-success','rejected'=>'bg-danger'][$q['status']] ?? 'bg-secondary'; ?>"><?php echo h(ucfirst($q['status'])); ?></span> গ্রাহকের ফেরত-আবেদন · <?php echo h(date('d M Y', strtotime($q['created_at']))); ?></div>
    <?php foreach ($q['items'] as $qi): ?><div class="small"><?php echo h($qi['product_name']); ?> &times;<?php echo (int)$qi['qty']; ?></div><?php endforeach; ?>
    <div class="fw-bold mt-2 rq-title"><?php echo h($q['reason']); ?></div>
    <?php if (!empty($q['details'])): ?><div class="small text-muted text-break rq-desc"><?php echo nl2br(h($q['details'])); ?></div><?php endif; ?>
    <?php if (!empty($q['admin_note'])): ?><div class="mt-3 p-2 bg-light rounded border-start border-4 border-primary text-break rq-note"><div class="fw-semibold small">দোকানের বার্তা</div><?php echo nl2br(h($q['admin_note'])); ?></div><?php endif; ?>
    <?php if ($q['status'] !== 'cancelled'): ?>
    <details class="mt-2 rq-edit">
      <summary class="small text-primary" style="cursor:pointer"><i class="fa-solid fa-pen"></i> <?php echo !empty($q['admin_note']) ? 'Edit Message' : 'Add Message'; ?></summary>
      <form method="post" action="order_return.php" class="mt-2">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="order_id" value="<?php echo (int)$o['id']; ?>">
        <input type="hidden" name="request_id" value="<?php echo (int)$q['id']; ?>">
        <input type="hidden" name="action" value="note">
        <textarea class="form-control form-control-sm mb-2" name="admin_note" rows="2" maxlength="255" aria-label="দোকানের বার্তা" placeholder="গ্রাহক দেখবেন"><?php echo h($q['admin_note'] ?? ''); ?></textarea>
        <button class="btn btn-primary btn-sm" type="submit">Save Message</button>
      </form>
    </details>
    <?php endif; ?>
    <?php if ($rqOpen || $q['status'] === 'rejected'): ?>
    <form method="post" action="order_return.php" class="d-flex flex-wrap gap-2 mt-2">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="order_id" value="<?php echo (int)$o['id']; ?>">
      <input type="hidden" name="request_id" value="<?php echo (int)$q['id']; ?>">
      <input class="form-control form-control-sm" style="max-width:340px" name="admin_note" maxlength="255" onkeydown="if(event.key==='Enter')event.preventDefault()" placeholder="<?php echo $q['status'] === 'rejected' ? 'নতুন বার্তা (ঐচ্ছিক)' : 'গ্রাহক দেখবেন (বাতিল করলে বাধ্যতামূলক)'; ?>">
      <?php if ($q['status'] !== 'approved'): ?><button class="btn btn-success btn-sm" type="submit" name="action" value="approve" onclick="return confirm('আবেদনটি Approve করবেন?')">Approve</button><?php endif; ?>
      <?php if ($rqOpen): ?><button class="btn btn-outline-danger btn-sm" type="submit" name="action" value="reject" onclick="return confirm('আবেদনটি Reject করবেন?')">Reject</button><?php endif; ?>
    </form>
    <?php endif; ?>
  </div>
  <?php endforeach; $rqQty = $rqApproved ? array_column($rqApproved['items'], 'qty', 'order_item_id') : []; ?>

  <?php if ($crList): ?>
  <div class="table-responsive mb-3">
    <table class="table table-sm align-middle mb-0" id="retTable">
      <thead><tr><th>Date</th><th>Items</th><th class="text-end">Value</th><th class="text-end">Refund</th><th>By</th><th class="text-end">Action</th></tr></thead>
      <tbody>
      <?php foreach ($crList as $cr): ?>
        <tr>
          <td data-label="Date"><?php echo h($cr['return_date']); ?></td>
          <td data-label="Items" class="small">
            <?php foreach ($cr['items'] as $ci): ?>
              <div><?php echo h($ci['product_name']); ?> &times;<?php echo (int)$ci['qty']; ?>
                <?php if ((int)$ci['restock'] !== 1): ?><span class="badge bg-danger">damaged</span><?php else: ?><span class="badge bg-light text-dark border">back in stock</span><?php endif; ?></div>
            <?php endforeach; ?>
            <?php if (!empty($cr['reason'])): ?><div class="text-muted">কারণ: <?php echo h($cr['reason']); ?></div><?php endif; ?>
          </td>
          <td data-label="Value" class="text-end fw-semibold"><?php echo money_bd($cr['items_total']); ?></td>
          <td data-label="Refund" class="text-end"><?php echo money_bd($cr['refund_amount']); ?>
            <?php if (!empty($cr['refund_method'])): ?><div class="small text-muted"><?php echo h(cr_methods()[$cr['refund_method']] ?? $cr['refund_method']); ?></div><?php endif; ?>
            <?php if (!empty($cr['refund_note'])): ?><div class="small text-muted"><?php echo h($cr['refund_note']); ?></div><?php endif; ?></td>
          <td data-label="By" class="small text-muted"><?php echo h($cr['by_user'] ?: '—'); ?></td>
          <td data-label="Action" class="text-end">
            <form method="post" action="order_return.php" class="d-inline" onsubmit="return confirm('ফেরতটি বাতিল করবেন? স্টকে ফেরানো পণ্য আবার স্টক থেকে কমবে।');">
              <?php echo csrf_field(); ?>
              <input type="hidden" name="order_id" value="<?php echo (int)$o['id']; ?>">
              <input type="hidden" name="return_id" value="<?php echo (int)$cr['id']; ?>">
              <input type="hidden" name="action" value="delete">
              <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($crMaxBase > 0): $lastCr = end($crList); ?>
  <form method="post" action="order_return.php" class="row g-2 align-items-end mb-3 p-2 border rounded bg-light" id="refundForm">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="order_id" value="<?php echo (int)$o['id']; ?>">
    <input type="hidden" name="return_id" value="<?php echo (int)$lastCr['id']; ?>">
    <input type="hidden" name="action" value="refund">
    <div class="col-12"><span class="badge bg-warning text-dark">রিফান্ড বাকি <?php echo money_bd($crMaxBase); ?></span> <span class="small text-muted">— সর্বশেষ ফেরতে যোগ হবে</span></div>
    <div class="col-6 col-md-3"><label class="form-label mb-1 small">পরিমাণ</label>
      <input class="form-control form-control-sm" name="amount" inputmode="decimal" value="<?php echo h(number_format($crMaxBase, 2, '.', '')); ?>" required></div>
    <div class="col-6 col-md-3"><label class="form-label mb-1 small">মাধ্যম</label>
      <select class="form-select form-select-sm" name="method"><?php foreach (cr_methods() as $mk => $ml): ?><option value="<?php echo h($mk); ?>"><?php echo h($ml); ?></option><?php endforeach; ?></select></div>
    <div class="col-12 col-md-4"><label class="form-label mb-1 small">নোট</label><input class="form-control form-control-sm" name="note" maxlength="255"></div>
    <div class="col-12 col-md-2"><button class="btn btn-success btn-sm w-100" type="submit">Add Refund</button></div>
  </form>
  <?php endif; ?>
  <?php else: ?>
    <div class="text-muted small mb-3" id="retNone">এই অর্ডারে এখনো কোনো ফেরত নেই।</div>
  <?php endif; ?>

  <?php if (!$crDelivered): ?>
    <div class="alert alert-light border small mb-0" id="retLocked">ফেরত শুধু <strong>Delivered</strong> অর্ডারে নেওয়া যায়। এই অর্ডার এখন <strong><?php echo h(ucfirst((string)$o['status'])); ?></strong> — আগে <a href="order_edit.php?id=<?php echo (int)$o['id']; ?>">অর্ডার এডিট</a> থেকে স্ট্যাটাস Delivered করুন।</div>
  <?php elseif (!$crAny): ?>
    <div class="alert alert-light border small mb-0" id="retAllDone">এই অর্ডারের সব পণ্য ইতিমধ্যে ফেরত নেওয়া হয়েছে।</div>
  <?php else: ?>
  <form method="post" action="order_return.php" id="retForm" data-net-paid="<?php echo h(number_format($ovMoney['net_paid'], 2, '.', '')); ?>" data-net-total="<?php echo h(number_format($ovMoney['net_total'], 2, '.', '')); ?>">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="order_id" value="<?php echo (int)$o['id']; ?>">
    <input type="hidden" name="action" value="create">
    <div class="fw-semibold small mb-2">নতুন ফেরত</div>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-2">
        <thead><tr><th>Product</th><th class="text-center">Sold</th><th class="text-center">Returned</th><th class="text-end">Unit Price</th><th style="width:110px">Return Qty</th><th class="text-center">Back to Stock</th></tr></thead>
        <tbody>
        <?php foreach ($crItems as $ci): if ($ci['remaining'] <= 0) continue; ?>
          <tr>
            <td data-label="Product"><?php echo h($ci['name']); ?></td>
            <td data-label="Sold" class="text-center"><?php echo (int)$ci['qty']; ?></td>
            <td data-label="Returned" class="text-center"><?php echo (int)$ci['returned']; ?></td>
            <td data-label="Unit Price" class="text-end"><?php echo money_bd($ci['unit_net']); ?></td>
            <td data-label="Return Qty"><input type="number" class="form-control form-control-sm ret-qty" name="qty[<?php echo (int)$ci['id']; ?>]" min="0" max="<?php echo (int)$ci['remaining']; ?>" value="<?php echo min((int)($rqQty[$ci['id']] ?? 0), (int)$ci['remaining']); ?>" data-price="<?php echo h(number_format($ci['unit_net'], 2, '.', '')); ?>" inputmode="numeric"></td>
            <td data-label="Back to Stock" class="text-center"><input type="checkbox" class="form-check-input" name="restock[<?php echo (int)$ci['id']; ?>]" value="1" checked title="ভালো অবস্থায় — স্টকে ফিরবে; নষ্ট হলে টিক তুলুন"></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="row g-2 align-items-end">
      <div class="col-6 col-md-2"><label class="form-label mb-1 small">তারিখ</label>
        <input class="form-control form-control-sm" type="date" name="return_date" max="<?php echo h(today()); ?>" value="<?php echo h(today()); ?>" required></div>
      <div class="col-12 col-md-4"><label class="form-label mb-1 small" for="retReason">ফেরতের কারণ <span class="text-danger">*</span></label>
        <input class="form-control form-control-sm" id="retReason" name="reason" value="<?php echo h($rqApproved['reason'] ?? ''); ?>" maxlength="255" required minlength="2" list="retReasons" placeholder="বাছুন বা লিখুন, যেমন: সাইজ মেলেনি" autocomplete="off">
        <datalist id="retReasons"><?php foreach (['সাইজ মেলেনি', 'পণ্য নষ্ট / ত্রুটিপূর্ণ', 'ভুল পণ্য এসেছে', 'বর্ণনা বা ছবির সাথে মেলেনি', 'রং / ডিজাইন পছন্দ হয়নি', 'গ্রাহক নিতে চায়নি', 'দেরিতে ডেলিভারি'] as $rs): ?><option value="<?php echo h($rs); ?>"><?php endforeach; ?></datalist></div>
      <div class="col-6 col-md-2"><label class="form-label mb-1 small">রিফান্ড (৳)</label>
        <input class="form-control form-control-sm" name="refund" id="retRefund" inputmode="decimal" value="0"></div>
      <div class="col-6 col-md-2"><label class="form-label mb-1 small">মাধ্যম</label>
        <select class="form-select form-select-sm" name="method"><?php foreach (cr_methods() as $mk => $ml): ?><option value="<?php echo h($mk); ?>"><?php echo h($ml); ?></option><?php endforeach; ?></select></div>
      <div class="col-12 col-md-2"><label class="form-label mb-1 small">রিফান্ড নোট</label>
        <input class="form-control form-control-sm" name="note" maxlength="255"></div>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
      <button class="btn btn-primary btn-sm" type="submit" id="retSubmit" disabled>Save Return</button>
      <span class="small text-muted" id="retPreview">ফেরতের পরিমাণ দিন।</span>
    </div>
  </form>
  <script>
  (function(){
    var f = document.getElementById('retForm'); if (!f) return;
    var qty = f.querySelectorAll('.ret-qty'), refund = document.getElementById('retRefund'), prev = document.getElementById('retPreview'), btn = document.getElementById('retSubmit');
    var netPaid = parseFloat(f.dataset.netPaid) || 0, netTotal = parseFloat(f.dataset.netTotal) || 0, touched = false;
    function fmt(n){ return '৳' + Math.round(n).toLocaleString('en-US'); }
    function calc(){
      var v = 0, n = 0;
      qty.forEach(function(q){
        var max = parseInt(q.max, 10) || 0, x = parseInt(q.value, 10) || 0;
        if (x < 0) x = 0; if (x > max) { x = max; q.value = max; }
        v += x * (parseFloat(q.dataset.price) || 0); n += x;
      });
      var maxRefund = Math.max(0, netPaid - (netTotal - v));
      if (!touched) refund.value = (Math.min(v, maxRefund)).toFixed(2).replace(/\.00$/, '');
      btn.disabled = n === 0;
      prev.textContent = n ? ('ফেরত-মূল্য ' + fmt(v) + ' · রিফান্ড সর্বোচ্চ ' + fmt(maxRefund)) : 'ফেরতের পরিমাণ দিন।';
    }
    qty.forEach(function(q){ q.addEventListener('input', calc); });
    refund.addEventListener('input', function(){ touched = true; });
    calc();
  })();
  </script>
  <?php endif; ?>
</div></div>
<?php endif; ?>

<!-- স্ট্যাটাস ইতিহাস -->
<div class="card mt-3" id="histCard"><div class="card-body">
  <h6 class="fw-bold mb-2">স্ট্যাটাস ইতিহাস</h6>
  <?php if ($ovHistory): ?>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0" id="histTable">
      <thead><tr><th>Time</th><th>Change</th><th>Source</th><th>By</th><th>Note</th></tr></thead>
      <tbody>
      <?php foreach ($ovHistory as $hs): ?>
        <tr>
          <td class="small"><?php echo dateBD(h($hs['created_at'])); ?></td>
          <td><?php echo h(ucfirst((string)($hs['from_status'] ?: '—'))) . ' → ' . h(ucfirst((string)$hs['to_status'])); ?></td>
          <td class="small text-muted"><?php echo h($hs['source'] ?: '—'); ?></td>
          <td class="small text-muted"><?php echo h($hs['by_user'] ?: '—'); ?></td>
          <td class="small text-muted"><?php echo h($hs['note'] ?: ''); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div class="text-muted small" id="histNone">এই অর্ডারে এখনো কোনো স্ট্যাটাস বদল হয়নি।</div>
  <?php endif; ?>
</div></div>

<?php require __DIR__.'/footer.php'; ?>

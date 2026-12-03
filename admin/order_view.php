<?php
// admin/order_view.php
require_once __DIR__.'/header.php';
require_once __DIR__.'/../includes/delivery.php';
require_once __DIR__.'/../includes/steadfast.php';
require_once __DIR__.'/../includes/ledger.php';
gate('manage_orders');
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
try {
  $ovPaid  = lg_pay_total($pdo, (int)$o['id']);
  $ovDue   = max(0.0, round((float)$o['total'] - $ovPaid, 2));
  $ovPayStatus = $ovPaid <= 0 ? 'unpaid' : ($ovPaid + 0.005 < (float)$o['total'] ? 'partial' : 'paid');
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

          <dt class="col-5 col-sm-4">আদায়</dt>
          <dd class="col-7 col-sm-8">
            <span class="badge <?php echo $ovPayStatus === 'paid' ? 'bg-success' : ($ovPayStatus === 'partial' ? 'bg-warning text-dark' : 'bg-secondary'); ?>" id="ovPayState"><?php echo h(lg_pay_status_label($ovPayStatus)); ?></span>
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
    <span class="small text-muted">মোট <?php echo money_bd($total); ?> · আদায় <?php echo money_bd($ovPaid); ?> · বাকি <span class="fw-bold"><?php echo money_bd($ovDue); ?></span></span>
  </div>

  <?php if ($ovPayments): ?>
  <div class="table-responsive mb-3">
    <table class="table table-sm align-middle mb-0" id="payTable">
      <thead><tr><th>Date</th><th>Qty</th><th>Method</th><th>Note</th><th>Entry By</th><th class="text-end">Action</th></tr></thead>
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

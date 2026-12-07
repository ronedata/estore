<?php
// admin/order_print.php
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/delivery.php';
require_once __DIR__.'/auth.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
gate('manage_orders');
$pdo = get_pdo();

/* ---------- helpers ---------- */
if (!function_exists('h')) {
  function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('money_bd')) {
  function money_bd($n){ $n=(float)$n; $n=round($n); return '৳'.number_format($n,0,'',','); }
}
function dateBD($ts){
  /* ইংরেজি অঙ্ক — বাংলা অঙ্ক ছোট আকারে গুলিয়ে যায় (১/৬, ৪/৮); সাইটের বাকি অংশের সাথে মিল */
  return date('d M Y, g:i A', is_numeric($ts)? (int)$ts : strtotime((string)$ts));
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

/* ---------- load settings (optional) ---------- */
$settings = $pdo->query("SELECT `key`,`value` FROM settings WHERE `key` IN ('store_name','store_phone','store_email','store_about','store_logo')")
                ->fetchAll(PDO::FETCH_KEY_PAIR);
$STORE_NAME  = $settings['store_name']  ?? (defined('APP_NAME') ? APP_NAME : 'Store');
$STORE_PHONE = $settings['store_phone'] ?? '';
$STORE_EMAIL = $settings['store_email'] ?? '';
$STORE_LOGO  = trim((string)($settings['store_logo'] ?? ''));
$logoAbs = '';
if ($STORE_LOGO !== '') {
  /* img_url() ব্যর্থ হলে খালি string বা default.jpg ফেরায় — দুটোই লোগো নয়,
     তাই আসল ফাইল ডিস্কে আছে কি না নিজে যাচাই করি। না থাকলে নাম দেখাব। */
  $cand = function_exists('img_url') ? img_url($STORE_LOGO, '') : $STORE_LOGO;
  $path = parse_url($cand, PHP_URL_PATH) ?: $cand;
  $fs   = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/\\') . '/' . ltrim($path, '/');
  $isDefault = (bool)preg_match('~/uploads/default\.(jpg|jpeg|png|webp)$~i', $path);
  if ($cand !== '' && !$isDefault && is_file($fs)) $logoAbs = $cand;
}

/* ---------- load order ---------- */
$id = safe_int($_GET['id'] ?? null, 0);
$stm = $pdo->prepare("SELECT * FROM orders WHERE id=?");
$stm->execute([$id]);
$o = $stm->fetch(PDO::FETCH_ASSOC);
if(!$o){ http_response_code(404); echo "Order not found"; exit; }

/* ---------- load items ---------- */
$it = $pdo->prepare("
  SELECT oi.*, COALESCE(p.name, CONCAT('#', oi.product_id)) AS pname
  FROM order_items oi
  LEFT JOIN products p ON p.id = oi.product_id
  WHERE oi.order_id=?
  ORDER BY oi.id
");
$it->execute([$id]); 
$items = $it->fetchAll(PDO::FETCH_ASSOC);

/* ---------- totals (fallbacks) ---------- */
$calcSub = 0;
foreach ($items as $r) { $calcSub += ((float)$r['price']) * ((int)$r['qty']); }
$subtotal = isset($o['subtotal']) && $o['subtotal'] !== null ? (float)$o['subtotal'] : $calcSub;
$shipping = isset($o['shipping_fee']) ? (float)$o['shipping_fee'] : 0;
$discount = (float)($o['discount'] ?? 0);
$total    = isset($o['total']) ? (float)$o['total'] : ($subtotal + $shipping);

/* ---------- date format ---------- */
$created = $o['created_at'] ?? '';
if ($created) {
  $ts = strtotime($created);
  if ($ts) $created = date('Y-m-d H:i', $ts);
}
?>
<!doctype html>
<html lang="bn">
<head>
  <meta charset="utf-8">
  <title>Invoice - #<?php echo h($o['order_code'] ?? $o['id']); ?> - <?php echo h($STORE_NAME); ?></title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

  <style>
    body{background:#fff}
    .wrap{max-width:980px;margin:16px auto;padding:16px}
    .head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;border-bottom:1px solid #e5e7eb;padding-bottom:12px;margin-bottom:12px}
    .store h5{margin:0}
    .store-logo{height:56px;width:auto;max-width:200px;object-fit:contain;display:block}
    .store h5{font-size:1.35rem;font-weight:800;letter-spacing:-.01em}
    .store-contact{display:flex;flex-direction:column;gap:5px;margin-top:8px}
    .store-contact .ci{display:inline-flex;align-items:center;gap:8px;line-height:1.4}
    .store-contact svg{width:14px;height:14px;flex:0 0 auto;color:#64748b}
    .store-contact span{word-break:break-word}
    @media print{
      .store-logo{height:50px;max-width:180px}
      .store-contact svg{color:#334155}
    }
    .meta td{padding:2px 8px}
    .card-mini .card-body{padding:12px}

    /* Mobile-friendly table */
    @media (max-width:576px){
      .head{flex-wrap:wrap}
      .table thead{display:none}
      .table tbody tr{
        display:block;border:1px solid #e9ecef;border-radius:10px;margin-bottom:10px;padding:8px
      }
      .table tbody td{
        display:flex;justify-content:space-between;gap:10px;border:0 !important;padding:6px 4px !important
      }
      .table tbody td::before{
        content:attr(data-label);font-weight:600;color:#64748b
      }
      .table tfoot th,.table tfoot td{padding:.5rem .25rem !important}
      .btn-toolbar{gap:8px}
    }
    /* Print */
    @page{ size:A4; margin:12mm; }
    @media print{
      .no-print{display:none!important}
      .wrap{margin:0;max-width:100%;padding:0}
      .table{border-color:#000}
      a{color:#000;text-decoration:none}
      /* প্রিন্টে কাস্টমার তথ্য ও অর্ডার তথ্য সবসময় পাশাপাশি */
      .row.g-3{ --bs-gutter-x:0; margin-left:0; margin-right:0; gap:12px; flex-wrap:nowrap; }
      .row.g-3 > .col-12, .row.g-3 > .col-sm-6{ flex:0 0 auto; width:calc(50% - 6px); max-width:calc(50% - 6px); padding-left:0; padding-right:0; }
      .card-mini, .table tr{ break-inside:avoid; page-break-inside:avoid; }
      body{ -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    }
  </style>
</head>
<body>
<div class="wrap">
  <!-- actions (hidden on print) -->
  <div class="d-flex justify-content-between align-items-center no-print mb-2">
    <div class="fw-semibold">অর্ডার ইনভয়েস</div>
    <div class="btn-toolbar">
      <a class="btn btn-sm btn-outline-secondary" href="orders.php">All Orders</a>
      <button class="btn btn-sm btn-primary" onclick="window.print()">Print</button>
    </div>
  </div>

  <!-- header -->
  <div class="head">
    <div class="store">
      <?php if ($logoAbs): ?>
        <!-- লোগো আছে → শুধু লোগো, নাম আলাদা করে নয় -->
        <img src="<?php echo h($logoAbs); ?>" alt="<?php echo h($STORE_NAME); ?>" class="store-logo">
      <?php else: ?>
        <!-- লোগো নেই/পাওয়া যায়নি → দোকানের নাম -->
        <h5><?php echo h($STORE_NAME); ?></h5>
      <?php endif; ?>
      <?php if ($STORE_PHONE || $STORE_EMAIL): ?>
      <div class="store-contact small text-muted">
        <?php if ($STORE_PHONE): ?>
        <span class="ci">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.8 19.8 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.12 4.18 2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.9.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
          <span><?php echo h($STORE_PHONE); ?></span>
        </span>
        <?php endif; ?>
        <?php if ($STORE_EMAIL): ?>
        <span class="ci">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 6-10 7L2 6"/></svg>
          <span><?php echo h($STORE_EMAIL); ?></span>
        </span>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <table class="meta small">
      <tr><td class="text-muted">ইনভয়েস</td><td>#<?php echo h($o['order_code'] ?? $o['id']); ?></td></tr>
      <tr><td class="text-muted">তারিখ</td><td><?php echo dateBD(h($created)); ?></td></tr>
      <tr><td class="text-muted">স্ট্যাটাস</td>
          <td><span class="badge <?php echo status_badge_class($o['status'] ?? ''); ?>"><?php echo ucfirst(h($o['status'] ?? '')); ?></span></td></tr>
    </table>
  </div>

  <!-- customer & order info -->
  <div class="row g-3 mb-3">
    <div class="col-12 col-sm-6">
      <div class="card card-mini">
        <div class="card-body">
          <h6 class="fw-bold mb-2">কাস্টমার তথ্য</h6>
          <div class="mb-1"><span class="text-muted">নাম:</span> <?php echo h($o['customer_name']); ?></div>
          <div class="mb-1"><span class="text-muted">মোবাইল:</span> <?php echo h($o['mobile']); ?></div>
          <div class="mb-1"><span class="text-muted">ঠিকানা:</span> <?php echo nl2br(h($o['address'])); ?></div>
          <?php if(!empty($o['note'])): ?>
            <div class="small text-muted mt-2"><span class="fw-semibold">নোট:</span> <?php echo nl2br(h($o['note'])); ?></div>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div class="col-12 col-sm-6">
      <div class="card card-mini">
        <div class="card-body">
          <h6 class="fw-bold mb-2">অর্ডার তথ্য</h6>
          <div class="mb-1"><span class="text-muted">শিপিং এরিয়া:</span> <?php echo h(dl_order_area_label($o)); ?></div>
          <div class="mb-1"><span class="text-muted">পেমেন্ট পদ্ধতি:</span> <?php echo h(payment_method_label($o['payment_method'] ?? '')); ?></div>
          <div class="mb-1"><span class="text-muted">ডেলিভারি চার্জ:</span> <?php echo money_bd($shipping); ?></div>
<?php if ($discount > 0): ?>
          <div class="mb-1"><span class="text-muted">ডিসকাউন্ট:</span> <?php echo '&minus;'.money_bd($discount); ?><?php echo !empty($o['discount_note']) ? ' ('.h($o['discount_note']).')' : ''; ?></div>
<?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- items -->
  <div class="table-responsive">
    <table class="table table-bordered align-middle">
      <thead class="table-light">
        <tr>
          <th>পণ্য</th>
          <th class="text-center">পরিমাণ</th>
          <th class="text-end">দাম</th>
          <th class="text-end">লাইন</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach($items as $r): 
          $qty   = (int)$r['qty'];
          $price = (float)$r['price'];
          $line  = $price * $qty;
        ?>
          <tr>
            <td data-label="পণ্য"><?php echo h($r['pname']); ?></td>
            <td data-label="পরিমাণ" class="text-center"><?php echo $qty; ?></td>
            <td data-label="দাম" class="text-end"><?php echo money_bd($price); ?></td>
            <td data-label="লাইন" class="text-end"><?php echo money_bd($line); ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$items): ?>
          <tr><td colspan="4" class="text-center text-muted">কোনো আইটেম নেই</td></tr>
        <?php endif; ?>
      </tbody>
      <tfoot>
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
          <th colspan="3" class="text-end">ডিসকাউন্ট</th>
          <th class="text-end"><?php echo '&minus;'.money_bd($discount); ?></th>
        </tr>
<?php endif; ?>
        <tr>
          <th colspan="3" class="text-end">মোট</th>
          <th class="text-end"><?php echo money_bd($total); ?></th>
        </tr>
      </tfoot>
    </table>
  </div>

  <!-- footer actions (hidden on print) -->
  <div class="no-print mt-3 d-flex gap-2">
    <button class="btn btn-dark" onclick="window.print()">Print</button>
    <a class="btn btn-outline-secondary" href="order_view.php?id=<?php echo (int)$o['id']; ?>">Details</a>
  </div>
</div>
</body>
</html>

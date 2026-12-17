<?php
// admin/header.php
require_once __DIR__.'/../includes/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/order_alerts.php';
require_once __DIR__ . '/../includes/asset_url.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

/* Fallback esc helper (যদি গ্লোবালি সংজ্ঞায়িত না থাকে) */
if (!function_exists('h')) {
  function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

/* Active class helper */
$SELF = basename($_SERVER['PHP_SELF']);
function is_active($files){
  $self = basename($_SERVER['PHP_SELF']);
  if (is_array($files)) { return in_array($self, $files, true) ? 'active' : ''; }
  return $self === $files ? 'active' : '';
}

/* Pagination helper */
function render_pagination(int $current_page, int $total_pages, array $params = []): void {
  if ($total_pages <= 1) return;

  // page প্যারামিটারটি বাদ দিয়ে বাকিগুলো নিয়ে query string তৈরি করুন
  unset($params['page']);
  $query_string = http_build_query($params);
  $base_url = basename($_SERVER['PHP_SELF']) . '?' . $query_string;

  // কতগুলো পেজ নম্বর দেখানো হবে
  $window = 2;
  $start = max(1, $current_page - $window);
  $end = min($total_pages, $current_page + $window);

  echo '<nav aria-label="Page navigation"><ul class="pagination justify-content-center">';

  // Previous button
  $prev_disabled = $current_page <= 1 ? 'disabled' : '';
  echo "<li class='page-item {$prev_disabled}'><a class='page-link' href='{$base_url}&page=".($current_page - 1)."'>&laquo;</a></li>";

  if ($start > 1) {
    echo "<li class='page-item'><a class='page-link' href='{$base_url}&page=1'>1</a></li>";
    if ($start > 2) echo "<li class='page-item disabled'><span class='page-link'>...</span></li>";
  }

  for ($i = $start; $i <= $end; $i++) {
    $active = $i === $current_page ? 'active' : '';
    echo "<li class='page-item {$active}'><a class='page-link' href='{$base_url}&page={$i}'>{$i}</a></li>";
  }

  if ($end < $total_pages) {
    if ($end < $total_pages - 1) echo "<li class='page-item disabled'><span class='page-link'>...</span></li>";
    echo "<li class='page-item'><a class='page-link' href='{$base_url}&page={$total_pages}'>{$total_pages}</a></li>";
  }

  // Next button
  $next_disabled = $current_page >= $total_pages ? 'disabled' : '';
  echo "<li class='page-item {$next_disabled}'><a class='page-link' href='{$base_url}&page=".($current_page + 1)."'>&raquo;</a></li>";
  echo '</ul></nav>';
}
?>
<!doctype html>
<html lang="bn">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin - <?php echo h(admin_store_name()); ?></title>
  <?php
    $adminFavicon = '';
    try {
      $stFav = get_pdo()->prepare("SELECT value FROM settings WHERE `key`='store_favicon' LIMIT 1");
      $stFav->execute();
      $adminFavicon = img_url((string)$stFav->fetchColumn(), '');
    } catch (Throwable $e) { $adminFavicon = ''; }
    if ($adminFavicon === '') $adminFavicon = BASE_URL . '/assets/favicon.ico';
  ?>
  <link rel="icon" href="<?php echo h($adminFavicon); ?>">
  <script>document.documentElement.classList.add('js');</script>

  <!-- Bootstrap CSS -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

  <!-- Font Awesome (CDN) -->
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">

  <style>
    :root{
      --sidebar-bg:#0f172a;
      --sidebar-hover:#1e293b;
      --sidebar-text:#cbd5e1;
      --sidebar-active:#ffffff;
    }
    body{overflow-x:hidden;background:#f6f8fb}
    .layout{
      display:grid; grid-template-columns:240px 1fr; min-height:100vh;
    }
    /* Topbar (mobile) */
    .topbar{
      background:var(--sidebar-bg); color:#fff; height:56px;
      display:flex; align-items:center; padding:0 12px;
    }
    .topbar .btn-nav{
      border:0; background:transparent; color:#fff; font-size:1.25rem;
    }

    /* Sidebar */
    .sidebar{
      background:var(--sidebar-bg); color:#fff; position:sticky; top:0; height:100vh;
      padding:16px; overflow-y:auto; overscroll-behavior:contain;
      scrollbar-width:thin; scrollbar-color:rgba(148,163,184,.55) transparent;
      display:flex; flex-direction:column;
    }
    .sidebar::-webkit-scrollbar{width:8px}
    .sidebar::-webkit-scrollbar-track{background:transparent}
    .sidebar::-webkit-scrollbar-thumb{background:rgba(148,163,184,.45);border-radius:8px}
    .sidebar::-webkit-scrollbar-thumb:hover{background:rgba(148,163,184,.7)}
    /* মেনু অংশটাই স্ক্রল হবে; ব্র্যান্ড উপরে স্থির থাকবে */
    .sidebar .navy{flex:1 1 auto; min-height:0; overflow-y:auto; overscroll-behavior:contain;
      scrollbar-width:thin; scrollbar-color:rgba(148,163,184,.55) transparent; margin-bottom:0}
    .sidebar .navy::-webkit-scrollbar{width:8px}
    .sidebar .navy::-webkit-scrollbar-track{background:transparent}
    .sidebar .navy::-webkit-scrollbar-thumb{background:rgba(148,163,184,.4);border-radius:8px}
    .brand{flex:0 0 auto}
    .brand{
      color:#fff; font-weight:700; display:flex; align-items:center; gap:8px;
      text-decoration:none; margin-bottom:14px;
    }
    .brand i{color:#60a5fa}

    .navy a{
      color:var(--sidebar-text); text-decoration:none; display:flex; align-items:center; gap:10px;
      padding:10px 12px; border-radius:10px; margin-bottom:6px; font-weight:600;
    }
    .navy a i{ width:1.25em; text-align:center; }
    .navy a:hover{ background:var(--sidebar-hover); color:#fff; }
    .navy a.active{ background:var(--sidebar-hover); color:var(--sidebar-active); }

    /* মেনু-গ্রুপ (ভাঁজ-করা); JS না চললে সব খোলা থাকে */
    .navy .nav-group{margin-bottom:4px}
    .navy .nav-group-toggle{
      width:100%; display:flex; align-items:center; gap:10px; background:transparent; border:0;
      color:#94a3b8; padding:9px 12px; border-radius:10px; font-size:.78rem; text-transform:none;
      letter-spacing:.2px; cursor:pointer; text-align:left;
    }
    .navy .nav-group-toggle:hover{ background:var(--sidebar-hover); color:#fff; }
    .navy .nav-group-toggle .ng-icon{ width:1.25em; text-align:center; font-size:.95rem; }
    .navy .nav-group-toggle .ng-label{ flex:1; font-weight:700; }
    .navy .nav-group-toggle .ng-caret{ font-size:.7rem; transition:transform .2s ease; }
    .navy .nav-group.open > .nav-group-toggle .ng-caret{ transform:rotate(180deg); }
    .navy .nav-group.has-active > .nav-group-toggle{ color:#fff; }
    .navy .nav-badge{ margin-left:auto; min-width:20px; padding:2px 6px; border-radius:999px; background:#ef4444; color:#fff; font-size:.7rem; font-weight:700; line-height:1.3; text-align:center; font-style:normal; }
    .navy .nav-badge::after{ content:attr(data-count); }
    .na-bell{ position:relative; border:0; background:transparent; color:#cbd5e1; font-size:1.1rem; width:38px; height:38px; border-radius:10px; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; }
    .na-bell:hover,.na-bell[aria-expanded="true"]{ background:var(--sidebar-hover); color:#fff; }
    .na-count{ position:absolute; top:1px; right:-1px; min-width:18px; padding:1px 5px; border-radius:999px; background:#ef4444; color:#fff; font-size:.68rem; font-weight:700; line-height:1.3; text-align:center; }
    .na-count[hidden]{ display:none; }
    .sidebar .na-bell-side{ position:absolute; top:12px; right:10px; }
    .sidebar .brand{ padding-right:44px; }
    .na-panel{ position:fixed; z-index:1060; display:none; width:min(360px,calc(100vw - 24px)); background:#fff; color:#0f172a; border-radius:14px; box-shadow:0 18px 44px -10px rgba(15,23,42,.35),0 6px 14px -6px rgba(15,23,42,.2); border:1px solid #e2e8f0; }
    .na-panel.show{ display:block; }
    .na-head{ display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px 14px; border-bottom:1px solid #eef2f7; font-weight:700; }
    .na-head label{ font-weight:500; font-size:.78rem; color:#64748b; display:flex; align-items:center; gap:6px; margin:0; cursor:pointer; }
    .na-list{ max-height:min(360px,55vh); overflow-y:auto; }
    .na-item{ display:block; padding:9px 14px; text-decoration:none; color:inherit; border-bottom:1px solid #f1f5f9; }
    .na-item:hover{ background:#f8fafc; }
    .na-line{ display:flex; justify-content:space-between; gap:10px; }
    .na-total{ font-weight:700; color:#0369a1; white-space:nowrap; }
    .na-sub{ display:block; font-size:.78rem; color:#64748b; overflow-wrap:anywhere; }
    .na-empty{ padding:16px 14px; text-align:center; color:#94a3b8; font-size:.85rem; }
    .na-foot{ display:flex; gap:8px; padding:10px 14px; }
    .na-foot .btn{ flex:1; }
    .na-toast{ position:fixed; right:16px; bottom:16px; z-index:1070; display:none; align-items:flex-start; gap:10px; max-width:min(340px,calc(100vw - 32px)); padding:12px 14px; border-radius:14px; background:#0f172a; color:#fff; box-shadow:0 14px 34px -8px rgba(0,0,0,.45); }
    .na-toast.show{ display:flex; }
    .na-toast .fa-bell{ color:#fbbf24; margin-top:3px; }
    .na-toast .na-sub{ color:#cbd5e1; }
    .na-toast a{ color:#7dd3fc; font-size:.85rem; }
    .na-toast button{ border:0; background:transparent; color:#94a3b8; font-size:1.2rem; line-height:1; margin-left:auto; cursor:pointer; }
    .navy .nav-group.open > .nav-group-toggle .nav-badge{ display:none; }
    .navy .nav-group-body{ padding-left:6px; border-left:1px solid rgba(148,163,184,.25); margin-left:18px; }
    .navy .nav-group-body a{ padding:8px 10px; margin-bottom:3px; font-weight:500; font-size:.92rem; }
    .js .navy .nav-group:not(.open) > .nav-group-body{ display:none; }

    /* Mobile: sidebar becomes offcanvas-like */
    @media(max-width:992px){
      .layout{ grid-template-columns:minmax(0,1fr); }
      .content{ min-width:0; }
      .sidebar{
        position:fixed; left:-260px; top:56px; height:calc(100vh - 56px);
        width:240px; z-index:1040; transition:left .25s ease; border-right:1px solid rgba(255,255,255,.08);
      }
      .sidebar.show{ left:0; }
      .content{ padding-top:56px; }
      .backdrop{
        content:""; position:fixed; inset:56px 0 0 0; background:rgba(0,0,0,.35);
        display:none; z-index:1039;
      }
      .backdrop.show{ display:block; }
    }

    /* Utilities */
    .thumb{width:64px;height:64px;object-fit:cover;border:1px solid #e5e7eb;border-radius:8px;background:#fff}
  </style>
</head>
<body>

<?php
$naOn = can('manage_orders');
$naCount = $naOn ? na_unseen_count(get_pdo()) : 0;
$naLatest = $naOn ? na_latest_id(get_pdo()) : 0;
$naUrl = BASE_URL . '/admin/new_orders.php';
?>
<!-- Topbar (mobile) -->
<div class="topbar d-lg-none">
  <button class="btn-nav" id="btnSidebarToggle" aria-label="Toggle menu">
    <i class="fa-solid fa-bars"></i>
  </button>
  <div class="ms-2 fw-semibold d-flex align-items-center gap-2">
    <i class="fa-solid fa-gauge-high"></i>
    <span>Admin Panel</span>
  </div>
  <div class="ms-auto small d-flex align-items-center gap-2">
    <?php if ($naOn): ?><button type="button" class="na-bell na-bell-top" aria-label="নতুন অর্ডার" aria-expanded="false" data-url="<?php echo h($naUrl); ?>" data-csrf="<?php echo h(csrf_token()); ?>" data-count="<?php echo (int)$naCount; ?>" data-latest="<?php echo (int)$naLatest; ?>" data-orders="<?php echo h(BASE_URL); ?>/admin/orders.php"><i class="fa-solid fa-bell"></i><span class="na-count"<?php echo $naCount > 0 ? '' : ' hidden'; ?>><?php echo $naCount > 99 ? '99+' : (int)$naCount; ?></span></button><?php endif; ?>
    <i class="fa-regular fa-user"></i>
    <span><?php echo h($_SESSION['admin_username'] ?? ''); ?></span>
  </div>
</div>

<div class="layout">
  <!-- Sidebar -->
  <aside class="sidebar">
    <a class="brand" href="<?php echo BASE_URL; ?>/admin/index.php">
      <i class="fa-solid fa-star"></i>
      <span id="adminBrandName"><?php echo h(admin_store_name()); ?></span>
    </a>
    <?php if ($naOn): ?><button type="button" class="na-bell na-bell-side" id="naBell" aria-label="নতুন অর্ডার" aria-expanded="false" data-url="<?php echo h($naUrl); ?>" data-csrf="<?php echo h(csrf_token()); ?>" data-count="<?php echo (int)$naCount; ?>" data-latest="<?php echo (int)$naLatest; ?>" data-orders="<?php echo h(BASE_URL); ?>/admin/orders.php"><i class="fa-solid fa-bell"></i><span class="na-count"<?php echo $naCount > 0 ? '' : ' hidden'; ?>><?php echo $naCount > 99 ? '99+' : (int)$naCount; ?></span></button><?php endif; ?>

    <nav class="navy" id="adminNav">
      <?php
      /* মেনু-গ্রুপ: can = পারমিশন (বা 'super' = শুধু Super Admin); files = সক্রিয় মেনুর ফাইল-তালিকা
         ক্রম = দৈনন্দিন ব্যবহারের গুরুত্ব অনুযায়ী: বিক্রয় → গ্রাহক → পণ্য → ক্রয়-হিসাব → রিপোর্ট → সাইট → সিস্টেম */
      $isSuperAdmin = (($_SESSION['admin_role_name'] ?? '') === 'Super Admin');
      $NAV_GROUPS = [
        ['key' => 'main', 'label' => null, 'icon' => '', 'items' => [
          ['can' => 'view_dashboard', 'files' => ['index.php'], 'href' => 'index.php', 'icon' => 'fa-gauge-high', 'label' => 'Dashboard'],
        ]],
        ['key' => 'sales', 'label' => 'Sales', 'icon' => 'fa-cart-shopping', 'items' => [
          ['can' => 'manage_orders', 'files' => ['orders.php','order_view.php','order_print.php','order_edit.php','order_payment.php'], 'href' => 'orders.php', 'icon' => 'fa-list-check', 'label' => 'Orders'],
          ['can' => 'manage_orders', 'files' => ['returns.php'], 'href' => 'returns.php', 'icon' => 'fa-rotate-left', 'label' => 'Returns'],
          ['can' => 'manage_orders', 'files' => ['coupons.php'], 'href' => 'coupons.php', 'icon' => 'fa-ticket', 'label' => 'Coupons'],
          ['can' => 'payments', 'files' => ['payments.php'], 'href' => 'payments.php', 'icon' => 'fa-credit-card', 'label' => 'Payments'],
          ['can' => 'manage_delivery', 'files' => ['delivery.php'], 'href' => 'delivery.php', 'icon' => 'fa-location-dot', 'label' => 'Delivery Charge'],
          ['can' => 'manage_courier', 'files' => ['courier.php'], 'href' => 'courier.php', 'icon' => 'fa-truck-fast', 'label' => 'Courier'],
        ]],
        ['key' => 'people', 'label' => 'Customers', 'icon' => 'fa-user-group', 'items' => [
          ['can' => 'manage_customers', 'files' => ['customers.php'], 'href' => 'customers.php', 'icon' => 'fa-user-group', 'label' => 'Customer List'],
          ['can' => 'manage_reviews', 'files' => ['reviews.php'], 'href' => 'reviews.php', 'icon' => 'fa-star-half-stroke', 'label' => 'Reviews'],
          ['can' => 'manage_messages', 'files' => ['messages.php'], 'href' => 'messages.php', 'icon' => 'fa-envelope', 'label' => 'Messages'],
        ]],
        ['key' => 'catalog', 'label' => 'Products & Catalog', 'icon' => 'fa-boxes-stacked', 'items' => [
          ['can' => 'manage_products', 'files' => ['products.php','product_form.php'], 'href' => 'products.php', 'icon' => 'fa-boxes-stacked', 'label' => 'Products'],
          ['can' => 'manage_products_quick', 'files' => ['product_add_for_mobile.php'], 'href' => 'product_add_for_mobile.php', 'icon' => 'fa-mobile-screen-button', 'label' => 'Quick Add Product'],
          ['can' => 'manage_categories', 'files' => ['categories.php'], 'href' => 'categories.php', 'icon' => 'fa-tags', 'label' => 'Categories'],
        ]],
        ['key' => 'accounts', 'label' => 'Purchase & Accounts', 'icon' => 'fa-scale-balanced', 'items' => [
          ['can' => 'manage_purchases', 'files' => ['purchases.php','purchase_form.php','purchase_view.php'], 'href' => 'purchases.php', 'icon' => 'fa-cart-flatbed', 'label' => 'Purchases'],
          ['can' => 'manage_purchases', 'files' => ['suppliers.php','supplier_view.php'], 'href' => 'suppliers.php', 'icon' => 'fa-truck-ramp-box', 'label' => 'Suppliers'],
          ['can' => 'manage_expenses', 'files' => ['expenses.php'], 'href' => 'expenses.php', 'icon' => 'fa-wallet', 'label' => 'Expenses'],
        ]],
        ['key' => 'reports', 'label' => 'Reports', 'icon' => 'fa-chart-line', 'items' => [
          ['can' => 'view_reports', 'files' => ['report_orders.php','report_profit.php','report_purchases.php','report_expenses.php'], 'href' => 'report_orders.php', 'icon' => 'fa-chart-line', 'label' => 'Sales Report'],
          ['can' => 'view_stock_report', 'files' => ['stock_report.php'], 'href' => 'stock_report.php', 'icon' => 'fa-warehouse', 'label' => 'Stock Report'],
          ['can' => 'view_stock_report', 'files' => ['stock_ledger.php'], 'href' => 'stock_ledger.php', 'icon' => 'fa-clock-rotate-left', 'label' => 'Stock Ledger'],
          ['can' => 'view_page_views', 'files' => ['page_views.php'], 'href' => 'page_views.php', 'icon' => 'fa-chart-simple', 'label' => 'Page Views'],
        ]],
        ['key' => 'site', 'label' => 'Site Design', 'icon' => 'fa-palette', 'items' => [
          ['can' => 'manage_sliders', 'files' => ['sliders.php','slider_form.php'], 'href' => 'sliders.php', 'icon' => 'fa-images', 'label' => 'Sliders'],
          ['can' => 'manage_home_sections', 'files' => ['home_sections.php','home_section_form.php'], 'href' => 'home_sections.php', 'icon' => 'fa-table-cells-large', 'label' => 'Home Sections'],
          ['can' => 'manage_announcements', 'files' => ['announcements.php','announcement_form.php'], 'href' => 'announcements.php', 'icon' => 'fa-bullhorn', 'label' => 'Announcements'],
          ['can' => 'manage_pages', 'files' => ['pages.php'], 'href' => 'pages.php', 'icon' => 'fa-file-lines', 'label' => 'Pages'],
        ]],
        ['key' => 'system', 'label' => 'System', 'icon' => 'fa-gear', 'items' => [
          ['can' => 'settings', 'files' => ['settings.php'], 'href' => 'settings.php', 'icon' => 'fa-gear', 'label' => 'Settings'],
          ['can' => 'manage_admin_users', 'files' => ['users.php','roles.php','role_form.php','permissions.php','permission_form.php'], 'href' => 'users.php', 'icon' => 'fa-users-gear', 'label' => 'Users & Roles'],
          ['can' => 'super', 'files' => ['login_security.php'], 'href' => 'login_security.php', 'icon' => 'fa-user-lock', 'label' => 'Login Security'],
          ['can' => 'super', 'files' => ['security.php'], 'href' => 'security.php', 'icon' => 'fa-shield-halved', 'label' => 'Security'],
          ['can' => 'super', 'files' => ['backup.php'], 'href' => 'backup.php', 'icon' => 'fa-cloud-arrow-down', 'label' => 'Backup'],
          ['can' => 'super', 'files' => ['unused_files.php'], 'href' => 'unused_files.php', 'icon' => 'fa-broom', 'label' => 'Unused Files'],
          ['can' => 'super', 'files' => ['thumbs.php'], 'href' => 'thumbs.php', 'icon' => 'fa-images', 'label' => 'Image Thumbs'],
        ]],
      ];
      $navBadges = [];
      if ($naOn && $naCount > 0) $navBadges['orders.php'] = $naCount;
      if (can('manage_orders')) {
        try { $navBadges['returns.php'] = (int)get_pdo()->query("SELECT COUNT(*) FROM return_requests WHERE status='pending'")->fetchColumn(); }
        catch (Throwable $e) {}
      }
      if (can('manage_messages')) {
        try { $navBadges['messages.php'] = (int)get_pdo()->query("SELECT COUNT(*) FROM contact_messages WHERE is_read=0")->fetchColumn(); }
        catch (Throwable $e) {}
      }
      $navBadge = function (int $n): string {
        return $n > 0 ? '<em class="nav-badge" title="অপঠিত" data-count="' . ($n > 99 ? '99+' : $n) . '"></em>' : '';
      };
      foreach ($NAV_GROUPS as $grp):
        $vis = [];
        foreach ($grp['items'] as $it) {
          $okAccess = $it['can'] === 'super' ? $isSuperAdmin : can($it['can']);
          if ($okAccess) $vis[] = $it;
        }
        if (!$vis) continue;
        $hasActive = false;
        foreach ($vis as $it) if (in_array($SELF, $it['files'], true)) { $hasActive = true; break; }
        if ($grp['label'] === null):
          foreach ($vis as $it): ?>
      <a class="<?php echo is_active($it['files']); ?>" href="<?php echo BASE_URL; ?>/admin/<?php echo h($it['href']); ?>">
        <i class="fa-solid <?php echo h($it['icon']); ?>"></i>
        <span><?php echo h($it['label']); ?></span>
        <?php echo $navBadge($navBadges[$it['href']] ?? 0); ?>
      </a>
          <?php endforeach;
        else: ?>
      <div class="nav-group<?php echo $hasActive ? ' open has-active' : ''; ?>" data-group="<?php echo h($grp['key']); ?>">
        <button type="button" class="nav-group-toggle" aria-expanded="<?php echo $hasActive ? 'true' : 'false'; ?>" aria-controls="ng-<?php echo h($grp['key']); ?>">
          <i class="fa-solid <?php echo h($grp['icon']); ?> ng-icon"></i>
          <b class="ng-label"><?php echo h($grp['label']); ?></b>
          <?php $grpCount = 0; foreach ($vis as $it) $grpCount += $navBadges[$it['href']] ?? 0; echo $navBadge($grpCount); ?>
          <i class="fa-solid fa-chevron-down ng-caret"></i>
        </button>
        <div class="nav-group-body" id="ng-<?php echo h($grp['key']); ?>">
          <?php foreach ($vis as $it): ?>
          <a class="<?php echo is_active($it['files']); ?>" href="<?php echo BASE_URL; ?>/admin/<?php echo h($it['href']); ?>">
            <i class="fa-solid <?php echo h($it['icon']); ?>"></i>
            <span><?php echo h($it['label']); ?></span>
            <?php echo $navBadge($navBadges[$it['href']] ?? 0); ?>
          </a>
          <?php endforeach; ?>
        </div>
      </div>
        <?php endif;
      endforeach; ?>
      <hr class="border-secondary">

      <a href="<?php echo BASE_URL; ?>/admin/logout.php">
        <i class="fa-solid fa-right-from-bracket"></i>
        <span>Logout</span>
      </a>
    </nav>
  </aside>

  <script>
  (function(){
    var KEY = 'adminNavOpen';
    var nav = document.getElementById('adminNav');
    if (!nav) return;
    var saved = [];
    try { saved = JSON.parse(localStorage.getItem(KEY) || '[]'); if (!Array.isArray(saved)) saved = []; } catch (e) { saved = []; }
    nav.querySelectorAll('.nav-group').forEach(function(g){
      if (saved.indexOf(g.dataset.group) !== -1) { g.classList.add('open'); g.querySelector('.nav-group-toggle').setAttribute('aria-expanded', 'true'); }
      g.querySelector('.nav-group-toggle').addEventListener('click', function(){
        var open = g.classList.toggle('open');
        this.setAttribute('aria-expanded', open ? 'true' : 'false');
        var now = [];
        nav.querySelectorAll('.nav-group.open').forEach(function(x){ if (!x.classList.contains('has-active')) now.push(x.dataset.group); });
        try { localStorage.setItem(KEY, JSON.stringify(now)); } catch (e) {}
      });
    });
  })();
  </script>

  <?php if ($naOn): ?>
  <div class="na-panel" id="naPanel" role="dialog" aria-label="নতুন অর্ডার">
    <div class="na-head"><span>নতুন অর্ডার</span><label><input type="checkbox" class="na-sound"> শব্দ</label></div>
    <div class="na-list"></div>
    <div class="na-foot"><button type="button" class="btn btn-sm btn-outline-secondary na-mark">Mark all seen</button><a class="btn btn-sm btn-primary" href="<?php echo h(BASE_URL); ?>/admin/orders.php">All Orders</a></div>
  </div>
  <script src="<?php echo h(asset_url('/assets/js/admin-alerts.js')); ?>" defer></script>
  <?php endif; ?>

  <!-- Backdrop for mobile -->
  <div id="sidebarBackdrop" class="backdrop d-lg-none"></div>

  <!-- Content -->
  <main class="content p-3 p-lg-4">

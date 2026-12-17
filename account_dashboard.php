<?php
// account_dashboard.php — customer orders, profile, logout
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/order_access.php';
require_once __DIR__.'/includes/returns.php';
require_once __DIR__.'/includes/return_requests.php';
require_once __DIR__.'/includes/customer_auth.php';
require_once __DIR__.'/includes/customer_guard.php';

$customer = require_customer();
$pdo = get_pdo();

if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'logout') {
  if (csrf_verify()) {
    unset($_SESSION['customer_id'], $_SESSION['customer_name']);
    session_regenerate_id(true);
    header('Location: '.BASE_URL.'/index.php'); exit;
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'profile') {
  if (!csrf_verify()) {
    $flash = 'err:সেশন মেয়াদোত্তীর্ণ।';
  } else {
    $name    = trim(ps('name'));
    $email   = trim(ps('email'));
    $address = trim(ps('address'));

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      $flash = 'err:বৈধ ইমেইল দিন।';
    } else {
      $pdo->prepare("UPDATE customers SET name=?, email=?, address=? WHERE id=?")
          ->execute([$name ?: null, $email ?: null, $address ?: null, (int)$customer['id']]);
      $_SESSION['customer_name'] = $name ?: $customer['mobile'];
      $flash = 'ok:প্রোফাইল সংরক্ষণ হয়েছে।';
      $customer = current_customer();
    }
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'password') {
  if (!csrf_verify()) {
    $flash = 'err:সেশন মেয়াদোত্তীর্ণ।';
  } else {
    $cur  = ps('current_password');
    $new1 = ps('new_password');
    $new2 = ps('new_password2');
    $gate = cg_login_state();
    if (cg_login_enabled() && $gate['locked']) {
      $flash = 'err:অনেকবার ভুল চেষ্টা হয়েছে। ' . cg_wait_text($gate['wait']) . ' পর আবার চেষ্টা করুন।';
    } else {
      $hq = $pdo->prepare("SELECT password_hash FROM customers WHERE id=?");
      $hq->execute([(int)$customer['id']]);
      if (!password_verify($cur, (string)$hq->fetchColumn())) {
        cg_login_fail((string)$customer['mobile']);
        $flash = 'err:বর্তমান পাসওয়ার্ড ভুল।';
      } elseif (strlen($new1) < 6) {
        $flash = 'err:নতুন পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে।';
      } elseif ($new1 !== $new2) {
        $flash = 'err:দুইবার লেখা নতুন পাসওয়ার্ড মিলছে না।';
      } elseif ($new1 === $cur) {
        $flash = 'err:নতুন পাসওয়ার্ড আগেরটির থেকে আলাদা দিন।';
      } else {
        $pdo->prepare("UPDATE customers SET password_hash=? WHERE id=?")
            ->execute([password_hash($new1, PASSWORD_DEFAULT), (int)$customer['id']]);
        try {
          $pdo->prepare("UPDATE customer_password_resets SET used_at=? WHERE customer_id=? AND used_at IS NULL")
              ->execute([date('Y-m-d H:i:s'), (int)$customer['id']]);
        } catch (Throwable $e) {}
        session_regenerate_id(true);
        $flash = 'ok:পাসওয়ার্ড বদলানো হয়েছে।';
      }
    }
  }
}

/* Orders — customer_id অথবা মোবাইল মিলিয়ে */
$orders = [];
try {
  $stm = $pdo->prepare("
    SELECT o.*, (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id=o.id) AS item_count
    FROM orders o
    WHERE o.customer_id = ? OR o.mobile = ?
    ORDER BY o.id DESC
    LIMIT 50
  ");
  $stm->execute([(int)$customer['id'], $customer['mobile']]);
  $orders = $stm->fetchAll();
} catch (Throwable $e) {}

$wishCount = 0;
try {
  $wq = $pdo->prepare("SELECT COUNT(*) FROM wishlists WHERE customer_id=?");
  $wq->execute([(int)$customer['id']]);
  $wishCount = (int)$wq->fetchColumn();
} catch (Throwable $e) {}

$statusLabels = [
  'pending'    => ['অপেক্ষমাণ', '#fef3c7', '#b45309'],
  'processing' => ['প্রসেসিং', '#dbeafe', '#1d4ed8'],
  'shipped'    => ['শিপড', '#e0e7ff', '#4338ca'],
  'delivered'  => ['ডেলিভার্ড', '#dcfce7', '#15803d'],
  'cancelled'  => ['বাতিল', '#fee2e2', '#b91c1c'],
];

include __DIR__.'/includes/partials_header.php';

$ongoingStatuses = ['pending', 'processing', 'shipped'];
$statusIcons = ['pending' => 'fa-clock', 'processing' => 'fa-gears', 'shipped' => 'fa-truck-fast', 'delivered' => 'fa-circle-check', 'cancelled' => 'fa-circle-xmark'];
$ongoingCount = 0;
foreach ($orders as $o) { if (in_array($o['status'], $ongoingStatuses, true)) $ongoingCount++; }
$displayName = trim((string)($customer['name'] ?? '')) !== '' ? (string)$customer['name'] : (string)$customer['mobile'];
$initial = trim((string)($customer['name'] ?? '')) !== '' ? mb_substr(trim((string)$customer['name']), 0, 1, 'UTF-8') : '';
$since = !empty($customer['created_at']) ? date('M Y', strtotime($customer['created_at'])) : '';
$flashFor = $flash !== '' ? (string)($_POST['action'] ?? '') : '';
$activeTab = in_array($flashFor, ['profile', 'password'], true) ? $flashFor : 'profile';
?>
<link rel="stylesheet" href="<?php echo h(asset_url('/assets/css/account.css')); ?>">
<div class="wrap">
<div class="ac">
  <div class="ac-hero">
    <div class="ac-avatar"><?php if ($initial !== ''): echo h($initial); else: ?><i class="fa-solid fa-user"></i><?php endif; ?></div>
    <div class="ac-who">
      <h2>স্বাগতম, <?php echo h($displayName); ?></h2>
      <p><i class="fa-solid fa-phone" style="font-size:.75rem"></i> <?php echo h($customer['mobile']); ?></p>
      <?php if ($since): ?><small>সদস্য: <?php echo h($since); ?></small><?php endif; ?>
    </div>
    <div class="ac-actions">
      <a class="ac-btn solid" href="<?php echo BASE_URL; ?>/track_orders.php"><i class="fa-solid fa-truck-fast"></i> অর্ডার ট্র্যাক</a>
      <form method="post">
        <input type="hidden" name="csrf" value="<?php echo h($_SESSION['csrf']); ?>">
        <input type="hidden" name="action" value="logout">
        <button class="ac-btn" type="submit"><i class="fa-solid fa-right-from-bracket"></i> লগআউট</button>
      </form>
    </div>
  </div>

  <?php if ($flash): ?>
    <div class="notice <?php echo flash_is_ok($flash) ? 'ok' : 'err'; ?>" role="alert">
      <?php echo h(flash_message($flash)); ?>
    </div>
  <?php endif; ?>

  <div class="ac-stats">
    <button type="button" class="ac-stat s1" data-filter="all">
      <span class="ic"><i class="fa-solid fa-bag-shopping"></i></span>
      <span><b><?php echo count($orders); ?></b><span class="lb">মোট অর্ডার</span></span>
    </button>
    <button type="button" class="ac-stat s2" data-filter="ongoing">
      <span class="ic"><i class="fa-solid fa-truck-fast"></i></span>
      <span><b><?php echo $ongoingCount; ?></b><span class="lb">চলমান অর্ডার</span></span>
    </button>
    <a class="ac-stat s3" href="<?php echo BASE_URL; ?>/wishlist.php">
      <span class="ic"><i class="fa-solid fa-heart"></i></span>
      <span><b><?php echo $wishCount; ?></b><span class="lb">উইশলিস্ট</span></span>
    </a>
  </div>

  <div class="ac-tabs" id="acTabs" role="tablist" hidden>
    <button type="button" role="tab" id="tab-profile" data-tab="profile"><i class="fa-solid fa-user-pen"></i> <span>প্রোফাইল</span></button>
    <button type="button" role="tab" id="tab-orders" data-tab="orders"><i class="fa-solid fa-receipt"></i> <span>আমার অর্ডার</span> <em><?php echo count($orders); ?></em></button>
    <button type="button" role="tab" id="tab-password" data-tab="password"><i class="fa-solid fa-key"></i> <span>পাসওয়ার্ড</span></button>
  </div>

  <div class="ac-panels" id="acPanels" data-active="<?php echo $activeTab; ?>"<?php echo $flashFor !== '' ? ' data-keep="1"' : ''; ?>>
    <section class="ac-card ac-panel ac-narrow" id="profile" role="tabpanel" aria-labelledby="tab-profile">
      <h3 class="ac-ph"><i class="fa-solid fa-user-pen"></i> প্রোফাইল</h3>
      <form method="post">
        <input type="hidden" name="csrf" value="<?php echo h($_SESSION['csrf']); ?>">
        <input type="hidden" name="action" value="profile">
        <div class="field">
          <label for="pName">নাম</label>
          <input id="pName" name="name" value="<?php echo h($customer['name'] ?? ''); ?>" maxlength="120" autocomplete="name">
        </div>
        <div class="field">
          <label for="pEmail">ইমেইল</label>
          <input id="pEmail" name="email" type="email" value="<?php echo h($customer['email'] ?? ''); ?>" autocomplete="email">
        </div>
        <div class="field">
          <label for="pAddr">ঠিকানা</label>
          <textarea id="pAddr" name="address" rows="3" autocomplete="street-address"><?php echo h($customer['address'] ?? ''); ?></textarea>
        </div>
        <button class="btn-pill ac-form-btn" type="submit"><i class="fa-solid fa-floppy-disk"></i> সংরক্ষণ</button>
      </form>
    </section>

  <section class="ac-card ac-panel" id="orders" role="tabpanel" aria-labelledby="tab-orders">
    <div class="ac-head">
      <h3 style="margin:0"><i class="fa-solid fa-receipt"></i> আমার অর্ডার</h3>
      <?php if ($orders): ?>
        <div class="ac-chips">
          <button type="button" class="ac-chip on" data-filter="all">সব</button>
          <button type="button" class="ac-chip" data-filter="ongoing">চলমান</button>
          <button type="button" class="ac-chip" data-filter="done">সম্পন্ন</button>
        </div>
      <?php endif; ?>
    </div>
    <?php if (!$orders): ?>
      <div class="ac-empty">
        <i class="fa-solid fa-box-open"></i>
        <h4>এখনো কোনো অর্ডার নেই</h4>
        <a class="btn-pill" href="<?php echo BASE_URL; ?>/shop.php">শপিং শুরু করুন</a>
      </div>
    <?php else: ?>
      <?php foreach ($orders as $o): ?>
        <?php
          $sl = $statusLabels[$o['status']] ?? [$o['status'], '#f1f5f9', '#475569'];
          $group = in_array($o['status'], $ongoingStatuses, true) ? 'ongoing' : 'done';
          $tk = oa_ensure_token($pdo, $o);
          $href = $tk ? oa_details_url($tk) : (BASE_URL.'/single_order_details.php?id='.(int)$o['id']);
          $retSt = ((float)($o['returned_amount'] ?? 0) > 0 || cr_has_returns($pdo, (int)$o['id'])) ? cr_return_state($pdo, (int)$o['id']) : null;
          $canReturn = $o['status'] === 'delivered' && rq_eligible($pdo, $o)[0];
        ?>
        <div class="ac-ordw" data-g="<?php echo $group; ?>">
        <a class="ac-ord" href="<?php echo h($href); ?>">
          <span class="oi" style="background:<?php echo $sl[1]; ?>;color:<?php echo $sl[2]; ?>"><i class="fa-solid <?php echo $statusIcons[$o['status']] ?? 'fa-box'; ?>"></i></span>
          <span class="om">
            <span class="oc" style="display:block"><?php echo h($o['order_code'] ?: ('#'.$o['id'])); ?></span>
            <span class="od" style="display:block"><?php echo date("d M Y, h:i A", strtotime($o["created_at"])); ?> · <span style="white-space:nowrap"><?php echo (int)$o["item_count"]; ?> আইটেম</span></span>
          </span>
          <span class="or">
            <span class="ot" style="display:block"><?php echo money_bd($o['total']); ?></span>
            <span class="ac-pill" style="background:<?php echo $sl[1]; ?>;color:<?php echo $sl[2]; ?>"><?php echo h($sl[0]); ?></span>
            <?php if ($retSt): ?><span class="ac-pill ac-retpill"><?php echo $retSt === 'full' ? 'Returned' : 'Partly returned'; ?></span><?php endif; ?>
          </span>
          <i class="fa-solid fa-chevron-right go"></i>
        </a>
        <?php if ($canReturn): ?><div class="ac-ordret"><a href="<?php echo h($href); ?>#odRequest"><i class="fa-solid fa-rotate-left"></i> ফেরত দিন</a></div><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <div class="ac-none" id="acNone" hidden>এই তালিকায় কোনো অর্ডার নেই।</div>
      <div class="ac-more"><button type="button" id="acMore" hidden>আরও দেখুন</button></div>
    <?php endif; ?>
  </section>
    <section class="ac-card ac-panel ac-narrow" id="password" role="tabpanel" aria-labelledby="tab-password">
      <h3 class="ac-ph"><i class="fa-solid fa-key"></i> পাসওয়ার্ড বদলান</h3>
      <form method="post">
        <input type="hidden" name="csrf" value="<?php echo h($_SESSION['csrf']); ?>">
        <input type="hidden" name="action" value="password">
        <div class="field">
          <label for="pCur">বর্তমান পাসওয়ার্ড</label>
          <div class="ac-pw"><input id="pCur" name="current_password" type="password" required autocomplete="current-password"><button type="button" aria-label="পাসওয়ার্ড দেখান"><i class="fa-solid fa-eye"></i></button></div>
        </div>
        <div class="field">
          <label for="pNew">নতুন পাসওয়ার্ড (কমপক্ষে 6 অক্ষর)</label>
          <div class="ac-pw"><input id="pNew" name="new_password" type="password" required minlength="6" autocomplete="new-password"><button type="button" aria-label="পাসওয়ার্ড দেখান"><i class="fa-solid fa-eye"></i></button></div>
          <div class="ac-meter"><i id="acMeter"></i></div>
          <div class="ac-hint" id="acStrength"></div>
        </div>
        <div class="field">
          <label for="pNew2">নতুন পাসওয়ার্ড আবার</label>
          <div class="ac-pw"><input id="pNew2" name="new_password2" type="password" required minlength="6" autocomplete="new-password"><button type="button" aria-label="পাসওয়ার্ড দেখান"><i class="fa-solid fa-eye"></i></button></div>
          <div class="ac-hint" id="acMatch"></div>
        </div>
        <button class="btn-pill ac-form-btn" type="submit"><i class="fa-solid fa-key"></i> পাসওয়ার্ড বদলান</button>
      </form>
    </section>
  </div>
</div>
</div>
<script>
(function () {
  var STEP = 5, shown = STEP, filter = 'all';
  var rows = [].slice.call(document.querySelectorAll('.ac-ordw'));
  var more = document.getElementById('acMore'), none = document.getElementById('acNone');
  var chips = [].slice.call(document.querySelectorAll('.ac-chip'));
  function render() {
    var vis = 0, total = 0;
    rows.forEach(function (r) {
      var ok = filter === 'all' || r.getAttribute('data-g') === filter;
      if (!ok) { r.hidden = true; return; }
      total++;
      if (vis < shown) { r.hidden = false; vis++; } else { r.hidden = true; }
    });
    if (none) none.hidden = total > 0;
    if (more) { more.hidden = vis >= total; more.textContent = 'আরও দেখুন (' + (total - vis) + ')'; }
    chips.forEach(function (c) { c.classList.toggle('on', c.getAttribute('data-filter') === filter); });
  }
  function setFilter(f) { filter = f; shown = STEP; render(); }
  chips.forEach(function (c) { c.addEventListener('click', function () { setFilter(c.getAttribute('data-filter')); }); });
  [].slice.call(document.querySelectorAll('.ac-stat[data-filter]')).forEach(function (s) {
    s.addEventListener('click', function () {
      setFilter(s.getAttribute('data-filter'));
      showTab('orders', true);
    });
  });
  if (more) more.addEventListener('click', function () { shown += 10; render(); });
  if (rows.length) render();

  var tabsBar = document.getElementById('acTabs'), panelsBox = document.getElementById('acPanels');
  var tabBtns = [].slice.call(tabsBar.querySelectorAll('[data-tab]'));
  var panels = {};
  tabBtns.forEach(function (b) { panels[b.getAttribute('data-tab')] = document.getElementById(b.getAttribute('data-tab')); });
  function showTab(name, scroll) {
    if (!panels[name]) name = 'profile';
    tabBtns.forEach(function (b) {
      var on = b.getAttribute('data-tab') === name;
      b.classList.toggle('on', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
      b.tabIndex = on ? 0 : -1;
    });
    Object.keys(panels).forEach(function (k) { panels[k].hidden = k !== name; });
    if (scroll) tabsBar.scrollIntoView({ behavior: 'smooth', block: 'start' });
    if (history.replaceState) history.replaceState(null, '', '#' + name);
  }
  tabsBar.hidden = false;
  tabBtns.forEach(function (b, i) {
    b.addEventListener('click', function () { showTab(b.getAttribute('data-tab'), false); });
    b.addEventListener('keydown', function (e) {
      var d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
      if (!d) return;
      var n = tabBtns[(i + d + tabBtns.length) % tabBtns.length];
      n.focus(); showTab(n.getAttribute('data-tab'), false);
    });
  });
  var hash = location.hash.replace('#', '');
  showTab(panels[hash] && !panelsBox.getAttribute('data-keep') ? hash : panelsBox.getAttribute('data-active'), false);

  [].slice.call(document.querySelectorAll('.ac-pw button')).forEach(function (b) {
    b.addEventListener('click', function () {
      var i = b.parentNode.querySelector('input'), show = i.type === 'password';
      i.type = show ? 'text' : 'password';
      b.setAttribute('aria-label', show ? 'পাসওয়ার্ড লুকান' : 'পাসওয়ার্ড দেখান');
      b.firstChild.className = show ? 'fa-solid fa-eye-slash' : 'fa-solid fa-eye';
    });
  });
  var n1 = document.getElementById('pNew'), n2 = document.getElementById('pNew2');
  var meter = document.getElementById('acMeter'), st = document.getElementById('acStrength'), mt = document.getElementById('acMatch');
  function strength() {
    var v = n1.value, s = 0;
    if (v.length >= 6) s++;
    if (v.length >= 10) s++;
    if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
    if (/\d/.test(v)) s++;
    if (/[^A-Za-z0-9]/.test(v)) s++;
    if (!v) { meter.style.width = '0'; st.textContent = ''; st.className = 'ac-hint'; return; }
    if (v.length < 6) { meter.style.width = '15%'; meter.style.background = '#ef4444'; st.textContent = 'খুব ছোট'; st.className = 'ac-hint bad'; return; }
    if (s <= 2) { meter.style.width = '35%'; meter.style.background = '#ef4444'; st.textContent = 'দুর্বল'; st.className = 'ac-hint bad'; }
    else if (s <= 3) { meter.style.width = '65%'; meter.style.background = '#f59e0b'; st.textContent = 'মাঝারি'; st.className = 'ac-hint mid'; }
    else { meter.style.width = '100%'; meter.style.background = '#16a34a'; st.textContent = 'শক্তিশালী'; st.className = 'ac-hint ok'; }
  }
  function match() {
    if (!n2.value) { mt.textContent = ''; mt.className = 'ac-hint'; return; }
    var ok = n1.value === n2.value;
    mt.textContent = ok ? 'মিলেছে' : 'মিলছে না';
    mt.className = 'ac-hint ' + (ok ? 'ok' : 'bad');
  }
  n1.addEventListener('input', function () { strength(); match(); });
  n2.addEventListener('input', match);
})();
</script>
<?php include __DIR__.'/includes/partials_footer.php'; ?>

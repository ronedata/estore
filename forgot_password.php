<?php
// forgot_password.php — গ্রাহক পাসওয়ার্ড রিসেটের অনুরোধ + নতুন পাসওয়ার্ড সেট
// রিসেট লিংক এই পেজে কখনো দেখানো হয় না (মোবাইল নম্বর গোপন নয় — দেখালে যে কেউ অন্যের অ্যাকাউন্ট দখল করতে পারত)।
// লিংক তৈরি করেন অ্যাডমিন (admin/customers.php); গ্রাহক যাচাইয়ের পর লিংক পান। এই পেজে শুধু লিংক খুলে নতুন পাসওয়ার্ড দেওয়া হয়।
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/customer_auth.php';
require_once __DIR__.'/includes/customer_guard.php';

if (current_customer()) { header('Location: '.BASE_URL.'/account_dashboard.php'); exit; }

$pdo = get_pdo();
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

$pageTitle = 'পাসওয়ার্ড রিসেট';
$errors = [];
$done   = '';

$step = isset($_GET['token']) && is_string($_GET['token']) ? 'reset' : 'request';
$tokenRow = null;
if ($step === 'reset') {
  $tokenRow = cg_reset_find(trim((string)$_GET['token']));
  if (!$tokenRow) $errors[] = 'লিংকটি সঠিক নয় বা মেয়াদ শেষ হয়েছে। আবার অনুরোধ করুন।';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_verify()) {
    $errors[] = 'সেশন মেয়াদোত্তীর্ণ। আবার চেষ্টা করুন।';
  } elseif (ps('action') === 'reset') {
    $tok = trim(ps('token'));
    $row = cg_reset_find($tok);
    $p1 = ps('password');
    $p2 = ps('password2');
    if (!$row) {
      $errors[] = 'লিংকটি সঠিক নয় বা মেয়াদ শেষ হয়েছে।';
    } elseif (strlen($p1) < 6) {
      $errors[] = 'পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে।';
    } elseif ($p1 !== $p2) {
      $errors[] = 'দুইবার লেখা পাসওয়ার্ড মিলছে না।';
    } else {
      try {
        $pdo->prepare("UPDATE customers SET password_hash=? WHERE id=?")
            ->execute([password_hash($p1, PASSWORD_DEFAULT), (int)$row['customer_id']]);
        cg_reset_consume((int)$row['id']);
        $done = 'পাসওয়ার্ড বদলানো হয়েছে। এখন লগইন করুন।';
        $step = 'success';
        $tokenRow = null;
      } catch (Throwable $e) {
        $errors[] = 'পাসওয়ার্ড বদলানো যায়নি। পরে চেষ্টা করুন।';
      }
    }
  }
}

$fpPhone = '';
try { $q = $pdo->prepare("SELECT value FROM settings WHERE `key`='store_phone' LIMIT 1"); $q->execute(); $fpPhone = trim((string)$q->fetchColumn()); } catch (Throwable $e) {}

include __DIR__.'/includes/partials_header.php';
?>
<div class="wrap" style="max-width:460px">
  <div style="text-align:center;margin:20px 0 22px">
    <div style="width:66px;height:66px;border-radius:50%;background:#f0edff;color:var(--primary-purple);display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-size:26px">
      <i class="fa-solid fa-key"></i>
    </div>
    <h2 style="font-size:1.15rem;font-weight:800">পাসওয়ার্ড রিসেট</h2>
    <p style="font-size:.82rem;color:var(--text-muted);margin-top:5px">
      পাসওয়ার্ড ভুলে গেলে দোকানে যোগাযোগ করুন। যাচাইয়ের পর আমরা আপনাকে একটি রিসেট লিংক দেব।
    </p>
  </div>

  <?php if ($errors): ?>
    <div class="notice err"><ul style="margin:0;padding-left:18px">
      <?php foreach ($errors as $e): ?><li><?php echo h($e); ?></li><?php endforeach; ?>
    </ul></div>
  <?php endif; ?>

  <?php if ($done): ?><div class="notice ok"><?php echo h($done); ?></div><?php endif; ?>


  <div class="card-box">
    <?php if ($step === 'success'): ?>
      <a class="btn-pill wide" href="<?php echo BASE_URL; ?>/account.php"><i class="fa-solid fa-right-to-bracket"></i> লগইন করুন</a>

    <?php elseif ($step === 'reset' && $tokenRow): ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?php echo h($_SESSION['csrf']); ?>">
        <input type="hidden" name="action" value="reset">
        <input type="hidden" name="token" value="<?php echo h(trim((string)$_GET['token'])); ?>">
        <div class="field">
          <label for="np">নতুন পাসওয়ার্ড</label>
          <input id="np" name="password" type="password" autocomplete="new-password" minlength="6" required>
          <div class="help">কমপক্ষে ৬ অক্ষর</div>
        </div>
        <div class="field">
          <label for="np2">আবার লিখুন</label>
          <input id="np2" name="password2" type="password" autocomplete="new-password" minlength="6" required>
        </div>
        <button class="btn-pill wide" type="submit"><i class="fa-solid fa-check"></i> পাসওয়ার্ড বদলান</button>
      </form>

    <?php else: ?>
      <div id="fpContact" style="text-align:center;font-size:.9rem;line-height:1.7">
        <p style="margin:0 0 10px">অনুগ্রহ করে নিচের নম্বরে যোগাযোগ করুন। আপনার পরিচয় যাচাই করে আমরা পাসওয়ার্ড রিসেটের লিংক পাঠাব।</p>
        <?php if ($fpPhone !== ''): ?>
          <a class="btn-pill wide" href="tel:<?php echo h(preg_replace('/[^0-9+]/', '', $fpPhone)); ?>"><i class="fa-solid fa-phone"></i> <?php echo h($fpPhone); ?></a>
        <?php else: ?>
          <a class="btn-pill wide" href="<?php echo BASE_URL; ?>/contact.php"><i class="fa-solid fa-envelope"></i> যোগাযোগ পেজে যান</a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <p style="text-align:center;font-size:.8rem;color:var(--text-muted);margin-bottom:20px">
    <a href="<?php echo BASE_URL; ?>/account.php" style="color:var(--primary-purple);font-weight:700">লগইনে ফিরে যান</a>
  </p>
</div>
<?php include __DIR__.'/includes/partials_footer.php'; ?>

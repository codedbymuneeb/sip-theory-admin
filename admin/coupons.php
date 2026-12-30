<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = $_POST['action'] ?? '';
    if ($act === 'add_coupon') {
        $code = strtoupper(preg_replace('/[^A-Z0-9\-]/i', '', (string)($_POST['code'] ?? '')));
        $pct = max(1, min(90, (int)($_POST['discount_percent'] ?? 10)));
        $min = max(0, (int)($_POST['min_order'] ?? 0));
        $exp = (string)($_POST['expiry_date'] ?? date('Y-m-d', strtotime('+30 days')));
        if ($code !== '') {
            $pdo->prepare("INSERT INTO coupons (code, discount_percent, min_order, expiry_date) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE discount_percent=VALUES(discount_percent), min_order=VALUES(min_order), expiry_date=VALUES(expiry_date)")->execute([$code, $pct, $min, $exp]);
            flash_set('ok', "Coupon $code saved.");
        }
    } elseif ($act === 'toggle_coupon') {
        $pdo->prepare("UPDATE coupons SET is_active = IF(is_active=1,0,1) WHERE id = ?")->execute([(int)$_POST['id']]);
    } elseif ($act === 'delete_coupon') {
        $pdo->prepare("DELETE FROM coupons WHERE id = ?")->execute([(int)$_POST['id']]);
    } elseif ($act === 'add_promo') {
        $badge = cleanText((string)($_POST['badge'] ?? 'OFFER'), 40);
        $title = cleanText((string)($_POST['title'] ?? ''), 120);
        $desc = cleanText((string)($_POST['description'] ?? ''), 255);
        if ($title !== '') {
            $pdo->prepare("INSERT INTO promotions (badge, title, description) VALUES (?, ?, ?)")->execute([$badge, $title, $desc]);
            flash_set('ok', 'Promotion added.');
        }
    } elseif ($act === 'delete_promo') {
        $pdo->prepare("DELETE FROM promotions WHERE id = ?")->execute([(int)$_POST['id']]);
    }
    header('Location: coupons.php');
    exit;
}

$coupons = $pdo->query("SELECT * FROM coupons ORDER BY id DESC")->fetchAll();
$promos = $pdo->query("SELECT * FROM promotions ORDER BY id DESC")->fetchAll();
$pageTitle = 'Offers & Coupons';
include __DIR__ . '/includes/header.php';
?>
<div class="panel">
  <h2 class="panel-title" style="margin-bottom:14px;">Create Discount Coupon</h2>
  <form method="POST" class="form-grid" style="align-items:end;">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_coupon">
    <div class="field"><label>Coupon Code</label><input name="code" required placeholder="SIP20"></div>
    <div class="field"><label>Discount (%)</label><input name="discount_percent" type="number" min="1" max="90" value="15"></div>
    <div class="field"><label>Min Order (PKR)</label><input name="min_order" type="number" min="0" value="1000"></div>
    <div class="field"><label>Expiry Date</label><input name="expiry_date" type="date" required value="<?= date('Y-m-d', strtotime('+30 days')) ?>"></div>
    <div><button class="btn btn-primary">+ Save Coupon</button></div>
  </form>
</div>
<div class="panel">
  <h2 class="panel-title" style="margin-bottom:14px;">Active Coupons</h2>
  <?php if (empty($coupons)): ?><p style="font-size:13px;color:var(--muted);">No coupons created yet.</p><?php else: ?>
  <div class="table-wrap"><table>
    <tr><th>Code</th><th>Discount</th><th>Min Order</th><th>Expiry</th><th>Status</th><th>Actions</th></tr>
    <?php foreach ($coupons as $c): ?>
      <tr>
        <td><strong><?= e($c['code']) ?></strong></td>
        <td><?= (int)$c['discount_percent'] ?>%</td>
        <td><?= fmt_rs($c['min_order']) ?></td>
        <td><?= e($c['expiry_date']) ?></td>
        <td><?= $c['is_active'] ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-muted">Inactive</span>' ?></td>
        <td>
          <form method="POST" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_coupon"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-outline btn-sm">Toggle</button></form>
          <form method="POST" class="inline-form" onsubmit="return confirmAction('Delete coupon?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete_coupon"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-danger btn-sm">Delete</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>
<div class="panel">
  <h2 class="panel-title" style="margin-bottom:14px;">Combo Offers & Promotional Banners</h2>
  <form method="POST" class="form-grid" style="align-items:end;margin-bottom:14px;">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_promo">
    <div class="field"><label>Badge</label><input name="badge" value="COMBO"></div>
    <div class="field"><label>Title</label><input name="title" required placeholder="2-Cup Duo Deal"></div>
    <div class="field"><label>Description</label><input name="description" required placeholder="Save on any 2 drinks"></div>
    <div><button class="btn btn-dark">+ Add Offer</button></div>
  </form>
  <?php foreach ($promos as $p): ?>
    <div style="border-top:1px solid var(--border);padding:10px 0;display:flex;justify-content:space-between;align-items:center;font-size:13px;">
      <div><span class="badge badge-dark"><?= e($p['badge']) ?></span> <strong><?= e($p['title']) ?></strong> — <?= e($p['description']) ?></div>
      <form method="POST" onsubmit="return confirmAction('Delete offer?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete_promo"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn btn-danger btn-sm">Delete</button></form>
    </div>
  <?php endforeach; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

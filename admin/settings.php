<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$rows = db()->query("SELECT setting_key, setting_value FROM store_settings")->fetchAll();
$s = [];
foreach ($rows as $r) $s[$r['setting_key']] = $r['setting_value'];
$pageTitle = 'Store Settings';
include __DIR__ . '/includes/header.php';
?>
<div class="panel">
  <h2 class="panel-title" style="margin-bottom:14px;">General Store Settings</h2>
  <form method="POST" action="actions/settings-actions.php">
    <?= csrf_field() ?>
    <div class="form-grid">
      <?php foreach ([
        ['store_name', 'Store Name'],
        ['contact_info', 'Contact Information'],
        ['store_location', 'Store Address'],
        ['opening_hours', 'Opening Hours'],
        ['delivery_charges', 'Delivery Charges (PKR)'],
        ['min_order_amount', 'Minimum Order Amount (PKR)'],
        ['delivery_info', 'Delivery Policy Text'],
        ['payment_methods', 'Payment Methods'],
        ['social_instagram', 'Instagram URL'],
        ['social_facebook', 'Facebook URL'],
        ['social_whatsapp', 'WhatsApp Number'],
      ] as [$key, $label]): ?>
        <div class="field"><label><?= e($label) ?></label><input name="<?= e($key) ?>" value="<?= e($s[$key] ?? '') ?>"></div>
      <?php endforeach; ?>
    </div>
    <button type="submit" class="btn btn-primary" style="margin-top:18px;">Save Store Settings</button>
  </form>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

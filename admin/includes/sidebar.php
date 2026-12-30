<?php
$current = basename($_SERVER['PHP_SELF']);
$nav = [
  ['dashboard.php',    '📊', 'Dashboard'],
  ['products.php',     '🥤', 'Products'],
  ['categories.php',   '🏷️', 'Categories'],
  ['orders.php',       '📦', 'Orders'],
  ['customers.php',    '👥', 'Customers'],
  ['inventory.php',    '📋', 'Inventory'],
  ['feedback.php',     '⭐', 'Feedback'],
  ['messages.php',     '✉️', 'Messages'],
  ['ai-assistant.php', '🤖', 'AI Assistant'],
  ['coupons.php',      '🎟️', 'Offers & Coupons'],
  ['reports.php',      '📈', 'Reports'],
  ['settings.php',     '⚙️', 'Store Settings'],
];
?>
<aside class="sidebar" id="sidebar">
  <div class="brand">
    <span class="brand-mark">SIP</span>
    <div>
      <div class="brand-name">SIP THEORY</div>
      <div class="brand-sub">Admin Console</div>
    </div>
  </div>
  <nav class="nav">
    <?php foreach ($nav as [$href, $icon, $label]): ?>
      <a href="<?= e($href) ?>" class="nav-link <?= $current === $href ? 'active' : '' ?>">
        <span class="nav-icon"><?= $icon ?></span>
        <span><?= e($label) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>
  <div class="sidebar-foot">
    <a href="http://localhost:3000" target="_blank" rel="noopener" class="nav-link">
      <span class="nav-icon">🌐</span>
      <span>View Storefront ↗</span>
    </a>
  </div>
</aside>

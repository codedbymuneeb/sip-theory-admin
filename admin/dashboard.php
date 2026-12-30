<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

if (isset($_POST['mark_all_read'])) {
    verify_csrf();
    $pdo->exec("UPDATE notifications SET is_read = 1 WHERE is_read = 0");
    flash_set('ok', 'All notifications marked as read.');
    header('Location: dashboard.php#notifications');
    exit;
}

$totalRevenue   = (int) $pdo->query("SELECT COALESCE(SUM(subtotal), 0) FROM orders WHERE status != 'Cancelled'")->fetchColumn();
$totalOrders    = (int) $pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$totalCustomers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'customer'")->fetchColumn();
$totalProducts  = (int) $pdo->query("SELECT COUNT(*) FROM flavours")->fetchColumn();
$pendingOrders  = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status IN ('Pending','Placed','Confirmed','Preparing','Out for Delivery')")->fetchColumn();
$doneOrders     = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'Delivered'")->fetchColumn();
$totalFeedback  = (int) $pdo->query("SELECT COUNT(*) FROM feedback")->fetchColumn();
$lowStockCount  = (int) $pdo->query("SELECT COUNT(*) FROM flavours WHERE stock_qty <= low_stock_threshold")->fetchColumn();

// Sales trend (last 7 days from real MySQL orders)
$dailyRows = $pdo->query("SELECT DATE(created_at) AS d, SUM(subtotal) AS total FROM orders WHERE status != 'Cancelled' GROUP BY DATE(created_at) ORDER BY d DESC LIMIT 7")->fetchAll();
$dailyRows = array_reverse($dailyRows);
$recentOrders = $pdo->query("SELECT order_code, customer_name, subtotal, status, created_at FROM orders ORDER BY id DESC LIMIT 6")->fetchAll();
$lowStock = $pdo->query("SELECT id, name, category, stock_qty, low_stock_threshold FROM flavours WHERE stock_qty <= low_stock_threshold ORDER BY stock_qty ASC")->fetchAll();
$notifications = $pdo->query("SELECT id, type, title, body, is_read, created_at FROM notifications ORDER BY id DESC LIMIT 10")->fetchAll();

$pageTitle = 'Dashboard Overview';
include __DIR__ . '/includes/header.php';
?>
<div class="kpi-grid">
  <div class="kpi-card dark"><div class="kpi-label">Total Revenue</div><div class="kpi-value"><?= fmt_rs($totalRevenue) ?></div><div class="kpi-sub">Excludes cancelled orders</div></div>
  <div class="kpi-card"><div class="kpi-label">Total Orders</div><div class="kpi-value"><?= $totalOrders ?></div><div class="kpi-sub"><?= $pendingOrders ?> active · <?= $doneOrders ?> delivered</div></div>
  <div class="kpi-card"><div class="kpi-label">Customers</div><div class="kpi-value"><?= $totalCustomers ?></div><div class="kpi-sub">Registered accounts</div></div>
  <div class="kpi-card"><div class="kpi-label">Products</div><div class="kpi-value"><?= $totalProducts ?></div><div class="kpi-sub">Drinks & ice creams</div></div>
  <div class="kpi-card"><div class="kpi-label">Pending Orders</div><div class="kpi-value"><?= $pendingOrders ?></div><div class="kpi-sub">Awaiting completion</div></div>
  <div class="kpi-card"><div class="kpi-label">Completed Orders</div><div class="kpi-value"><?= $doneOrders ?></div><div class="kpi-sub">Delivered successfully</div></div>
  <div class="kpi-card"><div class="kpi-label">Total Feedback</div><div class="kpi-value"><?= $totalFeedback ?></div><div class="kpi-sub">Customer reviews</div></div>
  <div class="kpi-card"><div class="kpi-label">Low Stock Items</div><div class="kpi-value" style="color:<?= $lowStockCount ? 'var(--danger)' : 'var(--ok)' ?>"><?= $lowStockCount ?></div><div class="kpi-sub">At or below threshold</div></div>
</div>

<div class="grid-2">
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">Sales Performance (Last 7 Active Days)</h2><a href="reports.php" class="btn btn-outline btn-sm">Full Reports →</a></div>
    <?php if (empty($dailyRows)): ?>
      <p style="font-size:13px;color:var(--muted);">No orders recorded yet. Real daily sales bars appear here as soon as orders are placed.</p>
    <?php else: ?>
      <canvas id="salesChart" height="170"></canvas>
    <?php endif; ?>
  </div>

  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">Low Stock Alerts</h2><a href="inventory.php" class="btn btn-outline btn-sm">Manage Stock →</a></div>
    <?php if (empty($lowStock)): ?>
      <p style="font-size:13px;color:var(--ok);font-weight:700;">All drinks and ice creams are well stocked.</p>
    <?php else: ?>
      <div class="table-wrap"><table>
        <tr><th>Product</th><th>Category</th><th>Stock</th><th>Threshold</th></tr>
        <?php foreach ($lowStock as $item): ?>
          <tr>
            <td><strong><?= e($item['name']) ?></strong></td>
            <td><?= e($item['category']) ?></td>
            <td><span class="badge badge-danger"><?= (int)$item['stock_qty'] ?></span></td>
            <td><?= (int)$item['low_stock_threshold'] ?></td>
          </tr>
        <?php endforeach; ?>
      </table></div>
    <?php endif; ?>
  </div>
</div>

<div class="panel">
  <div class="panel-head"><h2 class="panel-title">Recent Orders</h2><a href="orders.php" class="btn btn-primary btn-sm">View All Orders →</a></div>
  <?php if (empty($recentOrders)): ?>
    <p style="font-size:13px;color:var(--muted);">No orders placed yet.</p>
  <?php else: ?>
    <div class="table-wrap"><table>
      <tr><th>Order ID</th><th>Customer</th><th>Total</th><th>Status</th><th>Date</th></tr>
      <?php foreach ($recentOrders as $o): ?>
        <tr>
          <td><strong><?= e($o['order_code']) ?></strong></td>
          <td><?= e($o['customer_name']) ?></td>
          <td><?= fmt_rs($o['subtotal']) ?></td>
          <td><span class="badge badge-dark"><?= e($o['status']) ?></span></td>
          <td><?= e($o['created_at']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>

<div class="panel" id="notifications">
  <div class="panel-head">
    <h2 class="panel-title">Notifications</h2>
    <form method="POST"><?= csrf_field() ?><button name="mark_all_read" value="1" class="btn btn-outline btn-sm">Mark all read</button></form>
  </div>
  <?php if (empty($notifications)): ?>
    <p style="font-size:13px;color:var(--muted);">No notifications yet.</p>
  <?php else: ?>
    <div class="table-wrap"><table>
      <tr><th>Type</th><th>Title</th><th>Details</th><th>Time</th><th>State</th></tr>
      <?php foreach ($notifications as $n): ?>
        <tr>
          <td><span class="badge badge-muted"><?= e($n['type']) ?></span></td>
          <td><strong><?= e($n['title']) ?></strong></td>
          <td><?= e($n['body']) ?></td>
          <td><?= e($n['created_at']) ?></td>
          <td><?= $n['is_read'] ? '<span class="badge badge-muted">Read</span>' : '<span class="badge badge-warn">Unread</span>' ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>

<?php if (!empty($dailyRows)): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
new Chart(document.getElementById('salesChart'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_column($dailyRows, 'd')) ?>,
    datasets: [{
      label: 'Revenue (PKR)',
      data: <?= json_encode(array_map('intval', array_column($dailyRows, 'total'))) ?>,
      backgroundColor: '#C8E64A',
      borderColor: '#171311',
      borderWidth: 1,
      borderRadius: 8
    }]
  },
  options: { responsive: true, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
});
</script>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>

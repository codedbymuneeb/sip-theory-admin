<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

$q = trim((string) ($_GET['q'] ?? ''));
$stFilter = trim((string) ($_GET['status'] ?? ''));
$statuses = ['Pending', 'Confirmed', 'Preparing', 'Out for Delivery', 'Delivered', 'Cancelled'];

$sql = "SELECT * FROM orders WHERE 1=1";
$params = [];
if ($q !== '') { $sql .= " AND (order_code LIKE ? OR customer_name LIKE ? OR phone LIKE ?)"; $params = ["%$q%", "%$q%", "%$q%"]; }
if ($stFilter !== '') { $sql .= " AND status = ?"; $params[] = $stFilter; }
$sql .= " ORDER BY id DESC LIMIT 100";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

$itemsByOrder = [];
foreach ($orders as $o) {
    $is = $pdo->prepare("SELECT name, details, unit_price, qty FROM order_items WHERE order_id = ?");
    $is->execute([$o['id']]);
    $itemsByOrder[$o['id']] = $is->fetchAll();
}

$pageTitle = 'Order Management';
include __DIR__ . '/includes/header.php';
?>
<div class="panel">
  <div class="panel-head">
    <h2 class="panel-title">Customer Orders (<?= count($orders) ?>)</h2>
    <form method="GET" class="filter-bar" style="margin:0;">
      <input name="q" value="<?= e($q) ?>" placeholder="Search order ID / name / phone">
      <select name="status"><option value="">All Statuses</option>
        <?php foreach ($statuses as $st): ?><option <?= $stFilter === $st ? 'selected' : '' ?>><?= e($st) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-dark btn-sm">Filter</button>
    </form>
  </div>
  <?php if (empty($orders)): ?>
    <p style="font-size:13px;color:var(--muted);">No matching orders found.</p>
  <?php else: ?>
    <div class="table-wrap"><table>
      <tr><th>Order ID</th><th>Customer & Address</th><th>Items</th><th>Payment</th><th>Total</th><th>Status</th></tr>
      <?php foreach ($orders as $o): ?>
        <tr>
          <td><strong><?= e($o['order_code']) ?></strong><br><span style="font-size:11px;color:var(--muted);"><?= e($o['created_at']) ?></span></td>
          <td><strong><?= e($o['customer_name']) ?></strong><br><span style="font-size:11px;color:var(--muted);"><?= e($o['phone']) ?> · <?= e($o['address']) ?></span></td>
          <td style="font-size:12px;">
            <?php foreach ($itemsByOrder[$o['id']] as $it): ?>
              <div><?= (int)$it['qty'] ?>× <?= e($it['name']) ?> <span style="color:var(--muted);">(<?= fmt_rs($it['unit_price']) ?>)</span></div>
            <?php endforeach; ?>
          </td>
          <td style="font-size:12px;"><?= e($o['payment_method']) ?></td>
          <td><strong><?= fmt_rs($o['subtotal']) ?></strong></td>
          <td>
            <form method="POST" action="actions/order-actions.php" class="inline-form">
              <?= csrf_field() ?><input type="hidden" name="order_code" value="<?= e($o['order_code']) ?>">
              <select name="status" onchange="this.form.submit()" style="padding:5px 8px;border:1px solid var(--border);border-radius:8px;font-size:12px;font-weight:700;">
                <?php foreach ($statuses as $st): ?><option <?= $o['status'] === $st ? 'selected' : '' ?>><?= e($st) ?></option><?php endforeach; ?>
              </select>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

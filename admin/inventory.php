<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$items = db()->query("SELECT id, name, category, stock_qty, low_stock_threshold, is_available FROM flavours ORDER BY stock_qty ASC, name ASC")->fetchAll();
$pageTitle = 'Inventory Management';
include __DIR__ . '/includes/header.php';
?>
<div class="panel">
  <div class="panel-head"><h2 class="panel-title">Drinks & Ice Cream Stock Control</h2></div>
  <div class="table-wrap"><table>
    <tr><th>Product</th><th>Category</th><th>Status</th><th>Stock Quantity</th><th>Quick Actions</th></tr>
    <?php foreach ($items as $it): $low = $it['stock_qty'] <= $it['low_stock_threshold']; ?>
      <tr>
        <td><strong><?= e($it['name']) ?></strong></td>
        <td><?= e($it['category']) ?></td>
        <td>
          <?php if ((int)$it['stock_qty'] === 0 || !$it['is_available']): ?>
            <span class="badge badge-danger">Out of Stock</span>
          <?php elseif ($low): ?>
            <span class="badge badge-warn">Low Stock (≤ <?= (int)$it['low_stock_threshold'] ?>)</span>
          <?php else: ?>
            <span class="badge badge-ok">In Stock</span>
          <?php endif; ?>
        </td>
        <td>
          <form method="POST" action="actions/product-actions.php" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="action" value="stock"><input type="hidden" name="id" value="<?= e($it['id']) ?>">
            <input name="stock_qty" type="number" min="0" value="<?= (int)$it['stock_qty'] ?>" style="width:80px;padding:5px 8px;border:1px solid var(--border);border-radius:8px;">
            <button class="btn btn-primary btn-sm">Update</button>
          </form>
        </td>
        <td>
          <form method="POST" action="actions/product-actions.php" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="action" value="stock"><input type="hidden" name="id" value="<?= e($it['id']) ?>"><input type="hidden" name="stock_qty" value="0">
            <button class="btn btn-danger btn-sm">Mark Out of Stock</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

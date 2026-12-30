<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $name = cleanText((string) ($_POST['name'] ?? ''), 60);
        $desc = cleanText((string) ($_POST['description'] ?? ''), 200);
        $sort = max(0, (int) ($_POST['sort_order'] ?? 0));
        if ($name !== '') {
            $pdo->prepare("INSERT INTO categories (name, description, sort_order) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE description=VALUES(description), sort_order=VALUES(sort_order)")->execute([$name, $desc, $sort]);
            flash_set('ok', "Category '$name' saved.");
        }
    } elseif ($action === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE categories SET is_active = IF(is_active=1,0,1) WHERE id = ?")->execute([$id]);
        flash_set('ok', 'Category status updated.');
    } elseif ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$id]);
        flash_set('ok', 'Category deleted.');
    }
    header('Location: categories.php');
    exit;
}

$cats = $pdo->query("SELECT c.*, (SELECT COUNT(*) FROM flavours f WHERE f.category = c.name) AS product_count FROM categories c ORDER BY c.sort_order ASC, c.name ASC")->fetchAll();
$pageTitle = 'Categories';
include __DIR__ . '/includes/header.php';
?>
<div class="panel">
  <h2 class="panel-title" style="margin-bottom:14px;">Add / Update Category</h2>
  <form method="POST" class="form-grid" style="align-items:end;">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <div class="field"><label>Category Name</label><input name="name" required placeholder="e.g. Milkshakes"></div>
    <div class="field"><label>Description</label><input name="description" placeholder="Short description"></div>
    <div class="field"><label>Sort Order</label><input name="sort_order" type="number" value="6"></div>
    <div><button class="btn btn-primary">+ Save Category</button></div>
  </form>
</div>
<div class="panel">
  <h2 class="panel-title" style="margin-bottom:14px;">All Categories</h2>
  <div class="table-wrap"><table>
    <tr><th>Name</th><th>Description</th><th>Products</th><th>Status</th><th>Actions</th></tr>
    <?php foreach ($cats as $c): ?>
      <tr>
        <td><strong><?= e($c['name']) ?></strong></td>
        <td><?= e($c['description']) ?></td>
        <td><?= (int)$c['product_count'] ?></td>
        <td><?= $c['is_active'] ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-muted">Disabled</span>' ?></td>
        <td>
          <form method="POST" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-outline btn-sm">Toggle</button></form>
          <form method="POST" class="inline-form" onsubmit="return confirmAction('Delete this category?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-danger btn-sm">Delete</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

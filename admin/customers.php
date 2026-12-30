<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

$q = trim((string) ($_GET['q'] ?? ''));
$sql = "SELECT id, name, email, phone, status, created_at FROM users WHERE role = 'customer'";
$params = [];
if ($q !== '') { $sql .= " AND (name LIKE ? OR email LIKE ? OR phone LIKE ?)"; $params = ["%$q%", "%$q%", "%$q%"]; }
$sql .= " ORDER BY id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$customers = $stmt->fetchAll();

$pageTitle = 'Customer Management';
include __DIR__ . '/includes/header.php';
?>
<div class="panel">
  <div class="panel-head">
    <h2 class="panel-title">Registered Customers (<?= count($customers) ?>)</h2>
    <form method="GET" class="filter-bar" style="margin:0;">
      <input name="q" value="<?= e($q) ?>" placeholder="Search name or email...">
      <button class="btn btn-dark btn-sm">Search</button>
    </form>
  </div>
  <?php if (empty($customers)): ?>
    <p style="font-size:13px;color:var(--muted);">No registered customer accounts yet.</p>
  <?php else: ?>
    <div class="table-wrap"><table>
      <tr><th>Name</th><th>Email</th><th>Phone</th><th>Joined</th><th>Status</th><th>Action</th></tr>
      <?php foreach ($customers as $c): ?>
        <tr>
          <td><strong><?= e($c['name']) ?></strong></td>
          <td><?= e($c['email']) ?></td>
          <td><?= e($c['phone'] ?: '—') ?></td>
          <td><?= e($c['created_at']) ?></td>
          <td><?= $c['status'] === 'active' ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-danger">Blocked</span>' ?></td>
          <td>
            <form method="POST" action="actions/customer-actions.php" class="inline-form">
              <?= csrf_field() ?><input type="hidden" name="action" value="toggle_status"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
              <button class="btn btn-outline btn-sm"><?= $c['status'] === 'active' ? 'Block' : 'Unblock' ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $id = (int) ($_POST['id'] ?? 0);
    if (($_POST['action'] ?? '') === 'toggle') {
        $pdo->prepare("UPDATE feedback SET status = IF(status='visible','hidden','visible') WHERE id = ?")->execute([$id]);
        flash_set('ok', 'Review visibility updated.');
    } elseif (($_POST['action'] ?? '') === 'delete') {
        $pdo->prepare("DELETE FROM feedback WHERE id = ?")->execute([$id]);
        flash_set('ok', 'Review deleted.');
    }
    header('Location: feedback.php');
    exit;
}

$flavourFilter = trim((string) ($_GET['flavour'] ?? ''));
$flavours = $pdo->query("SELECT name FROM flavours ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
$sql = "SELECT * FROM feedback WHERE 1=1";
$params = [];
if ($flavourFilter !== '') { $sql .= " AND flavour = ?"; $params[] = $flavourFilter; }
$sql .= " ORDER BY id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$reviews = $stmt->fetchAll();

$avg = $pdo->query("SELECT ROUND(AVG(rating), 1) FROM feedback")->fetchColumn() ?: '—';
$pageTitle = 'Feedback & Reviews';
include __DIR__ . '/includes/header.php';
?>
<div class="kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,260px));">
  <div class="kpi-card dark"><div class="kpi-label">Average Rating</div><div class="kpi-value"><?= e((string)$avg) ?> ★</div></div>
  <div class="kpi-card"><div class="kpi-label">Total Reviews</div><div class="kpi-value"><?= count($reviews) ?></div></div>
</div>
<div class="panel">
  <div class="panel-head">
    <h2 class="panel-title">Customer Reviews</h2>
    <form method="GET" class="filter-bar" style="margin:0;">
      <select name="flavour"><option value="">All Products</option>
        <?php foreach ($flavours as $fl): ?><option <?= $flavourFilter === $fl ? 'selected' : '' ?>><?= e($fl) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-dark btn-sm">Filter</button>
    </form>
  </div>
  <?php if (empty($reviews)): ?>
    <p style="font-size:13px;color:var(--muted);">No reviews found.</p>
  <?php else: ?>
    <div class="table-wrap"><table>
      <tr><th>Customer</th><th>Product</th><th>Rating</th><th>Comment</th><th>Status</th><th>Actions</th></tr>
      <?php foreach ($reviews as $r): ?>
        <tr>
          <td><strong><?= e($r['author']) ?></strong><br><span style="font-size:11px;color:var(--muted);"><?= e($r['created_at']) ?></span></td>
          <td><?= e($r['flavour']) ?></td>
          <td style="color:#d97706;font-weight:900;"><?= str_repeat('★', (int)$r['rating']) ?></td>
          <td><?= e($r['comment']) ?></td>
          <td><?= $r['status'] === 'visible' ? '<span class="badge badge-ok">Visible</span>' : '<span class="badge badge-muted">Hidden</span>' ?></td>
          <td style="white-space:nowrap;">
            <form method="POST" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-outline btn-sm"><?= $r['status'] === 'visible' ? 'Hide' : 'Show' ?></button></form>
            <form method="POST" class="inline-form" onsubmit="return confirmAction('Delete this review?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-danger btn-sm">Delete</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

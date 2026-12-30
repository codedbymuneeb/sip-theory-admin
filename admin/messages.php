<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $id = (int) ($_POST['id'] ?? 0);
    if (($_POST['action'] ?? '') === 'toggle') {
        $pdo->prepare("UPDATE contact_messages SET status = IF(status='pending','resolved','pending') WHERE id = ?")->execute([$id]);
        flash_set('ok', 'Inquiry status updated.');
    } elseif (($_POST['action'] ?? '') === 'delete') {
        $pdo->prepare("DELETE FROM contact_messages WHERE id = ?")->execute([$id]);
        flash_set('ok', 'Message deleted.');
    }
    header('Location: messages.php');
    exit;
}

$messages = $pdo->query("SELECT * FROM contact_messages ORDER BY id DESC")->fetchAll();
$pageTitle = 'Contact Messages';
include __DIR__ . '/includes/header.php';
?>
<div class="panel">
  <h2 class="panel-title" style="margin-bottom:14px;">Customer Inquiries (<?= count($messages) ?>)</h2>
  <?php if (empty($messages)): ?>
    <p style="font-size:13px;color:var(--muted);">No contact messages yet.</p>
  <?php else: ?>
    <div class="table-wrap"><table>
      <tr><th>Sender</th><th>Subject</th><th>Message</th><th>Status</th><th>Actions</th></tr>
      <?php foreach ($messages as $m): ?>
        <tr>
          <td><strong><?= e($m['name']) ?></strong><br><span style="font-size:11px;color:var(--muted);"><?= e($m['email']) ?></span></td>
          <td><strong><?= e($m['subject']) ?></strong><br><span style="font-size:11px;color:var(--muted);"><?= e($m['created_at']) ?></span></td>
          <td><?= e($m['message']) ?></td>
          <td><?= $m['status'] === 'resolved' ? '<span class="badge badge-ok">Resolved</span>' : '<span class="badge badge-warn">Pending</span>' ?></td>
          <td style="white-space:nowrap;">
            <form method="POST" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn btn-primary btn-sm"><?= $m['status'] === 'resolved' ? 'Reopen' : 'Mark Resolved' ?></button></form>
            <form method="POST" class="inline-form" onsubmit="return confirmAction('Delete this message?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn btn-danger btn-sm">Delete</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

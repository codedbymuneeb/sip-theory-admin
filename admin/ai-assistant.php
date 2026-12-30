<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_faq') {
    verify_csrf();
    $q = cleanText((string) ($_POST['question'] ?? ''), 255);
    $a = cleanText((string) ($_POST['answer'] ?? ''), 1000);
    if ($q !== '' && $a !== '') {
        $pdo->prepare("INSERT INTO faqs (question, answer) VALUES (?, ?)")->execute([$q, $a]);
        flash_set('ok', 'FAQ added.');
    }
    header('Location: ai-assistant.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_faq') {
    verify_csrf();
    $pdo->prepare("DELETE FROM faqs WHERE id = ?")->execute([(int)($_POST['id'] ?? 0)]);
    flash_set('ok', 'FAQ deleted.');
    header('Location: ai-assistant.php');
    exit;
}

$sessions = $pdo->query("SELECT * FROM chat_sessions ORDER BY updated_at DESC LIMIT 20")->fetchAll();
foreach ($sessions as &$s) {
    $st = $pdo->prepare("SELECT role, message, intent, created_at FROM chat_messages WHERE session_id = ? ORDER BY id ASC LIMIT 30");
    $st->execute([$s['id']]);
    $s['messages'] = $st->fetchAll();
}
$faqs = $pdo->query("SELECT * FROM faqs ORDER BY id DESC")->fetchAll();
$settingsRows = $pdo->query("SELECT setting_key, setting_value FROM store_settings")->fetchAll();
$settings = [];
foreach ($settingsRows as $r) $settings[$r['setting_key']] = $r['setting_value'];
$logs = $pdo->query("SELECT * FROM ai_logs ORDER BY id DESC LIMIT 20")->fetchAll();
$apiConfigured = (getenv('GROQ_API_KEY') ?: '') !== '';

$pageTitle = 'AI Assistant Management';
include __DIR__ . '/includes/header.php';
?>
<div class="kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,260px));">
  <div class="kpi-card dark"><div class="kpi-label">AI Model Status</div><div class="kpi-value" style="font-size:20px;"><?= $apiConfigured ? 'Connected' : 'Not Set' ?></div><div class="kpi-sub">API key stays hidden on server</div></div>
  <div class="kpi-card"><div class="kpi-label">Total Sessions</div><div class="kpi-value"><?= count($sessions) ?></div></div>
  <div class="kpi-card"><div class="kpi-label">Unresolved Queries</div><div class="kpi-value"><?= count(array_filter($sessions, fn($x) => !empty($x['unresolved']))) ?></div></div>
  <div class="kpi-card"><div class="kpi-label">Saved FAQs</div><div class="kpi-value"><?= count($faqs) ?></div></div>
</div>

<div class="grid-2">
  <div class="panel">
    <h2 class="panel-title" style="margin-bottom:12px;">Store Info Used by SIP Assistant</h2>
    <form method="POST" action="actions/settings-actions.php" style="display:flex;flex-direction:column;gap:10px;">
      <?= csrf_field() ?><input type="hidden" name="redirect" value="ai">
      <?php foreach ([['store_location','Location'],['opening_hours','Opening Hours'],['delivery_info','Delivery Info'],['payment_methods','Payment Methods'],['contact_info','Contact Info']] as [$k,$lbl]): ?>
        <div class="field"><label><?= e($lbl) ?></label><input name="<?= e($k) ?>" value="<?= e($settings[$k] ?? '') ?>"></div>
      <?php endforeach; ?>
      <button class="btn btn-primary" style="align-self:flex-start;">Save AI Knowledge Base</button>
    </form>
  </div>

  <div class="panel">
    <h2 class="panel-title" style="margin-bottom:12px;">Manage FAQs</h2>
    <form method="POST" style="display:flex;flex-direction:column;gap:10px;margin-bottom:16px;">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_faq">
      <div class="field"><label>Question</label><input name="question" required placeholder="Do you offer oat milk?"></div>
      <div class="field"><label>Answer</label><textarea name="answer" rows="2" required placeholder="Yes! Oat and Almond milk are available on milk-based drinks."></textarea></div>
      <button class="btn btn-dark" style="align-self:flex-start;">+ Add FAQ</button>
    </form>
    <?php foreach ($faqs as $f): ?>
      <div style="border-top:1px solid var(--border);padding:10px 0;font-size:13px;display:flex;justify-content:space-between;gap:10px;">
        <div><strong><?= e($f['question']) ?></strong><br><span style="color:var(--muted);"><?= e($f['answer']) ?></span></div>
        <form method="POST" onsubmit="return confirmAction('Delete FAQ?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete_faq"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="btn btn-danger btn-sm">Delete</button></form>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="panel">
  <h2 class="panel-title" style="margin-bottom:14px;">Recent Customer Conversations</h2>
  <?php if (empty($sessions)): ?>
    <p style="font-size:13px;color:var(--muted);">No chatbot sessions logged in MySQL yet.</p>
  <?php else: ?>
    <?php foreach ($sessions as $s): ?>
      <div style="border:1px solid var(--border);border-radius:12px;padding:14px;margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;margin-bottom:8px;font-size:12px;">
          <strong><?= e($s['customer_name']) ?> — <?= e($s['session_token']) ?></strong>
          <?= $s['unresolved'] ? '<span class="badge badge-danger">Unresolved</span>' : '<span class="badge badge-ok">Handled</span>' ?>
        </div>
        <?php foreach ($s['messages'] as $m): ?>
          <p style="font-size:12px;margin:4px 0;"><strong style="text-transform:uppercase;"><?= e($m['role']) ?>:</strong> <?= e($m['message']) ?></p>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

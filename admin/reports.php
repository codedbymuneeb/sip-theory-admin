<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

// CSV export
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sip-theory-sales-report.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Order Code', 'Customer', 'Payment Method', 'Subtotal (PKR)', 'Status', 'Created At']);
    foreach ($pdo->query("SELECT order_code, customer_name, payment_method, subtotal, status, created_at FROM orders ORDER BY id DESC") as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

$daily   = (int) $pdo->query("SELECT COALESCE(SUM(subtotal),0) FROM orders WHERE DATE(created_at)=CURDATE() AND status!='Cancelled'")->fetchColumn();
$weekly  = (int) $pdo->query("SELECT COALESCE(SUM(subtotal),0) FROM orders WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND status!='Cancelled'")->fetchColumn();
$monthly = (int) $pdo->query("SELECT COALESCE(SUM(subtotal),0) FROM orders WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND status!='Cancelled'")->fetchColumn();
$bestDrinks = $pdo->query("SELECT oi.name, SUM(oi.qty) AS qty_sold, SUM(oi.qty * oi.unit_price) AS rev FROM order_items oi JOIN flavours f ON f.id = oi.flavour_id WHERE f.category != 'Ice Cream' GROUP BY oi.name ORDER BY qty_sold DESC LIMIT 5")->fetchAll();
$bestIce    = $pdo->query("SELECT oi.name, SUM(oi.qty) AS qty_sold, SUM(oi.qty * oi.unit_price) AS rev FROM order_items oi JOIN flavours f ON f.id = oi.flavour_id WHERE f.category = 'Ice Cream' GROUP BY oi.name ORDER BY qty_sold DESC LIMIT 5")->fetchAll();

$pageTitle = 'Reports & Analytics';
include __DIR__ . '/includes/header.php';
?>
<div class="kpi-grid">
  <div class="kpi-card dark"><div class="kpi-label">Today's Revenue</div><div class="kpi-value"><?= fmt_rs($daily) ?></div></div>
  <div class="kpi-card"><div class="kpi-label">Last 7 Days</div><div class="kpi-value"><?= fmt_rs($weekly) ?></div></div>
  <div class="kpi-card"><div class="kpi-label">Last 30 Days</div><div class="kpi-value"><?= fmt_rs($monthly) ?></div></div>
</div>
<div style="display:flex;gap:10px;margin-bottom:20px;">
  <a href="reports.php?export=csv" class="btn btn-primary">⬇ Export CSV Report</a>
  <button type="button" onclick="window.print()" class="btn btn-dark">🖨 Print / Save as PDF</button>
</div>
<div class="grid-2">
  <div class="panel">
    <h2 class="panel-title" style="margin-bottom:12px;">Best-Selling Drinks</h2>
    <?php if (empty($bestDrinks)): ?><p style="font-size:13px;color:var(--muted);">No drink sales yet.</p><?php else: ?>
    <table><tr><th>Drink</th><th>Units</th><th>Revenue</th></tr>
      <?php foreach ($bestDrinks as $d): ?><tr><td><strong><?= e($d['name']) ?></strong></td><td><?= (int)$d['qty_sold'] ?></td><td><?= fmt_rs($d['rev']) ?></td></tr><?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
  <div class="panel">
    <h2 class="panel-title" style="margin-bottom:12px;">Best-Selling Ice Creams</h2>
    <?php if (empty($bestIce)): ?><p style="font-size:13px;color:var(--muted);">No ice cream sales yet.</p><?php else: ?>
    <table><tr><th>Ice Cream</th><th>Units</th><th>Revenue</th></tr>
      <?php foreach ($bestIce as $d): ?><tr><td><strong><?= e($d['name']) ?></strong></td><td><?= (int)$d['qty_sold'] ?></td><td><?= fmt_rs($d['rev']) ?></td></tr><?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

<?php
require_once __DIR__ . '/../includes/auth.php';
require_admin_auth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../customers.php');
    exit;
}
verify_csrf();

$pdo = db();
$id = (int) ($_POST['id'] ?? 0);
$action = $_POST['action'] ?? '';

if ($id > 0 && $action === 'toggle_status') {
    $pdo->prepare("UPDATE users SET status = IF(status='active','blocked','active') WHERE id = ? AND role = 'customer'")->execute([$id]);
    flash_set('ok', 'Customer account status updated.');
}

header('Location: ../customers.php');
exit;

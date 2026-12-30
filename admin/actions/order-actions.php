<?php
require_once __DIR__ . '/../includes/auth.php';
require_admin_auth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../orders.php');
    exit;
}
verify_csrf();

$pdo = db();
$orderCode = cleanText((string) ($_POST['order_code'] ?? ''), 24);
$status = (string) ($_POST['status'] ?? '');
$allowed = ['Pending', 'Confirmed', 'Preparing', 'Out for Delivery', 'Delivered', 'Cancelled'];

if ($orderCode !== '' && in_array($status, $allowed, true)) {
    $pdo->prepare("UPDATE orders SET status = ? WHERE order_code = ?")->execute([$status, $orderCode]);
    flash_set('ok', "Order $orderCode updated to $status.");
} else {
    flash_set('error', 'Invalid order status.');
}

header('Location: ../orders.php');
exit;

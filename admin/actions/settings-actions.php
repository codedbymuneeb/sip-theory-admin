<?php
require_once __DIR__ . '/../includes/auth.php';
require_admin_auth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../settings.php');
    exit;
}
verify_csrf();

$pdo = db();
$allowed = [
    'store_name', 'store_location', 'opening_hours', 'delivery_info',
    'delivery_charges', 'min_order_amount', 'payment_methods',
    'contact_info', 'social_instagram', 'social_facebook', 'social_whatsapp',
];
$stmt = $pdo->prepare("INSERT INTO store_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
foreach ($allowed as $key) {
    if (isset($_POST[$key])) {
        $stmt->execute([$key, cleanText((string) $_POST[$key], 500)]);
    }
}
flash_set('ok', 'Store settings saved. SIP Assistant will use the updated info immediately.');
$back = ($_POST['redirect'] ?? '') === 'ai' ? '../ai-assistant.php' : '../settings.php';
header("Location: $back");
exit;

<?php
// Strict server-side admin role verification & CSRF protection
require_once __DIR__ . '/database.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . e($_SESSION['csrf_token']) . '">';
}

function verify_csrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        exit('Invalid security token (CSRF). Please refresh and try again.');
    }
}

function is_admin_logged_in(): bool {
    return !empty($_SESSION['admin_user_id']) && ($_SESSION['admin_user_role'] ?? '') === 'admin';
}

function require_admin_auth(): void {
    if (!is_admin_logged_in()) {
        header('Location: login.php');
        exit;
    }
    // Re-verify active admin role in MySQL on every request
    $stmt = db()->prepare("SELECT id, name, email, role, status FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['admin_user_id']]);
    $user = $stmt->fetch();
    if (!$user || $user['role'] !== 'admin' || $user['status'] !== 'active') {
        session_unset();
        session_destroy();
        header('Location: login.php?error=revoked');
        exit;
    }
    $_SESSION['admin_user_name'] = $user['name'];
    $_SESSION['admin_user_email'] = $user['email'];
}

function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

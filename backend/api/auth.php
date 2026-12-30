<?php
// GET/POST /backend/api/auth.php — Customer Login / Register / Logout / Session Check
require_once __DIR__ . '/../config.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!empty($_SESSION['user_id'])) {
        respond(200, [
            'authenticated' => true,
            'user' => [
                'name' => $_SESSION['user_name'] ?? '',
                'email' => $_SESSION['user_email'] ?? '',
            ],
        ]);
    }
    respond(200, ['authenticated' => false, 'user' => null]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed.']);
}

$data = readJson();
$action = (string) ($data['action'] ?? 'login');

if ($action === 'logout') {
    unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_email'], $_SESSION['user_role']);
    session_regenerate_id(true);
    respond(200, ['authenticated' => false, 'user' => null]);
}

checkRateLimit('auth_' . $action, 12, 60);

$email = strtolower(trim((string) ($data['email'] ?? '')));
$password = (string) ($data['password'] ?? '');
$name = cleanText((string) ($data['name'] ?? ''), 100);

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(400, ['error' => 'Please enter a valid email address.']);
}

$minLen = ($action === 'register') ? 6 : 4;
if (strlen($password) < $minLen) {
    respond(400, ['error' => "Password must be at least {$minLen} characters."]);
}

try {
    $pdo = db();
    if ($action === 'register') {
        if ($name === '') {
            respond(400, ['error' => 'Full name is required.']);
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
        $stmt->execute([$name, $email, $hash]);
        $userId = (int) $pdo->lastInsertId();

        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['user_name'] = $name;
        $_SESSION['user_email'] = $email;
        $_SESSION['user_role'] = 'customer';

        respond(201, ['user' => ['name' => $name, 'email' => $email]]);
    }

    if ($action !== 'login') {
        respond(400, ['error' => 'Unknown auth action.']);
    }

    try {
        $stmt = $pdo->prepare('SELECT id, name, email, password_hash, role, status FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
    } catch (PDOException $e) {
        // Fallback if admin_migration.sql has not been imported yet
        $stmt = $pdo->prepare('SELECT id, name, email, password_hash FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
    }
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        respond(401, ['error' => 'Invalid email or password.']);
    }
    if (isset($user['status']) && $user['status'] !== 'active') {
        respond(403, ['error' => 'This account has been blocked. Please contact support.']);
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role'] = $user['role'] ?? 'customer';

    respond(200, ['user' => ['name' => $user['name'], 'email' => $user['email']]]);
} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        respond(409, ['error' => 'An account with this email already exists.']);
    }
    error_log('SIP Auth DB error: ' . $e->getMessage());
    respond(500, ['error' => 'Auth database error.']);
}

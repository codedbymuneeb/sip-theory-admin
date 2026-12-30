<?php
// GET/POST /backend/api/admin.php — Authenticated Admin Dashboard API
require_once __DIR__ . '/../config.php';

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = readJson();
    $action = (string) ($data['action'] ?? '');

    if ($action === 'login') {
        checkRateLimit('admin_login', 10, 60);
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $password = (string) ($data['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            respond(400, ['error' => 'Valid email and password required.']);
        }

        // 1. Prefer database admin users (password_hash verified)
        $authenticated = false;
        $adminName = 'Admin';
        try {
            $stmt = $pdo->prepare("SELECT id, name, email, password_hash, role, status FROM users WHERE email = ? AND role = 'admin' LIMIT 1");
            $stmt->execute([$email]);
            $row = $stmt->fetch();
            if ($row && $row['status'] === 'active' && password_verify($password, $row['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['is_admin'] = true;
                $_SESSION['admin_email'] = $row['email'];
                $_SESSION['admin_user_id'] = (int) $row['id'];
                $_SESSION['admin_user_role'] = 'admin';
                $_SESSION['admin_user_name'] = $row['name'];
                $authenticated = true;
                $adminName = $row['name'];
            }
        } catch (PDOException $e) {
            // Table schema may not yet include role/status columns
        }

        // 2. Fallback to env-configured credentials ONLY (no hardcoded password fallback!)
        if (!$authenticated) {
            $expectedEmail = strtolower(trim(getenv('SIP_ADMIN_EMAIL') ?: ''));
            $expectedPass = (string) (getenv('SIP_ADMIN_PASS') ?: '');
            if ($expectedEmail !== '' && $expectedPass !== '' && $email === $expectedEmail && hash_equals($expectedPass, $password)) {
                session_regenerate_id(true);
                $_SESSION['is_admin'] = true;
                $_SESSION['admin_email'] = $email;
                $_SESSION['admin_user_role'] = 'admin';
                $authenticated = true;
            }
        }

        if ($authenticated) {
            respond(200, ['authenticated' => true, 'email' => $email, 'name' => $adminName]);
        }
        respond(401, ['error' => 'Invalid admin credentials.']);
    }

    if ($action === 'logout') {
        unset($_SESSION['is_admin'], $_SESSION['admin_email'], $_SESSION['admin_user_id'], $_SESSION['admin_user_role'], $_SESSION['admin_user_name']);
        session_regenerate_id(true);
        respond(200, ['authenticated' => false]);
    }

    requireAdmin();

    if ($action === 'update_settings') {
        $settings = $data['settings'] ?? [];
        if (!is_array($settings)) {
            respond(400, ['error' => 'Invalid settings payload.']);
        }
        $allowed = [
            'store_name', 'store_location', 'opening_hours', 'delivery_info',
            'delivery_charges', 'min_order_amount', 'payment_methods',
            'contact_info', 'social_instagram', 'social_facebook', 'social_whatsapp',
        ];
        $stmt = $pdo->prepare('INSERT INTO store_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($allowed as $key) {
            if (isset($settings[$key])) {
                $stmt->execute([$key, cleanText((string) $settings[$key], 500)]);
            }
        }
        respond(200, ['saved' => true]);
    }

    if ($action === 'mark_read') {
        $pdo->exec('UPDATE notifications SET is_read = 1 WHERE is_read = 0');
        respond(200, ['ok' => true]);
    }

    if ($action === 'update_order_status') {
        $code = cleanText((string) ($data['orderCode'] ?? ''), 24);
        $status = (string) ($data['status'] ?? '');
        $allowedStatuses = ['Pending', 'Placed', 'Confirmed', 'Preparing', 'Out for Delivery', 'Delivered', 'Cancelled'];
        if (!in_array($status, $allowedStatuses, true)) {
            respond(400, ['error' => 'Invalid order status.']);
        }
        $stmt = $pdo->prepare('UPDATE orders SET status = ? WHERE order_code = ?');
        $stmt->execute([$status, $code]);
        respond(200, ['updated' => true]);
    }

    respond(400, ['error' => 'Unknown admin action.']);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['check'] ?? '') === '1') {
        $ok = !empty($_SESSION['is_admin']) || (!empty($_SESSION['admin_user_id']) && ($_SESSION['admin_user_role'] ?? '') === 'admin');
        respond(200, ['authenticated' => $ok, 'email' => $_SESSION['admin_email'] ?? $_SESSION['admin_user_email'] ?? null]);
    }

    requireAdmin();

    try {
        $inquiries = $pdo->query('SELECT id, name, email, subject, message, created_at AS createdAt FROM contact_messages ORDER BY id DESC LIMIT 30')->fetchAll();
        $feedback = $pdo->query('SELECT id, author, flavour, rating, comment, created_at AS createdAt FROM feedback ORDER BY id DESC LIMIT 30')->fetchAll();
        $avgRating = $pdo->query('SELECT ROUND(AVG(rating), 1) AS avgRating, COUNT(*) AS total FROM feedback')->fetch();
        $notifications = $pdo->query('SELECT id, type, title, body, is_read AS isRead, created_at AS createdAt FROM notifications ORDER BY id DESC LIMIT 30')->fetchAll();
        $cancellations = $pdo->query('SELECT id, order_code AS orderCode, reason, status, created_at AS createdAt FROM order_cancellations ORDER BY id DESC LIMIT 20')->fetchAll();
        $orders = $pdo->query('SELECT order_code AS orderCode, customer_name AS customerName, subtotal, status, created_at AS createdAt FROM orders ORDER BY id DESC LIMIT 25')->fetchAll();
        $sessions = $pdo->query('SELECT id, session_token AS sessionToken, customer_name AS customerName, unresolved, updated_at AS updatedAt FROM chat_sessions ORDER BY updated_at DESC LIMIT 20')->fetchAll();

        foreach ($sessions as &$s) {
            $mStmt = $pdo->prepare('SELECT role, message, intent, created_at AS createdAt FROM chat_messages WHERE session_id = ? ORDER BY id ASC LIMIT 30');
            $mStmt->execute([$s['id']]);
            $s['messages'] = $mStmt->fetchAll();
        }

        $settingsRows = $pdo->query('SELECT setting_key, setting_value FROM store_settings')->fetchAll();
        $settings = [];
        foreach ($settingsRows as $r) {
            $settings[$r['setting_key']] = $r['setting_value'];
        }

        respond(200, [
            'inquiries' => $inquiries,
            'feedback' => $feedback,
            'ratingSummary' => $avgRating,
            'notifications' => $notifications,
            'cancellations' => $cancellations,
            'orders' => $orders,
            'conversations' => $sessions,
            'settings' => $settings,
        ]);
    } catch (Throwable $e) {
        error_log('SIP Admin API error: ' . $e->getMessage());
        respond(500, ['error' => 'Could not load admin dashboard data.']);
    }
}

respond(405, ['error' => 'Method not allowed.']);

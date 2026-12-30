<?php
require_once __DIR__ . '/includes/auth.php';

if (is_admin_logged_in()) {
    header('Location: dashboard.php');
    exit;
}

$pdo = db();
$adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
$setupMode = ($adminCount === 0);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');

    if ($setupMode) {
        $name = cleanText((string) ($_POST['name'] ?? ''), 100);
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            $error = 'Enter your name, a valid email, and a password of at least 8 characters.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, status) VALUES (?, ?, ?, 'admin', 'active')");
            $stmt->execute([$name, $email, $hash]);
            $newId = (int) $pdo->lastInsertId();
            session_regenerate_id(true);
            $_SESSION['admin_user_id'] = $newId;
            $_SESSION['admin_user_role'] = 'admin';
            $_SESSION['admin_user_name'] = $name;
            $_SESSION['admin_user_email'] = $email;
            flash_set('ok', 'Admin account created securely. Welcome to SIP THEORY Admin!');
            header('Location: dashboard.php');
            exit;
        }
    } else {
        $stmt = $pdo->prepare("SELECT id, name, email, password_hash, role, status FROM users WHERE email = ? AND role = 'admin' LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if (!$user || $user['status'] !== 'active' || !password_verify($password, $user['password_hash'])) {
            $error = 'Invalid admin email or password.';
        } else {
            session_regenerate_id(true);
            $_SESSION['admin_user_id'] = (int) $user['id'];
            $_SESSION['admin_user_role'] = 'admin';
            $_SESSION['admin_user_name'] = $user['name'];
            $_SESSION['admin_user_email'] = $user['email'];
            header('Location: dashboard.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $setupMode ? 'Create Admin Account' : 'Admin Login' ?> — SIP THEORY</title>
  <link rel="stylesheet" href="assets/css/admin.css">
</head>
<body>
<div class="auth-page">
  <div class="auth-card">
    <div style="display:flex;align-items:center;gap:10px;">
      <span class="brand-mark">SIP</span>
      <span class="eyebrow">SIP THEORY · Staff Only</span>
    </div>
    <h1><?= $setupMode ? 'Create First Admin' : 'Admin Login' ?></h1>
    <p class="lead">
      <?= $setupMode
        ? 'No admin account exists in MySQL yet. Create the first secure admin account to unlock the dashboard.'
        : 'Sign in with your administrator account to manage SIP THEORY.' ?>
    </p>
    <?php if ($error): ?>
      <div class="alert alert-error"><?= e($error) ?></div>
    <?php endif; ?>
    <form method="POST" style="display:flex;flex-direction:column;gap:14px;">
      <?= csrf_field() ?>
      <?php if ($setupMode): ?>
        <div class="field">
          <label for="name">Full Name</label>
          <input id="name" name="name" type="text" required placeholder="Store Administrator">
        </div>
      <?php endif; ?>
      <div class="field">
        <label for="email">Admin Email</label>
        <input id="email" name="email" type="email" required placeholder="you@domain.com">
      </div>
      <div class="field">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" required minlength="<?= $setupMode ? 8 : 1 ?>" placeholder="••••••••">
      </div>
      <button type="submit" class="btn btn-dark" style="width:100%;padding:12px;margin-top:4px;">
        <?= $setupMode ? 'Create Admin & Enter Dashboard →' : 'Sign In →' ?>
      </button>
    </form>
  </div>
</div>
</body>
</html>

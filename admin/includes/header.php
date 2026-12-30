<?php
$pageTitle = $pageTitle ?? 'Dashboard';
$unreadAlerts = (int) db()->query("SELECT COUNT(*) FROM notifications WHERE is_read = 0")->fetchColumn();
$flash = flash_get();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?> — SIP THEORY Admin</title>
  <link rel="stylesheet" href="assets/css/admin.css">
</head>
<body>
<div class="layout">
  <?php include __DIR__ . '/sidebar.php'; ?>
  <div class="main">
    <header class="topbar">
      <div class="topbar-left">
        <button class="menu-toggle" type="button" onclick="toggleSidebar()" aria-label="Toggle Menu">☰</button>
        <div>
          <p class="eyebrow">SIP THEORY · Staff Portal</p>
          <h1 class="page-title"><?= e($pageTitle) ?></h1>
        </div>
      </div>
      <div class="topbar-right">
        <a href="dashboard.php#notifications" class="pill-badge" title="Unread Alerts">
          🔔 Alerts <span class="badge-count"><?= $unreadAlerts ?></span>
        </a>
        <div class="admin-chip">
          <span class="avatar"><?= e(strtoupper(substr($_SESSION['admin_user_name'] ?? 'A', 0, 1))) ?></span>
          <span><?= e($_SESSION['admin_user_name'] ?? 'Admin') ?></span>
        </div>
        <a href="logout.php" class="btn btn-outline btn-sm">Logout</a>
      </div>
    </header>
    <main class="content">
      <?php if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['msg']) ?></div>
      <?php endif; ?>

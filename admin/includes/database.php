<?php
// Reuses existing backend/config.php PDO connection securely — no duplicate credentials.
require_once __DIR__ . '/../../backend/config.php';

// Override JSON header set by backend/config.php for HTML admin pages
if (!defined('ADMIN_JSON_MODE')) {
    header('Content-Type: text/html; charset=utf-8');
}

function e(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmt_rs(int|float $n): string {
    return 'Rs ' . number_format((float) $n, 0);
}

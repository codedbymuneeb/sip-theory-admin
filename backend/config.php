<?php
// SIP THEORY — XAMPP MySQL + Secure Session + Env Configuration

$envFile = __DIR__ . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (!isset($_ENV[$k])) {
            $_ENV[$k] = $v;
            putenv("$k=$v");
        }
    }
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOriginsEnv = getenv('SIP_ALLOWED_ORIGINS') ?: '';
$allowedOrigins = array_filter(array_map('trim', array_merge([
    'http://localhost:3000',
    'http://127.0.0.1:3000',
    'http://localhost',
    'http://127.0.0.1',
], explode(',', $allowedOriginsEnv))));

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 86400,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

define('DB_HOST', getenv('SIP_DB_HOST') ?: '127.0.0.1');
define('DB_NAME', getenv('SIP_DB_NAME') ?: 'sip_theory');
define('DB_USER', getenv('SIP_DB_USER') ?: 'root');
define('DB_PASS', getenv('SIP_DB_PASS') ?: '');

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function respond(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function readJson(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        respond(400, ['error' => 'Invalid JSON body.']);
    }
    return $data;
}

function cleanText(string $text, int $maxLen = 1000): string {
    $text = strip_tags(trim($text));
    return mb_substr($text, 0, $maxLen);
}

function checkRateLimit(string $bucket, int $maxRequests = 20, int $windowSec = 60): void {
    $now = time();
    $_SESSION['rate'][$bucket] = array_values(array_filter(
        $_SESSION['rate'][$bucket] ?? [],
        fn($t) => ($now - $t) < $windowSec
    ));
    if (count($_SESSION['rate'][$bucket]) >= $maxRequests) {
        respond(429, ['error' => 'Too many requests. Please wait a moment and try again.']);
    }
    $_SESSION['rate'][$bucket][] = $now;
}

function requireAdmin(): void {
    $isLegacyAdmin = !empty($_SESSION['is_admin']);
    $isRoleAdmin = !empty($_SESSION['admin_user_id']) && ($_SESSION['admin_user_role'] ?? '') === 'admin';
    if (!$isLegacyAdmin && !$isRoleAdmin) {
        respond(401, ['error' => 'Admin authentication required.']);
    }
}

function logAiEvent(string $sessionToken, string $eventType, string $message): void {
    try {
        $allowed = ['request', 'error', 'rate_limit'];
        $type = in_array($eventType, $allowed, true) ? $eventType : 'request';
        $stmt = db()->prepare('INSERT INTO ai_logs (session_token, event_type, message) VALUES (?, ?, ?)');
        $stmt->execute([cleanText($sessionToken, 64), $type, cleanText($message, 255)]);
    } catch (Throwable $e) {
        // Silently ignore if ai_logs table has not been migrated yet
    }
}

<?php
// POST /backend/api/newsletter.php — Save demo newsletter email to MySQL
require_once __DIR__ . '/../config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed.']);
}

checkRateLimit('newsletter_post', 10, 60);

$data = readJson();
$email = strtolower(trim((string) ($data['email'] ?? '')));

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 180) {
    respond(400, ['error' => 'Please enter a valid email address.']);
}

try {
    $stmt = db()->prepare('INSERT INTO newsletter_subscribers (email) VALUES (?)');
    $stmt->execute([$email]);
    respond(201, ['saved' => true, 'message' => 'Subscribed! Saved to demo database.']);
} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        respond(200, ['saved' => true, 'duplicate' => true, 'message' => 'You are already subscribed in our demo database.']);
    }
    error_log('SIP Newsletter error: ' . $e->getMessage());
    respond(500, ['error' => 'Could not save email. Check MySQL connection.']);
}

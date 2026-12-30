<?php
// POST /backend/api/contact.php — Contact Us form
require_once __DIR__ . '/../config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed.']);
}

checkRateLimit('contact_post', 10, 60);

$data = readJson();
$name = cleanText((string) ($data['name'] ?? ''), 100);
$email = strtolower(trim((string) ($data['email'] ?? '')));
$subject = cleanText((string) ($data['subject'] ?? 'General Inquiry'), 140) ?: 'General Inquiry';
$message = cleanText((string) ($data['message'] ?? ''), 2000);

if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $message === '') {
    respond(400, ['error' => 'Please enter your name, valid email, and message.']);
}

try {
    $pdo = db();
    $stmt = $pdo->prepare('INSERT INTO contact_messages (name, email, subject, message) VALUES (?, ?, ?, ?)');
    $stmt->execute([$name, $email, $subject, $message]);
    $pdo->prepare('INSERT INTO notifications (type, title, body) VALUES (?, ?, ?)')->execute([
        'inquiry',
        "New Inquiry: " . mb_substr($subject, 0, 100),
        "{$name} ({$email})",
    ]);
    respond(201, ['saved' => true, 'message' => 'Message sent! Our demo team received your note.']);
} catch (Throwable $e) {
    error_log('SIP Contact POST error: ' . $e->getMessage());
    respond(500, ['error' => 'Could not send message.']);
}

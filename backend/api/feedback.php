<?php
// GET/POST /backend/api/feedback.php — Customer ratings & reviews
require_once __DIR__ . '/../config.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $pdo = db();
        try {
            $rows = $pdo->query(
                "SELECT id, author, flavour, rating, comment, created_at AS createdAt
                 FROM feedback WHERE status = 'visible' ORDER BY id DESC LIMIT 12"
            )->fetchAll();
        } catch (PDOException $e) {
            // Fallback if admin_migration.sql has not been imported yet
            $rows = $pdo->query(
                'SELECT id, author, flavour, rating, comment, created_at AS createdAt
                 FROM feedback ORDER BY id DESC LIMIT 12'
            )->fetchAll();
        }
        respond(200, ['reviews' => $rows]);
    } catch (Throwable $e) {
        error_log('SIP Feedback GET error: ' . $e->getMessage());
        respond(500, ['error' => 'Could not load reviews.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed.']);
}

checkRateLimit('feedback_post', 10, 60);

$data = readJson();
$author = cleanText((string) ($data['author'] ?? ''), 80);
$flavour = cleanText((string) ($data['flavour'] ?? 'General'), 80) ?: 'General';
$rating = (int) ($data['rating'] ?? 5);
$comment = cleanText((string) ($data['comment'] ?? ''), 1000);

if ($author === '' || $comment === '' || $rating < 1 || $rating > 5) {
    respond(400, ['error' => 'Name, rating (1-5), and comment are required.']);
}

try {
    $pdo = db();
    $stmt = $pdo->prepare('INSERT INTO feedback (author, flavour, rating, comment) VALUES (?, ?, ?, ?)');
    $stmt->execute([$author, $flavour, $rating, $comment]);
    $pdo->prepare('INSERT INTO notifications (type, title, body) VALUES (?, ?, ?)')->execute([
        'feedback',
        "New {$rating}★ Review on {$flavour}",
        "{$author}: " . mb_substr($comment, 0, 120),
    ]);
    respond(201, ['saved' => true, 'message' => 'Thank you for your feedback!']);
} catch (Throwable $e) {
    error_log('SIP Feedback POST error: ' . $e->getMessage());
    respond(500, ['error' => 'Could not save feedback.']);
}

<?php
// POST /backend/api/reservations.php — Save demo table reservation to MySQL
require_once __DIR__ . '/../config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed.']);
}

checkRateLimit('reservation_post', 10, 60);

$data = readJson();
$name = cleanText((string) ($data['name'] ?? ''), 100);
$phone = cleanText((string) ($data['phone'] ?? ''), 40);
$date = trim((string) ($data['date'] ?? ''));
$time = cleanText((string) ($data['time'] ?? ''), 20);
$guests = (int) ($data['guests'] ?? 2);
$notes = cleanText((string) ($data['notes'] ?? ''), 255);

if ($name === '' || $phone === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $time === '' || $guests < 1 || $guests > 20) {
    respond(400, ['error' => 'Please complete all reservation fields with a valid date (1-20 guests).']);
}

try {
    $code = 'TBL-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $stmt = db()->prepare(
        'INSERT INTO reservations (reservation_code, guest_name, phone, reserve_date, reserve_time, guests, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $code,
        $name,
        $phone,
        $date,
        $time,
        $guests,
        $notes !== '' ? $notes : null,
    ]);

    respond(201, [
        'reservationCode' => $code,
        'message' => 'Demo table reserved in MySQL.',
    ]);
} catch (Throwable $e) {
    error_log('SIP Reservation error: ' . $e->getMessage());
    respond(500, ['error' => 'Could not save reservation. Check MySQL connection.']);
}

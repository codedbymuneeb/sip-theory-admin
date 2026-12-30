<?php
// GET/POST /backend/api/chat.php — SIP Assistant (Fast Cart Engine + Resilient Groq LLM Fallback)
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/order_assistant.php';

$pdo = db();
ensure_assistant_tables($pdo);

// Cryptographic server-side anonymous visitor ID (never uses IP address)
function ensure_visitor_session(): array {
    $isNewVisitor = false;
    $cookieVid = isset($_COOKIE['sip_visitor_id']) ? preg_replace('/[^a-f0-9]/', '', strtolower((string) $_COOKIE['sip_visitor_id'])) : '';
    $sessVid = isset($_SESSION['sip_visitor_id']) ? preg_replace('/[^a-f0-9]/', '', strtolower((string) $_SESSION['sip_visitor_id'])) : '';

    if ($sessVid !== '' && strlen($sessVid) === 32) {
        $visitorId = $sessVid;
    } elseif ($cookieVid !== '' && strlen($cookieVid) === 32) {
        $visitorId = $cookieVid;
        $_SESSION['sip_visitor_id'] = $visitorId;
    } else {
        $visitorId = bin2hex(random_bytes(16));
        $_SESSION['sip_visitor_id'] = $visitorId;
        $isNewVisitor = true;
    }

    if (!headers_sent()) {
        setcookie('sip_visitor_id', $visitorId, [
            'expires' => time() + 86400 * 30,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    return ['visitorId' => $visitorId, 'isNewVisitor' => $isNewVisitor];
}

function create_new_conversation(PDO $pdo, string $visitorId, ?int $userId = null, string $customerName = 'Guest'): array {
    // Deactivate previous active conversations for this visitor WITHOUT deleting orders or customer data
    try {
        $pdo->prepare('UPDATE chat_sessions SET is_active = 0 WHERE visitor_id = ? AND is_active = 1')->execute([$visitorId]);
    } catch (PDOException $e) {}

    $convId = 'conv_' . bin2hex(random_bytes(12));
    try {
        $ins = $pdo->prepare(
            'INSERT INTO chat_sessions (session_token, visitor_id, conversation_id, is_active, user_id, customer_name)
             VALUES (?, ?, ?, 1, ?, ?)'
        );
        $ins->execute([$convId, $visitorId, $convId, $userId, $customerName ?: 'Guest']);
        $sid = (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        // Fallback if migration columns are not yet imported
        $ins = $pdo->prepare('INSERT INTO chat_sessions (session_token, customer_name) VALUES (?, ?)');
        $ins->execute([$convId, $customerName ?: 'Guest']);
        $sid = (int) $pdo->lastInsertId();
    }

    $st = $pdo->prepare('SELECT * FROM chat_sessions WHERE id = ? LIMIT 1');
    $st->execute([$sid]);
    return $st->fetch() ?: ['id' => $sid, 'session_token' => $convId, 'conversation_id' => $convId, 'visitor_id' => $visitorId, 'customer_name' => $customerName];
}

function verify_session_ownership(array $sessionRow, string $visitorId, ?int $userId): bool {
    $rowVisitor = (string) ($sessionRow['visitor_id'] ?? '');
    $rowUserId = !empty($sessionRow['user_id']) ? (int) $sessionRow['user_id'] : null;

    // Strict check: if visitor_id is recorded on the row, caller MUST match it (or be the same authenticated user)
    if ($rowVisitor !== '') {
        if (hash_equals($rowVisitor, $visitorId)) {
            return true;
        }
        if ($userId && $rowUserId && $userId === $rowUserId) {
            return true;
        }
        return false;
    }

    // Legacy row without visitor_id: only allow if same authenticated user_id
    if ($rowUserId !== null) {
        return $userId !== null && $userId === $rowUserId;
    }

    // Never expose unclaimed legacy conversations to a random visitor
    return false;
}

$visitorMeta = ensure_visitor_session();
$visitorId = $visitorMeta['visitorId'];
$isNewVisitor = $visitorMeta['isNewVisitor'];
$sessionUserId = !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

function call_groq_with_fallback(string $apiKey, string $primaryModel, array $messages, string $sessionToken): array {
    $candidates = array_values(array_unique(array_filter([
        trim($primaryModel),
        'llama-3.3-70b-versatile',
        'llama-3.1-8b-instant',
    ])));

    $lastHttp = 0;
    $lastErr = '';

    foreach ($candidates as $model) {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => 0.3,
            'max_completion_tokens' => 380,
            'top_p' => 0.9,
        ];
        // Only send reasoning_effort for models that support it
        if (str_contains(strtolower($model), 'qwen')) {
            $payload['reasoning_effort'] = 'none';
        }

        // Single fast attempt per fallback model so total time stays well under proxy timeout
        $maxAttempts = ($model === trim($primaryModel)) ? 2 : 1;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $apiKey,
                ],
                CURLOPT_POSTFIELDS => json_encode($payload),
            ]);
            $rawResp = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            $lastHttp = $httpCode;
            $lastErr = $curlErr;

            if ($rawResp !== false && $httpCode >= 200 && $httpCode < 300) {
                $decoded = json_decode($rawResp, true);
                $content = $decoded['choices'][0]['message']['content'] ?? '';
                if (is_string($content) && trim($content) !== '') {
                    return ['ok' => true, 'content' => $content, 'model' => $model];
                }
            }

            // Log internally only (never expose API error details or keys to customers)
            $errSnippet = $curlErr !== '' ? ('curl=' . mb_substr($curlErr, 0, 80)) : '';
            if ($errSnippet === '' && is_string($rawResp) && $rawResp !== '') {
                $errJson = json_decode($rawResp, true);
                if (!empty($errJson['error']['code'])) {
                    $errSnippet = 'code=' . mb_substr((string) $errJson['error']['code'], 0, 40);
                } elseif (!empty($errJson['error']['type'])) {
                    $errSnippet = 'type=' . mb_substr((string) $errJson['error']['type'], 0, 40);
                }
            }
            logAiEvent($sessionToken, 'error', "model=$model http=$httpCode attempt=$attempt $errSnippet");
            error_log("SIP Assistant Groq fail model=$model http=$httpCode $errSnippet");

            // Break to next model on 400/404 (bad model or unsupported arg)
            if ($httpCode === 400 || $httpCode === 404 || $httpCode === 401) {
                break;
            }
            if ($attempt === 1 && ($httpCode === 429 || $httpCode >= 500 || $rawResp === false)) {
                usleep(250000); // 250ms backoff
            }
        }
    }

    return ['ok' => false, 'http' => $lastHttp, 'error' => $lastErr];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $requestedConv = cleanText((string) ($_GET['conversationId'] ?? ($_GET['sessionToken'] ?? '')), 64);
    if ($requestedConv === '') {
        // Fresh visit or new browser session: always return empty conversation (never load global history)
        respond(200, [
            'messages' => [],
            'conversationId' => null,
            'isNewVisitor' => $isNewVisitor,
            'cart' => null,
        ]);
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM chat_sessions WHERE (conversation_id = ? OR session_token = ?) LIMIT 1');
        $stmt->execute([$requestedConv, $requestedConv]);
        $session = $stmt->fetch();
        if (!$session) {
            respond(200, [
                'messages' => [],
                'conversationId' => null,
                'isNewVisitor' => $isNewVisitor,
                'cart' => null,
            ]);
        }
        // Strict ownership enforcement — block accessing another visitor's conversation by changing IDs
        if (!verify_session_ownership($session, $visitorId, $sessionUserId)) {
            respond(403, ['error' => 'Unauthorized conversation access.']);
        }
        // Only return messages belonging to this exact verified conversation
        $msgStmt = $pdo->prepare(
            'SELECT role, message, intent, created_at AS createdAt
             FROM chat_messages WHERE session_id = ? ORDER BY id ASC LIMIT 60'
        );
        $msgStmt->execute([(int) $session['id']]);
        $settingsRows = $pdo->query('SELECT setting_key, setting_value FROM store_settings')->fetchAll();
        $settings = [];
        foreach ($settingsRows as $sr) {
            $settings[$sr['setting_key']] = $sr['setting_value'];
        }
        $totals = calculate_order_total($pdo, (int) $session['id'], $settings, (string) ($session['fulfillment_type'] ?? 'delivery'));
        respond(200, [
            'messages' => $msgStmt->fetchAll(),
            'conversationId' => (string) ($session['conversation_id'] ?? $session['session_token']),
            'isNewVisitor' => false,
            'cart' => $totals,
        ]);
    } catch (Throwable $e) {
        respond(500, ['error' => 'Could not load chat history.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed.']);
}

checkRateLimit('sip_chat', 30, 60);

$data = readJson();
$requestedConv = cleanText((string) ($data['conversationId'] ?? ($data['sessionToken'] ?? '')), 64);
$token = $requestedConv;
$requestId = cleanText((string) ($data['requestId'] ?? ''), 64);
$action = (string) ($data['action'] ?? 'message');

// Start a brand-new isolated conversation (keeps customer data & stored orders completely intact)
if ($action === 'new_chat' || $action === 'clear') {
    try {
        $hintName = cleanText((string) ($data['customerName'] ?? 'Guest'), 100) ?: 'Guest';
        $newSession = create_new_conversation($pdo, $visitorId, $sessionUserId, $hintName);
        respond(200, [
            'cleared' => true,
            'conversationId' => (string) ($newSession['conversation_id'] ?? $newSession['session_token']),
            'isNewVisitor' => $isNewVisitor,
            'messages' => [],
        ]);
    } catch (Throwable $e) {
        respond(500, ['error' => 'Could not start a new chat.']);
    }
}

$userMsg = cleanText((string) ($data['message'] ?? ''), 1000);
$hintName = cleanText((string) ($data['customerName'] ?? ''), 100);
$hintPhone = cleanText((string) ($data['customerPhone'] ?? ''), 40);
$clientCart = is_array($data['currentCart'] ?? null) ? $data['currentCart'] : [];

if ($userMsg === '') {
    respond(400, ['error' => 'Message cannot be empty.']);
}

// 1. Resolve or create an owned conversation (strict isolation per visitor + conversation ID)
$session = null;
if ($requestedConv !== '') {
    try {
        $stmt = $pdo->prepare('SELECT * FROM chat_sessions WHERE (conversation_id = ? OR session_token = ?) LIMIT 1');
        $stmt->execute([$requestedConv, $requestedConv]);
        $candidate = $stmt->fetch();
        if ($candidate) {
            if (!verify_session_ownership($candidate, $visitorId, $sessionUserId)) {
                respond(403, ['error' => 'Unauthorized conversation access.']);
            }
            $session = $candidate;
        }
    } catch (PDOException $e) {
        $stmt = $pdo->prepare('SELECT * FROM chat_sessions WHERE session_token = ? LIMIT 1');
        $stmt->execute([$requestedConv]);
        $candidate = $stmt->fetch();
        if ($candidate && verify_session_ownership($candidate, $visitorId, $sessionUserId)) {
            $session = $candidate;
        }
    }
}

if (!$session) {
    $session = create_new_conversation($pdo, $visitorId, $sessionUserId, $hintName !== '' ? $hintName : 'Guest');
}

$sessionId = (int) $session['id'];
$conversationId = (string) ($session['conversation_id'] ?? $session['session_token']);
$token = $conversationId;

// Idempotency guard: prevent duplicate cart additions caused by API retries
if ($requestId !== '' && !empty($session['last_request_id']) && hash_equals((string) $session['last_request_id'], $requestId)) {
    $settingsRows = $pdo->query('SELECT setting_key, setting_value FROM store_settings')->fetchAll();
    $settings = [];
    foreach ($settingsRows as $sr) {
        $settings[$sr['setting_key']] = $sr['setting_value'];
    }
    $cartNow = calculate_order_total($pdo, $sessionId, $settings, (string) ($session['fulfillment_type'] ?? 'delivery'));
    respond(200, [
        'reply' => 'Already processed! Here is your current total: Rs ' . number_format((int) $cartNow['total']) . '.',
        'intent' => 'duplicate_guarded',
        'actionResult' => 'cart_viewed',
        'clientAction' => null,
        'cart' => $cartNow,
        'timestamp' => date('H:i'),
    ]);
}

if ($requestId !== '') {
    try {
        $pdo->prepare('UPDATE chat_sessions SET last_request_id = ? WHERE id = ?')->execute([$requestId, $sessionId]);
    } catch (PDOException $e) {}
}

// Auto-link authenticated user if logged in
if ($sessionUserId && empty($session['user_id'])) {
    try {
        $pdo->prepare('UPDATE chat_sessions SET user_id = ? WHERE id = ?')->execute([$sessionUserId, $sessionId]);
        $session['user_id'] = $sessionUserId;
    } catch (PDOException $e) {}
}

// Detect pickup / delivery preference
$fulfillment = (string) ($session['fulfillment_type'] ?? 'delivery');
if (preg_match('/\b(pickup|pick\s*up|self\s*pick|takeaway|take\s*away)\b/i', $userMsg)) {
    $fulfillment = 'pickup';
    try { $pdo->prepare('UPDATE chat_sessions SET fulfillment_type = ? WHERE id = ?')->execute(['pickup', $sessionId]); } catch (PDOException $e) {}
} elseif (preg_match('/\b(delivery|deliver)\b/i', $userMsg)) {
    $fulfillment = 'delivery';
    try { $pdo->prepare('UPDATE chat_sessions SET fulfillment_type = ? WHERE id = ?')->execute(['delivery', $sessionId]); } catch (PDOException $e) {}
}
$session['fulfillment_type'] = $fulfillment;

// Detect phone number if sent in message
$detectedPhone = $hintPhone;
if ($detectedPhone === '' && preg_match('/(\+?\d[\d\s\-]{7,16}\d)/', $userMsg, $pm)) {
    if (strlen(normalize_phone($pm[1])) >= 10) {
        $detectedPhone = $pm[1];
    }
}
if ($detectedPhone !== '') {
    $norm = normalize_phone($detectedPhone);
    if ($norm !== '') {
        try {
            $pdo->prepare('UPDATE chat_sessions SET phone = ?, normalized_phone = ? WHERE id = ?')
                ->execute([cleanText($detectedPhone, 40), $norm, $sessionId]);
            $session['phone'] = cleanText($detectedPhone, 40);
            $session['normalized_phone'] = $norm;
        } catch (PDOException $e) {}
    }
}

// Save user message
$pdo->prepare('INSERT INTO chat_messages (session_id, role, message) VALUES (?, ?, ?)')->execute([$sessionId, 'user', $userMsg]);

// 2. Load active menu (single source of truth) & store settings
try {
    $flavours = $pdo->query('SELECT id, name, word, category, base_price, has_milk, stock_qty, is_active, is_available FROM flavours WHERE is_active = 1 ORDER BY sort_order ASC')->fetchAll();
} catch (PDOException $e) {
    $flavours = $pdo->query('SELECT id, name, category, base_price, has_milk FROM flavours ORDER BY sort_order ASC')->fetchAll();
}

$settingsRows = $pdo->query('SELECT setting_key, setting_value FROM store_settings')->fetchAll();
$settings = [];
foreach ($settingsRows as $sr) {
    $settings[$sr['setting_key']] = $sr['setting_value'];
}

// Seed server cart from live website cart if DB cart is empty
if (!empty($clientCart)) {
    sync_client_cart_to_session($pdo, $sessionId, $flavours, $clientCart);
}

// 3. FAST PATH: Handle clear English / Urdu / Roman Urdu cart operations deterministically (0 API cost, 100% reliable!)
$fast = try_deterministic_cart_action($pdo, $sessionId, $flavours, $settings, $userMsg, $fulfillment);
if ($fast !== null) {
    $replyText = $fast['reply'];
    $intent = $fast['intent'];
    $actionResult = $fast['actionResult'];
    $cartAfter = $fast['cart'];
    $clientAction = !empty($fast['cartTouched']) ? [
        'type' => 'sync_cart',
        'items' => array_map(fn($it) => [
            'key' => $it['key'],
            'id' => $it['id'],
            'name' => $it['name'],
            'details' => $it['details'],
            'price' => (int) $it['price'],
            'qty' => (int) $it['qty'],
        ], $cartAfter['items']),
    ] : null;

    logAiEvent($token, 'request', "fast_path intent=$intent");
    $pdo->prepare('INSERT INTO chat_messages (session_id, role, message, intent) VALUES (?, ?, ?, ?)')->execute([$sessionId, 'assistant', $replyText, $intent]);

    respond(200, [
        'reply' => $replyText,
        'intent' => $intent,
        'conversationId' => $conversationId,
        'isNewVisitor' => $isNewVisitor,
        'actionResult' => $actionResult,
        'clientAction' => $clientAction,
        'cart' => $cartAfter,
        'timestamp' => date('H:i'),
    ]);
}

// 4. Conversational / Complex Request → Compact Groq Prompt with Model Fallback
$histStmt = $pdo->prepare('SELECT role, message FROM chat_messages WHERE session_id = ? ORDER BY id DESC LIMIT 6');
$histStmt->execute([$sessionId]);
$history = array_reverse($histStmt->fetchAll());

$custLookup = identify_customer($pdo, $sessionUserId, (string) ($session['phone'] ?? ''));
if ($custLookup['found'] && !empty($custLookup['customer'])) {
    $c = $custLookup['customer'];
    $session['customer_id'] = (int) $c['id'];
    $session['customer_name'] = $c['name'];
    $session['phone'] = $c['phone'];
    $session['normalized_phone'] = $c['normalized_phone'];
    $session['delivery_address'] = $c['default_address'];
    try {
        $pdo->prepare('UPDATE chat_sessions SET customer_id = ?, customer_name = ?, phone = ?, normalized_phone = ?, delivery_address = ? WHERE id = ?')
            ->execute([(int) $c['id'], $c['name'], $c['phone'], $c['normalized_phone'], $c['default_address'], $sessionId]);
    } catch (PDOException $e) {}
}

$cartBefore = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
$compactMenu = build_compact_menu($flavours);
$compactCart = build_compact_cart($cartBefore);
$custState = $custLookup['isReturning']
    ? "RETURNING: {$custLookup['customer']['name']}"
    : (!empty($session['normalized_phone']) ? "NEW (phone verified)" : "UNVERIFIED");

$orderContext = '';
if (preg_match('/\b(SIP-[A-Z0-9]{4,10})\b/i', $userMsg, $m)) {
    $code = strtoupper($m[1]);
    $oStmt = $pdo->prepare('SELECT order_code, status, subtotal FROM orders WHERE order_code = ? LIMIT 1');
    $oStmt->execute([$code]);
    $ord = $oStmt->fetch();
    $orderContext = $ord ? "ORDER $code: {$ord['status']}, Rs {$ord['subtotal']}" : "ORDER $code: NOT FOUND";
}

$systemPrompt = "You are SIP Assistant for SIP THEORY (Drinks & Ice Cream demo store, Gulberg III Lahore, 12PM-12AM, Free delivery > Rs 1200 else Rs 150, Pickup free).
Reply SHORT, friendly, matching user language (English / Urdu / Roman Urdu). Never invent products, prices, or order codes.
Distinguish Caramel Cloud Coffee (id:caramel-coffee, Rs 600) vs Caramel Cloud Frappé (id:caramel, Rs 700). Ask clarification if ambiguous.
CUSTOMER: $custState | MODE: $fulfillment
MENU:\n$compactMenu
CART: $compactCart" . ($orderContext ? "\n$orderContext" : "") . "
TOOLS (use actions array, never fake cart edits):
- identify_customer: {phone}
- save_customer: {name, phone, address}
- add_to_cart: {item, qty, size}
- remove_from_cart: {item, useLast}
- update_cart_item: {item, qty, qtyDelta, size}
- replace_cart_item: {oldItem, newItem, qty, size}
- get_cart: {}
- confirm_order: {customerName, phone, address, fulfillmentType:\"delivery|pickup\"}
- modify_confirmed_order: {orderCode, operation:\"add|remove|replace\", item, oldItem, newItem, qty, size}
- save_feedback: {author, flavour, rating, comment}
- save_contact: {name, email, subject, message}
- request_cancellation: {orderCode, reason}
Before confirm_order: show items, qty, subtotal, delivery fee, ask delivery/pickup + address (if delivery) + final confirmation. Demo order only (no real payment).
Return ONLY valid JSON:
{\"reply\":\"short text\",\"intent\":\"menu|add_to_cart|modify_cart|view_cart|confirm_order|modify_order|order_status|feedback|contact|cancel_order|store_info|general\",\"actions\":[{\"type\":\"tool\",\"data\":{}}]}";

$messages = [['role' => 'system', 'content' => $systemPrompt]];
foreach ($history as $h) {
    $messages[] = ['role' => $h['role'], 'content' => mb_substr((string) $h['message'], 0, 260)];
}

$apiKey = getenv('GROQ_API_KEY') ?: '';
$model = getenv('GROQ_MODEL') ?: 'llama-3.3-70b-versatile';

$isUrduMsg = (bool) preg_match('/(kar do|kardo|karna|chahiye|mera|meri|mujhe|kitna|batao|dikhao|mein|kya|jagah|hata|nikal|ek|yeh|ye|iska|iski|uski|aur|bhai|shukriya|de do|dedo|bana|hai|theek|acha|nahi|bhi|ہو|ہے|کیا|میرا|کریں|مجھے|چاہیے|دکھاؤ)/i', strtolower($userMsg));
$replyText = $isUrduMsg
    ? "Thora clear bata dein — kya aap menu dekhna chahte hain, cart check karna chahte hain, ya koi drink add/replace karna chahte hain?"
    : "Could you clarify that a bit? Would you like to see the menu, check your cart, or add/replace an item?";
$intent = 'clarify';
$actionResult = null;
$clientAction = null;
$toolNotes = [];
$cartTouched = false;
$showCartSummary = false;

$groq = $apiKey !== '' ? call_groq_with_fallback($apiKey, $model, $messages, $token) : ['ok' => false];

if ($groq['ok']) {
    $content = preg_replace('/<think>.*?<\/think>/s', '', $groq['content']);
    $content = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($content));
    $parsed = json_decode($content, true);
    if (!is_array($parsed) && preg_match('/\{[\s\S]*\}/', $content, $jm)) {
        $parsed = json_decode($jm[0], true);
    }

    if (is_array($parsed) && isset($parsed['reply'])) {
        $replyText = cleanText((string) $parsed['reply'], 1200);
        $intent = cleanText((string) ($parsed['intent'] ?? 'general'), 40);

        $actionList = !empty($parsed['actions']) && is_array($parsed['actions'])
            ? $parsed['actions']
            : (!empty($parsed['action']) && is_array($parsed['action']) ? [$parsed['action']] : []);

        foreach ($actionList as $act) {
            if (!is_array($act) || empty($act['type'])) continue;
            $type = (string) $act['type'];
            $d = is_array($act['data'] ?? null) ? $act['data'] : [];

            if ($type === 'identify_customer') {
                $phone = cleanText((string) ($d['phone'] ?? ''), 40);
                $res = identify_customer($pdo, $sessionUserId, $phone);
                if ($res['found'] && !empty($res['customer'])) {
                    $c = $res['customer'];
                    $session['customer_id'] = (int) $c['id'];
                    $session['customer_name'] = $c['name'];
                    $session['phone'] = $c['phone'];
                    $session['normalized_phone'] = $c['normalized_phone'];
                    $session['delivery_address'] = $c['default_address'];
                    try {
                        $pdo->prepare('UPDATE chat_sessions SET customer_id = ?, customer_name = ?, phone = ?, normalized_phone = ?, delivery_address = ? WHERE id = ?')
                            ->execute([(int) $c['id'], $c['name'], $c['phone'], $c['normalized_phone'], $c['default_address'], $sessionId]);
                    } catch (PDOException $e) {}
                    $toolNotes[] = "Welcome back, {$c['name']}!";
                    $actionResult = 'customer_verified';
                } elseif (normalize_phone($phone) !== '') {
                    $norm = normalize_phone($phone);
                    $session['phone'] = $phone;
                    $session['normalized_phone'] = $norm;
                    try { $pdo->prepare('UPDATE chat_sessions SET phone = ?, normalized_phone = ? WHERE id = ?')->execute([$phone, $norm, $sessionId]); } catch (PDOException $e) {}
                    $actionResult = 'new_customer';
                }
            } elseif ($type === 'save_customer') {
                $nm = cleanText((string) ($d['name'] ?? ($session['customer_name'] ?? '')), 100);
                if (strcasecmp($nm, 'Guest') === 0) $nm = '';
                $ph = cleanText((string) ($d['phone'] ?? ($session['phone'] ?? '')), 40);
                $ad = cleanText((string) ($d['address'] ?? ($session['delivery_address'] ?? '')), 255);
                if ($nm !== '') $session['customer_name'] = $nm;
                if ($ph !== '') { $session['phone'] = $ph; $session['normalized_phone'] = normalize_phone($ph); }
                if ($ad !== '') $session['delivery_address'] = $ad;
                try {
                    $pdo->prepare('UPDATE chat_sessions SET customer_name = ?, phone = ?, normalized_phone = ?, delivery_address = ? WHERE id = ?')
                        ->execute([$session['customer_name'] ?? 'Guest', $session['phone'] ?? '', $session['normalized_phone'] ?? '', $session['delivery_address'] ?? '', $sessionId]);
                } catch (PDOException $e) {}
                if ($nm !== '' && normalize_phone($ph) !== '') {
                    $up = upsert_customer($pdo, $nm, $ph, $ad, $sessionUserId);
                    if ($up['ok']) {
                        $session['customer_id'] = (int) $up['customer']['id'];
                        try { $pdo->prepare('UPDATE chat_sessions SET customer_id = ? WHERE id = ?')->execute([$session['customer_id'], $sessionId]); } catch (PDOException $e) {}
                        $actionResult = $up['created'] ? 'customer_saved' : 'customer_updated';
                    }
                }
            } elseif ($type === 'add_to_cart') {
                $r = add_to_cart($pdo, $sessionId, $flavours, cleanText((string) ($d['item'] ?? ''), 80), max(1, min(20, (int) ($d['qty'] ?? 1))), cleanText((string) ($d['size'] ?? 'Medium'), 20));
                $toolNotes[] = $r['message'];
                if ($r['ok']) { $cartTouched = true; $showCartSummary = true; $actionResult = 'cart_updated'; }
            } elseif ($type === 'remove_from_cart') {
                $r = remove_from_cart($pdo, $sessionId, cleanText((string) ($d['item'] ?? ''), 80), null, !empty($d['useLast']));
                $toolNotes[] = $r['message'];
                if ($r['ok']) { $cartTouched = true; $showCartSummary = true; $actionResult = 'cart_updated'; }
            } elseif ($type === 'update_cart_item') {
                $r = update_cart_item(
                    $pdo, $sessionId, $flavours, cleanText((string) ($d['item'] ?? ''), 80),
                    isset($d['qty']) && $d['qty'] !== null ? (int) $d['qty'] : null,
                    isset($d['qtyDelta']) && $d['qtyDelta'] !== null ? (int) $d['qtyDelta'] : null,
                    !empty($d['size']) ? cleanText((string) $d['size'], 20) : null
                );
                $toolNotes[] = $r['message'];
                if ($r['ok']) { $cartTouched = true; $showCartSummary = true; $actionResult = 'cart_updated'; }
            } elseif ($type === 'replace_cart_item') {
                $r = replace_cart_item(
                    $pdo, $sessionId, $flavours, cleanText((string) ($d['oldItem'] ?? ''), 80), cleanText((string) ($d['newItem'] ?? ''), 80),
                    isset($d['qty']) && $d['qty'] !== null ? (int) $d['qty'] : null,
                    !empty($d['size']) ? cleanText((string) $d['size'], 20) : null
                );
                $toolNotes[] = $r['message'];
                if ($r['ok']) { $cartTouched = true; $showCartSummary = true; $actionResult = 'cart_updated'; }
            } elseif ($type === 'get_cart' || $type === 'calculate_order_total') {
                $showCartSummary = true;
                $cartTouched = true;
                if ($actionResult === null) $actionResult = 'cart_viewed';
            } elseif ($type === 'confirm_order' || $type === 'place_order') {
                $fMode = !empty($d['fulfillmentType']) ? (string) $d['fulfillmentType'] : $fulfillment;
                $r = confirm_order($pdo, $sessionId, $session, $settings, [
                    'customerName' => $d['customerName'] ?? ($session['customer_name'] ?? ''),
                    'phone' => $d['phone'] ?? ($session['phone'] ?? ''),
                    'address' => $d['address'] ?? ($session['delivery_address'] ?? ''),
                    'fulfillmentType' => $fMode,
                ]);
                if ($r['ok']) {
                    $ord = $r['order'];
                    $replyText = "Demo order confirmed! 🎉\nCode: {$ord['orderCode']}\nTotal: Rs " . number_format((int) $ord['subtotal']) . " ({$fMode})\nStatus: {$ord['status']}\n(University demo — no real payment taken)";
                    $actionResult = 'order_placed';
                    $clientAction = ['type' => 'order_placed', 'order' => $ord];
                    $cartTouched = true;
                    $showCartSummary = false;
                    $toolNotes = [];
                } else {
                    $toolNotes[] = $r['message'];
                }
            } elseif ($type === 'modify_confirmed_order') {
                $r = modify_confirmed_order($pdo, (string) ($d['orderCode'] ?? ''), $session, $flavours, $settings, $d);
                $toolNotes[] = $r['message'];
                if ($r['ok']) $actionResult = 'order_modified';
            } elseif ($type === 'save_feedback') {
                $author = cleanText((string) ($d['author'] ?? ($session['customer_name'] ?? 'Guest')), 80);
                $flavour = cleanText((string) ($d['flavour'] ?? 'General'), 80);
                $rating = max(1, min(5, (int) ($d['rating'] ?? 5)));
                $comment = cleanText((string) ($d['comment'] ?? ''), 1000);
                if ($author !== '' && $comment !== '') {
                    $pdo->prepare('INSERT INTO feedback (author, flavour, rating, comment) VALUES (?, ?, ?, ?)')->execute([$author, $flavour, $rating, $comment]);
                    $pdo->prepare('INSERT INTO notifications (type, title, body) VALUES (?, ?, ?)')->execute(['feedback', "New {$rating}★ Review on {$flavour}", "{$author}: " . mb_substr($comment, 0, 120)]);
                    $actionResult = 'feedback_saved';
                }
            } elseif ($type === 'save_contact') {
                $name = cleanText((string) ($d['name'] ?? ($session['customer_name'] ?? 'Guest')), 100);
                $email = strtolower(cleanText((string) ($d['email'] ?? ''), 180));
                $subject = cleanText((string) ($d['subject'] ?? 'Support Inquiry'), 140);
                $msg = cleanText((string) ($d['message'] ?? ''), 1000);
                if ($name !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && $msg !== '') {
                    $pdo->prepare('INSERT INTO contact_messages (name, email, subject, message) VALUES (?, ?, ?, ?)')->execute([$name, $email, $subject, $msg]);
                    $pdo->prepare('INSERT INTO notifications (type, title, body) VALUES (?, ?, ?)')->execute(['inquiry', "New Inquiry: {$subject}", "{$name} ({$email})"]);
                    $actionResult = 'contact_saved';
                }
            } elseif ($type === 'request_cancellation') {
                $oCode = strtoupper(cleanText((string) ($d['orderCode'] ?? ''), 24));
                $reason = cleanText((string) ($d['reason'] ?? 'Customer requested via SIP Assistant'), 255);
                $chk = $pdo->prepare('SELECT status FROM orders WHERE order_code = ? LIMIT 1');
                $chk->execute([$oCode]);
                $ordRow = $chk->fetch();
                if ($ordRow && in_array($ordRow['status'], ['Pending', 'Placed', 'Preparing'], true)) {
                    $pdo->prepare('INSERT INTO order_cancellations (order_code, reason) VALUES (?, ?)')->execute([$oCode, $reason]);
                    $pdo->prepare('INSERT INTO notifications (type, title, body) VALUES (?, ?, ?)')->execute(['cancellation', "Cancellation Request: {$oCode}", $reason]);
                    $actionResult = 'cancellation_requested';
                }
            }
        }
    } elseif (trim($content) !== '') {
        $replyText = cleanText($content, 1000);
    }

    logAiEvent($token, 'request', "model={$groq['model']} intent=$intent");
} else {
    // Local product-matching fallback when AI provider is temporarily unavailable
    logAiEvent($token, 'error', 'groq_unavailable_used_local_fallback');
    $localMatch = detect_flavour_in_text($flavours, $userMsg);
    if ($localMatch['status'] === 'ambiguous') {
        $opts = implode(' ya ', array_map('format_flavour_label', $localMatch['matches']));
        $replyText = $isUrduMsg ? "Aapko kaunsa chahiye: {$opts}?" : "Which one would you like: {$opts}?";
        $intent = 'clarify';
    } elseif ($localMatch['status'] === 'exact') {
        $p = $localMatch['product'];
        $pFmt = number_format((int) $p['base_price']);
        $replyText = $isUrduMsg
            ? "{$p['name']} Rs {$pFmt} ka hai. Kya main isko cart mein add kar doon?"
            : "{$p['name']} is Rs {$pFmt}. Would you like me to add it to your cart?";
        $intent = 'clarify';
    }
}

$cartAfter = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
if (!empty($toolNotes)) {
    $replyText = implode("\n", $toolNotes);
}
if ($showCartSummary && $actionResult !== 'order_placed') {
    $replyText .= "\nNew Total: Rs " . number_format((int) $cartAfter['total']);
}
if ($cartTouched && $clientAction === null) {
    $clientAction = [
        'type' => 'sync_cart',
        'items' => array_map(fn($it) => [
            'key' => $it['key'],
            'id' => $it['id'],
            'name' => $it['name'],
            'details' => $it['details'],
            'price' => (int) $it['price'],
            'qty' => (int) $it['qty'],
        ], $cartAfter['items']),
    ];
}

$pdo->prepare('INSERT INTO chat_messages (session_id, role, message, intent) VALUES (?, ?, ?, ?)')->execute([$sessionId, 'assistant', $replyText, $intent]);

respond(200, [
    'reply' => $replyText,
    'intent' => $intent,
    'conversationId' => $conversationId,
    'isNewVisitor' => $isNewVisitor,
    'actionResult' => $actionResult,
    'clientAction' => $clientAction,
    'cart' => $cartAfter,
    'timestamp' => date('H:i'),
]);

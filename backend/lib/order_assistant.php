<?php
// SIP THEORY — Authoritative Server-Side Cart, Customer Recognition & Order Tool Library
// Used by backend/api/chat.php so the AI agent executes real database operations.

const SIP_SIZE_DELTAS = ['Small' => -100, 'Medium' => 0, 'Large' => 150];
const SIP_MILK_DELTAS = ['Full cream' => 0, 'Oat' => 120, 'Almond' => 140];
const SIP_MODIFIABLE_STATUSES = ['Pending', 'Placed', 'Confirmed', 'Preparing'];
const SIP_LOCKED_STATUSES = ['Out for Delivery', 'Delivered', 'Cancelled'];

function normalize_phone(string $raw): string {
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if ($digits === '') return '';
    // Normalize Pakistan numbers: 03001234567 -> 923001234567, 3001234567 -> 923001234567
    if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        $digits = '92' . substr($digits, 1);
    } elseif (strlen($digits) === 10 && str_starts_with($digits, '3')) {
        $digits = '92' . $digits;
    }
    return strlen($digits) >= 7 ? substr($digits, 0, 20) : '';
}

function ensure_assistant_tables(PDO $pdo): void {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS customers (
              id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              user_id           INT UNSIGNED NULL DEFAULT NULL,
              name              VARCHAR(100) NOT NULL,
              phone             VARCHAR(40) NOT NULL,
              normalized_phone  VARCHAR(30) NOT NULL UNIQUE,
              default_address   VARCHAR(255) NOT NULL DEFAULT '',
              created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              KEY idx_customers_user_id (user_id)
            ) ENGINE=InnoDB
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS chat_cart_items (
              id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              session_id  INT UNSIGNED NOT NULL,
              flavour_id  VARCHAR(40) NOT NULL,
              item_name   VARCHAR(80) NOT NULL,
              size        ENUM('Small', 'Medium', 'Large') NOT NULL DEFAULT 'Medium',
              milk        VARCHAR(40) NOT NULL DEFAULT '',
              details     VARCHAR(255) NOT NULL DEFAULT '',
              unit_price  INT UNSIGNED NOT NULL,
              qty         INT UNSIGNED NOT NULL DEFAULT 1,
              updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              KEY idx_chat_cart_session (session_id),
              CONSTRAINT fk_chat_cart_session FOREIGN KEY (session_id) REFERENCES chat_sessions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB
        ");
    } catch (Throwable $e) {
        error_log('ensure_assistant_tables error: ' . $e->getMessage());
    }
}

function get_delivery_config(array $settings): array {
    $charge = isset($settings['delivery_charges']) ? max(0, (int) $settings['delivery_charges']) : 150;
    $freeAbove = 1200;
    if (!empty($settings['delivery_info']) && preg_match('/above\s*Rs\.?\s*([\d,]+)/i', $settings['delivery_info'], $m)) {
        $freeAbove = max(0, (int) str_replace(',', '', $m[1]));
    }
    return ['standardFee' => $charge, 'freeAbove' => $freeAbove];
}

function identify_customer(PDO $pdo, ?int $userId, string $rawPhone = ''): array {
    $normPhone = normalize_phone($rawPhone);
    $customer = null;

    if ($userId && $userId > 0) {
        try {
            $st = $pdo->prepare('SELECT id, user_id, name, phone, normalized_phone, default_address FROM customers WHERE user_id = ? LIMIT 1');
            $st->execute([$userId]);
            $customer = $st->fetch() ?: null;
        } catch (PDOException $e) {
            $customer = null;
        }
        if (!$customer) {
            try {
                $uSt = $pdo->prepare('SELECT id, name, phone FROM users WHERE id = ? LIMIT 1');
                $uSt->execute([$userId]);
                $u = $uSt->fetch();
                if ($u) {
                    $uNorm = normalize_phone((string) ($u['phone'] ?? ''));
                    if ($uNorm !== '' && $normPhone === '') {
                        $normPhone = $uNorm;
                    }
                    return [
                        'found' => false,
                        'verifiedBy' => 'user_id',
                        'isReturning' => false,
                        'customer' => [
                            'id' => null,
                            'user_id' => (int) $u['id'],
                            'name' => $u['name'],
                            'phone' => $u['phone'] ?? '',
                            'normalized_phone' => $uNorm,
                            'default_address' => '',
                        ],
                        'orderHistory' => get_customer_order_history($pdo, null, (int) $u['id'], $uNorm),
                    ];
                }
            } catch (PDOException $e) {
                // ignore
            }
        }
    }

    if (!$customer && $normPhone !== '') {
        try {
            $st = $pdo->prepare('SELECT id, user_id, name, phone, normalized_phone, default_address FROM customers WHERE normalized_phone = ? LIMIT 1');
            $st->execute([$normPhone]);
            $customer = $st->fetch() ?: null;
        } catch (PDOException $e) {
            $customer = null;
        }
    }

    if ($customer) {
        $history = get_customer_order_history(
            $pdo,
            (int) $customer['id'],
            !empty($customer['user_id']) ? (int) $customer['user_id'] : $userId,
            (string) $customer['normalized_phone']
        );
        return [
            'found' => true,
            'verifiedBy' => ($userId && (int) ($customer['user_id'] ?? 0) === $userId) ? 'user_id' : 'phone',
            'isReturning' => true,
            'customer' => $customer,
            'orderHistory' => $history,
        ];
    }

    return [
        'found' => false,
        'verifiedBy' => $normPhone !== '' ? 'phone' : 'none',
        'isReturning' => false,
        'customer' => null,
        'orderHistory' => [],
    ];
}

function get_customer_order_history(PDO $pdo, ?int $customerId, ?int $userId, string $normalizedPhone): array {
    // Only return history when we have a verified identifier (never by name alone)
    if (!$customerId && !$userId && $normalizedPhone === '') {
        return [];
    }
    try {
        $conds = [];
        $params = [];
        if ($customerId) {
            $conds[] = 'customer_id = ?';
            $params[] = $customerId;
        }
        if ($userId) {
            $conds[] = 'user_id = ?';
            $params[] = $userId;
        }
        $rows = [];
        if (!empty($conds)) {
            $sql = 'SELECT id, order_code, status, subtotal, created_at FROM orders WHERE (' . implode(' OR ', $conds) . ') ORDER BY id DESC LIMIT 5';
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll();
        }
        if (empty($rows) && $normalizedPhone !== '') {
            $tail = substr($normalizedPhone, -10);
            $st = $pdo->prepare("SELECT id, order_code, phone, status, subtotal, created_at FROM orders WHERE phone != '' ORDER BY id DESC LIMIT 50");
            $st->execute();
            foreach ($st->fetchAll() as $r) {
                $rNorm = normalize_phone((string) ($r['phone'] ?? ''));
                if ($rNorm !== '' && substr($rNorm, -10) === $tail) {
                    $rows[] = $r;
                    if (count($rows) >= 5) break;
                }
            }
        }

        $out = [];
        $iSt = $pdo->prepare('SELECT name, qty, unit_price, details FROM order_items WHERE order_id = ?');
        foreach ($rows as $o) {
            $iSt->execute([(int) $o['id']]);
            $out[] = [
                'orderCode' => $o['order_code'],
                'status' => $o['status'],
                'subtotal' => (int) $o['subtotal'],
                'createdAt' => $o['created_at'],
                'modifiable' => in_array($o['status'], SIP_MODIFIABLE_STATUSES, true),
                'items' => $iSt->fetchAll(),
            ];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

function upsert_customer(PDO $pdo, string $name, string $phone, string $address, ?int $userId = null): array {
    $norm = normalize_phone($phone);
    if ($norm === '') {
        return ['ok' => false, 'error' => 'A valid phone number is required to save customer details.'];
    }
    $cleanName = cleanText($name, 100);
    $cleanPhone = cleanText($phone, 40);
    $cleanAddr = cleanText($address, 255);
    if ($cleanName === '') {
        return ['ok' => false, 'error' => 'Customer name is required.'];
    }

    try {
        $st = $pdo->prepare('SELECT id, user_id, name, phone, normalized_phone, default_address FROM customers WHERE normalized_phone = ? LIMIT 1');
        $st->execute([$norm]);
        $existing = $st->fetch();

        if ($existing) {
            $newName = $cleanName !== '' ? $cleanName : $existing['name'];
            $newAddr = $cleanAddr !== '' ? $cleanAddr : $existing['default_address'];
            $newUid = !empty($existing['user_id']) ? (int) $existing['user_id'] : $userId;
            $pdo->prepare('UPDATE customers SET name = ?, phone = ?, default_address = ?, user_id = ? WHERE id = ?')
                ->execute([$newName, $cleanPhone, $newAddr, $newUid, (int) $existing['id']]);
            $existing['name'] = $newName;
            $existing['phone'] = $cleanPhone;
            $existing['default_address'] = $newAddr;
            $existing['user_id'] = $newUid;
            return ['ok' => true, 'customer' => $existing, 'created' => false];
        }

        $pdo->prepare('INSERT INTO customers (user_id, name, phone, normalized_phone, default_address) VALUES (?, ?, ?, ?, ?)')
            ->execute([$userId, $cleanName, $cleanPhone, $norm, $cleanAddr]);
        $cid = (int) $pdo->lastInsertId();
        return [
            'ok' => true,
            'created' => true,
            'customer' => [
                'id' => $cid,
                'user_id' => $userId,
                'name' => $cleanName,
                'phone' => $cleanPhone,
                'normalized_phone' => $norm,
                'default_address' => $cleanAddr,
            ],
        ];
    } catch (Throwable $e) {
        error_log('upsert_customer error: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Could not save customer record.'];
    }
}

function resolve_flavour(array $flavours, string $query): array {
    $q = strtolower(trim($query));
    if ($q === '') {
        return ['status' => 'not_found', 'matches' => []];
    }

    // 1. Exact ID match always wins
    foreach ($flavours as $fl) {
        if (strtolower($fl['id']) === $q) {
            return ['status' => 'exact', 'product' => $fl, 'matches' => [$fl]];
        }
    }

    // 2. Disambiguate Caramel Cloud Coffee (Rs 600) vs Caramel Cloud Frappé (Rs 700)
    $hasCoffeeHint = str_contains($q, 'coffee');
    $hasFrappeHint = str_contains($q, 'frappe') || str_contains($q, 'frappé');
    if (str_contains($q, 'caramel cloud') || ($q === 'caramel' && ($hasCoffeeHint || $hasFrappeHint))) {
        $ccMatches = array_values(array_filter($flavours, fn($fl) => stripos($fl['name'], 'caramel cloud') !== false));
        if (count($ccMatches) > 1) {
            if ($hasCoffeeHint && !$hasFrappeHint) {
                foreach ($ccMatches as $m) {
                    if (stripos($m['category'] ?? '', 'coffee') !== false) {
                        return ['status' => 'exact', 'product' => $m, 'matches' => [$m]];
                    }
                }
            }
            if ($hasFrappeHint && !$hasCoffeeHint) {
                foreach ($ccMatches as $m) {
                    if (stripos($m['category'] ?? '', 'frapp') !== false) {
                        return ['status' => 'exact', 'product' => $m, 'matches' => [$m]];
                    }
                }
            }
            return ['status' => 'ambiguous', 'matches' => $ccMatches];
        }
    }

    // 3. Exact name match (only unambiguous if 1 product shares that exact name)
    $exactNames = array_values(array_filter($flavours, fn($fl) => strtolower($fl['name']) === $q));
    if (count($exactNames) === 1) {
        return ['status' => 'exact', 'product' => $exactNames[0], 'matches' => $exactNames];
    }
    if (count($exactNames) > 1) {
        return ['status' => 'ambiguous', 'matches' => $exactNames];
    }

    // 4. Substring / word match (e.g., "caramel" matches Caramel Cloud Coffee, Frappé, AND Caramel Biscuit!)
    $matches = [];
    foreach ($flavours as $fl) {
        $hay = strtolower($fl['id'] . ' ' . $fl['name'] . ' ' . ($fl['category'] ?? '') . ' ' . ($fl['word'] ?? ''));
        if (str_contains($hay, $q)) {
            $matches[] = $fl;
        }
    }

    if (count($matches) === 1) {
        return ['status' => 'exact', 'product' => $matches[0], 'matches' => $matches];
    }
    if (count($matches) > 1) {
        return ['status' => 'ambiguous', 'matches' => $matches];
    }

    return ['status' => 'not_found', 'matches' => []];
}

function format_flavour_label(array $fl): string {
    if (stripos($fl['name'], 'caramel cloud') !== false) {
        $cat = stripos($fl['category'] ?? '', 'coffee') !== false ? 'Coffee' : 'Frappé';
        return "{$fl['name']} ({$cat} — Rs {$fl['base_price']})";
    }
    return "{$fl['name']} (Rs {$fl['base_price']})";
}

function is_flavour_available(array $prod, int $neededQty = 1): array {
    if (isset($prod['is_active']) && !(int) $prod['is_active']) {
        return ['ok' => false, 'reason' => "{$prod['name']} is no longer available on the menu."];
    }
    $avail = !isset($prod['is_available']) || (int) $prod['is_available'] === 1;
    $stock = isset($prod['stock_qty']) ? (int) $prod['stock_qty'] : 99;
    if (!$avail || $stock <= 0) {
        return ['ok' => false, 'reason' => "Sorry, {$prod['name']} is currently out of stock."];
    }
    if ($stock < $neededQty) {
        return ['ok' => false, 'reason' => "Sorry, only {$stock} of {$prod['name']} left in stock."];
    }
    return ['ok' => true, 'stock' => $stock];
}

function compute_item_price(array $prod, string $size, string $milk = ''): array {
    $normSize = isset(SIP_SIZE_DELTAS[$size]) ? $size : 'Medium';
    $hasMilk = !empty($prod['has_milk']);
    $normMilk = '';
    $milkDelta = 0;

    if ($hasMilk) {
        $milkClean = ucfirst(strtolower(trim($milk)));
        if (str_contains($milkClean, 'Oat')) {
            $normMilk = 'Oat';
            $milkDelta = SIP_MILK_DELTAS['Oat'];
        } elseif (str_contains($milkClean, 'Almond')) {
            $normMilk = 'Almond';
            $milkDelta = SIP_MILK_DELTAS['Almond'];
        } else {
            $normMilk = 'Full cream';
            $milkDelta = 0;
        }
    }

    $unitPrice = max(1, (int) $prod['base_price'] + SIP_SIZE_DELTAS[$normSize] + $milkDelta);
    $parts = [$normSize];
    if ($hasMilk && $normMilk !== '') $parts[] = "{$normMilk} milk";
    $parts[] = 'Regular ice';
    $parts[] = '100% sweet';
    $details = implode(', ', $parts);

    return [
        'size' => $normSize,
        'milk' => $normMilk,
        'details' => $details,
        'unitPrice' => $unitPrice,
    ];
}

function get_cart(PDO $pdo, int $sessionId): array {
    try {
        $st = $pdo->prepare(
            'SELECT id, flavour_id AS flavourId, item_name AS name, size, milk, details, unit_price AS unitPrice, qty
             FROM chat_cart_items WHERE session_id = ? ORDER BY id ASC'
        );
        $st->execute([$sessionId]);
        $rows = $st->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'cartItemId' => (int) $r['id'],
                'key' => $r['flavourId'] . '|' . $r['details'],
                'id' => $r['flavourId'],
                'name' => $r['name'],
                'size' => $r['size'],
                'milk' => $r['milk'],
                'details' => $r['details'],
                'price' => (int) $r['unitPrice'],
                'qty' => (int) $r['qty'],
                'lineTotal' => (int) $r['unitPrice'] * (int) $r['qty'],
            ];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

function calculate_order_total(PDO $pdo, int $sessionId, array $settings = [], string $fulfillmentType = 'delivery'): array {
    $items = get_cart($pdo, $sessionId);
    $subtotal = 0;
    $itemCount = 0;
    foreach ($items as $it) {
        $subtotal += (int) $it['lineTotal'];
        $itemCount += (int) $it['qty'];
    }
    $del = get_delivery_config($settings);
    $isPickup = strtolower($fulfillmentType) === 'pickup';
    $deliveryFee = ($isPickup || $subtotal === 0 || $subtotal >= $del['freeAbove']) ? 0 : $del['standardFee'];
    $grandTotal = $subtotal + $deliveryFee;

    return [
        'items' => $items,
        'itemCount' => $itemCount,
        'fulfillmentType' => $isPickup ? 'pickup' : 'delivery',
        'subtotal' => $subtotal,
        'deliveryFee' => $deliveryFee,
        'freeDeliveryAbove' => $del['freeAbove'],
        'total' => $grandTotal,
    ];
}

function find_cart_row(PDO $pdo, int $sessionId, string $query = '', ?int $cartItemId = null, bool $useLast = false): array {
    $st = $pdo->prepare('SELECT * FROM chat_cart_items WHERE session_id = ? ORDER BY id ASC');
    $st->execute([$sessionId]);
    $rows = $st->fetchAll();

    if (empty($rows)) {
        return ['status' => 'empty', 'matches' => []];
    }
    if ($cartItemId !== null && $cartItemId > 0) {
        foreach ($rows as $r) {
            if ((int) $r['id'] === $cartItemId) {
                return ['status' => 'exact', 'row' => $r];
            }
        }
    }
    if ($useLast && trim($query) === '') {
        return ['status' => 'exact', 'row' => end($rows)];
    }

    $q = strtolower(trim($query));
    if ($q === '') {
        if (count($rows) === 1) {
            return ['status' => 'exact', 'row' => $rows[0]];
        }
        return ['status' => 'ambiguous', 'matches' => $rows];
    }

    foreach ($rows as $r) {
        if (strtolower($r['flavour_id']) === $q || strtolower($r['item_name']) === $q) {
            return ['status' => 'exact', 'row' => $r];
        }
    }

    $matches = [];
    foreach ($rows as $r) {
        if (str_contains(strtolower($r['flavour_id'] . ' ' . $r['item_name']), $q)) {
            $matches[] = $r;
        }
    }
    if (count($matches) === 1) {
        return ['status' => 'exact', 'row' => $matches[0]];
    }
    if (count($matches) > 1) {
        return ['status' => 'ambiguous', 'matches' => $matches];
    }

    return ['status' => 'not_found', 'matches' => $rows];
}

function add_to_cart(PDO $pdo, int $sessionId, array $flavours, string $query, int $qty = 1, string $size = 'Medium', string $milk = ''): array {
    $qty = max(1, min(20, $qty));
    $res = resolve_flavour($flavours, $query);
    if ($res['status'] === 'ambiguous') {
        $names = implode(', ', array_map(fn($m) => $m['name'], $res['matches']));
        return ['ok' => false, 'ambiguous' => true, 'message' => "Which item did you mean: {$names}?"];
    }
    if ($res['status'] !== 'exact') {
        return ['ok' => false, 'message' => "I couldn't find '{$query}' on our menu. Please check the product name."];
    }

    $prod = $res['product'];
    $calc = compute_item_price($prod, $size, $milk);

    // Check existing row with same flavour + size + milk
    $chk = $pdo->prepare('SELECT id, qty FROM chat_cart_items WHERE session_id = ? AND flavour_id = ? AND size = ? AND milk = ? LIMIT 1');
    $chk->execute([$sessionId, $prod['id'], $calc['size'], $calc['milk']]);
    $existing = $chk->fetch();
    $newTotalQty = ($existing ? (int) $existing['qty'] : 0) + $qty;

    $avail = is_flavour_available($prod, $newTotalQty);
    if (!$avail['ok']) {
        return ['ok' => false, 'message' => $avail['reason']];
    }

    if ($existing) {
        $pdo->prepare('UPDATE chat_cart_items SET qty = ?, unit_price = ?, details = ? WHERE id = ?')
            ->execute([$newTotalQty, $calc['unitPrice'], $calc['details'], (int) $existing['id']]);
    } else {
        $pdo->prepare('INSERT INTO chat_cart_items (session_id, flavour_id, item_name, size, milk, details, unit_price, qty) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$sessionId, $prod['id'], $prod['name'], $calc['size'], $calc['milk'], $calc['details'], $calc['unitPrice'], $qty]);
    }

    return [
        'ok' => true,
        'action' => 'add_to_cart',
        'message' => "Added {$qty}× {$prod['name']} ({$calc['size']}) to your cart.",
    ];
}

function remove_from_cart(PDO $pdo, int $sessionId, string $query = '', ?int $cartItemId = null, bool $useLast = false): array {
    $found = find_cart_row($pdo, $sessionId, $query, $cartItemId, $useLast);
    if ($found['status'] === 'empty') {
        return ['ok' => false, 'message' => 'Your cart is already empty.'];
    }
    if ($found['status'] === 'ambiguous') {
        $names = implode(', ', array_map(fn($r) => "{$r['item_name']} ({$r['size']})", $found['matches']));
        return ['ok' => false, 'ambiguous' => true, 'message' => "Which item should I remove: {$names}?"];
    }
    if ($found['status'] !== 'exact') {
        return ['ok' => false, 'message' => "I couldn't find '{$query}' in your cart."];
    }

    $row = $found['row'];
    $pdo->prepare('DELETE FROM chat_cart_items WHERE id = ? AND session_id = ?')->execute([(int) $row['id'], $sessionId]);
    return [
        'ok' => true,
        'action' => 'remove_from_cart',
        'message' => "Removed {$row['item_name']} ({$row['size']}) from your cart.",
    ];
}

function update_cart_item(PDO $pdo, int $sessionId, array $flavours, string $query = '', ?int $qty = null, ?int $qtyDelta = null, ?string $size = null, ?string $milk = null, ?int $cartItemId = null): array {
    $found = find_cart_row($pdo, $sessionId, $query, $cartItemId, $query === '');
    if ($found['status'] === 'empty') {
        return ['ok' => false, 'message' => 'Your cart is empty.'];
    }
    if ($found['status'] === 'ambiguous') {
        $names = implode(', ', array_map(fn($r) => "{$r['item_name']} ({$r['size']})", $found['matches']));
        return ['ok' => false, 'ambiguous' => true, 'message' => "Which item would you like to update: {$names}?"];
    }
    if ($found['status'] !== 'exact') {
        return ['ok' => false, 'message' => "I couldn't find '{$query}' in your cart."];
    }

    $row = $found['row'];
    $newQty = (int) $row['qty'];
    if ($qty !== null) {
        $newQty = $qty;
    } elseif ($qtyDelta !== null) {
        $newQty += $qtyDelta;
    }

    if ($newQty <= 0) {
        $pdo->prepare('DELETE FROM chat_cart_items WHERE id = ? AND session_id = ?')->execute([(int) $row['id'], $sessionId]);
        return ['ok' => true, 'action' => 'update_cart_item', 'message' => "Removed {$row['item_name']} from your cart."];
    }

    $newQty = min(20, $newQty);
    $res = resolve_flavour($flavours, $row['flavour_id']);
    $prod = $res['product'] ?? null;
    if (!$prod) {
        return ['ok' => false, 'message' => "{$row['item_name']} is no longer available."];
    }

    $avail = is_flavour_available($prod, $newQty);
    if (!$avail['ok']) {
        return ['ok' => false, 'message' => $avail['reason']];
    }

    $targetSize = ($size !== null && isset(SIP_SIZE_DELTAS[$size])) ? $size : $row['size'];
    $targetMilk = $milk !== null ? $milk : $row['milk'];
    $calc = compute_item_price($prod, $targetSize, $targetMilk);

    $pdo->prepare('UPDATE chat_cart_items SET size = ?, milk = ?, details = ?, unit_price = ?, qty = ? WHERE id = ? AND session_id = ?')
        ->execute([$calc['size'], $calc['milk'], $calc['details'], $calc['unitPrice'], $newQty, (int) $row['id'], $sessionId]);

    return [
        'ok' => true,
        'action' => 'update_cart_item',
        'message' => "Updated {$row['item_name']} to {$newQty}× ({$calc['size']}) — Rs " . ($calc['unitPrice'] * $newQty) . '.',
    ];
}

function replace_cart_item(PDO $pdo, int $sessionId, array $flavours, string $oldQuery, string $newQuery, ?int $qty = null, ?string $size = null, ?string $milk = null, ?int $cartItemId = null): array {
    $oldFound = find_cart_row($pdo, $sessionId, $oldQuery, $cartItemId, $oldQuery === '');
    if ($oldFound['status'] === 'empty') {
        return ['ok' => false, 'message' => 'Your cart is empty, so there is nothing to replace.'];
    }
    if ($oldFound['status'] === 'ambiguous') {
        $names = implode(', ', array_map(fn($r) => "{$r['item_name']} ({$r['size']})", $oldFound['matches']));
        return ['ok' => false, 'ambiguous' => true, 'message' => "Which item should I replace: {$names}?"];
    }
    if ($oldFound['status'] !== 'exact') {
        return ['ok' => false, 'message' => "I couldn't find '{$oldQuery}' in your cart."];
    }

    $newRes = resolve_flavour($flavours, $newQuery);
    if ($newRes['status'] === 'ambiguous') {
        $names = implode(', ', array_map(fn($m) => $m['name'], $newRes['matches']));
        return ['ok' => false, 'ambiguous' => true, 'message' => "Which item would you like as the replacement: {$names}?"];
    }
    if ($newRes['status'] !== 'exact') {
        return ['ok' => false, 'message' => "I couldn't find '{$newQuery}' on our menu."];
    }

    $oldRow = $oldFound['row'];
    $newProd = $newRes['product'];
    $newQty = $qty !== null ? max(1, min(20, $qty)) : (int) $oldRow['qty'];

    $avail = is_flavour_available($newProd, $newQty);
    if (!$avail['ok']) {
        return ['ok' => false, 'message' => $avail['reason']];
    }

    $newSize = ($size !== null && isset(SIP_SIZE_DELTAS[$size])) ? $size : $oldRow['size'];
    $newMilk = $milk !== null ? $milk : '';
    $calc = compute_item_price($newProd, $newSize, $newMilk);

    $pdo->prepare('UPDATE chat_cart_items SET flavour_id = ?, item_name = ?, size = ?, milk = ?, details = ?, unit_price = ?, qty = ? WHERE id = ? AND session_id = ?')
        ->execute([$newProd['id'], $newProd['name'], $calc['size'], $calc['milk'], $calc['details'], $calc['unitPrice'], $newQty, (int) $oldRow['id'], $sessionId]);

    return [
        'ok' => true,
        'action' => 'replace_cart_item',
        'message' => "Replaced {$oldRow['item_name']} with {$newQty}× {$newProd['name']} ({$calc['size']}).",
    ];
}

function confirm_order(PDO $pdo, int $sessionId, array $sessionRow, array $settings, array $customerData = []): array {
    $fulfillment = strtolower((string) ($customerData['fulfillmentType'] ?? ($sessionRow['fulfillment_type'] ?? 'delivery')));
    if ($fulfillment !== 'pickup') $fulfillment = 'delivery';
    $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
    if (empty($totals['items'])) {
        return ['ok' => false, 'message' => 'Your cart is empty. Please add an item before confirming your order.'];
    }

    $cName = cleanText((string) ($customerData['customerName'] ?? ($sessionRow['customer_name'] ?? '')), 100);
    if (strcasecmp($cName, 'Guest') === 0) $cName = '';
    $cPhone = cleanText((string) ($customerData['phone'] ?? ($sessionRow['phone'] ?? '')), 40);
    $cAddress = $fulfillment === 'pickup'
        ? 'Store Pickup (Demo)'
        : cleanText((string) ($customerData['address'] ?? ($sessionRow['delivery_address'] ?? '')), 255);
    $userId = !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : (!empty($sessionRow['user_id']) ? (int) $sessionRow['user_id'] : null);

    $missing = [];
    if ($cName === '') $missing[] = 'full name';
    if (normalize_phone($cPhone) === '') $missing[] = 'valid phone number';
    if ($fulfillment === 'delivery' && $cAddress === '') $missing[] = 'delivery address';
    if (!empty($missing)) {
        return [
            'ok' => false,
            'needsInfo' => true,
            'message' => 'Before I confirm your demo order, please share your ' . implode(', ', $missing) . ' (and confirm Delivery or Pickup).',
        ];
    }

    // Save/update customer record (deduplicated by normalized_phone)
    $custRes = upsert_customer($pdo, $cName, $cPhone, $cAddress, $userId);
    $customerId = $custRes['ok'] ? (int) $custRes['customer']['id'] : null;
    $normPhone = normalize_phone($cPhone);

    $orderCode = 'SIP-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $paymentMethod = cleanText((string) ($customerData['paymentMethod'] ?? 'Cash on Delivery (Demo)'), 50);

    try {
        $pdo->beginTransaction();

        $pChk = $pdo->prepare('SELECT id, name, stock_qty, is_available, is_active FROM flavours WHERE id = ? FOR UPDATE');
        $stockUpd = $pdo->prepare('UPDATE flavours SET stock_qty = stock_qty - ?, is_available = IF(stock_qty - ? > 0, is_available, 0) WHERE id = ?');

        foreach ($totals['items'] as $it) {
            $pChk->execute([$it['id']]);
            $pRow = $pChk->fetch();
            if (!$pRow || !(int) ($pRow['is_active'] ?? 1)) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => "{$it['name']} is no longer available. Please update your cart."];
            }
            if (isset($pRow['stock_qty']) && ((int) $pRow['stock_qty'] < (int) $it['qty'] || !(int) ($pRow['is_available'] ?? 1))) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => "Insufficient stock for {$pRow['name']} (available: " . (int) $pRow['stock_qty'] . ').'];
            }
        }

        try {
            $oIns = $pdo->prepare(
                'INSERT INTO orders (order_code, user_id, customer_id, customer_name, phone, address, payment_method, subtotal, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $oIns->execute([$orderCode, $userId, $customerId, $cName, $cPhone, $cAddress, $paymentMethod, $totals['total'], 'Confirmed']);
        } catch (PDOException $ex) {
            $oIns = $pdo->prepare(
                'INSERT INTO orders (order_code, customer_name, phone, address, payment_method, subtotal, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $oIns->execute([$orderCode, $cName, $cPhone, $cAddress, $paymentMethod, $totals['total'], 'Confirmed']);
        }

        $orderId = (int) $pdo->lastInsertId();
        $itemIns = $pdo->prepare('INSERT INTO order_items (order_id, flavour_id, name, details, unit_price, qty) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($totals['items'] as $it) {
            $itemIns->execute([$orderId, $it['id'], $it['name'], $it['details'], $it['price'], $it['qty']]);
            $stockUpd->execute([$it['qty'], $it['qty'], $it['id']]);
        }

        // Clear server-side cart & record last_order_code on session
        $pdo->prepare('DELETE FROM chat_cart_items WHERE session_id = ?')->execute([$sessionId]);
        try {
            $pdo->prepare('UPDATE chat_sessions SET customer_id = ?, customer_name = ?, phone = ?, normalized_phone = ?, delivery_address = ?, summary_presented = 0, last_order_code = ? WHERE id = ?')
                ->execute([$customerId, $cName, $cPhone, $normPhone, $cAddress, $orderCode, $sessionId]);
        } catch (PDOException $ex) {
            $pdo->prepare('UPDATE chat_sessions SET customer_name = ? WHERE id = ?')->execute([$cName, $sessionId]);
        }

        $pdo->commit();

        return [
            'ok' => true,
            'action' => 'confirm_order',
            'order' => [
                'orderCode' => $orderCode,
                'customerName' => $cName,
                'phone' => $cPhone,
                'address' => $cAddress,
                'paymentMethod' => $paymentMethod,
                'subtotal' => $totals['total'],
                'deliveryFee' => $totals['deliveryFee'],
                'status' => 'Confirmed',
                'createdAt' => date('Y-m-d H:i:s'),
                'items' => $totals['items'],
            ],
            'totals' => $totals,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('confirm_order error: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Could not finalize the order right now. Please try again.'];
    }
}

function modify_confirmed_order(PDO $pdo, string $orderCode, array $sessionRow, array $flavours, array $settings, array $modData): array {
    $code = strtoupper(cleanText($orderCode ?: (string) ($sessionRow['last_order_code'] ?? ''), 24));
    if ($code === '') {
        return ['ok' => false, 'message' => 'Please share the order code (e.g., SIP-XXXXXX) you would like to modify.'];
    }

    try {
        $st = $pdo->prepare('SELECT * FROM orders WHERE order_code = ? LIMIT 1');
        $st->execute([$code]);
        $order = $st->fetch();
        if (!$order) {
            return ['ok' => false, 'message' => "I couldn't find order {$code}."];
        }

        // Verify ownership (session placed it, or matching verified phone / customer_id / user_id)
        $ownsOrder = false;
        if (!empty($sessionRow['last_order_code']) && strcasecmp($sessionRow['last_order_code'], $code) === 0) {
            $ownsOrder = true;
        }
        if (!empty($sessionRow['customer_id']) && !empty($order['customer_id']) && (int) $sessionRow['customer_id'] === (int) $order['customer_id']) {
            $ownsOrder = true;
        }
        if (!empty($_SESSION['user_id']) && !empty($order['user_id']) && (int) $_SESSION['user_id'] === (int) $order['user_id']) {
            $ownsOrder = true;
        }
        $sessNorm = (string) ($sessionRow['normalized_phone'] ?? '');
        if ($sessNorm !== '' && normalize_phone((string) ($order['phone'] ?? '')) === $sessNorm) {
            $ownsOrder = true;
        }

        if (!$ownsOrder) {
            return [
                'ok' => false,
                'message' => "For your privacy, please share the phone number used on order {$code} before I can view or modify it.",
            ];
        }

        if (in_array($order['status'], SIP_LOCKED_STATUSES, true) || !in_array($order['status'], SIP_MODIFIABLE_STATUSES, true)) {
            return [
                'ok' => false,
                'locked' => true,
                'message' => "Order {$code} is currently '{$order['status']}' and can no longer be modified. I can help you place a new order or contact support.",
            ];
        }

        $op = (string) ($modData['operation'] ?? '');
        $oid = (int) $order['id'];
        $pdo->beginTransaction();

        if ($op === 'add') {
            $res = resolve_flavour($flavours, (string) ($modData['item'] ?? ''));
            if ($res['status'] !== 'exact') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => "Please specify the exact item you want to add to order {$code}."];
            }
            $prod = $res['product'];
            $qty = max(1, min(20, (int) ($modData['qty'] ?? 1)));
            $avail = is_flavour_available($prod, $qty);
            if (!$avail['ok']) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => $avail['reason']];
            }
            $calc = compute_item_price($prod, (string) ($modData['size'] ?? 'Medium'), (string) ($modData['milk'] ?? ''));
            $pdo->prepare('INSERT INTO order_items (order_id, flavour_id, name, details, unit_price, qty) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$oid, $prod['id'], $prod['name'], $calc['details'], $calc['unitPrice'], $qty]);
            $pdo->prepare('UPDATE flavours SET stock_qty = GREATEST(0, stock_qty - ?), is_available = IF(stock_qty - ? > 0, is_available, 0) WHERE id = ?')
                ->execute([$qty, $qty, $prod['id']]);
            $summary = "Added {$qty}× {$prod['name']} ({$calc['size']}) to order {$code}.";
        } elseif ($op === 'remove') {
            $q = strtolower(trim((string) ($modData['item'] ?? '')));
            $iSt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ?');
            $iSt->execute([$oid]);
            $items = $iSt->fetchAll();
            $target = null;
            foreach ($items as $it) {
                if ($q !== '' && (strtolower($it['flavour_id']) === $q || str_contains(strtolower($it['name']), $q))) {
                    $target = $it;
                    break;
                }
            }
            if (!$target) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => "I couldn't find '{$modData['item']}' in order {$code}."];
            }
            $pdo->prepare('DELETE FROM order_items WHERE id = ?')->execute([(int) $target['id']]);
            $pdo->prepare('UPDATE flavours SET stock_qty = stock_qty + ?, is_available = 1 WHERE id = ?')
                ->execute([(int) $target['qty'], $target['flavour_id']]);
            $summary = "Removed {$target['name']} from order {$code}.";
        } elseif ($op === 'replace') {
            $oldQ = strtolower(trim((string) ($modData['oldItem'] ?? '')));
            $newRes = resolve_flavour($flavours, (string) ($modData['newItem'] ?? ''));
            if ($newRes['status'] !== 'exact') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => "I couldn't find '{$modData['newItem']}' on the menu."];
            }
            $iSt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ?');
            $iSt->execute([$oid]);
            $target = null;
            foreach ($iSt->fetchAll() as $it) {
                if ($oldQ !== '' && (strtolower($it['flavour_id']) === $oldQ || str_contains(strtolower($it['name']), $oldQ))) {
                    $target = $it;
                    break;
                }
            }
            if (!$target) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => "I couldn't find '{$modData['oldItem']}' in order {$code}."];
            }
            $newProd = $newRes['product'];
            $newQty = max(1, (int) ($modData['qty'] ?? $target['qty']));
            $avail = is_flavour_available($newProd, $newQty);
            if (!$avail['ok']) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => $avail['reason']];
            }
            $calc = compute_item_price($newProd, (string) ($modData['size'] ?? 'Medium'), (string) ($modData['milk'] ?? ''));
            $pdo->prepare('UPDATE flavours SET stock_qty = stock_qty + ?, is_available = 1 WHERE id = ?')
                ->execute([(int) $target['qty'], $target['flavour_id']]);
            $pdo->prepare('UPDATE order_items SET flavour_id = ?, name = ?, details = ?, unit_price = ?, qty = ? WHERE id = ?')
                ->execute([$newProd['id'], $newProd['name'], $calc['details'], $calc['unitPrice'], $newQty, (int) $target['id']]);
            $pdo->prepare('UPDATE flavours SET stock_qty = GREATEST(0, stock_qty - ?), is_available = IF(stock_qty - ? > 0, is_available, 0) WHERE id = ?')
                ->execute([$newQty, $newQty, $newProd['id']]);
            $summary = "Replaced {$target['name']} with {$newQty}× {$newProd['name']} ({$calc['size']}) in order {$code}.";
        } else {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Please specify whether to add, remove, or replace an item in your order.'];
        }

        // Recalculate order total safely
        $sumSt = $pdo->prepare('SELECT COALESCE(SUM(unit_price * qty), 0) FROM order_items WHERE order_id = ?');
        $sumSt->execute([$oid]);
        $itemsSubtotal = (int) $sumSt->fetchColumn();
        $del = get_delivery_config($settings);
        $fee = ($itemsSubtotal === 0 || $itemsSubtotal >= $del['freeAbove']) ? 0 : $del['standardFee'];
        $newTotal = $itemsSubtotal + $fee;
        $pdo->prepare('UPDATE orders SET subtotal = ? WHERE id = ?')->execute([$newTotal, $oid]);
        $pdo->prepare('INSERT INTO notifications (type, title, body) VALUES (?, ?, ?)')->execute(['inquiry', "Order Modified: {$code}", $summary]);
        $pdo->commit();

        return [
            'ok' => true,
            'action' => 'modify_confirmed_order',
            'orderCode' => $code,
            'subtotal' => $newTotal,
            'message' => "{$summary} Updated total: Rs {$newTotal}.",
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('modify_confirmed_order error: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Could not update the confirmed order right now.'];
    }
}

function format_cart_summary(array $totals): string {
    if (empty($totals['items'])) {
        return "Your cart is currently empty.";
    }
    $lines = [];
    foreach ($totals['items'] as $idx => $it) {
        $n = $idx + 1;
        $lines[] = "{$n}. {$it['qty']}× {$it['name']} ({$it['size']}) — Rs " . number_format((int) $it['lineTotal']);
    }
    $lines[] = "Subtotal: Rs " . number_format((int) $totals['subtotal']);
    if (($totals['fulfillmentType'] ?? 'delivery') === 'pickup') {
        $lines[] = "Pickup: Free";
    } else {
        $lines[] = $totals['deliveryFee'] === 0
            ? "Delivery: Free (above Rs " . number_format((int) $totals['freeDeliveryAbove']) . ")"
            : "Delivery: Rs " . number_format((int) $totals['deliveryFee']);
    }
    $lines[] = "Total: Rs " . number_format((int) $totals['total']);
    return implode("\n", $lines);
}

function build_compact_menu(array $flavours): string {
    $lines = [];
    foreach ($flavours as $fl) {
        $avail = (!isset($fl['is_available']) || (int) $fl['is_available'] === 1) && (!isset($fl['stock_qty']) || (int) $fl['stock_qty'] > 0);
        $stockNote = $avail ? '' : ' [OUT]';
        $lines[] = "{$fl['id']}|{$fl['name']} ({$fl['category']})|Rs {$fl['base_price']}{$stockNote}";
    }
    return implode("\n", $lines);
}

function build_compact_cart(array $totals): string {
    if (empty($totals['items'])) return 'EMPTY';
    $lines = [];
    foreach ($totals['items'] as $it) {
        $lines[] = "{$it['id']}: {$it['qty']}x {$it['name']} ({$it['size']}) Rs {$it['lineTotal']}";
    }
    return implode('; ', $lines) . " | Sub: Rs {$totals['subtotal']} | Del: Rs {$totals['deliveryFee']} | Total: Rs {$totals['total']}";
}

function sync_client_cart_to_session(PDO $pdo, int $sessionId, array $flavours, array $clientCart): void {
    // Only seed DB cart from client cart if DB cart is empty and client has items
    // (keeps website cart and chatbot cart synchronized on first message after page reload)
    try {
        $cntSt = $pdo->prepare('SELECT COUNT(*) FROM chat_cart_items WHERE session_id = ?');
        $cntSt->execute([$sessionId]);
        $existingCount = (int) $cntSt->fetchColumn();
        if ($existingCount > 0 || empty($clientCart)) return;

        foreach (array_slice($clientCart, 0, 20) as $ci) {
            if (!is_array($ci)) continue;
            $fid = cleanText((string) ($ci['id'] ?? ''), 40);
            $qty = max(1, min(20, (int) ($ci['qty'] ?? 1)));
            $details = cleanText((string) ($ci['details'] ?? ''), 255);
            $size = 'Medium';
            if (stripos($details, 'Small') !== false) $size = 'Small';
            elseif (stripos($details, 'Large') !== false) $size = 'Large';
            $milk = '';
            if (stripos($details, 'Oat') !== false) $milk = 'Oat';
            elseif (stripos($details, 'Almond') !== false) $milk = 'Almond';
            if ($fid !== '') {
                add_to_cart($pdo, $sessionId, $flavours, $fid, $qty, $size, $milk);
            }
        }
    } catch (Throwable $e) {
        // Ignore if table not migrated yet
    }
}

function detect_flavour_in_text(array $flavours, string $text): array {
    $lower = strtolower($text);
    // Check Caramel Cloud variants carefully first
    if (str_contains($lower, 'caramel cloud')) {
        if (str_contains($lower, 'coffee')) {
            foreach ($flavours as $fl) {
                if ($fl['id'] === 'caramel-coffee') return ['status' => 'exact', 'product' => $fl];
            }
        }
        if (str_contains($lower, 'frappe') || str_contains($lower, 'frappé')) {
            foreach ($flavours as $fl) {
                if ($fl['id'] === 'caramel') return ['status' => 'exact', 'product' => $fl];
            }
        }
        $cc = array_values(array_filter($flavours, fn($fl) => stripos($fl['name'], 'caramel cloud') !== false));
        if (count($cc) > 1) {
            return ['status' => 'ambiguous', 'matches' => $cc];
        }
    }

    // Longer names first so "Caramel Biscuit" matches before "Caramel"
    $sorted = $flavours;
    usort($sorted, fn($a, $b) => strlen($b['name']) <=> strlen($a['name']));
    foreach ($sorted as $fl) {
        $nameL = strtolower($fl['name']);
        $idL = strtolower($fl['id']);
        if (str_contains($lower, $nameL) || str_contains($lower, $idL)) {
            return ['status' => 'exact', 'product' => $fl];
        }
    }

    // Short word aliases (e.g., "matcha", "strawberry", "mocha", "mango", "berry", "mint", "pista", "coconut", "kesar", "cookies")
    $matches = [];
    foreach ($flavours as $fl) {
        $w = strtolower($fl['word'] ?? '');
        if ($w !== '' && preg_match('/\b' . preg_quote($w, '/') . '\b/i', $lower)) {
            $matches[] = $fl;
        }
    }
    if (count($matches) === 1) return ['status' => 'exact', 'product' => $matches[0]];
    if (count($matches) > 1) return ['status' => 'ambiguous', 'matches' => $matches];
    return ['status' => 'none', 'matches' => []];
}

function try_deterministic_cart_action(PDO $pdo, int $sessionId, array $flavours, array $settings, string $userMsg, string $fulfillment = 'delivery'): ?array {
    $msg = trim($userMsg);
    $lower = strtolower($msg);
    $isUrdu = (bool) preg_match('/(kar do|kardo|karna|chahiye|mera|meri|mujhe|kitna|batao|dikhao|mein|kya|jagah|hata|nikal|ek|yeh|ye|iska|iski|uski|aur|bhai|shukriya|de do|dedo|bhej|bana|hai|theek|acha|nahi|bhi|ہو|ہے|کیا|میرا|کریں|مجھے|چاہیے|دکھاؤ)/i', $lower);

    // 0. Greetings (instant reply, 0 API cost)
    if (preg_match('/^(hi+|hello+|hey+|salam+|slam+|assalam\s*o\s*alaikum|aslam\s*o\s*alaikum|aoa|yo|hy+|good\s*(morning|afternoon|evening))\b[!.,\s]*$/i', $msg)) {
        return [
            'handled' => true,
            'intent' => 'greeting',
            'actionResult' => null,
            'reply' => "Hey! Welcome to SIP THEORY! 🥤\nHow can I help you today? You can ask for the menu, prices, or tell me what you'd like to order!",
            'cart' => calculate_order_total($pdo, $sessionId, $settings, $fulfillment),
            'cartTouched' => false,
        ];
    }

    // 0a. Thanks / acknowledgements
    if (preg_match('/^(thanks?|thank\s+you|thx|shukriya|jazakallah|ok+|okay|theek\s+hai|acha|bye|allah\s*hafiz)\b[!.,\s]*$/i', $msg)) {
        return [
            'handled' => true,
            'intent' => 'greeting',
            'actionResult' => null,
            'reply' => $isUrdu
                ? "Shukriya! Aur kuch chahiye to zaroor batayein. 😊"
                : "You're welcome! Let me know if you'd like anything else. 😊",
            'cart' => calculate_order_total($pdo, $sessionId, $settings, $fulfillment),
            'cartTouched' => false,
        ];
    }

    // 0b. Menu & Prices (real MySQL data, 0 API cost)
    if (preg_match('/\b(menu|prices?|rates?|list|drinks?|ice\s*cream|items?|kya\s+kya\s+hai)\b/i', $lower)
        && !preg_match('/\b(cart|bag|add|remove|replace|jagah|chahiye|order|confirm|cancel|delete|hata)\b/i', $lower)) {
        $lines = [];
        foreach ($flavours as $fl) {
            $tag = stripos($fl['name'], 'caramel cloud') !== false ? " ({$fl['category']})" : '';
            $lines[] = "• {$fl['name']}{$tag}: Rs " . number_format((int) $fl['base_price']);
        }
        return [
            'handled' => true,
            'intent' => 'menu',
            'actionResult' => null,
            'reply' => "Our Menu:\n" . implode("\n", $lines) . "\n\nJust tell me which one you'd like to order!",
            'cart' => calculate_order_total($pdo, $sessionId, $settings, $fulfillment),
            'cartTouched' => false,
        ];
    }

    // 0c. Store hours / delivery / location / contact (real MySQL settings, 0 API cost)
    if (preg_match('/\b(hours?|timing|open|close|location|where|delivery\s*(fee|charges?|info|time)?|fee|charges?|contact|email)\b/i', $lower)
        && !preg_match('/\b(confirm|my\s+address|add|remove|replace|jagah)\b/i', $lower)
        && !preg_match('/\b(total|bill)\b/i', $lower)) {
        $loc = $settings['store_location'] ?? 'Gulberg III, Lahore (Demo Store)';
        $hrs = $settings['opening_hours'] ?? 'Every day 12:00 PM – 12:00 AM';
        $del = $settings['delivery_info'] ?? 'Free delivery above Rs 1,200 (Rs 150 standard).';
        $cnt = $settings['contact_info'] ?? 'hello@siptheory.demo';
        return [
            'handled' => true,
            'intent' => 'store_info',
            'actionResult' => null,
            'reply' => "📍 {$loc}\n🕒 {$hrs}\n🚚 {$del}\n📞 {$cnt}",
            'cart' => calculate_order_total($pdo, $sessionId, $settings, $fulfillment),
            'cartTouched' => false,
        ];
    }

    // 1. Check total / bill ("Mera bill kitna bana hai?", "total kitna", "how much")
    if (preg_match('/\b(total|bill|grand\s+total|amount|pais[ae]y?|how\s+much)\b/i', $lower)
        && !preg_match('/\b(add|remove|replace|jagah|confirm)\b/i', $lower)) {
        $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
        if (empty($totals['items'])) {
            return [
                'handled' => true,
                'intent' => 'view_cart',
                'actionResult' => 'cart_viewed',
                'reply' => $isUrdu ? 'Aapka cart abhi khali hai.' : 'Your cart is currently empty.',
                'cart' => $totals,
                'cartTouched' => false,
            ];
        }
        $tFmt = number_format((int) $totals['total']);
        $reply = $isUrdu
            ? "Aapka current total Rs {$tFmt} hai."
            : "Your current total is Rs {$tFmt}.";
        if ($totals['deliveryFee'] > 0) {
            $reply .= " (Subtotal: Rs " . number_format((int) $totals['subtotal']) . " + Delivery: Rs " . number_format((int) $totals['deliveryFee']) . ")";
        }
        return [
            'handled' => true,
            'intent' => 'view_cart',
            'actionResult' => 'cart_viewed',
            'reply' => $reply,
            'cart' => $totals,
            'cartTouched' => false,
        ];
    }

    // 2. View cart ("Cart dikhao.", "cart mein kya hai", "show bag", "summary")
    if (preg_match('/\b(cart|bag|basket|summary)\b/i', $lower)
        && preg_match('/\b(dikhao|show|view|check|kya|mein|my|mera|meri|open|list|summary|status)\b/i', $lower)
        && !preg_match('/\b(add|remove|replace|jagah|delete|hata|nikal|confirm)\b/i', $lower)
        || preg_match('/^(cart|bag|my\s+cart|my\s+bag|order\s+summary|show\s+cart)\s*[!?.]*$/i', $msg)) {
        $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
        return [
            'handled' => true,
            'intent' => 'view_cart',
            'actionResult' => 'cart_viewed',
            'reply' => format_cart_summary($totals),
            'cart' => $totals,
            'cartTouched' => true,
        ];
    }

    // 2b. Order confirmation readiness (shows full summary & asks delivery/pickup + details)
    if (preg_match('/\b(confirm|checkout|place\s+(?:my\s+)?order|final\s+kar|book\s+kar|order\s+pakka)\b/i', $lower)
        && !preg_match('/\bSIP-[A-Z0-9]{4,10}\b/i', $msg)) {
        $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
        if (empty($totals['items'])) {
            return [
                'handled' => true,
                'intent' => 'confirm_order',
                'actionResult' => null,
                'reply' => $isUrdu
                    ? 'Aapka cart abhi khali hai. Pehle koi drink ya ice cream select kar lein!'
                    : 'Your cart is empty. Please add an item before confirming your order!',
                'cart' => $totals,
                'cartTouched' => false,
            ];
        }
        $summary = format_cart_summary($totals);
        $reply = $isUrdu
            ? "Yeh raha aapka order summary:\n{$summary}\n\nConfirm karne ke liye batayein:\n• Delivery ya Pickup?\n• Aapka naam aur phone number" . ($fulfillment === 'pickup' ? '' : "\n• Delivery address") . "\n(Demo order — koi real payment nahi hogi)"
            : "Here is your order summary:\n{$summary}\n\nTo confirm your demo order, please share:\n• Delivery or Pickup?\n• Your name & phone number" . ($fulfillment === 'pickup' ? '' : "\n• Delivery address") . "\n(University demo — no real payment taken)";
        return [
            'handled' => true,
            'intent' => 'confirm_order',
            'actionResult' => 'cart_viewed',
            'reply' => $reply,
            'cart' => $totals,
            'cartTouched' => true,
        ];
    }

    // 3. Replace item ("X ki jagah Y kar do", "iski jagah Y", "replace X with Y", "swap X with Y", "change X to Y")
    if (preg_match('/(.+?)\s+(?:ki\s+jagah|instead\s+of|ki\s+bajaye)\s+(.+)/i', $msg, $m)
        || preg_match('/(?:replace|swap|change)\s+(.+?)\s+(?:with|to|for)\s+(.+)/i', $msg, $m)) {
        $isPronoun = (bool) preg_match('/^(iski|is|uski|us|yeh|ye|it|that|this|last\s+one)\b/i', trim($m[1]));
        $oldPart = $isPronoun ? '' : trim($m[1]);
        $newPart = trim($m[2]);

        $newDet = detect_flavour_in_text($flavours, $newPart);
        if ($newDet['status'] === 'ambiguous') {
            $opts = implode(' ya ', array_map('format_flavour_label', $newDet['matches']));
            return [
                'handled' => true,
                'intent' => 'modify_cart',
                'actionResult' => null,
                'reply' => "Which one would you like: {$opts}?",
                'cart' => calculate_order_total($pdo, $sessionId, $settings, $fulfillment),
                'cartTouched' => false,
            ];
        }
        if ($newDet['status'] === 'exact') {
            $oldQuery = '';
            $oldLabel = '';
            if ($oldPart !== '') {
                $oldDet = detect_flavour_in_text($flavours, $oldPart);
                if ($oldDet['status'] === 'exact') {
                    $oldQuery = $oldDet['product']['id'];
                    $oldLabel = $oldDet['product']['name'];
                } else {
                    $oldQuery = $oldPart;
                }
            }
            $res = replace_cart_item($pdo, $sessionId, $flavours, $oldQuery, $newDet['product']['id']);
            $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
            if ($res['ok']) {
                $tFmt = number_format((int) $totals['total']);
                $reply = $isUrdu
                    ? "Done! " . ($oldLabel ?: 'Previous item') . " replace karke {$newDet['product']['name']} add kar diya.\nNew Total: Rs {$tFmt}."
                    : "Done! Replaced " . ($oldLabel ?: 'the item') . " with {$newDet['product']['name']}.\nNew Total: Rs {$tFmt}.";
            } else {
                $reply = $res['message'];
            }
            return [
                'handled' => true,
                'intent' => 'modify_cart',
                'actionResult' => $res['ok'] ? 'cart_updated' : null,
                'reply' => $reply,
                'cart' => $totals,
                'cartTouched' => $res['ok'],
            ];
        }
    }

    // 4. Remove item ("Matcha remove kar do", "remove matcha", "Matcha hata do")
    if (preg_match('/\b(remove|delete|hata|nikal|drop)\b/i', $lower) && !preg_match('/\border\s+SIP-/i', $lower)) {
        $det = detect_flavour_in_text($flavours, $msg);
        $useLast = (bool) preg_match('/\b(last|yeh|ye|it|that|iski)\b/i', $lower);
        if ($det['status'] === 'exact' || $useLast) {
            $q = $det['status'] === 'exact' ? $det['product']['id'] : '';
            $res = remove_from_cart($pdo, $sessionId, $q, null, $useLast);
            $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
            $tFmt = number_format((int) $totals['total']);
            $reply = $res['ok']
                ? ($isUrdu ? "{$res['message']}\nNew Total: Rs {$tFmt}." : "{$res['message']}\nNew Total: Rs {$tFmt}.")
                : $res['message'];
            return [
                'handled' => true,
                'intent' => 'modify_cart',
                'actionResult' => $res['ok'] ? 'cart_updated' : null,
                'reply' => $reply,
                'cart' => $totals,
                'cartTouched' => $res['ok'],
            ];
        }
    }

    // 5. Update quantity ("quantity 2 kar do", "make it 3", "aur ek add kar do")
    if (preg_match('/\b(qty|quantity)\s*(?:to\s*)?(\d{1,2})\b/i', $lower, $qm)
        || preg_match('/\bmake\s+(?:it|that)\s+(\d{1,2})\b/i', $lower, $qm)) {
        $newQty = (int) end($qm);
        $det = detect_flavour_in_text($flavours, $msg);
        $q = $det['status'] === 'exact' ? $det['product']['id'] : '';
        $res = update_cart_item($pdo, $sessionId, $flavours, $q, $newQty);
        $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
        $tFmt = number_format((int) $totals['total']);
        $reply = $res['ok']
            ? "{$res['message']}\nNew Total: Rs {$tFmt}."
            : $res['message'];
        return [
            'handled' => true,
            'intent' => 'modify_cart',
            'actionResult' => $res['ok'] ? 'cart_updated' : null,
            'reply' => $reply,
            'cart' => $totals,
            'cartTouched' => $res['ok'],
        ];
    }

    // 5b. Relative quantity ("aur ek", "ek aur", "double kar do", "1 kam kar do")
    if (preg_match('/\b(aur\s+ek|ek\s+aur|one\s+more|plus\s+1|\+1|increase|badha\s*do)\b/i', $lower)
        || preg_match('/\b(1\s*kam|ek\s+kam|minus\s+1|-1|decrease|kam\s*kar\s*do)\b/i', $lower)) {
        $delta = preg_match('/\b(1\s*kam|ek\s+kam|minus\s+1|-1|decrease|kam\s*kar\s*do)\b/i', $lower) ? -1 : 1;
        $det = detect_flavour_in_text($flavours, $msg);
        $q = $det['status'] === 'exact' ? $det['product']['id'] : '';
        $res = update_cart_item($pdo, $sessionId, $flavours, $q, null, $delta);
        $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
        $tFmt = number_format((int) $totals['total']);
        return [
            'handled' => true,
            'intent' => 'modify_cart',
            'actionResult' => $res['ok'] ? 'cart_updated' : null,
            'reply' => $res['ok'] ? "{$res['message']}\nNew Total: Rs {$tFmt}." : $res['message'],
            'cart' => $totals,
            'cartTouched' => $res['ok'],
        ];
    }

    // 6. Add item — natural English, Urdu & Roman Urdu (even without exact keyword "add"!)
    $detAdd = detect_flavour_in_text($flavours, $msg);
    $hasAddVerb = (bool) preg_match('/\b(add|chahiye|order|daal|dal|shamil|want|need|buy|de\s*do|dedo|bhej\s*do|lena|lene|bhi|ek|one|give|get|i\'ll\s+have|mujhe)\b/i', $lower);
    $isQuestionOnly = (bool) preg_match('/\b(price\s+kya|kya\s+price|kitne\s+ka|how\s+much|ingredients?|details?|story|about)\b/i', $lower);
    $isBlockedVerb = (bool) preg_match('/\b(confirm|final|address|cancel|replace|jagah|remove|hata|nikal|delete)\b/i', $lower);

    if (!$isBlockedVerb && $detAdd['status'] !== 'none' && !$isQuestionOnly) {
        if ($detAdd['status'] === 'ambiguous') {
            $opts = implode(' ya ', array_map('format_flavour_label', $detAdd['matches']));
            return [
                'handled' => true,
                'intent' => 'add_to_cart',
                'actionResult' => null,
                'reply' => $isUrdu ? "Aapko kaunsa chahiye: {$opts}?" : "Which one would you like: {$opts}?",
                'cart' => calculate_order_total($pdo, $sessionId, $settings, $fulfillment),
                'cartTouched' => false,
            ];
        }
        $wordCount = count(preg_split('/\s+/', $msg) ?: []);
        if ($detAdd['status'] === 'exact' && ($hasAddVerb || $wordCount <= 5)) {
            $qty = 1;
            if (preg_match('/\b(\d{1,2})\s*(?:x|×|cups?)?\s*' . preg_quote($detAdd['product']['word'], '/') . '/i', $lower, $nm)) {
                $qty = max(1, min(20, (int) $nm[1]));
            } elseif (preg_match('/\b(?:add|want|need|order)\s+(\d{1,2})\b/i', $lower, $nm)) {
                $qty = max(1, min(20, (int) $nm[1]));
            }
            $size = 'Medium';
            if (preg_match('/\b(small|chota|choti)\b/i', $lower)) $size = 'Small';
            elseif (preg_match('/\b(large|bara|bari)\b/i', $lower)) $size = 'Large';

            $res = add_to_cart($pdo, $sessionId, $flavours, $detAdd['product']['id'], $qty, $size);
            $totals = calculate_order_total($pdo, $sessionId, $settings, $fulfillment);
            if ($res['ok']) {
                $tFmt = number_format((int) $totals['total']);
                $pFmt = number_format((int) $detAdd['product']['base_price']);
                $qtyLabel = $qty > 1 ? "{$qty}× " : '';
                $reply = $isUrdu
                    ? "{$qtyLabel}{$detAdd['product']['name']} (Rs {$pFmt}) cart mein add kar diya! 🥤\nNew Total: Rs {$tFmt}"
                    : "Added {$qtyLabel}{$detAdd['product']['name']} (Rs {$pFmt}) to your cart! 🥤\nNew Total: Rs {$tFmt}";
            } else {
                $reply = $res['message'];
            }
            return [
                'handled' => true,
                'intent' => 'add_to_cart',
                'actionResult' => $res['ok'] ? 'cart_updated' : null,
                'reply' => $reply,
                'cart' => $totals,
                'cartTouched' => $res['ok'],
            ];
        }
    }

    // 6b. Asking price/details of a specific product (0 API cost)
    if ($detAdd['status'] === 'exact' && $isQuestionOnly) {
        $p = $detAdd['product'];
        $pFmt = number_format((int) $p['base_price']);
        return [
            'handled' => true,
            'intent' => 'menu',
            'actionResult' => null,
            'reply' => "{$p['name']} ({$p['category']}) — Rs {$pFmt}. Add karna ho to bas \"{$p['name']} add kar do\" likh dein! 🥤",
            'cart' => calculate_order_total($pdo, $sessionId, $settings, $fulfillment),
            'cartTouched' => false,
        ];
    }

    return null;
}

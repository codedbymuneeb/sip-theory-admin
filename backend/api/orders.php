<?php
// GET/POST /backend/api/orders.php — Server-validated checkout, order history & tracking
require_once __DIR__ . '/../config.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $code = strtoupper(cleanText((string) ($_GET['code'] ?? ''), 24));
    try {
        $pdo = db();
        if ($code !== '') {
            // Public order lookup returns non-PII summary unless authenticated as admin
            $isAdmin = !empty($_SESSION['is_admin']) || (!empty($_SESSION['admin_user_id']) && ($_SESSION['admin_user_role'] ?? '') === 'admin');
            if ($isAdmin) {
                $stmt = $pdo->prepare(
                    'SELECT id, order_code AS orderCode, customer_name AS customerName, phone, address,
                            payment_method AS paymentMethod, subtotal, status, created_at AS createdAt
                     FROM orders WHERE order_code = ? LIMIT 1'
                );
            } else {
                $stmt = $pdo->prepare(
                    'SELECT order_code AS orderCode, payment_method AS paymentMethod,
                            subtotal, status, created_at AS createdAt
                     FROM orders WHERE order_code = ? LIMIT 1'
                );
            }
            $stmt->execute([$code]);
            $order = $stmt->fetch();
            if (!$order) {
                respond(404, ['error' => 'Order code not found.']);
            }
            $order['subtotal'] = (int) $order['subtotal'];
            if (!$isAdmin) {
                $order['customerName'] = '';
                $order['address'] = '';
            }
            respond(200, ['order' => $order]);
        }

        // Listing multiple orders requires authentication (prevents PII leak)
        $isAdmin = !empty($_SESSION['is_admin']) || (!empty($_SESSION['admin_user_id']) && ($_SESSION['admin_user_role'] ?? '') === 'admin');
        if ($isAdmin) {
            $orders = $pdo->query(
                'SELECT id, order_code AS orderCode, customer_name AS customerName, address,
                        payment_method AS paymentMethod, subtotal, status, created_at AS createdAt
                 FROM orders ORDER BY id DESC LIMIT 50'
            )->fetchAll();
            respond(200, ['orders' => $orders]);
        }

        if (!empty($_SESSION['user_id'])) {
            $stmt = $pdo->prepare(
                'SELECT id, order_code AS orderCode, customer_name AS customerName, address,
                        payment_method AS paymentMethod, subtotal, status, created_at AS createdAt
                 FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 25'
            );
            $stmt->execute([(int) $_SESSION['user_id']]);
            respond(200, ['orders' => $stmt->fetchAll()]);
        }

        respond(401, ['error' => 'Authentication required to list orders. Provide ?code= to track a specific order.']);
    } catch (Throwable $e) {
        error_log('SIP Orders GET error: ' . $e->getMessage());
        respond(500, ['error' => 'Database error while loading orders.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed.']);
}

checkRateLimit('orders_create', 15, 60);

$data = readJson();
$items = $data['items'] ?? [];
$customerName = cleanText((string) ($data['customerName'] ?? ($_SESSION['user_name'] ?? 'Guest')), 100) ?: 'Guest';
$phone = cleanText((string) ($data['phone'] ?? ''), 40);
$address = cleanText((string) ($data['address'] ?? ''), 255);
$paymentMethod = cleanText((string) ($data['paymentMethod'] ?? 'Cash on Delivery (Demo)'), 50);

if (!is_array($items) || count($items) === 0 || count($items) > 30) {
    respond(400, ['error' => 'Cart is empty or has too many line items.']);
}

// Authoritative customization pricing (mirrors data/flavours.ts)
$SIZE_DELTA = ['Small' => -100, 'Medium' => 0, 'Large' => 150];
$MILK_DELTA = ['Full cream milk' => 0, 'Oat milk' => 120, 'Almond milk' => 140];
$TOPPING_DELTA = ['Whipped cream' => 90, 'Extra shot' => 150, 'Boba pearls' => 120];

function computeServerUnitPrice(int $basePrice, bool $hasMilk, string $details, array $sizeDelta, array $milkDelta, array $toppingDelta): int {
    $price = $basePrice;
    foreach ($sizeDelta as $label => $delta) {
        if (stripos($details, $label) !== false) {
            $price += $delta;
            break;
        }
    }
    if ($hasMilk) {
        foreach ($milkDelta as $label => $delta) {
            if (stripos($details, $label) !== false) {
                $price += $delta;
                break;
            }
        }
    }
    foreach ($toppingDelta as $label => $delta) {
        if (stripos($details, $label) !== false) {
            $price += $delta;
        }
    }
    return max(1, $price);
}

try {
    $pdo = db();
    $pdo->beginTransaction();

    $subtotal = 0;
    $cleanItems = [];
    $prodStmt = $pdo->prepare('SELECT id, name, base_price, has_milk, stock_qty, is_active, is_available FROM flavours WHERE id = ? FOR UPDATE');
    $stockStmt = $pdo->prepare('UPDATE flavours SET stock_qty = stock_qty - ?, is_available = IF(stock_qty - ? > 0, is_available, 0) WHERE id = ?');

    foreach ($items as $item) {
        $flavourId = cleanText((string) ($item['id'] ?? ''), 40);
        $details = cleanText((string) ($item['details'] ?? ''), 255);
        $qty = (int) ($item['qty'] ?? 0);

        if ($flavourId === '' || $qty <= 0 || $qty > 50) {
            $pdo->rollBack();
            respond(400, ['error' => 'Invalid order item quantity or ID.']);
        }

        $prodStmt->execute([$flavourId]);
        $prod = $prodStmt->fetch();
        if (!$prod || (isset($prod['is_active']) && !(int) $prod['is_active'])) {
            $pdo->rollBack();
            respond(400, ['error' => "Product '$flavourId' is not available."]);
        }

        if (isset($prod['stock_qty'])) {
            $avail = isset($prod['is_available']) ? (int) $prod['is_available'] : 1;
            if (!$avail || (int) $prod['stock_qty'] < $qty) {
                $pdo->rollBack();
                respond(409, ['error' => "Insufficient stock for {$prod['name']}."]);
            }
        }

        $serverUnitPrice = computeServerUnitPrice(
            (int) $prod['base_price'],
            (bool) $prod['has_milk'],
            $details,
            $SIZE_DELTA,
            $MILK_DELTA,
            $TOPPING_DELTA
        );

        $subtotal += $serverUnitPrice * $qty;
        $cleanItems[] = [
            'flavour_id' => $prod['id'],
            'name' => $prod['name'],
            'details' => $details,
            'unit_price' => $serverUnitPrice,
            'qty' => $qty,
        ];

        if (isset($prod['stock_qty'])) {
            $stockStmt->execute([$qty, $qty, $prod['id']]);
        }
    }

    $orderCode = 'SIP-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $initialStatus = 'Preparing';
    $userId = !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO orders (order_code, user_id, customer_name, phone, address, payment_method, subtotal, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$orderCode, $userId, $customerName, $phone, $address, $paymentMethod, $subtotal, $initialStatus]);
    } catch (PDOException $e) {
        // Fallback if migrations_audit_fix.sql has not yet added user_id
        $stmt = $pdo->prepare(
            'INSERT INTO orders (order_code, customer_name, phone, address, payment_method, subtotal, status)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$orderCode, $customerName, $phone, $address, $paymentMethod, $subtotal, $initialStatus]);
    }

    $orderId = (int) $pdo->lastInsertId();
    $itemStmt = $pdo->prepare(
        'INSERT INTO order_items (order_id, flavour_id, name, details, unit_price, qty)
         VALUES (?, ?, ?, ?, ?, ?)'
    );

    foreach ($cleanItems as $ci) {
        $itemStmt->execute([
            $orderId,
            $ci['flavour_id'],
            $ci['name'],
            $ci['details'],
            $ci['unit_price'],
            $ci['qty'],
        ]);
    }

    $pdo->commit();
    respond(201, [
        'orderCode' => $orderCode,
        'subtotal' => $subtotal,
        'status' => $initialStatus,
        'message' => 'Demo order saved to MySQL. Prices verified server-side. No real payment was taken.',
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SIP Orders POST error: ' . $e->getMessage());
    respond(500, ['error' => 'Could not save demo order. Make sure schema.sql is imported.']);
}

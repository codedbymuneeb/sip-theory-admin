<?php
// GET /backend/api/flavours.php — Fetch live active products, stock & ingredient images from MySQL
require_once __DIR__ . '/../config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(405, ['error' => 'Method not allowed.']);
}

function normalize_media_url(?string $url): ?string {
    if ($url === null) return null;
    $u = trim($url);
    if ($u === '') return null;
    // Ensure uploads resolve cleanly via Next.js route in both dev & production
    if (str_starts_with($u, '/assets/uploads/')) {
        $file = basename($u);
        return '/api/uploads/' . rawurlencode($file);
    }
    return $u;
}

try {
    $pdo = db();
    try {
        $rows = $pdo->query(
            'SELECT id, name, word, category, dark_hex AS dark, mid_hex AS mid, light_hex AS light,
                    base_price AS price, has_milk AS milk, description, story,
                    cup_image AS cupImage, part_images AS partImagesRaw,
                    stock_qty AS stockQty, low_stock_threshold AS lowStockThreshold,
                    is_active AS isActive, is_available AS isAvailable
             FROM flavours
             WHERE is_active = 1
             ORDER BY sort_order ASC, name ASC'
        )->fetchAll();
    } catch (PDOException $e) {
        $rows = $pdo->query(
            'SELECT id, name, word, category, dark_hex AS dark, mid_hex AS mid, light_hex AS light,
                    base_price AS price, has_milk AS milk, description, story, cup_image AS cupImage,
                    stock_qty AS stockQty, low_stock_threshold AS lowStockThreshold,
                    is_active AS isActive, is_available AS isAvailable
             FROM flavours
             WHERE is_active = 1
             ORDER BY sort_order ASC, name ASC'
        )->fetchAll();
    }

    // Load structured ingredients if product_ingredients table exists
    $ingredientsByFlavour = [];
    try {
        $ingRows = $pdo->query(
            'SELECT flavour_id, name, image_url FROM product_ingredients ORDER BY sort_order ASC, id ASC'
        )->fetchAll();
        foreach ($ingRows as $ir) {
            $norm = normalize_media_url($ir['image_url'] ?? '');
            if ($norm) {
                $ingredientsByFlavour[$ir['flavour_id']][] = [
                    'name' => (string) ($ir['name'] ?? ''),
                    'image' => $norm,
                ];
            }
        }
    } catch (PDOException $e) {
        // Table not migrated yet — fallback to part_images JSON below
    }

    foreach ($rows as &$row) {
        $row['price'] = (int) $row['price'];
        $row['milk'] = (bool) $row['milk'];
        $row['stockQty'] = (int) $row['stockQty'];
        $row['lowStockThreshold'] = (int) $row['lowStockThreshold'];
        $row['isActive'] = (bool) $row['isActive'];
        $row['isAvailable'] = (bool) $row['isAvailable'] && $row['stockQty'] > 0;
        $row['cupImage'] = normalize_media_url($row['cupImage'] ?? null);

        $parts = [];
        if (!empty($row['partImagesRaw'])) {
            $decoded = json_decode((string) $row['partImagesRaw'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $u) {
                    if (is_string($u) && trim($u) !== '') {
                        $parts[] = normalize_media_url($u);
                    }
                }
            }
        }
        unset($row['partImagesRaw']);

        if (!empty($ingredientsByFlavour[$row['id']])) {
            $row['ingredients'] = $ingredientsByFlavour[$row['id']];
            $row['partImages'] = array_values(array_map(fn($it) => $it['image'], $ingredientsByFlavour[$row['id']]));
        } else {
            $row['partImages'] = array_values(array_filter($parts));
            $row['ingredients'] = array_map(fn($url) => ['name' => '', 'image' => $url], $row['partImages']);
        }
    }

    respond(200, ['flavours' => $rows]);
} catch (Throwable $e) {
    error_log('SIP Flavours error: ' . $e->getMessage());
    respond(500, ['error' => 'Database error while loading flavours.']);
}

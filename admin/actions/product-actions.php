<?php
require_once __DIR__ . '/../includes/auth.php';
require_admin_auth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../products.php');
    exit;
}
verify_csrf();

$pdo = db();
$action = $_POST['action'] ?? '';
$redirect = '../products.php';

function ensure_media_schema(PDO $pdo): void {
    try {
        $colChk = $pdo->query("SHOW COLUMNS FROM flavours LIKE 'part_images'");
        if (!$colChk || $colChk->rowCount() === 0) {
            $pdo->exec("ALTER TABLE flavours ADD COLUMN part_images TEXT NULL DEFAULT NULL AFTER cup_image");
        }
    } catch (Throwable $e) {
        error_log('ensure_media_schema part_images error: ' . $e->getMessage());
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS product_ingredients (
              id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              flavour_id  VARCHAR(40) NOT NULL,
              name        VARCHAR(80) NOT NULL DEFAULT '',
              image_url   VARCHAR(255) NOT NULL,
              sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
              created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              KEY idx_product_ingredients_flavour (flavour_id)
            ) ENGINE=InnoDB
        ");
    } catch (Throwable $e) {
        error_log('ensure_media_schema product_ingredients error: ' . $e->getMessage());
    }
}

function normalize_upload_path(string $url): string {
    $u = trim($url);
    if ($u === '') return '';
    if (str_starts_with($u, '/api/uploads/')) {
        return '/assets/uploads/' . basename($u);
    }
    return $u;
}

function safe_unlink_upload(string $url, string $uploadDir): void {
    $norm = normalize_upload_path($url);
    if (!str_starts_with($norm, '/assets/uploads/')) return;
    $root = realpath($uploadDir);
    $target = realpath($uploadDir . '/' . basename($norm));
    if ($target && $root && str_starts_with($target, $root . DIRECTORY_SEPARATOR) && is_file($target)) {
        @unlink($target);
    }
}

function upload_error_message(int $code): string {
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File exceeds the allowed upload size limit.',
        UPLOAD_ERR_PARTIAL => 'File was only partially uploaded. Please try again.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server temporary upload folder is missing.',
        UPLOAD_ERR_CANT_WRITE => 'Server failed to write the uploaded file to disk.',
        UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload.',
        default => 'File upload failed.',
    };
}

/**
 * Single shared upload pipeline used by BOTH main product images and ingredient images.
 */
function upload_single_media(array $file, string $prefix, string $uploadDir, int $maxBytes, array $allowedExts): array {
    $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    $origName = (string) ($file['name'] ?? 'image');

    if ($errCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'skipped' => true, 'url' => null];
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => "$origName: " . upload_error_message($errCode)];
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    $fileSize = (int) ($file['size'] ?? 0);
    if ($fileSize <= 0 || $fileSize > $maxBytes) {
        return ['ok' => false, 'error' => "$origName exceeds the 5 MB size limit."];
    }

    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo->file($tmpName);
    $allowedMimes = array_values($allowedExts);

    if (!isset($allowedExts[$ext]) || !in_array($detectedMime, $allowedMimes, true)) {
        return ['ok' => false, 'error' => "$origName is invalid. Only PNG, JPG, or WebP files are allowed."];
    }

    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        return ['ok' => false, 'error' => 'Could not create uploads directory on server.'];
    }

    $uniqueSuffix = bin2hex(random_bytes(3));
    $filename = "{$prefix}-" . time() . "-{$uniqueSuffix}.{$ext}";
    $destPath = $uploadDir . '/' . $filename;

    if (!move_uploaded_file($tmpName, $destPath)) {
        return ['ok' => false, 'error' => "Could not save $origName to server storage."];
    }

    return ['ok' => true, 'skipped' => false, 'url' => '/assets/uploads/' . $filename];
}

function normalize_uploaded_files(array $field): array {
    $files = [];
    if (!isset($field['name']) || !is_array($field['name'])) {
        return $files;
    }
    $count = count($field['name']);
    for ($i = 0; $i < $count; $i++) {
        $files[] = [
            'name' => $field['name'][$i] ?? '',
            'type' => $field['type'][$i] ?? '',
            'tmp_name' => $field['tmp_name'][$i] ?? '',
            'error' => $field['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size' => $field['size'][$i] ?? 0,
        ];
    }
    return $files;
}

if ($action === 'save') {
    ensure_media_schema($pdo);

    $id = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim((string) ($_POST['id'] ?? ''))));
    $name = cleanText((string) ($_POST['name'] ?? ''), 80);
    $word = strtoupper(cleanText((string) ($_POST['word'] ?? $name), 40));
    $category = cleanText((string) ($_POST['category'] ?? 'Coffee'), 60);
    $darkHex = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['dark_hex'] ?? '') ? $_POST['dark_hex'] : '#294D32';
    $midHex = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['mid_hex'] ?? '') ? $_POST['mid_hex'] : '#8EA85D';
    $lightHex = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['light_hex'] ?? '') ? $_POST['light_hex'] : '#E3EBCB';
    $price = max(0, (int) ($_POST['base_price'] ?? 0));
    $stock = max(0, (int) ($_POST['stock_qty'] ?? 25));
    $low = max(1, (int) ($_POST['low_stock_threshold'] ?? 5));
    $hasMilk = !empty($_POST['has_milk']) ? 1 : 0;
    $isActive = !empty($_POST['is_active']) ? 1 : 0;
    $isAvailable = !empty($_POST['is_available']) ? 1 : 0;
    $description = cleanText((string) ($_POST['description'] ?? ''), 255);
    $story = cleanText((string) ($_POST['story'] ?? ''), 255);

    if ($id === '' || $name === '' || $price <= 0) {
        flash_set('error', 'Product ID, name, and valid price are required.');
        header("Location: $redirect");
        exit;
    }

    $maxBytes = 5 * 1024 * 1024; // 5 MB
    $allowedExts = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];
    $uploadDir = __DIR__ . '/../../public/assets/uploads';

    // Track files to delete ONLY after database save succeeds (prevents broken image links on error!)
    $filesToDeleteAfterSave = [];
    $newlyUploadedFiles = [];

    // 1. Main product image (uses shared upload_single_media)
    $existingCup = normalize_upload_path(cleanText((string) ($_POST['existing_image'] ?? ''), 255));
    $cupImage = $existingCup !== '' ? $existingCup : null;

    if (!empty($_POST['remove_cup_image']) && $cupImage) {
        $filesToDeleteAfterSave[] = $cupImage;
        $cupImage = null;
    }

    if (!empty($_FILES['image'])) {
        $res = upload_single_media($_FILES['image'], $id, $uploadDir, $maxBytes, $allowedExts);
        if (!$res['ok']) {
            flash_set('error', $res['error']);
            header("Location: $redirect?edit=" . urlencode($id));
            exit;
        }
        if (empty($res['skipped']) && !empty($res['url'])) {
            if ($cupImage && $cupImage !== $res['url']) {
                $filesToDeleteAfterSave[] = $cupImage;
            }
            $cupImage = $res['url'];
            $newlyUploadedFiles[] = $res['url'];
        }
    }

    // 2. Fixed 4-slot Ingredients list:
    //    Slot 0 = Ingredient 1 (top left, required)
    //    Slot 1 = Ingredient 2 (bottom left, required)
    //    Slot 2 = Ingredient 3 (right, required)
    //    Slot 3 = Ingredient 4 (circle icon only, optional)
    $existingPartsRaw = (string) ($_POST['existing_part_images'] ?? '[]');
    $decodedExisting = json_decode($existingPartsRaw, true);
    $prevSavedParts = is_array($decodedExisting)
        ? array_values(array_filter(array_map('normalize_upload_path', array_filter($decodedExisting, 'is_string'))))
        : [];

    $savedIngredients = []; // [['name' => string, 'url' => string, 'sort' => int], ...]
    $uploadErrors = [];
    $missingRequiredSlots = [];

    $slotLabels = [
        0 => 'Ingredient 1 (top left)',
        1 => 'Ingredient 2 (bottom left)',
        2 => 'Ingredient 3 (right)',
        3 => 'Ingredient 4 (circle icon only)',
    ];

    $hasStructuredIngredients = isset($_POST['ingredient_names']) && is_array($_POST['ingredient_names']);
    if ($hasStructuredIngredients) {
        $ingNames = $_POST['ingredient_names'];
        $ingExisting = is_array($_POST['ingredient_existing_images'] ?? null) ? $_POST['ingredient_existing_images'] : [];
        $ingFiles = !empty($_FILES['ingredient_files']) ? normalize_uploaded_files($_FILES['ingredient_files']) : [];

        for ($slot = 0; $slot < 4; $slot++) {
            $label = cleanText((string) ($ingNames[$slot] ?? ''), 80);
            $existUrl = normalize_upload_path((string) ($ingExisting[$slot] ?? ''));
            $finalUrl = $existUrl !== '' ? $existUrl : null;

            if (isset($ingFiles[$slot])) {
                $res = upload_single_media($ingFiles[$slot], "{$id}-slot{$slot}", $uploadDir, $maxBytes, $allowedExts);
                if (!$res['ok']) {
                    $uploadErrors[] = $res['error'];
                    continue;
                }
                if (empty($res['skipped']) && !empty($res['url'])) {
                    if ($finalUrl && $finalUrl !== $res['url']) {
                        $filesToDeleteAfterSave[] = $finalUrl;
                    }
                    $finalUrl = $res['url'];
                    $newlyUploadedFiles[] = $res['url'];
                }
            }

            if ($finalUrl !== null && $finalUrl !== '') {
                $savedIngredients[] = [
                    'name' => $label !== '' ? $label : $slotLabels[$slot],
                    'url' => $finalUrl,
                    'sort' => $slot,
                ];
            }
        }
    }

    if (!empty($uploadErrors)) {
        foreach ($newlyUploadedFiles as $nf) {
            safe_unlink_upload($nf, $uploadDir);
        }
        flash_set('error', 'Ingredient image upload failed: ' . implode(' ', $uploadErrors));
        header("Location: $redirect?edit=" . urlencode($id));
        exit;
    }

    $partImages = array_values(array_map(fn($it) => $it['url'], $savedIngredients));
    foreach ($prevSavedParts as $oldUrl) {
        if (!in_array($oldUrl, $partImages, true)) {
            $filesToDeleteAfterSave[] = $oldUrl;
        }
    }

    $partImagesJson = !empty($partImages) ? json_encode($partImages, JSON_UNESCAPED_SLASHES) : null;

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO flavours (id, name, word, category, dark_hex, mid_hex, light_hex, base_price, has_milk, description, story, cup_image, part_images, stock_qty, low_stock_threshold, is_active, is_available)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               name=VALUES(name), word=VALUES(word), category=VALUES(category),
               dark_hex=VALUES(dark_hex), mid_hex=VALUES(mid_hex), light_hex=VALUES(light_hex),
               base_price=VALUES(base_price), has_milk=VALUES(has_milk), description=VALUES(description),
               story=VALUES(story), cup_image=VALUES(cup_image), part_images=VALUES(part_images), stock_qty=VALUES(stock_qty),
               low_stock_threshold=VALUES(low_stock_threshold), is_active=VALUES(is_active), is_available=VALUES(is_available)"
        );
        $stmt->execute([$id, $name, $word, $category, $darkHex, $midHex, $lightHex, $price, $hasMilk, $description, $story, $cupImage, $partImagesJson, $stock, $low, $isActive, $isAvailable]);

        // Keep structured product_ingredients table synced with exact slot order & names
        $pdo->prepare("DELETE FROM product_ingredients WHERE flavour_id = ?")->execute([$id]);
        if (!empty($savedIngredients)) {
            $iIns = $pdo->prepare("INSERT INTO product_ingredients (flavour_id, name, image_url, sort_order) VALUES (?, ?, ?, ?)");
            foreach ($savedIngredients as $ing) {
                $iIns->execute([$id, $ing['name'], $ing['url'], (int) $ing['sort']]);
            }
        }

        // Now that DB save succeeded, safely delete removed/replaced files
        foreach (array_unique($filesToDeleteAfterSave) as $oldFile) {
            if ($oldFile !== $cupImage && !in_array($oldFile, $partImages, true)) {
                safe_unlink_upload($oldFile, $uploadDir);
            }
        }

        flash_set('ok', "Product '$name' saved with " . count($savedIngredients) . " ingredient(s).");
    } catch (PDOException $e) {
        foreach ($newlyUploadedFiles as $nf) {
            safe_unlink_upload($nf, $uploadDir);
        }
        error_log('SIP product save error: ' . $e->getMessage());
        flash_set('error', 'Database error while saving product images. Please try again.');
        header("Location: $redirect?edit=" . urlencode($id));
        exit;
    }
} elseif ($action === 'toggle') {
    $id = cleanText((string) ($_POST['id'] ?? ''), 40);
    $field = ($_POST['field'] ?? '') === 'is_available' ? 'is_available' : 'is_active';
    $pdo->prepare("UPDATE flavours SET $field = IF($field = 1, 0, 1) WHERE id = ?")->execute([$id]);
    flash_set('ok', 'Product status updated.');
} elseif ($action === 'stock') {
    $id = cleanText((string) ($_POST['id'] ?? ''), 40);
    $qty = max(0, (int) ($_POST['stock_qty'] ?? 0));
    $avail = $qty > 0 ? 1 : 0;
    $pdo->prepare("UPDATE flavours SET stock_qty = ?, is_available = ? WHERE id = ?")->execute([$qty, $avail, $id]);
    flash_set('ok', 'Inventory updated.');
    $redirect = '../inventory.php';
} elseif ($action === 'delete') {
    $id = cleanText((string) ($_POST['id'] ?? ''), 40);
    $chk = $pdo->prepare("SELECT COUNT(*) FROM order_items WHERE flavour_id = ?");
    $chk->execute([$id]);
    $usedCount = (int) $chk->fetchColumn();
    if ($usedCount > 0) {
        $pdo->prepare("UPDATE flavours SET is_active = 0, is_available = 0 WHERE id = ?")->execute([$id]);
        flash_set('ok', "Product is linked to $usedCount past order item(s), so it was safely archived (hidden from menu) to preserve order history.");
    } else {
        try {
            $pdo->prepare("DELETE FROM product_ingredients WHERE flavour_id = ?")->execute([$id]);
        } catch (PDOException $e) {}
        $pdo->prepare("DELETE FROM flavours WHERE id = ?")->execute([$id]);
        flash_set('ok', 'Product deleted.');
    }
}

header("Location: $redirect");
exit;

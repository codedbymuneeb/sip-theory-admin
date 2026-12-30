<?php
require_once __DIR__ . '/includes/auth.php';
require_admin_auth();
$pdo = db();

$edit = null;
$editIngredients = [];
if (!empty($_GET['edit'])) {
    $st = $pdo->prepare("SELECT * FROM flavours WHERE id = ? LIMIT 1");
    $st->execute([$_GET['edit']]);
    $edit = $st->fetch() ?: null;

    if ($edit) {
        try {
            $iSt = $pdo->prepare("SELECT name, image_url FROM product_ingredients WHERE flavour_id = ? ORDER BY sort_order ASC, id ASC LIMIT 4");
            $iSt->execute([$edit['id']]);
            foreach ($iSt->fetchAll() as $ir) {
                if (!empty($ir['image_url'])) {
                    $editIngredients[] = ['name' => (string) ($ir['name'] ?? ''), 'image' => (string) $ir['image_url']];
                }
            }
        } catch (PDOException $e) {}

        if (empty($editIngredients) && !empty($edit['part_images'])) {
            $dec = json_decode((string) $edit['part_images'], true);
            if (is_array($dec)) {
                $storyParts = array_values(array_filter(array_map('trim', preg_split('/[,&]/', (string) ($edit['story'] ?? '')) ?: [])));
                foreach (array_slice(array_values(array_filter($dec, 'is_string')), 0, 4) as $idx => $url) {
                    $editIngredients[] = ['name' => $storyParts[$idx] ?? ('Ingredient ' . ($idx + 1)), 'image' => $url];
                }
            }
        }
    }
}

$categories = $pdo->query("SELECT name FROM categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC")->fetchAll(PDO::FETCH_COLUMN);
$q = trim((string) ($_GET['q'] ?? ''));
$catFilter = trim((string) ($_GET['cat'] ?? ''));

$sql = "SELECT * FROM flavours WHERE 1=1";
$params = [];
if ($q !== '') { $sql .= " AND (name LIKE ? OR id LIKE ? OR description LIKE ?)"; $params = ["%$q%", "%$q%", "%$q%"]; }
if ($catFilter !== '') { $sql .= " AND category = ?"; $params[] = $catFilter; }
$sql .= " ORDER BY sort_order ASC, name ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

function admin_img_src(string $url): string {
    $u = trim($url);
    if ($u === '') return '';
    if (str_starts_with($u, 'http://') || str_starts_with($u, 'https://')) return $u;
    if (str_starts_with($u, '/api/uploads/')) return '../public/assets/uploads/' . basename($u);
    if (str_starts_with($u, '/')) return '../public' . $u;
    return $u;
}

$pageTitle = 'Product Management';
include __DIR__ . '/includes/header.php';
?>
<div class="panel">
  <div class="panel-head">
    <h2 class="panel-title"><?= $edit ? 'Edit Product: ' . e($edit['name']) : 'Add New Drink / Ice Cream' ?></h2>
    <?php if ($edit): ?><a href="products.php" class="btn btn-outline btn-sm">Cancel Edit</a><?php endif; ?>
  </div>
  <form method="POST" action="actions/product-actions.php" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="existing_image" value="<?= e($edit['cup_image'] ?? '') ?>">
    <input type="hidden" name="existing_part_images" value="<?= e($edit['part_images'] ?? '[]') ?>">
    <div class="form-grid">
      <div class="field"><label>Product ID (slug)</label><input name="id" required value="<?= e($edit['id'] ?? '') ?>" <?= $edit ? 'readonly' : '' ?> placeholder="e.g. vanilla-bean"></div>
      <div class="field"><label>Product Name</label><input name="name" required value="<?= e($edit['name'] ?? '') ?>" placeholder="Vanilla Bean"></div>
      <div class="field"><label>Hero Word</label><input name="word" value="<?= e($edit['word'] ?? '') ?>" placeholder="VANILLA"></div>
      <div class="field"><label>Category</label>
        <select name="category">
          <?php foreach ($categories as $c): ?>
            <option <?= ($edit['category'] ?? '') === $c ? 'selected' : '' ?>><?= e($c) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field"><label>Price (PKR)</label><input name="base_price" type="number" min="1" required value="<?= e((string)($edit['base_price'] ?? 600)) ?>"></div>
      <div class="field"><label>Stock Qty</label><input name="stock_qty" type="number" min="0" value="<?= e((string)($edit['stock_qty'] ?? 25)) ?>"></div>
      <div class="field"><label>Low Stock Threshold</label><input name="low_stock_threshold" type="number" min="1" value="<?= e((string)($edit['low_stock_threshold'] ?? 5)) ?>"></div>
      <div class="field">
        <label>Main Product Image (PNG/JPG/WebP)</label>
        <input name="image" id="cupImageInput" type="file" accept=".png,.jpg,.jpeg,.webp">
      </div>
      <div class="field"><label>Dark Color</label><input name="dark_hex" type="color" value="<?= e($edit['dark_hex'] ?? '#294D32') ?>"></div>
      <div class="field"><label>Mid Color</label><input name="mid_hex" type="color" value="<?= e($edit['mid_hex'] ?? '#8EA85D') ?>"></div>
      <div class="field"><label>Light Color</label><input name="light_hex" type="color" value="<?= e($edit['light_hex'] ?? '#E3EBCB') ?>"></div>
    </div>
    <div class="form-grid" style="margin-top:14px;">
      <div class="field"><label>Short Description</label><input name="description" value="<?= e($edit['description'] ?? '') ?>" placeholder="Tasting note..."></div>
      <div class="field"><label>Ingredients / Story (comma-separated)</label><input name="story" value="<?= e($edit['story'] ?? '') ?>" placeholder="e.g. Cocoa, cold milk, ice"></div>
    </div>

    <!-- Current & Live Preview: Main Product Image -->
    <div style="margin-top:14px;display:flex;flex-wrap:wrap;align-items:center;gap:14px;">
      <?php if (!empty($edit['cup_image'])): ?>
        <div style="display:flex;align-items:center;gap:8px;padding:6px 10px;border:1px solid var(--border);border-radius:12px;background:var(--bg);">
          <img src="<?= e(admin_img_src($edit['cup_image'])) ?>" alt="Current product image" class="thumb" onerror="this.style.opacity='0.3'">
          <div>
            <div style="font-size:11px;font-weight:800;">Current Product Image</div>
            <label style="font-size:11px;font-weight:700;color:var(--danger);cursor:pointer;">
              <input type="checkbox" name="remove_cup_image" value="1"> Remove
            </label>
          </div>
        </div>
      <?php endif; ?>
      <div id="cupPreviewWrap" style="display:none;align-items:center;gap:8px;padding:6px 10px;border:1px dashed var(--dark);border-radius:12px;background:#fff;">
        <img id="cupPreviewImg" alt="New product preview" class="thumb">
        <span style="font-size:11px;font-weight:800;color:var(--ok);">New Image Ready</span>
      </div>
    </div>

    <!-- Automatic Ingredients Collage Splitter -->
    <?php
      $slotDefs = [
        0 => ['label' => 'Top Left', 'placeholder' => 'e.g. Ice Cubes'],
        1 => ['label' => 'Bottom Left', 'placeholder' => 'e.g. Coffee Beans'],
        2 => ['label' => 'Right', 'placeholder' => 'e.g. Matcha Leaves'],
        3 => ['label' => '4th Circle Icon (optional)', 'placeholder' => 'e.g. Cream Splash'],
      ];
      $firstSavedImg = !empty($editIngredients[0]['image']) ? admin_img_src($editIngredients[0]['image']) : '';
    ?>
    <div style="margin-top:18px;padding:16px;border:1px solid var(--border);border-radius:14px;background:var(--bg);">
      <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;">
        <div>
          <strong style="font-size:13px;">Ingredients — Auto-Split Transparent Collage</strong>
          <div style="font-size:11px;color:var(--muted);">Upload ONE transparent PNG/WebP containing separate objects. We detect &amp; crop them automatically into separate cutouts.</div>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
          <label class="btn btn-dark btn-sm" style="cursor:pointer;">
            Upload Ingredients Image
            <input type="file" id="collageUploadInput" accept=".png,.webp" style="display:none;">
          </label>
          <?php if ($firstSavedImg !== ''): ?>
            <button type="button" id="reprocessBtn" data-src="<?= e($firstSavedImg) ?>" class="btn btn-outline btn-sm">
              Re-process Saved Image
            </button>
          <?php endif; ?>
        </div>
      </div>

      <p id="splitterWarning" style="display:none;margin-top:10px;padding:9px 12px;border-radius:10px;background:#fef3c7;color:#92400e;font-size:12px;font-weight:700;"></p>
      <p id="uploadClientError" style="display:none;margin-top:8px;font-size:12px;font-weight:700;color:var(--danger);"></p>

      <!-- Assigned 4 Positions (click any position to swap with a detected cutout below) -->
      <div class="form-grid" style="margin-top:14px;">
        <?php foreach ($slotDefs as $idx => $slot):
          $sIng = $editIngredients[$idx] ?? ['name' => '', 'image' => ''];
          $hasImg = !empty($sIng['image']);
        ?>
          <div class="slot-card" data-slot="<?= $idx ?>" style="cursor:pointer;display:flex;flex-direction:column;gap:8px;padding:12px;border:2px solid var(--border);border-radius:12px;background:#fff;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
              <strong style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--ink);">
                <?= e($slot['label']) ?>
              </strong>
              <button type="button" class="btn btn-danger btn-sm slot-clear" data-slot="<?= $idx ?>" style="padding:2px 8px;font-size:10px;<?= $hasImg ? '' : 'display:none;' ?>">Clear</button>
            </div>
            <div style="display:flex;align-items:center;gap:10px;">
              <img
                src="<?= $hasImg ? e(admin_img_src($sIng['image'])) : '' ?>"
                alt="<?= e($slot['label']) ?>"
                class="thumb slot-preview"
                style="<?= $hasImg ? '' : 'display:none;' ?>"
                onerror="this.style.opacity='0.25'"
              >
              <div class="slot-empty" style="font-size:11px;color:var(--muted);<?= $hasImg ? 'display:none;' : '' ?>">Empty</div>
              <input
                type="text"
                name="ingredient_names[<?= $idx ?>]"
                value="<?= e($sIng['name']) ?>"
                placeholder="<?= e($slot['placeholder']) ?>"
                onclick="event.stopPropagation();"
                style="flex:1;min-width:100px;border:1px solid rgba(28,20,15,.2);border-radius:8px;padding:6px 8px;font-size:12px;"
              >
            </div>
            <input type="hidden" name="ingredient_existing_images[<?= $idx ?>]" value="<?= e($sIng['image']) ?>" class="slot-existing">
            <input type="file" name="ingredient_files[<?= $idx ?>]" class="slot-file-input" style="display:none;">
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Detected Cutouts Tray (click a slot above, then click any cutout here to swap) -->
      <div id="detectedTrayWrap" style="display:none;margin-top:14px;padding-top:12px;border-top:1px solid var(--border);">
        <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);margin-bottom:8px;">
          Detected Cutouts (<span id="detectedCount">0</span>) — click a position above, then click a cutout to swap:
        </div>
        <div id="detectedTray" style="display:flex;flex-wrap:wrap;gap:8px;"></div>
      </div>
    </div>

    <div style="display:flex;flex-wrap:wrap;gap:18px;align-items:center;margin-top:16px;">
      <label style="font-size:13px;font-weight:700;"><input type="checkbox" name="has_milk" value="1" <?= !isset($edit) || !empty($edit['has_milk']) ? 'checked' : '' ?>> Has Milk Option</label>
      <label style="font-size:13px;font-weight:700;"><input type="checkbox" name="is_active" value="1" <?= !isset($edit) || !empty($edit['is_active']) ? 'checked' : '' ?>> Active (Visible)</label>
      <label style="font-size:13px;font-weight:700;"><input type="checkbox" name="is_available" value="1" <?= !isset($edit) || !empty($edit['is_available']) ? 'checked' : '' ?>> Available in Stock</label>
      <button type="submit" class="btn btn-primary" style="margin-left:auto;"><?= $edit ? 'Update Product' : '+ Save Product' ?></button>
    </div>
  </form>
</div>

<div class="panel">
  <div class="panel-head">
    <h2 class="panel-title">All Products (<?= count($products) ?>)</h2>
    <form method="GET" class="filter-bar" style="margin:0;">
      <input name="q" value="<?= e($q) ?>" placeholder="Search products...">
      <select name="cat"><option value="">All Categories</option>
        <?php foreach ($categories as $c): ?><option value="<?= e($c) ?>" <?= $catFilter === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-dark btn-sm">Filter</button>
    </form>
  </div>
  <div class="table-wrap"><table>
    <tr><th>Product</th><th>Ingredients</th><th>Category</th><th>Price</th><th>Stock</th><th>Status</th><th>Actions</th></tr>
    <?php foreach ($products as $p): ?>
      <?php
        $rowParts = [];
        if (!empty($p['part_images'])) {
            $dec = json_decode((string) $p['part_images'], true);
            if (is_array($dec)) $rowParts = array_values(array_filter($dec, 'is_string'));
        }
      ?>
      <tr>
        <td>
          <div style="display:flex;align-items:center;gap:10px;">
            <?php if (!empty($p['cup_image'])): ?>
              <img src="<?= e(admin_img_src($p['cup_image'])) ?>" alt="<?= e($p['name']) ?>" class="thumb" onerror="this.style.display='none'">
            <?php else: ?>
              <div class="thumb" style="display:grid;place-items:center;font-size:10px;color:var(--muted);">No img</div>
            <?php endif; ?>
            <div>
              <strong><?= e($p['name']) ?></strong><br>
              <span style="font-size:11px;color:var(--muted);"><?= e($p['id']) ?></span>
            </div>
          </div>
        </td>
        <td>
          <?php if (!empty($rowParts)): ?>
            <div style="display:flex;gap:4px;flex-wrap:wrap;">
              <?php foreach (array_slice($rowParts, 0, 4) as $rp): ?>
                <img src="<?= e(admin_img_src($rp)) ?>" alt="Ingredient" style="width:28px;height:28px;object-fit:contain;border-radius:6px;border:1px solid var(--border);background:var(--bg);padding:2px;" onerror="this.style.opacity='0.25'">
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <span style="font-size:11px;color:var(--muted);">None</span>
          <?php endif; ?>
        </td>
        <td><?= e($p['category']) ?></td>
        <td><strong><?= fmt_rs($p['base_price']) ?></strong></td>
        <td><?= (int)$p['stock_qty'] <= (int)$p['low_stock_threshold'] ? '<span class="badge badge-danger">' . (int)$p['stock_qty'] . '</span>' : (int)$p['stock_qty'] ?></td>
        <td>
          <?= $p['is_active'] ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-muted">Hidden</span>' ?>
          <?= $p['is_available'] ? '' : '<span class="badge badge-danger">Out of stock</span>' ?>
        </td>
        <td style="white-space:nowrap;">
          <a href="products.php?edit=<?= urlencode($p['id']) ?>" class="btn btn-outline btn-sm">Edit</a>
          <form method="POST" action="actions/product-actions.php" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= e($p['id']) ?>"><input type="hidden" name="field" value="is_active">
            <button class="btn btn-outline btn-sm"><?= $p['is_active'] ? 'Disable' : 'Enable' ?></button>
          </form>
          <form method="POST" action="actions/product-actions.php" class="inline-form" onsubmit="return confirmAction('Delete or archive this product? Past orders will remain intact.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($p['id']) ?>">
            <button class="btn btn-danger btn-sm">Delete</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>

<script src="assets/js/ingredient-splitter.js"></script>
<script>
const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;
const ALLOWED_MIME = ['image/png', 'image/jpeg', 'image/webp'];

function validateImageFile(file) {
  if (!ALLOWED_MIME.includes(file.type)) {
    return file.name + ' is not a supported image (use PNG, JPG, or WebP).';
  }
  if (file.size > MAX_UPLOAD_BYTES) {
    return file.name + ' exceeds the 5 MB limit.';
  }
  return null;
}

function showUploadError(msg) {
  const el = document.getElementById('uploadClientError');
  if (!el) return;
  el.textContent = msg || '';
  el.style.display = msg ? 'block' : 'none';
}

function showSplitterWarning(msg) {
  const el = document.getElementById('splitterWarning');
  if (!el) return;
  el.textContent = msg || '';
  el.style.display = msg ? 'block' : 'none';
}

document.getElementById('cupImageInput')?.addEventListener('change', function (e) {
  const file = e.target.files?.[0];
  const wrap = document.getElementById('cupPreviewWrap');
  const img = document.getElementById('cupPreviewImg');
  showUploadError('');
  if (!file || !wrap || !img) {
    if (wrap) wrap.style.display = 'none';
    return;
  }
  const err = validateImageFile(file);
  if (err) {
    showUploadError(err);
    e.target.value = '';
    wrap.style.display = 'none';
    return;
  }
  if (img.dataset.objUrl) URL.revokeObjectURL(img.dataset.objUrl);
  const url = URL.createObjectURL(file);
  img.src = url;
  img.dataset.objUrl = url;
  wrap.style.display = 'flex';
});

// Auto-Cutout Splitter State
let detectedCutouts = [];
let activeSlot = 0;

function selectSlot(slotIdx) {
  activeSlot = slotIdx;
  document.querySelectorAll('.slot-card').forEach((card) => {
    const isAct = Number(card.dataset.slot) === slotIdx;
    card.style.borderColor = isAct ? '#171311' : 'var(--border)';
    card.style.boxShadow = isAct ? '0 0 0 2px #C8E64A' : 'none';
  });
}

function assignCutoutToSlot(slotIdx, cutoutIdx) {
  const card = document.querySelector(`.slot-card[data-slot="${slotIdx}"]`);
  if (!card) return;
  const img = card.querySelector('.slot-preview');
  const empty = card.querySelector('.slot-empty');
  const clearBtn = card.querySelector('.slot-clear');
  const existInput = card.querySelector('.slot-existing');
  const fileInput = card.querySelector('.slot-file-input');

  if (cutoutIdx === null || !detectedCutouts[cutoutIdx]) {
    if (img) { img.src = ''; img.style.display = 'none'; }
    if (empty) empty.style.display = 'block';
    if (clearBtn) clearBtn.style.display = 'none';
    if (existInput) existInput.value = '';
    if (fileInput) fileInput.value = '';
    return;
  }

  const cut = detectedCutouts[cutoutIdx];
  const file = new File([cut.blob], `ingredient-slot${slotIdx}.png`, { type: 'image/png' });
  const dt = new DataTransfer();
  dt.items.add(file);
  if (fileInput) fileInput.files = dt.files;
  if (existInput) existInput.value = '';
  if (img) { img.src = cut.dataUrl; img.style.display = 'block'; img.style.opacity = '1'; }
  if (empty) empty.style.display = 'none';
  if (clearBtn) clearBtn.style.display = 'inline-flex';
}

function renderDetectedTray() {
  const wrap = document.getElementById('detectedTrayWrap');
  const tray = document.getElementById('detectedTray');
  const countEl = document.getElementById('detectedCount');
  if (!wrap || !tray) return;
  tray.innerHTML = '';
  if (detectedCutouts.length === 0) {
    wrap.style.display = 'none';
    return;
  }
  if (countEl) countEl.textContent = String(detectedCutouts.length);
  detectedCutouts.forEach((c, idx) => {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.title = `Use cutout #${idx + 1} (${c.width}×${c.height}px)`;
    btn.style.cssText = 'padding:6px;border:1px solid var(--border);border-radius:10px;background:#fff;cursor:pointer;display:flex;flex-direction:column;align-items:center;gap:2px;';
    btn.innerHTML = `<img src="${c.dataUrl}" alt="Cutout ${idx + 1}" style="width:48px;height:48px;object-fit:contain;"><span style="font-size:10px;font-weight:700;color:var(--muted);">#${idx + 1}</span>`;
    btn.addEventListener('click', () => assignCutoutToSlot(activeSlot, idx));
    tray.appendChild(btn);
  });
  wrap.style.display = 'block';
}

async function runSplitter(source) {
  showUploadError('');
  showSplitterWarning('Detecting separate ingredient cutouts…');
  try {
    const res = await window.SipIngredientSplitter.splitIngredientsImage(source);
    if (!res.ok) {
      detectedCutouts = [];
      renderDetectedTray();
      showSplitterWarning(res.warning);
      return;
    }
    detectedCutouts = res.cutouts;
    renderDetectedTray();
    for (let s = 0; s < 4; s++) {
      assignCutoutToSlot(s, res.assigned[s] ?? null);
    }
    selectSlot(0);
    showSplitterWarning(res.warning || '');
  } catch (err) {
    showSplitterWarning('');
    showUploadError('Could not process image. Please upload a valid transparent PNG or WebP.');
  }
}

document.querySelectorAll('.slot-card').forEach((card) => {
  card.addEventListener('click', () => selectSlot(Number(card.dataset.slot)));
});
document.querySelectorAll('.slot-clear').forEach((btn) => {
  btn.addEventListener('click', (e) => {
    e.stopPropagation();
    assignCutoutToSlot(Number(btn.dataset.slot), null);
  });
});
selectSlot(0);

document.getElementById('collageUploadInput')?.addEventListener('change', (e) => {
  const file = e.target.files?.[0];
  if (!file) return;
  const err = validateImageFile(file);
  if (err) {
    showUploadError(err);
    e.target.value = '';
    return;
  }
  runSplitter(file);
});

document.getElementById('reprocessBtn')?.addEventListener('click', (e) => {
  const src = e.currentTarget.dataset.src;
  if (src) runSplitter(src);
});
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>

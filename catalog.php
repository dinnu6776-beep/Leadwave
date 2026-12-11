<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$wsId = require_ws();
$accts = wa_accounts($wsId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150);
        $sku = strtoupper(preg_replace('/[^A-Za-z0-9_-]+/', '-', trim((string)($_POST['sku'] ?? ''))));
        if ($sku === '') $sku = 'SKU-' . strtoupper(bin2hex(random_bytes(3)));
        $price = max(0, (float)($_POST['price'] ?? 0));
        if ($name === '') { flash('Product name is required.', 'err'); redirect('catalog.php'); }
        q('INSERT INTO products (workspace_id, sku, name, category, unit, price, description, in_stock, sort_order)
           VALUES (?,?,?,?,?,?,?,1,?)
           ON DUPLICATE KEY UPDATE name = VALUES(name), category = VALUES(category), unit = VALUES(unit),
             price = VALUES(price), description = VALUES(description), sort_order = VALUES(sort_order)', [
            $wsId, mb_substr($sku, 0, 60), $name,
            mb_substr(trim((string)($_POST['category'] ?? '')), 0, 80) ?: null,
            mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 40) ?: null,
            $price,
            mb_substr(trim((string)($_POST['description'] ?? '')), 0, 500) ?: null,
            (int)($_POST['sort_order'] ?? 0),
        ]);
        flash("Product \"$name\" saved.");
        redirect('catalog.php');
    }

    if ($action === 'toggle_stock') {
        q('UPDATE products SET in_stock = IF(in_stock = 1, 0, 1) WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        redirect('catalog.php');
    }

    if ($action === 'delete') {
        q('DELETE FROM products WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        flash('Product deleted.');
        redirect('catalog.php');
    }

    if ($action === 'meta_catalog') {
        $aid = (int)($_POST['wa_account_id'] ?? 0);
        $catId = preg_replace('/\D+/', '', (string)($_POST['catalog_id'] ?? '')) ?: null;
        q('UPDATE wa_accounts SET catalog_id = ? WHERE id = ? AND workspace_id = ?', [$catId, $aid, $wsId]);
        flash($catId ? 'Meta Commerce Catalog ID saved. Workflows will send native WhatsApp catalog messages.' : 'Cleared Meta Catalog ID — Workflows will use your built-in product list below.');
        redirect('catalog.php');
    }
}

$products = rows('SELECT * FROM products WHERE workspace_id = ? ORDER BY sort_order ASC, id ASC', [$wsId]);
$ws = current_ws();

layout_start('Catalog', 'catalog');
?>
<div class="toolbar">
  <span class="muted">Products shown in WhatsApp order journeys. Free-delivery threshold: <b>₹<?= number_format((float)($ws['free_shipping_threshold'] ?? 999), 0) ?></b> (<a href="integrations.php">edit</a>).</span>
  <div>
    <a class="btn" href="orders.php">View orders</a>
    <button class="btn primary" onclick="LW.toggle('new-prod')">+ Add product</button>
  </div>
</div>

<?php if ($accts): ?>
<div class="card">
  <h3>Meta WhatsApp Catalog connection (optional)</h3>
  <p class="muted small">Leave empty to use LeadWave's built-in interactive product menu below (works immediately without Meta Commerce Manager). If your client has a Meta Commerce Catalog linked to their WABA, enter its Catalog ID to send native WhatsApp multi-product carts—and keep matching SKUs below for stock &amp; price lookups.</p>
  <?php foreach ($accts as $a): ?>
    <form method="post" class="inline" style="margin-top:6px">
      <?= csrf_field() ?><input type="hidden" name="action" value="meta_catalog"><input type="hidden" name="wa_account_id" value="<?= $a['id'] ?>">
      <span class="small"><b><?= h($a['display_phone'] ?: $a['phone_number_id']) ?>:</b></span>
      <input name="catalog_id" value="<?= h($a['catalog_id'] ?? '') ?>" placeholder="Meta Catalog ID (optional)" style="width:220px">
      <button class="btn sm">Save</button>
    </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card <?= $products ? 'hidden' : '' ?>" id="new-prod">
  <h3>Add / update product (by SKU)</h3>
  <form method="post" class="grid4">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label>SKU / Retailer ID <input name="sku" placeholder="GARAM-500G" required></label>
    <label>Product name <input name="name" placeholder="Royal Garam Masala" required></label>
    <label>Pack / Unit <input name="unit" placeholder="500g pack"></label>
    <label>Price (₹) <input type="number" name="price" min="1" step="0.01" placeholder="280" required></label>
    <label>Category <input name="category" placeholder="Blended Masalas"></label>
    <label style="grid-column:span 2">Short description <input name="description" placeholder="Freshly stone-ground whole spices"></label>
    <button class="btn primary">Save product</button>
  </form>
</div>

<div class="card nopad">
  <table class="tbl">
    <tr><th>SKU</th><th>Product</th><th>Category</th><th>Unit</th><th>Price</th><th>Status</th><th></th></tr>
    <?php foreach ($products as $p): ?>
      <tr>
        <td><code><?= h($p['sku']) ?></code></td>
        <td><b><?= h($p['name']) ?></b><?php if ($p['description']): ?><div class="small muted"><?= h($p['description']) ?></div><?php endif; ?></td>
        <td><?= h($p['category'] ?: '—') ?></td>
        <td><?= h($p['unit'] ?: '—') ?></td>
        <td><b>₹<?= number_format((float)$p['price'], 0) ?></b></td>
        <td><?= $p['in_stock'] ? '<span class="status s-approved">In stock</span>' : '<span class="status s-paused">Out of stock</span>' ?></td>
        <td style="text-align:right;white-space:nowrap">
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $p['id'] ?>">
            <button name="action" value="toggle_stock" class="btn sm"><?= $p['in_stock'] ? 'Mark out' : 'Mark in stock' ?></button>
            <button name="action" value="delete" class="btn sm danger" onclick="return confirm('Delete this product?')">Delete</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$products): ?><tr><td colspan="7" class="muted pad">No products added yet. Add items above to power WhatsApp catalog &amp; order workflows.</td></tr><?php endif; ?>
  </table>
</div>
<?php layout_end();

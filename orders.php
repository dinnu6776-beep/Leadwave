<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
if (is_file(__DIR__ . '/lib/AutomationEngine.php')) require_once __DIR__ . '/lib/AutomationEngine.php';
require_login();
$wsId = require_ws();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $oid = (int)($_POST['id'] ?? 0);
    $ord = row('SELECT * FROM orders WHERE id = ? AND workspace_id = ?', [$oid, $wsId]);
    if ($ord) {
        if (isset($_POST['order_status']) && in_array($_POST['order_status'], ['new', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled'], true)) {
            $newSt = (string)$_POST['order_status'];
            q('UPDATE orders SET order_status = ?, updated_at = NOW() WHERE id = ?', [$newSt, $oid]);
            if (function_exists('automation_fire_event')) {
                $ct = row('SELECT * FROM contacts WHERE id = ?', [$ord['contact_id']]);
                if ($ct) automation_fire_event($wsId, 'order_status', $ct, ['order' => array_merge($ord, ['order_status' => $newSt])]);
            }
            flash('Order #' . $ord['order_number'] . ' marked as ' . $newSt . '.');
        }
        if (($_POST['action'] ?? '') === 'mark_paid') {
            q("UPDATE orders SET payment_status = 'paid', order_status = IF(order_status = 'new', 'confirmed', order_status), updated_at = NOW() WHERE id = ?", [$oid]);
            $ct = row('SELECT * FROM contacts WHERE id = ?', [$ord['contact_id']]);
            $fresh = row('SELECT * FROM orders WHERE id = ?', [$oid]);
            if ($ct && $fresh) finalize_confirmed_order($wsId, $fresh, $ct);
            flash('Order #' . $ord['order_number'] . ' marked paid and synced.');
        }
    }
    redirect('orders.php');
}

$filter = $_GET['st'] ?? 'all';
$where = 'o.workspace_id = :w';
$p = ['w' => $wsId];
if ($filter === 'paid') $where .= " AND o.payment_status = 'paid'";
elseif ($filter === 'cod') $where .= " AND o.payment_status = 'cod_pending'";
elseif ($filter === 'pending') $where .= " AND o.payment_status = 'pending'";

$orders = rows("SELECT o.*, (SELECT COALESCE(m.status,q.status) FROM outbound_queue q LEFT JOIN messages m ON m.wamid=q.wamid WHERE q.idempotency_key=CONCAT('rzp-paid-',o.id) LIMIT 1) AS receipt_status, c.wa_id, c.ad_campaign_name, b.name AS broadcast_name
    FROM orders o JOIN contacts c ON c.id = o.contact_id LEFT JOIN broadcasts b ON b.id = o.broadcast_id
    WHERE $where ORDER BY o.id DESC LIMIT 200", $p);

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="orders-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Order #', 'Date', 'Customer', 'Phone', 'Items', 'Total (INR)', 'Method', 'Payment', 'Status', 'Address', 'Ad / Broadcast']);
    foreach ($orders as $o) {
        $items = json_decode((string)$o['items_json'], true) ?: [];
        $istr = implode('; ', array_map(fn($i) => ($i['name'] ?? '') . ' x' . ($i['qty'] ?? 1), $items));
        $attr = $o['broadcast_name'] ? ('Broadcast: ' . $o['broadcast_name']) : ($o['ad_source_id'] ? ('Ad: ' . $o['ad_source_id']) : 'Organic');
        fputcsv($out, [
            $o['order_number'], $o['created_at'], csv_safe($o['customer_name']), '+' . $o['wa_id'], csv_safe($istr),
            $o['total'], strtoupper((string)$o['payment_method']), $o['payment_status'], $o['order_status'],
            csv_safe(trim(($o['shipping_address'] ?? '') . ' ' . ($o['pincode'] ?? ''))), csv_safe($attr),
        ]);
    }
    exit;
}

layout_start('Orders', 'orders');
?>
<div class="toolbar">
  <div class="seg">
    <a href="?st=all" class="<?= $filter === 'all' ? 'on' : '' ?>">All</a>
    <a href="?st=paid" class="<?= $filter === 'paid' ? 'on' : '' ?>">Paid</a>
    <a href="?st=cod" class="<?= $filter === 'cod' ? 'on' : '' ?>">COD</a>
    <a href="?st=pending" class="<?= $filter === 'pending' ? 'on' : '' ?>">Awaiting payment</a>
  </div>
  <div>
    <a class="btn" href="catalog.php">Products</a>
    <a class="btn" href="?st=<?= h($filter) ?>&amp;export=csv">Export CSV</a>
  </div>
</div>

<div class="card nopad">
  <table class="tbl">
    <tr><th>Order</th><th>Customer &amp; Address</th><th>Items</th><th>Total</th><th>Payment</th><th>Fulfilment status</th><th>Attribution</th></tr>
    <?php foreach ($orders as $o):
        $items = json_decode((string)$o['items_json'], true) ?: []; ?>
      <tr>
        <td>
          <b><?= h($o['order_number']) ?></b>
          <div class="small muted"><?= date('d M, h:i a', strtotime($o['created_at'])) ?></div>
          <?php if ($o['conversation_id']): ?><a class="small" href="inbox.php?c=<?= (int)$o['conversation_id'] ?>">Open chat ↗</a><?php endif; ?>
        </td>
        <td class="small">
          <b><?= h($o['customer_name'] ?: 'Customer') ?></b> · +<?= h($o['wa_id']) ?><br>
          <span class="muted"><?= h($o['shipping_address']) ?><?= $o['pincode'] ? ' - ' . h($o['pincode']) : '' ?><?= $o['landmark'] ? ' (' . h($o['landmark']) . ')' : '' ?></span>
        </td>
        <td class="small">
          <?php foreach ($items as $it): ?><div><?= h($it['name'] ?? '') ?> × <?= (int)($it['qty'] ?? 1) ?></div><?php endforeach; ?>
        </td>
        <td>
          <b>₹<?= number_format((float)$o['total'], 0) ?></b>
          <?php if ((float)$o['shipping_fee'] > 0): ?><div class="small muted">incl. ₹<?= number_format((float)$o['shipping_fee'], 0) ?> ship</div><?php endif; ?>
        </td>
        <td class="small">
          <span class="status s-<?= $o['payment_status'] === 'paid' ? 'approved' : ($o['payment_status'] === 'failed' ? 'rejected' : 'pending') ?>"><?= h($o['payment_status']) ?></span>
          <div class="muted"><?= h(strtoupper((string)$o['payment_method'])) ?></div>
          <?php if ($o['receipt_status']): ?><div class="small">WhatsApp receipt · <?= h($o['receipt_status']) ?></div><?php endif; ?>
          <?php if ($o['razorpay_short_url'] && $o['payment_status'] === 'pending'): ?>
            <a href="<?= h($o['razorpay_short_url']) ?>" target="_blank" rel="noopener">Pay link ↗</a>
          <?php endif; ?>
          <?php if ($o['payment_status'] !== 'paid'): ?>
            <form method="post" style="margin-top:4px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $o['id'] ?>">
              <button name="action" value="mark_paid" class="linkbtn" onclick="return confirm('Mark this order as Paid?')">Mark paid</button></form>
          <?php endif; ?>
        </td>
        <td>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $o['id'] ?>">
            <select name="order_status" onchange="this.form.submit()" style="width:auto;padding:4px 8px;font-size:12.5px">
              <?php foreach (['new', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled'] as $st): ?>
                <option value="<?= $st ?>" <?= $o['order_status'] === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
              <?php endforeach; ?>
            </select>
          </form>
        </td>
        <td class="small muted">
          <?php if ($o['broadcast_name']): ?><span class="tag">📣 <?= h($o['broadcast_name']) ?></span>
          <?php elseif ($o['ad_source_id']): ?><span class="tag ad">Ad: <?= h($o['ad_campaign_name'] ?: $o['ad_source_id']) ?></span>
          <?php else: ?>Organic<?php endif; ?>
          <?php if ($o['sheets_synced_at']): ?><div class="ok-dot" style="margin-top:3px">Sheets</div><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$orders): ?><tr><td colspan="7" class="muted pad">No orders yet. Orders placed via WhatsApp workflows appear here with ad &amp; broadcast attribution.</td></tr><?php endif; ?>
  </table>
</div>
<?php layout_end();

<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$wsId = require_ws();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
        if ($name === '') { flash('Give the segment a name.', 'err'); redirect('segments.php'); }
        $filter = [
            'tag' => trim((string)($_POST['tag'] ?? '')),
            'exclude_tag' => trim((string)($_POST['exclude_tag'] ?? '')),
            'source' => trim((string)($_POST['source'] ?? '')),
            'customer_type' => trim((string)($_POST['customer_type'] ?? '')),
            'city' => trim((string)($_POST['city'] ?? '')),
            'order_rule' => trim((string)($_POST['order_rule'] ?? '')),
            'order_days' => max(1, (int)($_POST['order_days'] ?? 30)),
        ];
        q('INSERT INTO segments (workspace_id, name, filter_json) VALUES (?,?,?)', [$wsId, $name, json_encode($filter, JSON_UNESCAPED_UNICODE)]);
        flash("Segment \"$name\" saved.");
        redirect('segments.php');
    }
    if ($action === 'delete') {
        q('DELETE FROM segments WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        flash('Segment deleted.');
        redirect('segments.php');
    }
}

$allTags = [];
foreach (rows('SELECT tags FROM contacts WHERE workspace_id = ? AND tags IS NOT NULL', [$wsId]) as $r) {
    foreach (explode(',', (string)$r['tags']) as $t) if (($t = trim($t)) !== '') $allTags[$t] = true;
}
ksort($allTags);

$segments = rows('SELECT * FROM segments WHERE workspace_id = ? ORDER BY id DESC', [$wsId]);
foreach ($segments as &$s) {
    $f = json_decode((string)$s['filter_json'], true) ?: [];
    [$wh, $p] = segment_build_where($wsId, $f);
    $s['total_count'] = (int)val("SELECT COUNT(*) FROM contacts c WHERE $wh", $p);
    $s['optin_count'] = (int)val("SELECT COUNT(*) FROM contacts c WHERE $wh AND c.opted_in = 1", $p);
    $s['filter'] = $f;
}
unset($s);

layout_start('Segments', 'contacts');
?>
<div class="toolbar">
  <span><a href="contacts.php" class="muted">← Back to Contacts</a> · Build reusable audiences from tags, source, B2C/B2B type, city and order history.</span>
  <button class="btn primary" onclick="LW.toggle('new-seg')">+ New segment</button>
</div>

<div class="card <?= $segments ? 'hidden' : '' ?>" id="new-seg">
  <h3>Create a saved segment</h3>
  <form method="post" class="grid4">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <label>Segment name <input name="name" required placeholder="B2B Hyderabad Caterers"></label>
    <label>Has tag
      <input name="tag" list="tag-list" placeholder="e.g. wholesale">
      <datalist id="tag-list"><?php foreach (array_keys($allTags) as $t): ?><option value="<?= h($t) ?>"><?php endforeach; ?></datalist>
    </label>
    <label>Exclude tag <input name="exclude_tag" list="tag-list" placeholder="e.g. competitor"></label>
    <label>Lead source
      <select name="source">
        <option value="">Any source</option>
        <option value="ctwa_ad">Click-to-WhatsApp Ad</option>
        <option value="landing_page">Landing page</option>
        <option value="inbound">Organic WhatsApp inbound</option>
        <option value="import">CSV import</option>
        <option value="manual">Manual</option>
      </select>
    </label>
    <label>Customer type
      <select name="customer_type">
        <option value="">All (B2C &amp; B2B)</option>
        <option value="b2c">B2C (Household / Retail)</option>
        <option value="b2b">B2B (Wholesale / Business)</option>
      </select>
    </label>
    <label>City contains <input name="city" placeholder="Hyderabad"></label>
    <label>Order behaviour
      <select name="order_rule">
        <option value="">Any</option>
        <option value="past_buyers">Past buyers (1+ orders)</option>
        <option value="never_ordered">Leads who never ordered</option>
        <option value="ordered_within">Ordered within last N days</option>
        <option value="inactive_over">No order in over N days</option>
      </select>
    </label>
    <label>Days (N) <input type="number" name="order_days" value="30" min="1" max="730"></label>
    <button class="btn primary">Save segment</button>
  </form>
</div>

<div class="card nopad">
  <table class="tbl">
    <tr><th>Segment</th><th>Rules</th><th>Total contacts</th><th>Opted-in</th><th></th></tr>
    <?php foreach ($segments as $s):
        $f = $s['filter'];
        $chips = array_filter([
            !empty($f['tag']) ? 'tag: ' . $f['tag'] : null,
            !empty($f['exclude_tag']) ? 'not: ' . $f['exclude_tag'] : null,
            !empty($f['source']) ? 'source: ' . str_replace('_', ' ', $f['source']) : null,
            !empty($f['customer_type']) ? strtoupper($f['customer_type']) : null,
            !empty($f['city']) ? 'city: ' . $f['city'] : null,
            !empty($f['order_rule']) ? str_replace('_', ' ', $f['order_rule']) . (in_array($f['order_rule'], ['ordered_within', 'inactive_over'], true) ? ' (' . (int)$f['order_days'] . 'd)' : '') : null,
        ]); ?>
      <tr>
        <td><b><?= h($s['name']) ?></b></td>
        <td><?php foreach ($chips ?: ['All contacts'] as $ch): ?><span class="tag"><?= h($ch) ?></span><?php endforeach; ?></td>
        <td><?= number_format($s['total_count']) ?></td>
        <td><span class="ok-dot"><?= number_format($s['optin_count']) ?></span></td>
        <td style="text-align:right;white-space:nowrap">
          <a class="btn sm primary" href="broadcasts.php?seg=<?= $s['id'] ?>">Broadcast</a>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $s['id'] ?>">
            <button name="action" value="delete" class="btn sm danger" onclick="return confirm('Delete this saved segment?')">Delete</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$segments): ?><tr><td colspan="5" class="muted pad">No saved segments yet. Create one above to reuse across festival &amp; seasonal broadcasts.</td></tr><?php endif; ?>
  </table>
</div>
<?php layout_end();

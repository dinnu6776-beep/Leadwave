<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
require_superadmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $st = (string)($_POST['status'] ?? '');
    if (in_array($st, ['new', 'contacted', 'converted', 'junk'], true)) q('UPDATE site_leads SET status = ? WHERE id = ?', [$st, $id]);
    redirect('signups.php' . (isset($_GET['kind']) ? '?kind=' . urlencode((string)$_GET['kind']) : ''));
}

$kind = (string)($_GET['kind'] ?? '');
$where = $kind === 'spam' ? "WHERE l.status = 'junk'" : "WHERE l.status <> 'junk'";
if (in_array($kind, ['lead','trial','contact'], true)) $where .= ' AND l.kind = ' . db()->quote($kind);

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="leadwave-website-leads-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Type', 'Name', 'Business', 'Email', 'Phone', 'Message', 'Source', 'Status']);
    foreach (rows("SELECT l.* FROM site_leads l $where ORDER BY l.id DESC") as $r) {
        fputcsv($out, [$r['created_at'], $r['kind'], $r['name'], $r['business'], $r['email'], $r['phone'], $r['message'], $r['utm'], $r['status']]);
    }
    exit;
}

$list = rows("SELECT l.*, w.name AS ws_name, w.trial_ends_at, w.plan FROM site_leads l LEFT JOIN workspaces w ON w.id = l.workspace_id $where ORDER BY l.id DESC LIMIT 300");
$counts = array_column(rows("SELECT IF(status='junk','spam',kind) bucket, COUNT(*) n FROM site_leads GROUP BY bucket"), 'n', 'bucket');
$kindLabel = ['lead' => 'Lead (no account yet)', 'trial' => 'Trial started', 'contact' => 'Contact form'];

layout_start('Website leads', 'signups');
?>
<div class="toolbar">
  <div class="tabs">
    <a href="signups.php" class="<?= $kind === '' ? 'on' : '' ?>">All</a>
    <a href="?kind=lead" class="<?= $kind === 'lead' ? 'on' : '' ?>">Leads (<?= (int)($counts['lead'] ?? 0) ?>)</a>
    <a href="?kind=trial" class="<?= $kind === 'trial' ? 'on' : '' ?>">Trials (<?= (int)($counts['trial'] ?? 0) ?>)</a>
    <a href="?kind=contact" class="<?= $kind === 'contact' ? 'on' : '' ?>">Contact (<?= (int)($counts['contact'] ?? 0) ?>)</a>
    <a href="?kind=spam" class="<?= $kind === 'spam' ? 'on' : '' ?>">Spam (<?= (int)($counts['spam'] ?? 0) ?>)</a>
  </div>
  <a class="btn" href="?<?= $kind ? 'kind=' . h($kind) . '&' : '' ?>export=csv">Export CSV</a>
</div>
<p class="muted small">"Lead" means they filled the home page form but have not set a password yet. Message them on WhatsApp to finish setup.</p>
<div class="card nopad">
<table class="tbl">
  <tr><th>When</th><th>Type</th><th>Person</th><th>Contact</th><th>Details</th><th>Status</th></tr>
  <?php if (!$list): ?><tr><td colspan="6" class="muted pad">No website leads yet. They appear here when someone fills the home page, free trial or contact form.</td></tr><?php endif; ?>
  <?php foreach ($list as $r): $utm = $r['utm'] ? (json_decode($r['utm'], true) ?: []) : []; ?>
  <tr>
    <td class="small"><?= h(date('d M, H:i', strtotime($r['created_at']))) ?></td>
    <td class="small"><?= h($kindLabel[$r['kind']] ?? $r['kind']) ?>
      <?php if ($r['ws_name']): $d = trial_days_left($r); ?><div class="muted"><?= h($r['ws_name']) ?><?= $d !== null ? " · $d days left" : '' ?></div><?php endif; ?></td>
    <td><b><?= h($r['name']) ?></b><div class="muted small"><?= h($r['business']) ?></div></td>
    <td class="small">
      <?php if ($r['phone']): ?><a href="https://wa.me/<?= h($r['phone']) ?>?text=<?= rawurlencode('Hi ' . explode(' ', (string)$r['name'])[0] . ', this is the LeadWave team. Thanks for signing up! Can we help you connect your WhatsApp number today?') ?>" target="_blank" rel="noopener">+<?= h($r['phone']) ?></a><br><?php endif; ?>
      <?php if ($r['email']): ?><a href="mailto:<?= h($r['email']) ?>"><?= h($r['email']) ?></a><?php endif; ?>
    </td>
    <td class="small"><?= $r['message'] ? nl2br(h(mb_substr($r['message'], 0, 300))) : '' ?>
      <?php if ($utm): ?><div class="muted"><?= h(implode(' / ', array_filter([$utm['utm_source'] ?? '', $utm['utm_medium'] ?? '', $utm['utm_campaign'] ?? '']))) ?></div><?php endif; ?></td>
    <td>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>">
        <?php if ($r['status'] === 'junk'): ?><button name="status" value="new" class="btn sm">Mark as genuine</button>
        <?php else: ?><select name="status" onchange="this.form.submit()" style="width:auto">
          <?php foreach (['new' => 'New', 'contacted' => 'Contacted', 'converted' => 'Converted', 'junk' => 'Junk'] as $k => $l): ?><option value="<?= $k ?>" <?= $r['status'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
        </select><?php endif; ?></form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
<?php layout_end();

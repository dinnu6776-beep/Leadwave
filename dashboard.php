<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$ws = require_ws();

$stats = row("SELECT
    (SELECT COUNT(*) FROM conversations WHERE workspace_id = :w) AS chats,
    (SELECT COUNT(*) FROM conversations WHERE workspace_id = :w AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) AS new7,
    (SELECT COUNT(*) FROM conversations WHERE workspace_id = :w AND ad_source_id IS NOT NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS ad30,
    (SELECT COUNT(*) FROM conversations WHERE workspace_id = :w AND lead_stage = 'won') AS won,
    (SELECT COALESCE(SUM(lead_value),0) FROM conversations WHERE workspace_id = :w AND lead_stage = 'won') AS won_value,
    (SELECT COALESCE(SUM(unread),0) FROM conversations WHERE workspace_id = :w) AS unread,
    (SELECT COUNT(*) FROM contacts WHERE workspace_id = :w AND opted_in = 1) AS optins", ['w' => $ws]);

$sent30 = row("SELECT COUNT(*) AS total,
    SUM(m.status IN ('delivered','read')) AS delivered, SUM(m.status = 'read') AS readc, SUM(m.status = 'failed') AS failed
    FROM messages m JOIN conversations c ON c.id = m.conversation_id
    WHERE c.workspace_id = ? AND m.direction = 'out' AND m.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", [$ws]);

$byDay = rows("SELECT DATE(created_at) d, COUNT(*) n FROM conversations
    WHERE workspace_id = ? AND created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY) GROUP BY DATE(created_at)", [$ws]);
$dayMap = array_column($byDay, 'n', 'd');
$days = [];
for ($i = 13; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i day"));
    $days[] = ['d' => $d, 'n' => (int)($dayMap[$d] ?? 0)];
}
$maxDay = max(1, max(array_column($days, 'n')));

$topAds = rows("SELECT COALESCE(NULLIF(ad_headline,''), ad_source_id) AS ad, COUNT(*) leads,
    SUM(lead_stage = 'won') won FROM conversations
    WHERE workspace_id = ? AND ad_source_id IS NOT NULL GROUP BY ad ORDER BY leads DESC LIMIT 5", [$ws]);
$funnel = rows("SELECT lead_stage, COUNT(*) n FROM conversations WHERE workspace_id = ? GROUP BY lead_stage", [$ws]);
$funnelMap = array_column($funnel, 'n', 'lead_stage');
$recent = rows("SELECT c.id, c.last_preview, c.last_message_at, c.unread, ct.name, ct.wa_id FROM conversations c
    JOIN contacts ct ON ct.id = c.contact_id WHERE c.workspace_id = ? ORDER BY c.last_message_at DESC LIMIT 6", [$ws]);
$hasNumber = (bool)wa_account($ws);

$lpCount = (int)val('SELECT COUNT(*) FROM landing_pages WHERE workspace_id = ?', [$ws]);
$contactCount = (int)val('SELECT COUNT(*) FROM contacts WHERE workspace_id = ?', [$ws]);
$wsRow = current_ws();

layout_start('Overview', 'dashboard');
if (!$hasNumber || $lpCount === 0):
    $steps = [
        [$hasNumber, 'Connect your WhatsApp number', 'Log in with Facebook and link your WhatsApp Business number yourself. Takes about 3 minutes.', $hasNumber ? 'settings.php' : 'connect.php', $hasNumber ? 'View number' : 'Connect WhatsApp', false],
        [$lpCount > 0, 'Publish your first landing page', 'Pick a template, add your offer and start collecting leads into your inbox.', 'landing_pages.php?new=1', $lpCount ? 'View pages' : 'Create a page', false],
        [$contactCount > 0, 'Add your contacts', 'Import a CSV of customers who agreed to hear from you, ready for broadcasts.', 'contacts.php', 'Open contacts', false],
    ];
?>
<div class="card onboard">
  <h3>Get started with LeadWave</h3>
  <ol class="ob-steps">
    <?php foreach ($steps as [$done, $t, $d, $href, $btn, $ext]): ?>
      <li class="<?= $done ? 'done' : '' ?>"><div><b><?= h($t) ?></b><span class="muted small"><?= h($d) ?></span></div>
        <a class="btn sm <?= $done ? '' : 'primary' ?>" href="<?= h($href) ?>"<?= $ext ? ' target="_blank" rel="noopener"' : '' ?>><?= $done ? 'Done · ' . h($btn) : h($btn) ?></a></li>
    <?php endforeach; ?>
  </ol>
  <?php if (!$hasNumber): ?><p class="muted small" style="margin:10px 0 0">Need a hand? <a href="<?= h(wa_link('Hi, I started a LeadWave trial for ' . ($wsRow['name'] ?? 'my business') . ' and need help connecting my WhatsApp number.')) ?>" target="_blank" rel="noopener">Message us on WhatsApp</a> and we'll connect it with you.</p><?php endif; ?>
</div>
<?php endif;
$pct = fn($a, $b) => $b ? round($a * 100 / $b) . '%' : '–';
?>
<section class="kpis">
  <div class="kpi"><span>New chats (7 days)</span><b><?= (int)$stats['new7'] ?></b></div>
  <div class="kpi"><span>Leads from ads (30 days)</span><b><?= (int)$stats['ad30'] ?></b></div>
  <div class="kpi"><span>Won</span><b><?= (int)$stats['won'] ?></b><small><?= inr($stats['won_value']) ?></small></div>
  <div class="kpi"><span>Unread</span><b><?= (int)$stats['unread'] ?></b></div>
  <div class="kpi"><span>Opted-in contacts</span><b><?= (int)$stats['optins'] ?></b></div>
</section>

<section class="grid2">
  <div class="card">
    <h3>New chats, last 14 days</h3>
    <div class="bars">
      <?php foreach ($days as $d): ?>
        <div class="bar" title="<?= h(date('d M', strtotime($d['d']))) ?>: <?= $d['n'] ?>"><i style="height:<?= round($d['n'] * 100 / $maxDay) ?>%"></i><small><?= date('d', strtotime($d['d'])) ?></small></div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="card">
    <h3>Lead funnel</h3>
    <?php $total = max(1, array_sum($funnelMap)); foreach (LEAD_STAGES as $k => $label): $n = (int)($funnelMap[$k] ?? 0); ?>
      <div class="frow"><span><?= $label ?></span><div class="fbar"><i class="st-<?= $k ?>" style="width:<?= round($n * 100 / $total) ?>%"></i></div><b><?= $n ?></b></div>
    <?php endforeach; ?>
  </div>
</section>

<section class="grid2">
  <div class="card">
    <h3>Outbound messages, last 30 days</h3>
    <div class="mini-kpis">
      <div><b><?= (int)$sent30['total'] ?></b><span>Sent</span></div>
      <div><b><?= $pct((int)$sent30['delivered'], (int)$sent30['total']) ?></b><span>Delivered</span></div>
      <div><b><?= $pct((int)$sent30['readc'], (int)$sent30['total']) ?></b><span>Read</span></div>
      <div><b><?= (int)$sent30['failed'] ?></b><span>Failed</span></div>
    </div>
    <h3 style="margin-top:18px">Top Click-to-WhatsApp ads</h3>
    <?php if (!$topAds): ?><p class="muted">Leads that start a chat from a Meta ad will show here with the ad they came from.</p><?php else: ?>
    <table class="tbl"><tr><th>Ad</th><th>Leads</th><th>Won</th></tr>
      <?php foreach ($topAds as $a): ?><tr><td><?= h($a['ad']) ?></td><td><?= (int)$a['leads'] ?></td><td><?= (int)$a['won'] ?></td></tr><?php endforeach; ?>
    </table><?php endif; ?>
  </div>
  <div class="card">
    <h3>Latest chats</h3>
    <?php if (!$recent): ?><p class="muted">No chats yet.</p><?php endif; ?>
    <?php foreach ($recent as $r): ?>
      <a class="recent" href="inbox.php?c=<?= $r['id'] ?>">
        <span class="av"><?= h(mb_strtoupper(mb_substr($r['name'] ?: '#', 0, 1))) ?></span>
        <span class="rb"><b><?= h($r['name'] ?: '+' . $r['wa_id']) ?></b><small><?= h($r['last_preview']) ?></small></span>
        <span class="rt"><?= time_ago($r['last_message_at']) ?><?php if ($r['unread']): ?><span class="badge"><?= (int)$r['unread'] ?></span><?php endif; ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</section>
<?php layout_end();

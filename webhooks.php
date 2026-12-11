<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
require_superadmin();

$list = rows('SELECT * FROM webhook_log ORDER BY id DESC LIMIT 100');
// keep the log small on shared hosting
q('DELETE FROM webhook_log WHERE received_at < DATE_SUB(NOW(), INTERVAL 14 DAY)');

layout_start('Webhook log', 'webhooks');
?>
<?php $review = rows("SELECT id, kind, error_text FROM webhook_jobs WHERE state = 'review' ORDER BY id LIMIT 100"); ?>
<?php if ($review): ?><h2>Payment events requiring review</h2>
<table class="tbl"><tr><th>Job</th><th>Type</th><th>Error</th></tr>
<?php foreach ($review as $job): ?><tr><td><?= (int)$job['id'] ?></td><td><?= h($job['kind']) ?></td><td><?= h($job['error_text']) ?></td></tr><?php endforeach; ?></table>
<?php endif; ?>
<p class="muted">Last 100 webhook calls from Meta (kept 14 days). Use this to check that incoming messages arrive.</p>
<div class="card nopad">
<table class="tbl">
  <tr><th>Received</th><th>Signature</th><th>Summary</th><th>Error</th></tr>
  <?php foreach ($list as $l):
      $p = json_decode((string)$l['body'], true) ?: [];
      $v = $p['entry'][0]['changes'][0]['value'] ?? [];
      $sum = isset($v['messages']) ? count($v['messages']) . ' message(s) from +' . ($v['messages'][0]['from'] ?? '?')
           : (isset($v['statuses']) ? 'status: ' . ($v['statuses'][0]['status'] ?? '?') : ($p['entry'][0]['changes'][0]['field'] ?? '—')); ?>
    <tr>
      <td><?= date('d M H:i:s', strtotime($l['received_at'])) ?></td>
      <td><?= $l['signature_ok'] ? '<span class="ok-dot">valid</span>' : '<span class="err-dot">invalid</span>' ?></td>
      <td><details><summary><?= h($sum) ?></summary><pre><?= h(json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre></details></td>
      <td class="small"><?= h($l['error_text']) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$list): ?><tr><td colspan="4" class="muted pad">Nothing received yet.</td></tr><?php endif; ?>
</table>
</div>
<?php layout_end();

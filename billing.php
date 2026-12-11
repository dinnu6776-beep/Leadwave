<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$wsId = require_ws();
$ws = current_ws();
$plan = plan_of($ws);
$left = trial_days_left($ws);

$usage = [
    'numbers' => (int)val('SELECT COUNT(*) FROM wa_accounts WHERE workspace_id = ?', [$wsId]),
    'seats' => (int)val("SELECT COUNT(*) FROM users WHERE workspace_id = ? AND role <> 'superadmin'", [$wsId]),
    'contacts' => (int)val('SELECT COUNT(*) FROM contacts WHERE workspace_id = ?', [$wsId]),
    'landing_pages' => (int)val('SELECT COUNT(*) FROM landing_pages WHERE workspace_id = ?', [$wsId]),
];
$labels = ['numbers' => 'WhatsApp numbers', 'seats' => 'Team logins', 'contacts' => 'Contacts', 'landing_pages' => 'Landing pages'];

layout_start('Plan & billing', 'billing');
?>
<?php if (trial_expired($ws)): ?>
  <div class="alert warn">Your 14-day free trial has ended. Your contacts and chats are safe. Choose a plan below and we'll switch your account back on, usually within an hour.</div>
<?php endif; ?>

<div class="grid2">
  <div class="card">
    <h3>Current plan</h3>
    <p style="font-size:22px;font-weight:700;margin:0 0 4px"><?= h($plan['name']) ?></p>
    <?php if ($left !== null): ?>
      <p class="muted"><?= $left > 0 ? "Trial ends on " . date('d M Y', strtotime($ws['trial_ends_at'])) . " ($left days left)." : 'Trial ended on ' . date('d M Y', strtotime($ws['trial_ends_at'])) . '.' ?></p>
    <?php else: ?>
      <p class="muted"><?= inr($plan['price']) ?> per month + GST</p>
    <?php endif; ?>
  </div>
  <div class="card">
    <h3>Usage</h3>
    <table class="tbl">
      <?php foreach ($labels as $k => $l): $lim = plan_limit($ws, $k); ?>
        <tr><td><?= h($l) ?></td><td style="text-align:right"><b><?= number_format($usage[$k]) ?></b> <span class="muted">of <?= fmt_limit($lim) ?></span></td></tr>
      <?php endforeach; ?>
    </table>
  </div>
</div>

<h3 style="margin:26px 0 12px">Plans</h3>
<div class="planrow">
  <?php foreach (plans() as $key => $p): if (empty($p['public'])) continue; $cur = ($ws['plan'] ?? '') === $key; ?>
    <div class="card plancard<?= !empty($p['popular']) ? ' pop' : '' ?>">
      <h3><?= h($p['name']) ?></h3>
      <p class="muted small"><?= h($p['tagline']) ?></p>
      <p style="font-size:26px;font-weight:700;margin:8px 0"><?= inr($p['price']) ?><span class="muted small"> / month + GST</span></p>
      <ul class="small">
        <li><?= fmt_limit($p['numbers']) ?> WhatsApp number<?= $p['numbers'] === 1 ? '' : 's' ?></li>
        <li><?= fmt_limit($p['seats']) ?> team logins</li>
        <li><?= fmt_limit($p['contacts']) ?> contacts</li>
        <li><?= fmt_limit($p['landing_pages']) ?> landing pages</li>
      </ul>
      <?php if ($cur): ?>
        <span class="pill">Your plan</span>
      <?php else: ?>
        <a class="btn <?= !empty($p['popular']) ? 'primary' : '' ?> block" target="_blank" rel="noopener"
           href="<?= h(wa_link("Hi, I'd like to move " . ($ws['name'] ?? 'my LeadWave account') . " to the {$p['name']} plan (" . inr($p['price']) . "/month).")) ?>">Choose <?= h($p['name']) ?></a>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
<p class="muted small" style="margin-top:14px">Choosing a plan opens WhatsApp with our team. We send a payment link and a GST invoice, then switch your plan on. WhatsApp message charges are billed by Meta separately.</p>
<?php layout_end();

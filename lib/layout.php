<?php
declare(strict_types=1);

function layout_start(string $title, string $active): void
{
    $u = current_user();
    $ws = current_ws();
    $unread = $ws ? (int)val('SELECT COALESCE(SUM(unread),0) FROM conversations WHERE workspace_id = ?', [$ws['id']]) : 0;
    $nav = [
        'Workspace' => [
            'dashboard' => 'Overview', 'inbox' => 'Inbox', 'leads' => 'Leads', 'contacts' => 'Contacts',
        ],
        'Marketing' => [
            'broadcasts' => 'Campaigns', 'templates' => 'Templates', 'landing_pages' => 'Landing pages',
            'workflows' => 'Chatbot flows', 'automations' => 'Automations',
        ],
        'Commerce' => ['catalog' => 'Catalog', 'orders' => 'Orders'],
        'Settings' => ['settings' => 'WhatsApp numbers', 'integrations' => 'Integrations', 'billing' => 'Plan & billing'],
    ];
    $allWs = is_superadmin() ? rows('SELECT id, name FROM workspaces ORDER BY name') : [];
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<title><?= h($title) ?> · LeadWave</title>
<link rel="stylesheet" href="assets/app.css?v=5">
<link rel="stylesheet" href="/assets/leadwave-ux.css?v=1">
</head>
<body>
<aside class="side">
  <a class="brand" href="dashboard.php"><span class="logo">〰</span> LeadWave</a>
  <nav>
    <?php foreach ($nav as $group => $links): ?>
      <div class="lw-nav-group">
        <div class="nav-sep"><?= h($group) ?></div>
        <?php foreach ($links as $key => $label): ?>
          <a href="<?= $key ?>.php" <?= $active === $key ? 'class="on" aria-current="page"' : '' ?>><?= h($label) ?>
            <?php if ($key === 'inbox' && $unread > 0): ?><span class="badge" id="nav-unread"><?= $unread ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
    <?php if (is_superadmin()): ?>
      <div class="nav-sep">Admin</div>
      <a href="workspaces.php" class="<?= $active === 'workspaces' ? 'on' : '' ?>"><span class="ic">▤</span>Clients</a>
      <a href="signups.php" class="<?= $active === 'signups' ? 'on' : '' ?>"><span class="ic">✦</span>Website leads</a>
      <a href="webhooks.php" class="<?= $active === 'webhooks' ? 'on' : '' ?>"><span class="ic">⇄</span>Webhook log</a>
    <?php endif; ?>
  </nav>
  <div class="side-foot">
    <div class="who"><?= h($u['name']) ?><small><?= h($u['email']) ?></small></div>
    <a href="logout.php" class="muted">Log out</a>
  </div>
</aside>
<main class="main">
  <header class="top">
    <h1><?= h($title) ?></h1>
    <?php if ($allWs): ?>
      <form method="post" action="workspaces.php" class="ws-switch">
        <?= csrf_field() ?><input type="hidden" name="action" value="switch">
        <label class="muted">Client</label>
        <select name="ws" onchange="this.form.submit()">
          <?php foreach ($allWs as $w): ?><option value="<?= $w['id'] ?>" <?= $ws && (int)$ws['id'] === (int)$w['id'] ? 'selected' : '' ?>><?= h($w['name']) ?></option><?php endforeach; ?>
        </select>
      </form>
    <?php elseif ($ws): ?>
      <span class="pill"><?= h($ws['name']) ?></span>
    <?php endif; ?>
  </header>
  <?php $left = trial_days_left($ws); if ($left !== null && $active !== 'billing'): ?>
    <div class="trialbar"><span><?= $left > 0 ? 'Free trial: <b>' . $left . ' day' . ($left === 1 ? '' : 's') . '</b> left' : 'Your free trial has ended' ?></span><a class="btn sm primary" href="billing.php">Choose a plan</a></div>
  <?php endif; ?>
  <?php foreach (flash() as $f): ?><div class="alert <?= h($f['type']) ?>"><?= h($f['msg']) ?></div><?php endforeach; ?>
<?php
}

function layout_end(string $script = ''): void
{
    ?>
</main>
<script src="assets/app.js?v=5"></script>
<?= $script ?>
</body></html>
<?php
}

function no_number_notice(): void
{
    echo '<div class="empty"><h3>No WhatsApp number connected yet</h3><p>Connect this client\'s WhatsApp Business number to start.</p><a class="btn primary" href="settings.php">Connect a number</a></div>';
}

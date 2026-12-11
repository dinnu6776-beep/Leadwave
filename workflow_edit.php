<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require_login();
$wsId = require_ws();

$wf = row('SELECT * FROM workflows WHERE id = ? AND workspace_id = ?', [(int)($_GET['id'] ?? 0), $wsId]);
if (!$wf) { flash('Workflow not found.', 'err'); redirect('workflows.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? 'save');
    $name = mb_substr(trim((string)($_POST['name'] ?? $wf['name'])), 0, 150) ?: $wf['name'];
    $trigType = in_array($_POST['trigger_type'] ?? '', ['ctwa_ad', 'keyword', 'broadcast_reply', 'tag_added', 'manual'], true) ? (string)$_POST['trigger_type'] : 'keyword';
    $trigVal = mb_substr(trim((string)($_POST['trigger_value'] ?? '')), 0, 255) ?: null;
    $testPhone = ($_POST['test_phone'] ?? '') !== '' ? normalize_phone((string)$_POST['test_phone']) : null;
    $stepsRaw = (string)($_POST['steps_json'] ?? '[]');
    $steps = json_decode($stepsRaw, true);
    if (!is_array($steps) || !$steps) {
        flash('Add at least one step on the canvas before saving.', 'err');
        redirect('workflow_edit.php?id=' . $wf['id']);
    }

    $status = $wf['status'];
    $pubVer = (int)$wf['published_version'];

    if ($do === 'test') {
        if (!$testPhone || strlen($testPhone) < 10) {
            flash('Click the green "When Flow Starts" card and enter your Test WhatsApp Number first.', 'warn');
            redirect('workflow_edit.php?id=' . $wf['id']);
        }
        $status = 'test';
    } elseif ($do === 'publish') {
        $pubVer++;
        q('INSERT INTO workflow_versions (workflow_id, version, steps_json) VALUES (?,?,?)',
            [$wf['id'], $pubVer, json_encode($steps, JSON_UNESCAPED_UNICODE)]);
        $status = 'live';
    } elseif ($do === 'pause') {
        $status = 'paused';
    }

    q('UPDATE workflows SET name = ?, trigger_type = ?, trigger_value = ?, test_phone = ?, draft_steps_json = ?,
         published_version = ?, status = ?, updated_at = NOW() WHERE id = ?', [
        $name, $trigType, $trigVal, $testPhone, json_encode($steps, JSON_UNESCAPED_UNICODE),
        $pubVer, $status, $wf['id'],
    ]);

    $msg = match ($do) {
        'publish' => "Published v$pubVer live! Active chats finish their started version; new chats enter v$pubVer.",
        'test' => "Test Mode active for +$testPhone! Message your WhatsApp number from +$testPhone to test.",
        'pause' => 'Flow paused.',
        default => 'Flow saved.',
    };
    flash($msg);
    redirect('workflow_edit.php?id=' . $wf['id']);
}

$steps = json_decode((string)$wf['draft_steps_json'], true) ?: [];
$statsRows = rows('SELECT * FROM workflow_step_stats WHERE workflow_id = ?', [$wf['id']]);
$stepStats = [];
foreach ($statsRows as $sr) $stepStats[$sr['step_id']] = $sr;

$templates = rows("SELECT id, name, language, category FROM templates WHERE workspace_id = ? AND status = 'APPROVED' ORDER BY name", [$wsId]);
$waFlows = rows('SELECT id, name, kind, status FROM wa_flows WHERE workspace_id = ? ORDER BY name', [$wsId]);
$productCategories = array_values(array_filter(array_map(
    fn($r) => trim((string)$r['category']),
    rows("SELECT DISTINCT category FROM products WHERE workspace_id = ? AND category IS NOT NULL AND category <> '' ORDER BY category", [$wsId])
)));
$flashes = flash();
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<title><?= h($wf['name']) ?> · Flow Studio · LeadWave</title>
<link rel="stylesheet" href="assets/app.css?v=6">
<link rel="stylesheet" href="assets/flow_builder.css?v=1">
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
</head>
<body class="studio-body">
<form method="post" id="wf-form" style="display:flex;flex-direction:column;width:100%;height:100vh">
  <?= csrf_field() ?>
  <input type="hidden" name="trigger_type" id="inp-trigger-type">
  <input type="hidden" name="trigger_value" id="inp-trigger-value">
  <input type="hidden" name="test_phone" id="inp-test-phone">
  <input type="hidden" name="steps_json" id="inp-steps-json">

  <header class="wf-topbar">
    <div class="wf-topbar-left">
      <a href="workflows.php" class="wf-back">← Flows</a>
      <input name="name" class="wf-title-inp" value="<?= h($wf['name']) ?>" required title="Click to rename flow">
      <span class="status s-<?= $wf['status'] === 'live' ? 'approved' : ($wf['status'] === 'test' ? 'pending' : 'draft') ?>"><?= h(strtoupper($wf['status'])) ?><?= (int)$wf['published_version'] > 0 ? ' · v' . (int)$wf['published_version'] : '' ?></span>
      <span class="muted small" style="margin-left:6px">Entries: <b><?= (int)$wf['entries_count'] ?></b> · Completed: <b><?= (int)$wf['completions_count'] ?></b> · Handoffs: <b><?= (int)$wf['handoffs_count'] ?></b></span>
    </div>
    <div class="wf-topbar-right">
      <button class="btn sm" name="do" value="save">Save draft</button>
      <button class="btn sm" name="do" value="test" title="Test safely on your own WhatsApp number">🧪 Test mode</button>
      <?php if ($wf['status'] === 'live'): ?>
        <button class="btn sm danger" name="do" value="pause">Pause</button>
      <?php endif; ?>
      <button class="btn sm primary" name="do" value="publish">🚀 Publish v<?= (int)$wf['published_version'] + 1 ?> Live</button>
    </div>
  </header>

  <?php foreach ($flashes as $f): ?>
    <div class="alert <?= h($f['type']) ?>" style="margin:0;border-radius:0;border-inline:0;padding:8px 18px;font-size:13px"><?= h($f['msg']) ?></div>
  <?php endforeach; ?>

  <div class="wf-studio">
    <!-- Left Drag-and-Drop Toolbox -->
    <aside class="wf-palette">
      <div class="wf-pal-hint">
        <b>Drag &amp; drop</b> any block onto the canvas—or drag a <b>●</b> dot from any card into empty space to connect!
      </div>

      <div class="wf-pal-group">Messages &amp; Menus</div>
      <div class="wf-pal-item" draggable="true" data-type="send_message">
        <span class="wf-pal-ico" style="background:#e0f2fe;color:#0369a1">💬</span>
        <span class="wf-pal-txt"><b>Send Message</b><small>Text, PDF/image or template</small></span>
      </div>
      <div class="wf-pal-item" draggable="true" data-type="buttons">
        <span class="wf-pal-ico" style="background:#dcfce7;color:#15803d">🔘</span>
        <span class="wf-pal-txt"><b>Buttons / Menu</b><small>Interactive reply branches</small></span>
      </div>
      <div class="wf-pal-item" draggable="true" data-type="question">
        <span class="wf-pal-ico" style="background:#fef3c7;color:#b45309">❓</span>
        <span class="wf-pal-txt"><b>Ask a Question</b><small>Save reply to contact field</small></span>
      </div>

      <div class="wf-pal-group">Commerce &amp; Forms</div>
      <div class="wf-pal-item" draggable="true" data-type="catalog">
        <span class="wf-pal-ico" style="background:#fce7f3;color:#be185d">🛍️</span>
        <span class="wf-pal-txt"><b>Product Catalog</b><small>Shop items + delivery nudge</small></span>
      </div>
      <div class="wf-pal-item" draggable="true" data-type="wa_flow">
        <span class="wf-pal-ico" style="background:#ede9fe;color:#6d28d9">📋</span>
        <span class="wf-pal-txt"><b>WhatsApp Form</b><small>Address or B2B popup form</small></span>
      </div>
      <div class="wf-pal-item" draggable="true" data-type="payment_link">
        <span class="wf-pal-ico" style="background:#d1fae5;color:#047857">💳</span>
        <span class="wf-pal-txt"><b>Collect Payment</b><small>Razorpay UPI link or COD</small></span>
      </div>

      <div class="wf-pal-group">Logic &amp; Actions</div>
      <div class="wf-pal-item" draggable="true" data-type="condition">
        <span class="wf-pal-ico" style="background:#ffedd5;color:#c2410c">🔀</span>
        <span class="wf-pal-txt"><b>If / Else Split</b><small>Branch by basket, city or tag</small></span>
      </div>
      <div class="wf-pal-item" draggable="true" data-type="wait">
        <span class="wf-pal-ico" style="background:#f1f5f9;color:#334155">⏱️</span>
        <span class="wf-pal-txt"><b>Wait / Delay</b><small>Pause 2h, 2d or until reply</small></span>
      </div>
      <div class="wf-pal-item" draggable="true" data-type="tag_update">
        <span class="wf-pal-ico" style="background:#e0e7ff;color:#3730a3">🏷️</span>
        <span class="wf-pal-txt"><b>Tag / Update Lead</b><small>Add tag, B2C/B2B or stage</small></span>
      </div>
      <div class="wf-pal-item" draggable="true" data-type="connect">
        <span class="wf-pal-ico" style="background:#dcfce7;color:#166534">📊</span>
        <span class="wf-pal-txt"><b>Google Sheets</b><small>Save row + Meta Ads CAPI</small></span>
      </div>
      <div class="wf-pal-item" draggable="true" data-type="handoff">
        <span class="wf-pal-ico" style="background:#fee2e2;color:#b91c1c">🙋</span>
        <span class="wf-pal-txt"><b>Assign to Human</b><small>Alert Sales Rep &amp; pause bot</small></span>
      </div>
    </aside>

    <!-- Center Infinite Dot-Grid Canvas -->
    <div class="wf-viewport" id="wf-viewport">
      <div class="wf-stage" id="wf-stage">
        <svg class="wf-wires" id="wf-wires"></svg>
        <div id="wf-nodes"></div>
      </div>

      <div class="wf-controls">
        <button type="button" onclick="FlowStudio.zoomBy(-0.1)" title="Zoom out">−</button>
        <button type="button" id="wf-zoom-lbl" onclick="FlowStudio.fitView()" title="Reset zoom">100%</button>
        <button type="button" onclick="FlowStudio.zoomBy(0.1)" title="Zoom in">+</button>
        <span style="color:#cbd5e1">|</span>
        <button type="button" onclick="FlowStudio.autoLayout()" title="Cleanly arrange all cards">✨ Auto-arrange</button>
      </div>
    </div>

    <!-- Right Slide-In Node Inspector -->
    <aside class="wf-inspector" id="wf-inspector">
      <div class="wf-insp-head">
        <h3 id="wf-insp-title">Step Settings</h3>
        <button type="button" class="wf-node-del" onclick="document.getElementById('wf-inspector').classList.add('closed')" title="Close panel">✕</button>
      </div>
      <div class="wf-insp-body" id="wf-insp-body"></div>
    </aside>
  </div>
</form>

<!-- Quick-Add Menu When Dropping a Wire onto Empty Space -->
<div class="wf-quickadd hidden" id="wf-quickadd">
  <div class="wf-quickadd-hd">Connect to new step:</div>
  <button type="button" onclick="FlowStudio.quickPick('send_message')">💬 Send Message</button>
  <button type="button" onclick="FlowStudio.quickPick('buttons')">🔘 Buttons / Menu</button>
  <button type="button" onclick="FlowStudio.quickPick('question')">❓ Ask a Question</button>
  <button type="button" onclick="FlowStudio.quickPick('catalog')">🛍️ Product Catalog</button>
  <button type="button" onclick="FlowStudio.quickPick('wa_flow')">📋 WhatsApp Form</button>
  <button type="button" onclick="FlowStudio.quickPick('payment_link')">💳 Collect Payment</button>
  <button type="button" onclick="FlowStudio.quickPick('condition')">🔀 If / Else Split</button>
  <button type="button" onclick="FlowStudio.quickPick('wait')">⏱️ Wait / Delay</button>
  <button type="button" onclick="FlowStudio.quickPick('tag_update')">🏷️ Tag / Update Lead</button>
  <button type="button" onclick="FlowStudio.quickPick('connect')">📊 Google Sheets</button>
  <button type="button" onclick="FlowStudio.quickPick('handoff')">🙋 Assign to Human</button>
</div>

<script src="assets/flow_builder.js?v=2"></script>
<script>
FlowStudio.init({
  steps: <?= json_encode($steps, JSON_UNESCAPED_UNICODE) ?>,
  trigger_type: <?= json_encode($wf['trigger_type']) ?>,
  trigger_value: <?= json_encode($wf['trigger_value'] ?? '') ?>,
  test_phone: <?= json_encode($wf['test_phone'] ?? '') ?>,
  stats: <?= json_encode($stepStats, JSON_UNESCAPED_UNICODE) ?>,
  templates: <?= json_encode($templates, JSON_UNESCAPED_UNICODE) ?>,
  waFlows: <?= json_encode($waFlows, JSON_UNESCAPED_UNICODE) ?>,
  categories: <?= json_encode($productCategories, JSON_UNESCAPED_UNICODE) ?>,
});
</script>
</body></html>

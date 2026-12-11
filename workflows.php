<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$wsId = require_ws();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'preset' || $action === 'create') {
        if ($action === 'preset') {
            $def = workflow_preset_definition((string)($_POST['preset'] ?? 'b2c_order'));
        } else {
            $def = [
                'name' => mb_substr(trim((string)($_POST['name'] ?? 'New Chatbot Flow')), 0, 150) ?: 'New Chatbot Flow',
                'kind' => 'general',
                'trigger_type' => (string)($_POST['trigger_type'] ?? 'keyword'),
                'trigger_value' => trim((string)($_POST['trigger_value'] ?? 'HI, HELLO')),
                'steps' => [
                    [
                        'id' => 's1', 'type' => 'buttons', 'label' => 'Welcome Menu',
                        'text' => 'Hi {first_name}! Welcome to *{brand}*. How can we help you today?',
                        'choices' => [
                            ['title' => 'Browse Products', 'next' => 'END'],
                            ['title' => 'Talk to Team', 'next' => 's2'],
                        ],
                    ],
                    ['id' => 's2', 'type' => 'handoff', 'label' => 'Hand over to Agent', 'text' => 'Connecting you with our team right away!'],
                ],
            ];
        }
        q('INSERT INTO workflows (workspace_id, name, kind, trigger_type, trigger_value, draft_steps_json, status, updated_at)
           VALUES (?,?,?,?,?,?,?,NOW())', [
            $wsId, $def['name'], $def['kind'], $def['trigger_type'], $def['trigger_value'] ?: null,
            json_encode($def['steps'], JSON_UNESCAPED_UNICODE), 'draft',
        ]);
        redirect('workflow_edit.php?id=' . db()->lastInsertId());
    }

    if ($action === 'toggle') {
        $w = row('SELECT * FROM workflows WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        if ($w) {
            if ($w['status'] === 'live') {
                q("UPDATE workflows SET status = 'paused' WHERE id = ?", [$w['id']]);
            } else {
                $ver = (int)$w['published_version'];
                if ($ver === 0) {
                    $ver = 1;
                    q('INSERT INTO workflow_versions (workflow_id, version, steps_json) VALUES (?,1,?)', [$w['id'], $w['draft_steps_json']]);
                }
                q("UPDATE workflows SET status = 'live', published_version = ? WHERE id = ?", [$ver, $w['id']]);
            }
        }
        redirect('workflows.php');
    }

    if ($action === 'delete') {
        q('DELETE FROM workflows WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        flash('Chatbot flow deleted.');
        redirect('workflows.php');
    }
}

$workflows = rows('SELECT * FROM workflows WHERE workspace_id = ? ORDER BY id DESC', [$wsId]);
$trigLabels = [
    'ctwa_ad' => '📣 Meta / Instagram Ad Click',
    'keyword' => '💬 Keyword Match',
    'broadcast_reply' => '↩️ Broadcast Reply',
    'tag_added' => '🏷️ Tag Added',
    'manual' => '⚡ Automation / Manual',
];

layout_start('Chatbot Flows', 'workflows');
?>
<link rel="stylesheet" href="assets/flow_builder.css?v=1">

<div class="toolbar">
  <span class="muted">Build visual drag-and-drop WhatsApp chatbots—connect messages, buttons, catalogs, popup forms &amp; payments with zero code.</span>
  <div>
    <a class="btn" href="flows.php">📋 WhatsApp Popup Forms</a>
  </div>
</div>

<h3 style="margin:4px 0 10px">Start from a Visual Template</h3>
<div class="auto-playbooks">
  <div class="auto-pb-card">
    <div>
      <span class="pill" style="display:inline-block;margin-bottom:8px">🛍️ E-Commerce / B2C</span>
      <b>B2C Catalog, Cart &amp; Checkout Bot</b>
      <p>Greets ad/keyword leads → Interactive Catalog + ₹999 Free-Delivery Nudge → Address Popup Form → Razorpay UPI / COD.</p>
    </div>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="preset"><button name="preset" value="b2c_order" class="btn sm primary">Use Template in Studio →</button></form>
  </div>

  <div class="auto-pb-card">
    <div>
      <span class="pill" style="display:inline-block;margin-bottom:8px">🏢 Wholesale / B2B</span>
      <b>B2B Lead Qualifier &amp; Rate Card Bot</b>
      <p>Captures Business Type, City, Items &amp; Monthly Volume → Sends Rate Card → Saves to Google Sheets → Alerts Sales Rep.</p>
    </div>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="preset"><button name="preset" value="b2b_enquiry" class="btn sm primary">Use Template in Studio →</button></form>
  </div>

  <div class="auto-pb-card">
    <div>
      <span class="pill" style="display:inline-block;margin-bottom:8px">✨ Custom Canvas</span>
      <b>Blank Drag-and-Drop Chatbot</b>
      <p>Start with a clean dot-grid canvas and drag Messages, Buttons, Forms, Conditions &amp; Human Handoff blocks freely.</p>
    </div>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create"><button class="btn sm">Open Blank Canvas →</button></form>
  </div>
</div>

<h3 style="margin:18px 0 10px">Your Chatbot Flows (<?= count($workflows) ?>)</h3>
<div class="auto-flow-list">
  <?php foreach ($workflows as $w):
      $stList = json_decode((string)$w['draft_steps_json'], true) ?: []; ?>
    <div class="auto-flow-card">
      <div>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px">
          <b style="font-size:15px"><a href="workflow_edit.php?id=<?= $w['id'] ?>" style="text-decoration:none;color:var(--ink)"><?= h($w['name']) ?></a></b>
          <span class="status s-<?= $w['status'] === 'live' ? 'approved' : ($w['status'] === 'test' ? 'pending' : 'draft') ?>"><?= h(strtoupper($w['status'])) ?><?= (int)$w['published_version'] > 0 ? ' · v' . (int)$w['published_version'] : '' ?></span>
        </div>
        <div class="auto-pipeline">
          <span class="auto-step-pill trig"><?= h($trigLabels[$w['trigger_type']] ?? $w['trigger_type']) ?><?= $w['trigger_value'] ? ': ' . h($w['trigger_value']) : '' ?></span>
          <span class="auto-arrow">──▶</span>
          <span class="auto-step-pill act">⑂ <?= count($stList) ?> visual steps</span>
          <span class="muted small" style="margin-left:6px">
            Entries: <b><?= number_format((int)$w['entries_count']) ?></b> ·
            Completed: <b><?= number_format((int)$w['completions_count']) ?></b> ·
            Human handoffs: <b><?= number_format((int)$w['handoffs_count']) ?></b>
          </span>
        </div>
      </div>

      <div style="display:flex;align-items:center;gap:10px">
        <form method="post" class="inline" title="Toggle Live / Paused">
          <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $w['id'] ?>">
          <label class="ios-switch" style="margin:0">
            <input type="checkbox" <?= $w['status'] === 'live' ? 'checked' : '' ?> onchange="this.form.submit()">
            <span class="ios-slider"></span>
          </label>
        </form>
        <a class="btn sm primary" href="workflow_edit.php?id=<?= $w['id'] ?>">✏️ Drag &amp; Drop Studio</a>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $w['id'] ?>">
          <button name="action" value="delete" class="btn sm danger" onclick="return confirm('Delete this chatbot flow?')">Delete</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>

  <?php if (!$workflows): ?>
    <div class="empty">
      <h3>No chatbot flows yet</h3>
      <p class="muted">Click one of the visual templates above to open the Drag-and-Drop Flow Studio!</p>
    </div>
  <?php endif; ?>
</div>
<?php layout_end();

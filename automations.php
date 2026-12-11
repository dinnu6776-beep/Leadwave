<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$wsId = require_ws();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'starter') {
        $installed = install_workspace_starter_pack($wsId);
        flash($installed ? 'Installed Starter Pack: ' . implode(', ', $installed) . '.' : 'Starter pack is already active.');
        redirect('automations.php');
    }

    if ($action === 'save_visual') {
        $payload = json_decode((string)($_POST['rule_json'] ?? '{}'), true) ?: [];
        $id = (int)($payload['id'] ?? 0);
        $name = mb_substr(trim((string)($payload['name'] ?? 'Visual Automation')), 0, 150) ?: 'Visual Automation';
        $trig = (string)($payload['trigger_type'] ?? 'ctwa_lead');
        $tcfg = (array)($payload['trigger_config'] ?? []);
        $cond = array_filter((array)($payload['conditions'] ?? []));
        $actions = array_values((array)($payload['actions'] ?? []));
        if (!$actions) { flash('Add at least one action block.', 'err'); redirect('automations.php'); }
        $primaryAct = (string)($actions[0]['type'] ?? 'send_text');
        $acfg = array_merge($actions[0], ['actions' => $actions]);

        if ($id > 0 && val('SELECT id FROM automations WHERE id = ? AND workspace_id = ?', [$id, $wsId])) {
            q('UPDATE automations SET name = ?, trigger_type = ?, trigger_config_json = ?, conditions_json = ?, action_type = ?, action_config_json = ? WHERE id = ?', [
                $name, $trig, json_encode($tcfg, JSON_UNESCAPED_UNICODE), $cond ? json_encode($cond, JSON_UNESCAPED_UNICODE) : null,
                $primaryAct, json_encode($acfg, JSON_UNESCAPED_UNICODE), $id,
            ]);
            flash("Automation \"$name\" updated.");
        } else {
            q('INSERT INTO automations (workspace_id, name, trigger_type, trigger_config_json, conditions_json, action_type, action_config_json, is_active)
               VALUES (?,?,?,?,?,?,?,1)', [
                $wsId, $name, $trig, json_encode($tcfg, JSON_UNESCAPED_UNICODE), $cond ? json_encode($cond, JSON_UNESCAPED_UNICODE) : null,
                $primaryAct, json_encode($acfg, JSON_UNESCAPED_UNICODE),
            ]);
            flash("Automation \"$name\" is now live!");
        }
        redirect('automations.php');
    }

    if ($action === 'toggle') {
        q('UPDATE automations SET is_active = IF(is_active = 1, 0, 1) WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        redirect('automations.php');
    }

    if ($action === 'delete') {
        q('DELETE FROM automations WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        flash('Automation deleted.');
        redirect('automations.php');
    }
}

$rules = rows('SELECT * FROM automations WHERE workspace_id = ? ORDER BY id DESC', [$wsId]);
$logs = rows('SELECT l.*, c.name AS cname, c.wa_id, a.name AS aname
    FROM automation_logs l LEFT JOIN contacts c ON c.id = l.contact_id LEFT JOIN automations a ON a.id = l.automation_id
    WHERE l.workspace_id = ? ORDER BY l.id DESC LIMIT 40', [$wsId]);
$workflows = rows('SELECT id, name FROM workflows WHERE workspace_id = ? ORDER BY name', [$wsId]);
$templates = rows("SELECT id, name, category FROM templates WHERE workspace_id = ? AND status = 'APPROVED' ORDER BY name", [$wsId]);
$wfMap = array_column($workflows, 'name', 'id');
$tplMap = array_column($templates, 'name', 'id');

$trigMeta = [
    'ctwa_lead' => ['📣', 'Meta Ad Click'],
    'keyword' => ['💬', 'Keyword Sent'],
    'drip_day' => ['⏱️', 'No Reply Drip'],
    'order_status' => ['🚚', 'Order Status'],
    'payment_received' => ['💳', 'Payment Paid'],
    'payment_failed' => ['⚠️', 'Payment Expired'],
    'tag_added' => ['🏷️', 'Tag Added'],
];
$actMeta = [
    'start_workflow' => ['⑂', 'Start Chatbot Flow'],
    'send_text' => ['💬', 'Send WhatsApp Message'],
    'send_template' => ['❏', 'Send Template'],
    'sync_sheets' => ['📊', 'Save to Google Sheets'],
    'add_tag' => ['🏷️', 'Add Tag'],
    'assign_agent' => ['👤', 'Round-Robin Assign'],
    'alert_rep' => ['🔔', 'Alert Sales Rep'],
];

layout_start('Automations Studio', 'automations');
?>
<link rel="stylesheet" href="assets/flow_builder.css?v=1">

<div class="toolbar">
  <span class="muted">Connect <b>When → If → Do</b> blocks visually—chain tags, Google Sheets, WhatsApp replies &amp; Chatbot Flows in one rule.</span>
  <div>
    <form method="post" class="inline"><?= csrf_field() ?><button name="action" value="starter" class="btn">⚡ Install All Starter Rules</button></form>
    <button class="btn primary" onclick="AutoStudio.openNew()">+ Build Visual Automation</button>
  </div>
</div>

<h3 style="margin:4px 0 10px">1-Click Visual Playbooks</h3>
<div class="auto-playbooks">
  <div class="auto-pb-card">
    <div>
      <span class="pill" style="display:inline-block;margin-bottom:8px">📣 Meta Ads</span>
      <b>Ad Lead → Sheet + Chatbot</b>
      <p>When someone clicks a Click-to-WhatsApp Ad, save lead to Google Sheets AND start your Greeting Flow.</p>
    </div>
    <button type="button" class="btn sm primary" onclick="AutoStudio.playbook('ad_lead')">Customize &amp; Turn On →</button>
  </div>

  <div class="auto-pb-card">
    <div>
      <span class="pill" style="display:inline-block;margin-bottom:8px">🏢 Wholesale Drip</span>
      <b>No-Reply Follow-Up (Day 2 / 5)</b>
      <p>If a B2B enquiry hasn't replied or ordered after 2 days, automatically send a gentle sample-kit check-in.</p>
    </div>
    <button type="button" class="btn sm primary" onclick="AutoStudio.playbook('b2b_drip')">Customize &amp; Turn On →</button>
  </div>

  <div class="auto-pb-card">
    <div>
      <span class="pill" style="display:inline-block;margin-bottom:8px">🚚 E-Commerce</span>
      <b>Order Shipped / Delivered Alert</b>
      <p>Automatically message the customer on WhatsApp the moment you mark their order Packed, Shipped or Delivered.</p>
    </div>
    <button type="button" class="btn sm primary" onclick="AutoStudio.playbook('order_shipped')">Customize &amp; Turn On →</button>
  </div>

  <div class="auto-pb-card" style="background:#f8fafc">
    <div>
      <span class="status s-approved" style="margin-bottom:8px">✓ Always Active</span>
      <b>Built-In Platform Safeguards</b>
      <p>🛒 <b>2h &amp; 24h Cart Drop-Off Recovery</b>, 🛑 <b>Instant STOP Opt-Out</b>, and 🌙 <b>After-Hours Away Replies</b> run automatically.</p>
    </div>
    <a href="integrations.php" class="btn sm">Configure Hours &amp; Caps →</a>
  </div>
</div>

<h3 style="margin:18px 0 10px">Active &amp; Saved Automations (<?= count($rules) ?>)</h3>
<div class="auto-flow-list">
  <?php foreach ($rules as $r):
      $tcfg = json_decode((string)($r['trigger_config_json'] ?? ''), true) ?: [];
      $cond = json_decode((string)($r['conditions_json'] ?? ''), true) ?: [];
      $acfg = json_decode((string)($r['action_config_json'] ?? ''), true) ?: [];
      $actChain = (!empty($acfg['actions']) && is_array($acfg['actions'])) ? $acfg['actions'] : [array_merge($acfg, ['type' => $r['action_type']])];
      [$tIco, $tName] = $trigMeta[$r['trigger_type']] ?? ['⚡', $r['trigger_type']];
      $tDetail = '';
      if ($r['trigger_type'] === 'keyword' && !empty($tcfg['keywords'])) $tDetail = ': ' . $tcfg['keywords'];
      if ($r['trigger_type'] === 'drip_day') $tDetail = ' (' . (int)($tcfg['days'] ?? 2) . 'd)';
      if ($r['trigger_type'] === 'order_status' && !empty($tcfg['order_status'])) $tDetail = ': ' . ucfirst($tcfg['order_status']);
      $editData = [
          'id' => (int)$r['id'],
          'name' => $r['name'],
          'trigger_type' => $r['trigger_type'],
          'trigger_config' => $tcfg,
          'conditions' => $cond,
          'actions' => $actChain,
      ];
  ?>
    <div class="auto-flow-card">
      <div style="flex:1;min-width:260px">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
          <b style="font-size:14.5px"><?= h($r['name']) ?></b>
          <span class="muted small">· <?= number_format((int)$r['runs_count']) ?> runs<?= $r['last_run_at'] ? ' (' . time_ago($r['last_run_at']) . ')' : '' ?></span>
        </div>
        <div class="auto-pipeline">
          <span class="auto-step-pill trig"><?= $tIco ?> <?= h($tName . $tDetail) ?></span>
          <?php if (!empty($cond['customer_type']) || !empty($cond['has_tag'])): ?>
            <span class="auto-arrow">──▶</span>
            <span class="auto-step-pill cond">🔍 If <?= h(strtoupper((string)($cond['customer_type'] ?? '')) . (!empty($cond['has_tag']) ? ' #' . $cond['has_tag'] : '')) ?></span>
          <?php endif; ?>
          <?php foreach ($actChain as $stAct):
              [$aIco, $aLbl] = $actMeta[$stAct['type'] ?? ''] ?? ['🚀', $stAct['type'] ?? 'Action'];
              $sub = '';
              if (($stAct['type'] ?? '') === 'start_workflow' && !empty($stAct['workflow_id'])) $sub = ': ' . ($wfMap[$stAct['workflow_id']] ?? ('#' . $stAct['workflow_id']));
              if (($stAct['type'] ?? '') === 'send_template' && !empty($stAct['template_id'])) $sub = ': ' . ($tplMap[$stAct['template_id']] ?? '');
              if (($stAct['type'] ?? '') === 'add_tag' && !empty($stAct['tag'])) $sub = ': ' . $stAct['tag'];
              if (($stAct['type'] ?? '') === 'sync_sheets') $sub = ' (' . ($stAct['sheet'] ?? 'leads') . ')';
          ?>
            <span class="auto-arrow">──▶</span>
            <span class="auto-step-pill act"><?= $aIco ?> <?= h($aLbl . $sub) ?></span>
          <?php endforeach; ?>
        </div>
      </div>

      <div style="display:flex;align-items:center;gap:10px">
        <form method="post" class="inline" title="Turn On / Off">
          <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $r['id'] ?>">
          <label class="ios-switch" style="margin:0">
            <input type="checkbox" <?= $r['is_active'] ? 'checked' : '' ?> onchange="this.form.submit()">
            <span class="ios-slider"></span>
          </label>
        </form>
        <button type="button" class="btn sm" onclick='AutoStudio.openEdit(<?= h(json_encode($editData, JSON_UNESCAPED_UNICODE)) ?>)'>✏️ Edit Flow</button>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>">
          <button name="action" value="delete" class="btn sm danger" onclick="return confirm('Delete this automation?')">✕</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>

  <?php if (!$rules): ?>
    <div class="empty">
      <h3>No custom automations yet</h3>
      <p class="muted">Pick a 1-Click Playbook above or click <b>+ Build Visual Automation</b> to connect triggers and actions visually.</p>
    </div>
  <?php endif; ?>
</div>

<details class="card nopad" style="padding:0">
  <summary style="padding:12px 16px;cursor:pointer;font-weight:700">📜 Live Automation Activity Log <span class="muted small" style="font-weight:400">(latest <?= count($logs) ?> runs)</span></summary>
  <table class="tbl">
    <tr><th>Time</th><th>Contact</th><th>Automation</th><th>Status</th><th>Details</th></tr>
    <?php foreach ($logs as $l): ?>
      <tr>
        <td class="small muted"><?= date('d M, H:i:s', strtotime($l['created_at'])) ?></td>
        <td class="small"><?= $l['wa_id'] ? h(($l['cname'] ?: 'Lead') . ' (+' . $l['wa_id'] . ')') : 'System' ?></td>
        <td class="small"><?= h($l['aname'] ?: $l['trigger_type']) ?></td>
        <td><span class="status s-<?= $l['result'] === 'ok' ? 'approved' : ($l['result'] === 'failed' ? 'rejected' : 'pending') ?>"><?= h($l['result']) ?></span></td>
        <td class="small muted"><?= h($l['detail'] ?? '') ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$logs): ?><tr><td colspan="5" class="muted pad">No runs recorded yet.</td></tr><?php endif; ?>
  </table>
</details>

<!-- Visual Trigger -> Filter -> Drag-and-Drop Actions Modal -->
<dialog id="auto-dlg" class="dlg" style="width:680px;max-height:90vh;overflow-y:auto;padding:22px">
  <form method="post" id="auto-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_visual">
    <input type="hidden" name="rule_json" id="auto-rule-json">

    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
      <h3 style="margin:0;font-size:17px">⚡ Visual Automation Builder</h3>
      <button type="button" class="wf-node-del" onclick="document.getElementById('auto-dlg').close()">✕</button>
    </div>

    <label>Automation Name <input id="ab-name" required placeholder="e.g. Meta Ad Lead → Save to Sheets + Start Bot"></label>

    <div class="vb-stack">
      <!-- 1. WHEN (Trigger Card) -->
      <div class="vb-box trig">
        <span class="pill" style="background:#dcfce7;color:#14532d">1 · WHEN THIS HAPPENS</span>
        <div class="vb-tile-grid" id="ab-trig-tiles"></div>
        <div id="ab-trig-opts"></div>
      </div>

      <div class="vb-connector"></div>

      <!-- 2. IF (Optional Condition Card) -->
      <div class="vb-box cond">
        <span class="pill" style="background:#fef3c7;color:#78350f">2 · ONLY IF (OPTIONAL FILTER)</span>
        <div class="grid2" style="margin-top:10px">
          <label style="margin:0">Customer Type
            <select id="ab-cond-ctype">
              <option value="">All Contacts (B2C &amp; B2B)</option>
              <option value="b2c">B2C (Household) Only</option>
              <option value="b2b">B2B (Wholesale / Business) Only</option>
            </select>
          </label>
          <label style="margin:0">Must Have Tag (optional)
            <input id="ab-cond-tag" placeholder="Any tag">
          </label>
        </div>
      </div>

      <div class="vb-connector"></div>

      <!-- 3. DO THESE ACTIONS (Draggable Multi-Action Stack) -->
      <div class="vb-box act">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
          <span class="pill" style="background:#dbeafe;color:#1e3a8a">3 · DO THESE ACTIONS (DRAG ⠿ TO REORDER)</span>
        </div>
        <div id="ab-actions-list"></div>
        <button type="button" class="btn sm" style="margin-top:8px;width:100%;justify-content:center;border-style:dashed" onclick="AutoStudio.addAction()">+ Add another action step in sequence</button>
      </div>
    </div>

    <div class="row-end">
      <button type="button" class="btn" onclick="document.getElementById('auto-dlg').close()">Cancel</button>
      <button class="btn primary">Save &amp; Turn On Automation</button>
    </div>
  </form>
</dialog>

<script>
const AutoStudio = (() => {
  const workflows = <?= json_encode($workflows, JSON_UNESCAPED_UNICODE) ?>;
  const templates = <?= json_encode($templates, JSON_UNESCAPED_UNICODE) ?>;
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

  const TRIGS = [
    ['ctwa_lead', '📣 Meta Ad Click'],
    ['keyword', '💬 Keyword Sent'],
    ['drip_day', '⏱️ No Reply Drip'],
    ['order_status', '🚚 Order Status'],
    ['payment_received', '💳 Payment Paid'],
    ['tag_added', '🏷️ Tag Added'],
  ];
  const ACTS = [
    ['start_workflow', '⑂ Start Chatbot Flow'],
    ['send_text', '💬 Send WhatsApp Message'],
    ['send_template', '❏ Send Approved Template'],
    ['sync_sheets', '📊 Save to Google Sheets'],
    ['add_tag', '🏷️ Add Tag to Contact'],
    ['assign_agent', '👤 Assign Team Member'],
    ['alert_rep', '🔔 Alert Sales Rep'],
  ];

  let state = { id: 0, name: '', trigger_type: 'ctwa_lead', trigger_config: {}, conditions: {}, actions: [] };
  let dragIdx = null;

  function openNew() {
    state = {
      id: 0,
      name: '',
      trigger_type: 'ctwa_lead',
      trigger_config: { days: 2, order_status: 'shipped' },
      conditions: { customer_type: '', has_tag: '' },
      actions: [{ type: workflows.length ? 'start_workflow' : 'send_text', workflow_id: workflows[0]?.id || 0, text: 'Hi {first_name}! How can we help you?' }],
    };
    mount();
  }

  function openEdit(data) {
    state = JSON.parse(JSON.stringify(data));
    state.conditions = state.conditions || {};
    state.trigger_config = state.trigger_config || {};
    mount();
  }

  function playbook(kind) {
    if (kind === 'ad_lead') {
      state = {
        id: 0, name: 'Meta Ad Click → Save to Sheets + Start Welcome Bot',
        trigger_type: 'ctwa_lead', trigger_config: {}, conditions: {},
        actions: [
          { type: 'add_tag', tag: 'meta-ad' },
          { type: 'sync_sheets', sheet: 'leads' },
          workflows.length ? { type: 'start_workflow', workflow_id: workflows[0].id } : { type: 'send_text', text: 'Hi {first_name}! Thanks for clicking our offer—how can we help you today?' },
        ],
      };
    } else if (kind === 'b2b_drip') {
      state = {
        id: 0, name: 'B2B Wholesale Follow-Up — 2 Days Without Reply',
        trigger_type: 'drip_day', trigger_config: { days: 2, customer_type: 'b2b' }, conditions: { customer_type: 'b2b' },
        actions: [{ type: 'send_text', text: 'Hi {first_name}, checking in on the wholesale rate card we shared—would you like a sample pack sent to {city}?' }],
      };
    } else {
      state = {
        id: 0, name: 'Order Shipped → WhatsApp Dispatch Update',
        trigger_type: 'order_status', trigger_config: { order_status: 'shipped' }, conditions: {},
        actions: [{ type: 'send_text', text: '🚚 Great news, {first_name}! Your order *{order_number}* ({order_total}) has been shipped and is on its way.' }],
      };
    }
    mount();
  }

  function mount() {
    document.getElementById('ab-name').value = state.name || '';
    document.getElementById('ab-cond-ctype').value = state.conditions.customer_type || '';
    document.getElementById('ab-cond-tag').value = state.conditions.has_tag || '';
    renderTrigger();
    renderActions();
    document.getElementById('auto-dlg').showModal();
  }

  function renderTrigger() {
    const box = document.getElementById('ab-trig-tiles');
    box.innerHTML = TRIGS.map(([k, lbl]) =>
      `<div class="vb-tile ${state.trigger_type === k ? 'on' : ''}" data-tk="${k}">${lbl}</div>`
    ).join('');
    box.querySelectorAll('.vb-tile').forEach(el => {
      el.onclick = () => { state.trigger_type = el.dataset.tk; renderTrigger(); };
    });

    const opts = document.getElementById('ab-trig-opts');
    const tc = state.trigger_config;
    if (state.trigger_type === 'keyword') {
      opts.innerHTML = `<label style="margin:0">Matching Keywords (comma-separated) <input id="tc-kw" value="${esc(tc.keywords || 'PRICE, ORDER')}" placeholder="PRICE, ORDER, WHOLESALE"></label>`;
      document.getElementById('tc-kw').oninput = e => tc.keywords = e.target.value;
    } else if (state.trigger_type === 'drip_day') {
      opts.innerHTML = `<label style="margin:0">Days without a reply or order <input type="number" id="tc-days" min="1" max="30" value="${+(tc.days || 2)}"></label>`;
      document.getElementById('tc-days').oninput = e => tc.days = +e.target.value || 2;
    } else if (state.trigger_type === 'order_status') {
      opts.innerHTML = `<label style="margin:0">When Order Status changes to <select id="tc-ost">${['confirmed','packed','shipped','delivered','cancelled'].map(s=>`<option value="${s}" ${tc.order_status===s?'selected':''}>${s.toUpperCase()}</option>`).join('')}</select></label>`;
      document.getElementById('tc-ost').onchange = e => tc.order_status = e.target.value;
    } else if (state.trigger_type === 'tag_added') {
      opts.innerHTML = `<label style="margin:0">When this Tag is added <input id="tc-tag" value="${esc(tc.tag || '')}" placeholder="vip"></label>`;
      document.getElementById('tc-tag').oninput = e => tc.tag = e.target.value;
    } else {
      opts.innerHTML = `<p class="muted small" style="margin:0">Fires automatically whenever this event occurs.</p>`;
    }
  }

  function renderActions() {
    const list = document.getElementById('ab-actions-list');
    list.innerHTML = state.actions.map((a, idx) => {
      let cfgHtml = '';
      if (a.type === 'start_workflow') {
        cfgHtml = workflows.length
          ? `<select data-ak="workflow_id">${workflows.map(w=>`<option value="${w.id}" ${+a.workflow_id===+w.id?'selected':''}>${esc(w.name)}</option>`).join('')}</select>`
          : `<p class="small err-t" style="margin:4px 0">Create a Chatbot Flow in the Workflows tab first.</p>`;
      } else if (a.type === 'send_text') {
        cfgHtml = `<textarea rows="2" data-ak="text" placeholder="Hi {first_name}, thanks for reaching out!">${esc(a.text || '')}</textarea>
          <select data-ak="fallback_template_id" style="margin-top:5px"><option value="0">Optional fallback template if 24h window closed…</option>${templates.map(t=>`<option value="${t.id}" ${+a.fallback_template_id===+t.id?'selected':''}>Fallback: ${esc(t.name)}</option>`).join('')}</select>`;
      } else if (a.type === 'send_template') {
        cfgHtml = `<div class="grid2"><select data-ak="template_id">${templates.map(t=>`<option value="${t.id}" ${+a.template_id===+t.id?'selected':''}>${esc(t.name)} (${esc(t.category)})</option>`).join('')}</select>
          <input data-ak="vars" value="${esc(Array.isArray(a.vars)?a.vars.join(' | '):(a.vars||'{first_name}'))}" placeholder="{first_name} | {order_number}"></div>`;
      } else if (a.type === 'add_tag') {
        cfgHtml = `<input data-ak="tag" value="${esc(a.tag || '')}" placeholder="Tag name (e.g. hot-lead)">`;
      } else if (a.type === 'sync_sheets') {
        cfgHtml = `<select data-ak="sheet"><option value="leads" ${a.sheet!=='orders'?'selected':''}>Google Sheets → Leads tab</option><option value="orders" ${a.sheet==='orders'?'selected':''}>Google Sheets → Orders tab</option></select>`;
      } else if (a.type === 'alert_rep') {
        cfgHtml = `<input data-ak="note" value="${esc(a.note || 'High-intent lead requires follow-up')}" placeholder="Alert note sent to Sales Rep">`;
      }

      return `<div class="card" draggable="true" data-idx="${idx}" style="margin-bottom:8px;padding:12px;background:#f8fafc;cursor:grab">
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:${cfgHtml ? '8px' : '0'}">
          <span title="Drag to reorder" style="color:#64748b;font-size:16px">⠿</span>
          <select data-atype="${idx}" style="font-weight:600">
            ${ACTS.map(([k, lbl]) => `<option value="${k}" ${a.type === k ? 'selected' : ''}>${lbl}</option>`).join('')}
          </select>
          ${state.actions.length > 1 ? `<button type="button" class="btn sm danger" data-adel="${idx}">✕</button>` : ''}
        </div>
        ${cfgHtml}
      </div>`;
    }).join('');

    list.querySelectorAll('select[data-atype]').forEach(sel => {
      sel.onchange = () => {
        const i = +sel.dataset.atype;
        state.actions[i] = { type: sel.value, workflow_id: workflows[0]?.id || 0, template_id: templates[0]?.id || 0, sheet: 'leads', vars: '{first_name}' };
        renderActions();
      };
    });
    list.querySelectorAll('[data-ak]').forEach(inp => {
      const card = inp.closest('[data-idx]');
      const i = +card.dataset.idx;
      const ev = inp.tagName === 'SELECT' ? 'change' : 'input';
      inp.addEventListener(ev, () => { state.actions[i][inp.dataset.ak] = inp.value; });
    });
    list.querySelectorAll('button[data-adel]').forEach(btn => {
      btn.onclick = () => { state.actions.splice(+btn.dataset.adel, 1); renderActions(); };
    });

    // HTML5 drag-and-drop reordering of action cards
    list.querySelectorAll('.card[draggable]').forEach(card => {
      card.addEventListener('dragstart', () => { dragIdx = +card.dataset.idx; card.style.opacity = '0.45'; });
      card.addEventListener('dragend', () => { card.style.opacity = '1'; dragIdx = null; });
      card.addEventListener('dragover', e => e.preventDefault());
      card.addEventListener('drop', e => {
        e.preventDefault();
        const to = +card.dataset.idx;
        if (dragIdx === null || dragIdx === to) return;
        const [moved] = state.actions.splice(dragIdx, 1);
        state.actions.splice(to, 0, moved);
        renderActions();
      });
    });
  }

  function addAction() {
    state.actions.push({ type: 'send_text', text: '' });
    renderActions();
  }

  document.getElementById('auto-form').addEventListener('submit', () => {
    state.name = document.getElementById('ab-name').value;
    state.conditions = {
      customer_type: document.getElementById('ab-cond-ctype').value,
      has_tag: document.getElementById('ab-cond-tag').value.trim(),
    };
    document.getElementById('auto-rule-json').value = JSON.stringify(state);
  });

  return { openNew, openEdit, playbook, addAction };
})();
</script>
<?php layout_end();

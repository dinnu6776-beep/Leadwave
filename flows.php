<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$wsId = require_ws();
$accts = wa_accounts($wsId);
$acct = wa_account($wsId, isset($_POST['wa_account_id']) ? (int)$_POST['wa_account_id'] : null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'preset') {
        $kind = ($_POST['kind'] ?? '') === 'b2b_qualifier' ? 'b2b_qualifier' : 'address';
        $p = preset_wa_flow_json($kind);
        q('INSERT INTO wa_flows (workspace_id, wa_account_id, name, kind, status, flow_json, field_map_json, cta_text, body_text)
           VALUES (?,?,?,?,?,?,?,?,?)', [
            $wsId, $acct['id'] ?? null, $p['name'], $kind, 'draft',
            json_encode($p['json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode($p['field_map'], JSON_UNESCAPED_UNICODE),
            $p['cta'], $p['body'],
        ]);
        flash("Created \"{$p['name']}\" Flow. Click \"Push & publish on Meta\" to activate it on WhatsApp.");
        redirect('flows.php');
    }

    if ($action === 'save') {
        $fid = (int)($_POST['id'] ?? 0);
        $rawJson = trim((string)($_POST['flow_json'] ?? ''));
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded) || empty($decoded['screens'])) {
            flash('Flow JSON must be valid JSON with a "screens" array.', 'err');
            redirect('flows.php');
        }
        q('UPDATE wa_flows SET name = ?, cta_text = ?, body_text = ?, flow_json = ?, field_map_json = ? WHERE id = ? AND workspace_id = ?', [
            mb_substr(trim((string)($_POST['name'] ?? 'Form')), 0, 120),
            mb_substr(trim((string)($_POST['cta_text'] ?? 'Open form')), 0, 30),
            mb_substr(trim((string)($_POST['body_text'] ?? '')), 0, 500),
            json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            trim((string)($_POST['field_map_json'] ?? '')) ?: null,
            $fid, $wsId,
        ]);
        flash('Flow updated.');
        redirect('flows.php');
    }

    if ($action === 'publish_meta' && $acct) {
        $f = row('SELECT * FROM wa_flows WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        if ($f) {
            $g = graph_for($acct);
            $metaId = (string)($f['meta_flow_id'] ?? '');
            if ($metaId === '') {
                $cr = $g->createFlow($acct['waba_id'], $f['name'] . '_' . $f['id'], ['LEAD_GENERATION']);
                if (!$cr['ok'] || empty($cr['data']['id'])) {
                    flash('Meta could not create the Flow: ' . ($cr['error'] ?? 'Unknown error'), 'err');
                    redirect('flows.php');
                }
                $metaId = (string)$cr['data']['id'];
                q('UPDATE wa_flows SET meta_flow_id = ?, wa_account_id = ? WHERE id = ?', [$metaId, $acct['id'], $f['id']]);
            }
            $up = $g->uploadFlowJson($metaId, (string)$f['flow_json']);
            if (!$up['ok']) {
                flash('Meta Flow JSON upload error: ' . $up['error'], 'err');
                redirect('flows.php');
            }
            $pub = $g->publishFlow($metaId);
            if ($pub['ok']) {
                q("UPDATE wa_flows SET status = 'published' WHERE id = ?", [$f['id']]);
                flash("Flow \"{$f['name']}\" published on Meta (ID $metaId) and ready for Workflows!");
            } else {
                flash("Uploaded Flow JSON (Draft ID $metaId). Note: Meta did not publish yet (" . $pub['error'] . ") — draft Flows still work on test numbers, and Workflows automatically fall back to chat questions if needed.", 'warn');
            }
        }
        redirect('flows.php');
    }

    if ($action === 'delete') {
        q('DELETE FROM wa_flows WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        flash('Flow removed from LeadWave.');
        redirect('flows.php');
    }
}

$flows = rows('SELECT * FROM wa_flows WHERE workspace_id = ? ORDER BY id DESC', [$wsId]);
layout_start('WhatsApp Flows (Forms)', 'workflows');
?>
<div class="toolbar">
  <span><a href="workflows.php" class="muted">← Back to Workflows</a> · Native in-chat forms for Delivery Addresses and B2B Lead Qualifiers (no encrypted endpoint needed).</span>
  <div>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="preset">
      <button name="kind" value="address" class="btn">+ Delivery Address Flow</button>
      <button name="kind" value="b2b_qualifier" class="btn primary">+ B2B Qualifier Flow</button>
    </form>
  </div>
</div>

<?php foreach ($flows as $f): ?>
  <div class="card">
    <div style="display:flex;justify-content:space-between;align-items:start;gap:12px;margin-bottom:10px">
      <div>
        <h3 style="margin:0"><?= h($f['name']) ?> <span class="status s-<?= $f['status'] === 'published' ? 'approved' : 'pending' ?>"><?= h($f['status']) ?></span></h3>
        <small class="muted">Kind: <?= h($f['kind']) ?><?= $f['meta_flow_id'] ? ' · Meta Flow ID: ' . h($f['meta_flow_id']) : ' · Not pushed to Meta yet' ?></small>
      </div>
      <div>
        <?php if ($acct): ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $f['id'] ?>">
            <button name="action" value="publish_meta" class="btn sm primary">Push &amp; publish on Meta</button>
            <button name="action" value="delete" class="btn sm danger" onclick="return confirm('Delete this Flow?')">Delete</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <details>
      <summary class="small muted" style="cursor:pointer">Edit message prompt, field mapping &amp; Flow JSON</summary>
      <form method="post" style="margin-top:10px">
        <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $f['id'] ?>">
        <div class="grid2">
          <label>Flow name <input name="name" value="<?= h($f['name']) ?>" required></label>
          <label>Button CTA text (max 30 chars) <input name="cta_text" maxlength="30" value="<?= h($f['cta_text']) ?>" required></label>
        </div>
        <label>Prompt shown above button <input name="body_text" value="<?= h($f['body_text'] ?? '') ?>"></label>
        <label>Field-to-contact mapping JSON <input name="field_map_json" value="<?= h($f['field_map_json'] ?? '') ?>"></label>
        <label>Meta Flow JSON (v6.0) <textarea name="flow_json" rows="8" style="font-family:ui-monospace,monospace;font-size:12px"><?= h($f['flow_json']) ?></textarea></label>
        <button class="btn sm primary">Save changes</button>
      </form>
    </details>
  </div>
<?php endforeach; ?>

<?php if (!$flows): ?>
  <div class="empty">
    <h3>No WhatsApp Flows yet</h3>
    <p class="muted">Click <b>+ Delivery Address Flow</b> or <b>+ B2B Qualifier Flow</b> above to create ready-to-use in-chat forms.</p>
  </div>
<?php endif; ?>
<?php layout_end();

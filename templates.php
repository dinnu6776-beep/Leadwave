<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$ws = require_ws();
$acct = wa_account($ws, isset($_GET['a']) ? (int)$_GET['a'] : null);

function sync_templates(array $acct): array
{
    $res = graph_for($acct)->templates($acct['waba_id']);
    if (!$res['ok']) return [false, $res['error']];
    $seen = [];
    foreach ($res['data'] as $t) {
        $body = template_body($t['components'] ?? []);
        preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
        $pc = $m[1] ? max(array_map('intval', $m[1])) : 0;
        q('INSERT INTO templates (workspace_id, wa_account_id, meta_id, name, language, category, status, body_text, param_count, components, header_format, synced_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())
           ON DUPLICATE KEY UPDATE meta_id = VALUES(meta_id), category = VALUES(category), status = VALUES(status),
             body_text = VALUES(body_text), param_count = VALUES(param_count), components = VALUES(components),
             header_format = VALUES(header_format), synced_at = NOW()', [
            $acct['workspace_id'], $acct['id'], $t['id'] ?? null, $t['name'], $t['language'], $t['category'] ?? null,
            $t['status'] ?? null, $body, $pc, json_encode($t['components'] ?? [], JSON_UNESCAPED_UNICODE),
            template_header_format($t['components'] ?? []),
        ]);
        $seen[] = $t['name'] . '|' . $t['language'];
    }
    // drop templates deleted on Meta's side
    foreach (rows('SELECT id, name, language FROM templates WHERE wa_account_id = ?', [$acct['id']]) as $r) {
        if (!in_array($r['name'] . '|' . $r['language'], $seen, true)) q('DELETE FROM templates WHERE id = ?', [$r['id']]);
    }
    return [true, count($res['data'])];
}

if ($acct && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'sync') {
        [$ok, $info] = sync_templates($acct);
        $ok ? flash("Synced $info templates from Meta.") : flash('Could not sync: ' . $info, 'err');
        redirect('templates.php');
    }
    if ($action === 'set_media') {
        $t = row('SELECT * FROM templates WHERE id = ? AND wa_account_id = ?', [(int)($_POST['id'] ?? 0), $acct['id']]);
        if ($t && in_array($t['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            try {
                [$path] = save_template_media('media', $ws, $t['header_format']);
                q('UPDATE templates SET header_media_url = ? WHERE id = ?', [$path, $t['id']]);
                flash('Header file saved. It will be sent with "' . $t['name'] . '".');
            } catch (RuntimeException $e) {
                flash($e->getMessage(), 'err');
            }
        }
        redirect('templates.php');
    }
    if ($action === 'create') {
        $name = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', trim((string)($_POST['name'] ?? ''))));
        $body = trim((string)($_POST['body'] ?? ''));
        $category = in_array($_POST['category'] ?? '', ['MARKETING', 'UTILITY'], true) ? $_POST['category'] : 'UTILITY';
        $lang = preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', (string)$_POST['language']) ? $_POST['language'] : 'en';
        preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
        $count = $m[1] ? max(array_map('intval', $m[1])) : 0;
        $examples = array_map('trim', explode('|', (string)($_POST['examples'] ?? '')));
        if ($name === '' || $body === '') { flash('Name and message text are required.', 'err'); redirect('templates.php'); }
        if ($count && count(array_filter($examples)) < $count) { flash("Give $count example values separated by | so Meta can review the template.", 'err'); redirect('templates.php'); }

        $bodyComp = ['type' => 'BODY', 'text' => $body];
        if ($count) $bodyComp['example'] = ['body_text' => [array_slice($examples, 0, $count)]];
        $components = [];
        $htype = strtoupper((string)($_POST['header_type'] ?? 'NONE'));
        $mediaPath = null;
        if ($htype === 'TEXT' && trim((string)($_POST['header'] ?? '')) !== '') {
            $components[] = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => mb_substr(trim((string)$_POST['header']), 0, 60)];
        } elseif (in_array($htype, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            try {
                [$mediaPath, $abs, $mime] = save_template_media('header_file', $ws, $htype);
                $up = graph_for($acct)->uploadHandle((string)cfg('meta_app_id'), $abs, $mime, basename($abs));
                if (!$up['ok']) throw new RuntimeException('Meta could not take the sample file: ' . $up['error']);
            } catch (RuntimeException $e) {
                flash($e->getMessage(), 'err');
                redirect('templates.php');
            }
            $components[] = ['type' => 'HEADER', 'format' => $htype, 'example' => ['header_handle' => [$up['data']['h']]]];
        }
        $components[] = $bodyComp;
        if (trim((string)($_POST['footer'] ?? '')) !== '') $components[] = ['type' => 'FOOTER', 'text' => trim((string)($_POST['footer'] ?? ''))];
        $buttons = [];
        foreach (array_filter(array_map('trim', explode("\n", (string)($_POST['quick_replies'] ?? '')))) as $qr) {
            $buttons[] = ['type' => 'QUICK_REPLY', 'text' => mb_substr($qr, 0, 25)];
        }
        $buttons = array_slice($buttons, 0, 3);
        $urlText = trim((string)($_POST['url_text'] ?? ''));
        $urlLink = trim((string)($_POST['url_link'] ?? ''));
        if ($urlText !== '' || $urlLink !== '') {
            if ($urlText === '' || !preg_match('~^https://[^\s{}]+$~i', $urlLink)) { flash('Website button needs both a label and a full https:// link.', 'err'); redirect('templates.php'); }
            $buttons[] = ['type' => 'URL', 'text' => mb_substr($urlText, 0, 25), 'url' => mb_substr($urlLink, 0, 2000)];
        }
        if ($buttons) $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];

        $res = graph_for($acct)->createTemplate($acct['waba_id'], [
            'name' => $name, 'language' => $lang, 'category' => $category, 'components' => $components,
        ]);
        if ($res['ok']) {
            sync_templates($acct);
            if ($mediaPath) q('UPDATE templates SET header_format = ?, header_media_url = ? WHERE wa_account_id = ? AND name = ? AND language = ?', [$htype, $mediaPath, $acct['id'], $name, $lang]);
            flash("Template \"$name\" submitted. Status: " . ($res['data']['status'] ?? 'PENDING') . '. Meta usually reviews within minutes.');
        } else {
            flash('Meta rejected the template: ' . $res['error'], 'err');
        }
        redirect('templates.php');
    }
}

layout_start('Templates', 'templates');
if (!$acct) { no_number_notice(); layout_end(); exit; }
$list = rows('SELECT * FROM templates WHERE wa_account_id = ? ORDER BY status = "APPROVED" DESC, name', [$acct['id']]);
?>
<div class="toolbar">
  <span class="muted">Templates for <?= h($acct['verified_name'] ?: $acct['display_phone']) ?>. Templates are needed to start chats and for broadcasts.</span>
  <div>
    <form method="post" class="inline"><?= csrf_field() ?><button name="action" value="sync" class="btn">↻ Sync from Meta</button></form>
    <button class="btn primary" onclick="LW.toggle('new-tpl')">+ New template</button>
  </div>
</div>

<div class="card hidden" id="new-tpl">
  <form method="post" class="grid2" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div>
      <label>Name (lowercase, underscores) <input name="name" required placeholder="lead_followup"></label>
      <div class="grid2">
        <label>Category <select name="category"><option value="UTILITY">Utility (updates, follow-ups)</option><option value="MARKETING">Marketing (offers, promos)</option></select></label>
        <label>Language <select name="language"><option value="en">English</option><option value="en_US">English (US)</option><option value="hi">Hindi</option><option value="te">Telugu</option><option value="ta">Tamil</option><option value="kn">Kannada</option></select></label>
      </div>
      <label>Header
        <select name="header_type" id="tpl-htype">
          <option value="NONE">No header</option><option value="TEXT">Text</option>
          <option value="IMAGE">Image (JPG or PNG, up to 5 MB)</option><option value="VIDEO">Video (MP4, up to 16 MB)</option><option value="DOCUMENT">Document (PDF, up to 16 MB)</option>
        </select></label>
      <label class="hidden" id="tpl-htext">Header text <input name="header" maxlength="60"></label>
      <label class="hidden" id="tpl-hfile">Header file <input type="file" name="header_file" accept=".jpg,.jpeg,.png,.mp4,.pdf">
        <span class="muted small">Sent to Meta as the sample for review, and used as the header when you send this template. You can change it later.</span></label>
      <label>Message text — use {{1}}, {{2}} for variables
        <textarea name="body" rows="5" required id="tpl-body" placeholder="Hi {{1}}, thanks for your interest in {{2}}. When is a good time for a quick call?"></textarea></label>
      <label>Example values for review, separated by | <input name="examples" placeholder="Priya | 3BHK at Tellapur"></label>
      <label>Footer (optional) <input name="footer" maxlength="60" placeholder="Reply STOP to opt out"></label>
      <label>Quick-reply buttons, one per line (max 3) <textarea name="quick_replies" rows="3" placeholder="Call me&#10;Send details&#10;Not interested"></textarea></label>
      <div class="grid2">
        <label>Website button label (optional) <input name="url_text" maxlength="25" placeholder="Start free trial"></label>
        <label>Website button link <input name="url_link" type="url" placeholder="https://leadswave.digital/freetrial"></label>
      </div>
      <button class="btn primary">Submit to Meta for approval</button>
    </div>
    <div>
      <p class="muted">Preview</p>
      <div class="phone"><div class="bubble in" id="tpl-live">Your message preview appears here.</div></div>
      <p class="muted small">Marketing templates cost more per message than Utility ones. Use Utility only for genuine updates and follow-ups, or Meta will reclassify the template.</p>
    </div>
  </form>
</div>

<div class="card nopad">
  <table class="tbl">
    <tr><th>Name</th><th>Category</th><th>Language</th><th>Status</th><th>Message</th></tr>
    <?php foreach ($list as $t): ?>
      <tr>
        <td><b><?= h($t['name']) ?></b></td>
        <td><?= h(ucfirst(strtolower((string)$t['category']))) ?></td>
        <td><?= h($t['language']) ?></td>
        <td><span class="status s-<?= h(strtolower((string)$t['status'])) ?>"><?= h(ucfirst(strtolower((string)$t['status']))) ?></span></td>
        <td class="wrap">
          <?php $hf = (string)($t['header_format'] ?? ''); if (in_array($hf, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)): ?>
            <div class="small" style="margin-bottom:6px">
              <span class="pill"><?= h(ucfirst(strtolower($hf))) ?> header</span>
              <?php if (!empty($t['header_media_url'])): ?>
                <a href="<?= h($t['header_media_url']) ?>" target="_blank" rel="noopener">View file</a>
              <?php else: ?>
                <span class="err-t">Add a file before sending</span>
              <?php endif; ?>
              <form method="post" enctype="multipart/form-data" class="inline" style="margin-left:6px">
                <?= csrf_field() ?><input type="hidden" name="action" value="set_media"><input type="hidden" name="id" value="<?= $t['id'] ?>">
                <input type="file" name="media" accept="<?= $hf === 'IMAGE' ? '.jpg,.jpeg,.png' : ($hf === 'VIDEO' ? '.mp4' : '.pdf') ?>" onchange="this.form.submit()" style="width:auto;display:inline;font-size:12px">
              </form>
            </div>
          <?php endif; ?>
          <?= nl2br(h($t['body_text'])) ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="5" class="muted pad">No templates yet. Click "Sync from Meta" to pull existing ones, or create a new one.</td></tr><?php endif; ?>
  </table>
</div>
<?php layout_end('<script>LW.tplPreview();(function(){var s=document.getElementById("tpl-htype");if(!s)return;function u(){var v=s.value;document.getElementById("tpl-htext").classList.toggle("hidden",v!=="TEXT");document.getElementById("tpl-hfile").classList.toggle("hidden",["IMAGE","VIDEO","DOCUMENT"].indexOf(v)<0);}s.addEventListener("change",u);u();})();</script>');

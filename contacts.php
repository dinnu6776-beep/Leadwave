<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$ws = require_ws();
$wsRow = current_ws();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        if ($limErr = plan_limit_error($wsRow, 'contacts', 1)) { flash($limErr, 'warn'); redirect('contacts.php'); }
        $wa = normalize_phone((string)$_POST['wa_id']);
        if (strlen($wa) < 10 || strlen($wa) > 15) { flash('Enter a valid phone number with country code.', 'err'); redirect('contacts.php'); }
        $opt = !empty($_POST['opted_in']);
        $optSrc = trim((string)($_POST['opt_in_source'] ?? '')) ?: 'added manually';
        $ctype = in_array($_POST['customer_type'] ?? '', ['b2c', 'b2b'], true) ? (string)$_POST['customer_type'] : 'unknown';
        try {
            q('INSERT INTO contacts (workspace_id, wa_id, name, email, city, customer_type, tags, opted_in, opted_in_at, opt_in_source, source) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [
                $ws, $wa, trim((string)($_POST['name'] ?? '')) ?: null, trim((string)($_POST['email'] ?? '')) ?: null,
                trim((string)($_POST['city'] ?? '')) ?: null, $ctype,
                trim((string)($_POST['tags'] ?? '')) ?: null,
                $opt ? 1 : 0, $opt ? date('Y-m-d H:i:s') : null, $opt ? $optSrc : null, 'manual',
            ]);
            if ($opt) record_consent($ws, (int)db()->lastInsertId(), true, $optSrc);
            flash('Contact added.');
        } catch (PDOException $e) {
            flash('That number is already in your contacts.', 'warn');
        }
        redirect('contacts.php');
    }

    if ($action === 'import' && !empty($_FILES['csv']['tmp_name'])) {
        $remaining = plan_remaining($wsRow, 'contacts');
        if ($remaining !== null && $remaining <= 0) {
            flash(plan_limit_error($wsRow, 'contacts', 1) ?? 'Plan contact limit reached.', 'warn');
            redirect('contacts.php');
        }
        $fh = fopen($_FILES['csv']['tmp_name'], 'r');
        $head = array_map(fn($x) => strtolower(trim((string)$x, " \t\n\r\0\x0B\xEF\xBB\xBF")), fgetcsv($fh) ?: []);
        $ix = fn($names) => array_values(array_intersect_key(array_flip($head), array_flip($names)))[0] ?? null;
        $iPhone = $ix(['phone', 'mobile', 'number', 'whatsapp', 'wa_id']);
        $iName = $ix(['name', 'full name', 'full_name']);
        $iEmail = $ix(['email']);
        $iTags = $ix(['tags', 'tag']);
        $optAll = !empty($_POST['opted_in']);
        $optSrc = trim((string)($_POST['opt_in_source'] ?? '')) ?: 'CSV import';
        if ($iPhone === null) { flash('CSV needs a column called phone (or mobile/number/whatsapp).', 'err'); redirect('contacts.php'); }
        $added = $skipped = $tagged = $capped = 0;
        while (($r = fgetcsv($fh)) !== false) {
            $wa = normalize_phone((string)($r[$iPhone] ?? ''));
            if (strlen($wa) < 10 || strlen($wa) > 15) { $skipped++; continue; }
            $rowTags = $iTags !== null ? trim((string)($r[$iTags] ?? '')) : '';
            $exists = row('SELECT id, tags FROM contacts WHERE workspace_id = ? AND wa_id = ?', [$ws, $wa]);
            if (!$exists) {
                if ($remaining !== null && $added >= $remaining) { $capped++; continue; }
                $ok = q('INSERT IGNORE INTO contacts (workspace_id, wa_id, name, email, tags, opted_in, opted_in_at, opt_in_source, source) VALUES (?,?,?,?,?,?,?,?,?)', [
                    $ws, $wa, $iName !== null ? trim((string)$r[$iName]) ?: null : null, $iEmail !== null ? trim((string)$r[$iEmail]) ?: null : null,
                    $rowTags ?: null, $optAll ? 1 : 0, $optAll ? date('Y-m-d H:i:s') : null, $optAll ? $optSrc : null, 'import',
                ])->rowCount();
                if ($ok) { $added++; continue; }
            } elseif ($rowTags !== '') {
                // Existing contact: merge any new tags from the file instead of skipping silently.
                $have = array_filter(array_map('trim', explode(',', (string)$exists['tags'])), 'strlen');
                $merged = array_values(array_unique(array_merge($have, array_filter(array_map('trim', explode(',', $rowTags)), 'strlen'))));
                if (count($merged) > count($have)) { q('UPDATE contacts SET tags = ? WHERE id = ?', [implode(', ', $merged), $exists['id']]); $tagged++; continue; }
            }
            $skipped++;
        }
        $msg = "Imported $added contacts"
            . ($tagged ? ", added new tags to $tagged existing contacts" : '')
            . ($skipped ? ", skipped $skipped (duplicates or invalid numbers)" : '')
            . ($capped ? ", skipped $capped due to plan contact limit (upgrade on Plan & billing)" : '') . '.';
        flash($msg, $capped ? 'warn' : 'ok');
        redirect('contacts.php');
    }

    if ($action === 'optin' || $action === 'optout') {
        $ids = array_map('intval', (array)($_POST['ids'] ?? []));
        if ($ids) {
            foreach ($ids as $cid) {
                if (val('SELECT id FROM contacts WHERE id = ? AND workspace_id = ?', [$cid, $ws])) {
                    record_consent($ws, $cid, $action === 'optin', $action === 'optin' ? 'marked by agent' : 'opted out by agent');
                }
            }
            flash(count($ids) . ' contacts updated.');
        }
        redirect('contacts.php?' . http_build_query(array_intersect_key($_GET, ['q' => 1, 'tag' => 1])));
    }

    if ($action === 'delete') {
        $ids = array_map('intval', (array)($_POST['ids'] ?? []));
        if ($ids) {
            q('DELETE FROM contacts WHERE workspace_id = ? AND id IN (' . implode(',', $ids) . ')', [$ws]);
            flash(count($ids) . ' contacts deleted.');
        }
        redirect('contacts.php');
    }
}

$s = trim((string)($_GET['q'] ?? ''));
$tag = trim((string)($_GET['tag'] ?? ''));
$where = 'workspace_id = :w';
$p = ['w' => $ws];
if ($s !== '') { $where .= ' AND (name LIKE :q OR wa_id LIKE :q OR email LIKE :q)'; $p['q'] = "%$s%"; }
if ($tag !== '') { $where .= ' AND FIND_IN_SET(:t, REPLACE(tags, ", ", ","))'; $p['t'] = $tag; }
$total = (int)val("SELECT COUNT(*) FROM contacts WHERE $where", $p);
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 50;
$list = rows("SELECT c.*, (SELECT id FROM conversations WHERE contact_id = c.id ORDER BY last_message_at DESC LIMIT 1) AS conv_id
    FROM contacts c WHERE $where ORDER BY c.created_at DESC LIMIT " . (($page - 1) * $per) . ", $per", $p);
$allTags = [];
foreach (rows('SELECT tags FROM contacts WHERE workspace_id = ? AND tags IS NOT NULL', [$ws]) as $r) {
    foreach (explode(',', $r['tags']) as $t) if (trim($t) !== '') $allTags[trim($t)] = true;
}
ksort($allTags);

layout_start('Contacts', 'contacts');
?>
<div class="toolbar">
  <form class="inline" method="get">
    <input type="search" name="q" value="<?= h($s) ?>" placeholder="Search contacts">
    <select name="tag" onchange="this.form.submit()"><option value="">All tags</option>
      <?php foreach (array_keys($allTags) as $t): ?><option <?= $t === $tag ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select>
  </form>
  <div>
    <a class="btn" href="segments.php">Segments</a>
    <button class="btn" onclick="LW.toggle('add-box')">+ Add contact</button>
    <button class="btn" onclick="LW.toggle('import-box')">Import CSV</button>
  </div>
</div>

<div class="card hidden" id="add-box">
  <form method="post" class="grid4">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label>Phone (with country code) <input name="wa_id" required placeholder="91 98765 43210"></label>
    <label>Name <input name="name"></label>
    <label>City <input name="city" placeholder="Hyderabad"></label>
    <label>Type <select name="customer_type"><option value="unknown">Unknown</option><option value="b2c">B2C (Household)</option><option value="b2b">B2B (Business)</option></select></label>
    <label>Email <input name="email" type="email"></label>
    <label>Tags (comma separated) <input name="tags" placeholder="spices, wholesale"></label>
    <label class="check"><input type="checkbox" name="opted_in" value="1"> This person agreed to get WhatsApp messages from us</label>
    <label>How they opted in <input name="opt_in_source" placeholder="Website form, 12 Nov"></label>
    <button class="btn primary">Save contact</button>
  </form>
</div>

<div class="card hidden" id="import-box">
  <form method="post" enctype="multipart/form-data" class="grid4">
    <?= csrf_field() ?><input type="hidden" name="action" value="import">
    <label>CSV file <input type="file" name="csv" accept=".csv" required></label>
    <p class="muted">Columns: <b>phone</b> (required), name, email, tags. 10-digit numbers are treated as Indian (+91). Contacts already in your list keep their details and get any new tags from the file.</p>
    <label class="check"><input type="checkbox" name="opted_in" value="1"> Everyone in this file opted in to WhatsApp messages</label>
    <label>Opt-in source <input name="opt_in_source" placeholder="Lead form, Nov 2026"></label>
    <button class="btn primary">Import</button>
  </form>
</div>

<form method="post" class="card nopad">
  <?= csrf_field() ?>
  <div class="bulk">
    <span class="muted"><?= number_format($total) ?> contacts</span>
    <button name="action" value="optin" class="btn sm">Mark opted in</button>
    <button name="action" value="optout" class="btn sm">Mark opted out</button>
    <button name="action" value="delete" class="btn sm danger" onclick="return confirm('Delete the selected contacts and their chats?')">Delete</button>
  </div>
  <table class="tbl">
    <tr><th><input type="checkbox" onclick="document.querySelectorAll('.cb').forEach(c=>c.checked=this.checked)"></th><th>Name</th><th>Phone</th><th>Tags</th><th>Opt-in</th><th>Source</th><th>Added</th><th></th></tr>
    <?php foreach ($list as $c): ?>
      <tr>
        <td><input type="checkbox" class="cb" name="ids[]" value="<?= $c['id'] ?>"></td>
        <td><?= h($c['name'] ?: '—') ?><?php if ($c['email']): ?><br><small class="muted"><?= h($c['email']) ?></small><?php endif; ?></td>
        <td>+<?= h($c['wa_id']) ?></td>
        <td><?php foreach (array_filter(array_map('trim', explode(',', (string)$c['tags']))) as $t): ?><span class="tag"><?= h($t) ?></span><?php endforeach; ?></td>
        <td><?= $c['opted_in'] ? '<span class="ok-dot">Yes</span>' : '<span class="muted">No</span>' ?><?php if ($c['opt_in_source']): ?><br><small class="muted"><?= h($c['opt_in_source']) ?></small><?php endif; ?></td>
        <td><?= h(str_replace('_', ' ', $c['source'])) ?></td>
        <td><?= date('d M Y', strtotime($c['created_at'])) ?></td>
        <td><?php if ($c['conv_id']): ?><a href="inbox.php?c=<?= $c['conv_id'] ?>" class="btn sm">Chat</a><?php else: ?><button type="button" class="btn sm" onclick="LW.startChat(<?= $c['id'] ?>)">Message</button><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="8" class="muted pad">No contacts yet. People who message your number are added automatically.</td></tr><?php endif; ?>
  </table>
  <?php if ($total > $per): ?>
    <div class="pager">
      <?php for ($i = 1; $i <= ceil($total / $per); $i++): ?><a class="<?= $i === $page ? 'on' : '' ?>" href="?<?= h(http_build_query(['q' => $s, 'tag' => $tag, 'page' => $i])) ?>"><?= $i ?></a><?php endfor; ?>
    </div>
  <?php endif; ?>
</form>
<?php
$accts = wa_accounts($ws);
$templates = $accts ? rows("SELECT id, wa_account_id, name, language, body_text, param_count, header_format, header_media_url FROM templates WHERE workspace_id = ? AND status = 'APPROVED' ORDER BY name", [$ws]) : [];
?>
<dialog id="start-chat" class="dlg">
  <h3>Start a chat with a template</h3>
  <p class="muted">WhatsApp only allows approved templates to start a conversation.</p>
  <?php if (count($accts) > 1): ?>
    <label>Send from WhatsApp number
      <select id="sc-acct">
        <?php foreach ($accts as $a): ?><option value="<?= $a['id'] ?>"><?= h(($a['verified_name'] ?: 'Number') . ' · ' . $a['display_phone']) ?></option><?php endforeach; ?>
      </select>
    </label>
  <?php endif; ?>
  <select id="sc-tpl"><option value="">Choose a template…</option>
    <?php foreach ($templates as $t):
      $hf = in_array((string)$t['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true) ? (string)$t['header_format'] : ''; ?>
      <option value="<?= $t['id'] ?>" data-acct="<?= (int)$t['wa_account_id'] ?>" data-body="<?= h($t['body_text']) ?>" data-params="<?= (int)$t['param_count'] ?>" data-kind="<?= h($hf) ?>" data-url="<?= h((string)($t['header_media_url'] ?? '')) ?>"><?= h($t['name']) ?> (<?= h($t['language']) ?>)<?= $hf ? ' · ' . strtolower($hf) : '' ?></option>
    <?php endforeach; ?>
  </select>
  <div id="sc-params"></div><div class="tpl-preview" id="sc-preview"></div>
  <p class="small err-t hidden" id="sc-attmiss">This template needs a header file. Upload it on the <a href="templates.php">Templates page</a> first.</p>
  <div class="row-end"><button class="btn" onclick="this.closest('dialog').close()">Cancel</button><button class="btn primary" id="sc-send">Send</button></div>
</dialog>
<?php layout_end();

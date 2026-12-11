<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/lp.php';
$u = require_login();
$wsId = require_ws();
$ws = current_ws();
$limit = plan_limit($ws, 'landing_pages');
$count = (int)val('SELECT COUNT(*) FROM landing_pages WHERE workspace_id = ?', [$wsId]);
$atLimit = !is_superadmin() && $limit !== null && $count >= $limit;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'create' || $action === 'duplicate') {
        if ($atLimit) { flash("Your plan includes $limit landing pages. Delete one or upgrade to add more.", 'warn'); redirect('landing_pages.php'); }
        if ($action === 'create') {
            $title = trim((string)($_POST['title'] ?? '')) ?: 'Free consultation';
            $tpl = isset(lp_templates()[$_POST['template'] ?? '']) ? (string)$_POST['template'] : 'split';
            $data = lp_defaults((string)($ws['name'] ?? 'Your business'));
            if ($tpl === 'whatsapp') { $data['cta_text'] = 'Chat on WhatsApp'; $data['wa_text'] = 'Hi, I would like to know more about ' . $title . '.'; }
        } else {
            $src = row('SELECT * FROM landing_pages WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
            if (!$src) redirect('landing_pages.php');
            $title = $src['title'] . ' (copy)';
            $tpl = $src['template'];
            $data = lp_data($src);
        }
        $acct = wa_account($wsId);
        q('INSERT INTO landing_pages (workspace_id, wa_account_id, slug, title, template, data, status, updated_at) VALUES (?,?,?,?,?,?,?,NOW())', [
            $wsId, $acct['id'] ?? null, lp_unique_slug($title), mb_substr($title, 0, 150), $tpl, json_encode($data, JSON_UNESCAPED_UNICODE), 'draft',
        ]);
        redirect('lp_edit.php?id=' . db()->lastInsertId());
    }

    if ($action === 'delete') {
        q('DELETE FROM landing_pages WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $wsId]);
        flash('Landing page deleted. Its leads stay in your contacts.');
        redirect('landing_pages.php');
    }

    if ($action === 'toggle') {
        q("UPDATE landing_pages SET status = IF(status = 'published', 'draft', 'published'), updated_at = NOW() WHERE id = ? AND workspace_id = ?", [(int)$_POST['id'], $wsId]);
        redirect('landing_pages.php');
    }
}

$pages = rows('SELECT * FROM landing_pages WHERE workspace_id = ? ORDER BY updated_at DESC, id DESC', [$wsId]);
$showNew = !empty($_GET['new']) || !$pages;

layout_start('Landing pages', 'landing_pages');
?>
<div class="toolbar">
  <span class="muted">Publish pages for your ads and bio links. Form leads go straight to your inbox and contacts. <?= $limit !== null ? "Your plan: $count of $limit pages." : '' ?></span>
  <?php if (!$showNew): ?><button class="btn primary" onclick="LW.toggle('new-lp')"<?= $atLimit ? ' disabled title="Plan limit reached"' : '' ?>>+ New landing page</button><?php endif; ?>
</div>

<div class="card <?= $showNew ? '' : 'hidden' ?>" id="new-lp">
  <h3>Create a landing page</h3>
  <?php if ($atLimit): ?>
    <div class="alert warn">Your plan includes <?= (int)$limit ?> landing pages. <a href="billing.php">Upgrade</a> to add more.</div>
  <?php else: ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div class="tplpick">
      <?php $first = true; foreach (lp_templates() as $k => $t): ?>
        <label><input type="radio" name="template" value="<?= $k ?>"<?= $first ? ' checked' : '' ?>><b><?= h($t['name']) ?></b><small><?= h($t['desc']) ?></small></label>
      <?php $first = false; endforeach; ?>
    </div>
    <label>Page name (also used for the link) <input name="title" required maxlength="150" placeholder="Free skin consultation"></label>
    <button class="btn primary">Create and edit</button>
  </form>
  <?php endif; ?>
</div>

<?php if ($pages): ?>
<div class="card nopad">
<table class="tbl">
  <tr><th>Page</th><th>Status</th><th>Visits</th><th>Leads</th><th>Conversion</th><th></th></tr>
  <?php foreach ($pages as $p): $conv = $p['views'] ? round($p['submissions'] * 100 / $p['views'], 1) . '%' : '–'; ?>
  <tr>
    <td><b><a href="lp_edit.php?id=<?= $p['id'] ?>"><?= h($p['title']) ?></a></b>
      <div class="small muted"><?= h(lp_templates()[$p['template']]['name'] ?? $p['template']) ?> · <a href="/p/<?= h($p['slug']) ?><?= $p['status'] === 'published' ? '' : '?preview=1' ?>" target="_blank" rel="noopener">/p/<?= h($p['slug']) ?></a></div></td>
    <td><span class="status <?= $p['status'] === 'published' ? 's-done' : 's-draft' ?>"><?= $p['status'] === 'published' ? 'Published' : 'Draft' ?></span></td>
    <td><?= number_format((int)$p['views']) ?></td>
    <td><a href="lp_leads.php?id=<?= $p['id'] ?>"><?= number_format((int)$p['submissions']) ?></a></td>
    <td><?= $conv ?></td>
    <td style="white-space:nowrap">
      <a class="btn sm" href="lp_edit.php?id=<?= $p['id'] ?>">Edit</a>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $p['id'] ?>">
        <button name="action" value="toggle" class="btn sm"><?= $p['status'] === 'published' ? 'Unpublish' : 'Publish' ?></button>
        <button name="action" value="duplicate" class="btn sm"<?= $atLimit ? ' disabled' : '' ?>>Duplicate</button>
        <button name="action" value="delete" class="btn sm danger" onclick="return confirm('Delete this landing page? The link will stop working. Leads already collected stay in Contacts.')">Delete</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
<?php endif; ?>
<?php layout_end();

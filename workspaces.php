<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
require_superadmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'switch') {
        $id = (int)$_POST['ws'];
        if (val('SELECT id FROM workspaces WHERE id = ?', [$id])) $_SESSION['ws'] = $id;
        $backPath = basename((string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH));
        $target = (preg_match('/^[a-z0-9_]+(\.php)?$/i', $backPath) && !in_array($backPath, ['workspaces', 'workspaces.php'], true))
            ? (str_ends_with($backPath, '.php') ? $backPath : $backPath . '.php')
            : 'dashboard.php';
        redirect($target);
    }

    if ($action === 'create') {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') { flash('Client name is required.', 'err'); redirect('workspaces.php'); }
        q('INSERT INTO workspaces (name, plan) VALUES (?, ?)', [$name, (string)($_POST['plan'] ?? 'starter')]);
        $wsId = (int)db()->lastInsertId();
        $email = strtolower(trim((string)$_POST['owner_email']));
        if ($email !== '') {
            $pass = bin2hex(random_bytes(5));
            try {
                q('INSERT INTO users (workspace_id, name, email, password_hash, role) VALUES (?,?,?,?,?)',
                    [$wsId, trim((string)$_POST['owner_name']) ?: $name, $email, password_hash($pass, PASSWORD_DEFAULT), 'owner']);
                flash("Client created. Their login: $email / $pass (share it privately; they can't see it again here).");
            } catch (PDOException $e) {
                flash('Client created, but that email already has a login.', 'warn');
            }
        } else {
            flash('Client workspace created.');
        }
        $_SESSION['ws'] = $wsId;
        redirect('workspaces.php');
    }

    if ($action === 'adduser') {
        $wsId = (int)$_POST['ws'];
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $role = ($_POST['role'] ?? '') === 'owner' ? 'owner' : 'agent';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('Enter a valid email.', 'err'); redirect('workspaces.php'); }
        $pass = bin2hex(random_bytes(5));
        try {
            q('INSERT INTO users (workspace_id, name, email, password_hash, role) VALUES (?,?,?,?,?)',
                [$wsId, trim((string)($_POST['name'] ?? '')) ?: $email, $email, password_hash($pass, PASSWORD_DEFAULT), $role]);
            flash("Login created: $email / $pass");
        } catch (PDOException $e) {
            flash('That email already has a login.', 'err');
        }
        redirect('workspaces.php');
    }

    if ($action === 'resetpass') {
        $uid = (int)$_POST['uid'];
        $pass = bin2hex(random_bytes(5));
        q("UPDATE users SET password_hash = ? WHERE id = ? AND role <> 'superadmin'", [password_hash($pass, PASSWORD_DEFAULT), $uid]);
        flash('New password: ' . $pass);
        redirect('workspaces.php');
    }

    if ($action === 'setplan') {
        $plan = (string)($_POST['plan'] ?? '');
        if (isset(plans()[$plan]) || $plan === 'internal') {
            if ($plan === 'trial') {
                q('UPDATE workspaces SET plan = ?, trial_ends_at = DATE_ADD(GREATEST(COALESCE(trial_ends_at, NOW()), NOW()), INTERVAL ? DAY) WHERE id = ?', [$plan, TRIAL_DAYS, (int)$_POST['ws']]);
                flash('Trial extended by ' . TRIAL_DAYS . ' days.');
            } else {
                q('UPDATE workspaces SET plan = ? WHERE id = ?', [$plan, (int)$_POST['ws']]);
                flash('Plan updated.');
            }
        }
        redirect('workspaces.php');
    }

    if ($action === 'status') {
        q('UPDATE workspaces SET status = IF(status = "active", "paused", "active") WHERE id = ?', [(int)$_POST['ws']]);
        redirect('workspaces.php');
    }
}

$list = rows('SELECT w.*,
    (SELECT COUNT(*) FROM wa_accounts a WHERE a.workspace_id = w.id) AS numbers,
    (SELECT COUNT(*) FROM conversations c WHERE c.workspace_id = w.id AND c.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS chats30,
    (SELECT COUNT(*) FROM contacts ct WHERE ct.workspace_id = w.id) AS contacts
    FROM workspaces w ORDER BY w.created_at DESC');
$users = rows("SELECT id, workspace_id, name, email, role, last_login_at FROM users WHERE role <> 'superadmin' ORDER BY name");
$byWs = [];
foreach ($users as $x) $byWs[$x['workspace_id']][] = $x;

layout_start('Clients', 'workspaces');
?>
<div class="toolbar"><span class="muted">Each client gets their own workspace, WhatsApp number, contacts and logins.</span>
  <button class="btn primary" onclick="LW.toggle('new-ws')">+ New client</button></div>

<div class="card hidden" id="new-ws">
  <form method="post" class="grid4">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <label>Client / business name <input name="name" required placeholder="Fortune Home Health Care"></label>
    <label>Plan <select name="plan"><?php foreach (plans() as $k => $p): if ($k === 'trial') continue; ?><option value="<?= $k ?>"><?= h($p['name']) ?></option><?php endforeach; ?><option value="internal">Internal</option></select></label>
    <label>Owner name <input name="owner_name"></label>
    <label>Owner email (creates their login) <input name="owner_email" type="email"></label>
    <button class="btn primary">Create client</button>
  </form>
</div>

<div class="card nopad">
<table class="tbl">
  <tr><th>Client</th><th>Plan</th><th>Numbers</th><th>Chats (30d)</th><th>Contacts</th><th>Logins</th><th></th></tr>
  <?php foreach ($list as $w): ?>
  <tr class="<?= (int)($_SESSION['ws'] ?? 0) === (int)$w['id'] ? 'sel' : '' ?>">
    <td><b><?= h($w['name']) ?></b><?php if ($w['status'] === 'paused'): ?> <span class="status s-paused">paused</span><?php endif; ?></td>
    <td>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="setplan"><input type="hidden" name="ws" value="<?= $w['id'] ?>">
        <select name="plan" onchange="this.form.submit()" style="width:auto">
          <?php foreach (array_merge(array_keys(plans()), ['internal']) as $k): ?><option value="<?= $k ?>" <?= $w['plan'] === $k ? 'selected' : '' ?>><?= h(plans()[$k]['name'] ?? ucfirst($k)) ?><?= $k === 'trial' && $w['plan'] === 'trial' ? '' : '' ?></option><?php endforeach; ?>
        </select>
      </form>
      <?php if ($w['plan'] === 'trial' && !empty($w['trial_ends_at'])): $d = trial_days_left($w); ?>
        <div class="small <?= $d === 0 ? 'err-t' : 'muted' ?>"><?= $d > 0 ? "$d days left" : 'Trial ended' ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="setplan"><input type="hidden" name="ws" value="<?= $w['id'] ?>"><button name="plan" value="trial" class="linkbtn">+<?= TRIAL_DAYS ?> days</button></form></div>
      <?php endif; ?>
      <?php if (!empty($w['phone'])): ?><div class="small muted">+<?= h($w['phone']) ?></div><?php endif; ?>
    </td>
    <td><?= (int)$w['numbers'] ?></td>
    <td><?= (int)$w['chats30'] ?></td>
    <td><?= (int)$w['contacts'] ?></td>
    <td class="small">
      <?php foreach ($byWs[$w['id']] ?? [] as $x): ?>
        <div><?= h($x['email']) ?> <span class="muted">(<?= h($x['role']) ?>)</span>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="uid" value="<?= $x['id'] ?>"><button name="action" value="resetpass" class="linkbtn" onclick="return confirm('Reset this password?')">reset</button></form></div>
      <?php endforeach; ?>
      <details><summary class="muted">+ add login</summary>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="adduser"><input type="hidden" name="ws" value="<?= $w['id'] ?>">
          <input name="name" placeholder="Name"><input name="email" type="email" placeholder="Email" required>
          <select name="role"><option value="agent">Agent</option><option value="owner">Owner</option></select><button class="btn sm">Add</button></form>
      </details>
    </td>
    <td>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="ws" value="<?= $w['id'] ?>">
        <button name="action" value="switch" class="btn sm">Open</button>
        <button name="action" value="status" class="btn sm"><?= $w['status'] === 'active' ? 'Pause' : 'Resume' ?></button></form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
<?php layout_end();

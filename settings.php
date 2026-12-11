<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
$u = require_login();
$ws = require_ws();
$wsRow = current_ws();
$canManage = in_array($u['role'], ['superadmin', 'owner'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$canManage) { flash('Only the account owner can change settings.', 'err'); redirect('settings.php'); }
    $action = $_POST['action'] ?? '';

    if ($action === 'receipt_template') {
        $acct = wa_account($ws, (int)$_POST['id']);
        $tid = (int)($_POST['template_id'] ?? 0);
        if ($acct && (!$tid || val("SELECT id FROM templates WHERE id=? AND wa_account_id=? AND category='UTILITY' AND status='APPROVED' AND param_count=2 AND COALESCE(header_format,'') IN ('','NONE')", [$tid,$acct['id']]))) {
            q('UPDATE wa_accounts SET receipt_template_id=? WHERE id=?', [$tid ?: null,$acct['id']]);
            flash('Payment receipt template saved.');
        }
        redirect('settings.php');
    }

    if ($action === 'connect') {
        if ($limErr = plan_limit_error($wsRow, 'numbers', 1)) { flash($limErr, 'warn'); redirect('settings.php'); }
        $waba = preg_replace('/\D/', '', (string)$_POST['waba_id']);
        $phone = preg_replace('/\D/', '', (string)$_POST['phone_number_id']);
        $token = trim((string)$_POST['token']);
        if (!$waba || !$phone || !$token) { flash('All three fields are required.', 'err'); redirect('settings.php'); }
        $g = new Graph($token);
        $info = $g->phoneInfo($phone);
        if (!$info['ok']) { flash('Meta did not accept these details: ' . $info['error'], 'err'); redirect('settings.php'); }
        $sub = $g->subscribeApp($waba);
        try {
            $lim = isset($info['data']['messaging_limit_tier']) ? Graph::tierToLimit((string)$info['data']['messaging_limit_tier']) : 250;
            q('INSERT INTO wa_accounts (workspace_id, waba_id, phone_number_id, display_phone, verified_name, quality_rating, messaging_limit, access_token_enc, connected_via) VALUES (?,?,?,?,?,?,?,?,?)', [
                $ws, $waba, $phone, $info['data']['display_phone_number'] ?? null, $info['data']['verified_name'] ?? null,
                $info['data']['quality_rating'] ?? null, $lim, enc($token), 'manual',
            ]);
        } catch (PDOException $e) {
            flash('This phone number is already connected to a LeadWave workspace.', 'err');
            redirect('settings.php');
        }
        flash('Connected ' . ($info['data']['display_phone_number'] ?? $phone) . '.' . ($sub['ok'] ? '' : ' Note: webhook subscription failed (' . $sub['error'] . '); incoming messages may not arrive.'), $sub['ok'] ? 'ok' : 'warn');
        redirect('settings.php');
    }

    if ($action === 'refresh' || $action === 'resubscribe') {
        $acct = wa_account($ws, (int)$_POST['id']);
        if ($acct) {
            $g = graph_for($acct);
            if ($action === 'refresh') {
                $info = $g->phoneInfo($acct['phone_number_id']);
                if ($info['ok']) {
                    $lim = isset($info['data']['messaging_limit_tier']) ? Graph::tierToLimit((string)$info['data']['messaging_limit_tier']) : (int)($acct['messaging_limit'] ?? 250);
                    q('UPDATE wa_accounts SET display_phone = ?, verified_name = ?, quality_rating = ?, messaging_limit = ? WHERE id = ?', [
                        $info['data']['display_phone_number'] ?? null, $info['data']['verified_name'] ?? null, $info['data']['quality_rating'] ?? null, $lim, $acct['id'],
                    ]);
                    flash('Number details and live messaging limit refreshed.');
                } else flash('Could not reach Meta: ' . $info['error'], 'err');
            } else {
                $sub = $g->subscribeApp($acct['waba_id']);
                $sub['ok'] ? flash('Webhook subscription is active.') : flash('Subscription failed: ' . $sub['error'], 'err');
            }
        }
        redirect('settings.php');
    }

    if ($action === 'token') {
        $acct = wa_account($ws, (int)$_POST['id']);
        $token = trim((string)$_POST['token']);
        if ($acct && $token) {
            $info = (new Graph($token))->phoneInfo($acct['phone_number_id']);
            if ($info['ok']) { q('UPDATE wa_accounts SET access_token_enc = ? WHERE id = ?', [enc($token), $acct['id']]); flash('Access token updated.'); }
            else flash('That token did not work: ' . $info['error'], 'err');
        }
        redirect('settings.php');
    }

    if ($action === 'disconnect') {
        q('DELETE FROM wa_accounts WHERE id = ? AND workspace_id = ?', [(int)$_POST['id'], $ws]);
        flash('Number disconnected from LeadWave. Its chats were removed from this workspace.');
        redirect('settings.php');
    }

    if ($action === 'team_add') {
        if ($limErr = plan_limit_error($wsRow, 'seats', 1)) { flash($limErr, 'warn'); redirect('settings.php'); }
        $email = mb_substr(strtolower(trim((string)($_POST['email'] ?? ''))), 0, 190);
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
        $role = ($_POST['role'] ?? '') === 'owner' ? 'owner' : 'agent';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('Enter a valid email address.', 'err'); redirect('settings.php'); }
        $pass = bin2hex(random_bytes(5));
        try {
            q('INSERT INTO users (workspace_id, name, email, password_hash, role) VALUES (?,?,?,?,?)',
                [$ws, $name ?: $email, $email, password_hash($pass, PASSWORD_DEFAULT), $role]);
            flash("Team login created: $email / $pass (copy and share this password privately).");
        } catch (PDOException $e) {
            flash('That email already has a LeadWave login.', 'err');
        }
        redirect('settings.php');
    }

    if ($action === 'team_remove') {
        $targetId = (int)($_POST['uid'] ?? 0);
        if ($targetId === (int)$u['id']) { flash('You cannot remove your own login.', 'err'); redirect('settings.php'); }
        q("DELETE FROM users WHERE id = ? AND workspace_id = ? AND role <> 'superadmin'", [$targetId, $ws]);
        flash('Team login removed.');
        redirect('settings.php');
    }
}

$accts = wa_accounts($ws);
layout_start('WhatsApp number', 'settings');
$webhookUrl = rtrim((string)cfg('base_url'), '/') . '/webhook.php';
?>
<?php foreach ($accts as $a): ?>
  <div class="card numcard">
    <div>
      <h3><?= h($a['verified_name'] ?: 'WhatsApp number') ?></h3>
      <p class="big"><?= h($a['display_phone'] ?: $a['phone_number_id']) ?></p>
      <p class="muted small">WABA <?= h($a['waba_id']) ?> · Phone ID <?= h($a['phone_number_id']) ?> · Limit: <b><?= (int)($a['messaging_limit'] ?? 250) > 0 ? number_format((int)($a['messaging_limit'] ?? 250)) . '/24h' : 'Unlimited' ?></b> · connected via <?= h(str_replace('_', ' ', $a['connected_via'])) ?></p>
    </div>
    <div class="quality q-<?= h(strtolower((string)$a['quality_rating'])) ?>">Quality<br><b><?= h($a['quality_rating'] ?: 'n/a') ?></b></div>
    <?php if ($canManage): ?>
    <div class="numactions">
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $a['id'] ?>">
        <button name="action" value="refresh" class="btn sm">Refresh</button>
        <button name="action" value="resubscribe" class="btn sm">Re-subscribe webhook</button>
        <button name="action" value="disconnect" class="btn sm danger" onclick="return confirm('Disconnect this number? Its chats in LeadWave will be deleted.')">Disconnect</button>
      </form>
      <details><summary class="muted small">Replace access token</summary>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $a['id'] ?>"><input type="hidden" name="action" value="token">
          <input name="token" type="password" placeholder="New permanent token" required><button class="btn sm">Save</button></form>
      </details>
    </div>
    <?php endif; ?>
  </div>
<?php if ($canManage): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="receipt_template"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
<label>Payment receipt template (order number, then amount in INR)
<select name="template_id"><option value="0">No approved template selected</option>
<?php foreach (rows("SELECT id,name FROM templates WHERE wa_account_id=? AND category='UTILITY' AND status='APPROVED' AND param_count=2 AND COALESCE(header_format,'') IN ('','NONE') ORDER BY name",[$a['id']]) as $tpl): ?>
<option value="<?= (int)$tpl['id'] ?>" <?= ($a['receipt_template_id'] ?? null)==$tpl['id']?'selected':'' ?>><?= h($tpl['name']) ?></option><?php endforeach; ?></select></label><button class="btn">Save receipt template</button></form>
<?php endif; ?>
<?php endforeach; ?>

<?php if ($canManage): ?>
<div class="grid2">
  <?php if (cfg('embedded_signup_config_id')): ?>
  <div class="card">
    <h3>Connect with Facebook (recommended)</h3>
    <p class="muted">The business owner logs in with Facebook, picks or creates their WhatsApp Business account and verifies their number. Takes about 3 minutes.</p>
    <button class="btn primary" id="es-btn">Connect WhatsApp</button>
    <p id="es-status" class="muted small"></p>
  </div>
  <?php endif; ?>
  <div class="card">
    <h3><?= $accts ? 'Add another number' : 'Connect a number manually' ?></h3>
    <p class="muted small">From Meta Business Suite › WhatsApp Manager, or the app's WhatsApp › API Setup page. Use a <b>permanent System User token</b> with whatsapp_business_messaging and whatsapp_business_management, not the 24-hour test token.</p>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="connect">
      <label>WhatsApp Business Account ID <input name="waba_id" required inputmode="numeric"></label>
      <label>Phone number ID <input name="phone_number_id" required inputmode="numeric"></label>
      <label>Access token <input name="token" type="password" required></label>
      <button class="btn primary">Test &amp; connect</button>
    </form>
  </div>
  <?php if (is_superadmin()): ?>
  <div class="card">
    <h3>Webhook (set once in the Meta app)</h3>
    <p class="muted small">Meta › LeadWave app › WhatsApp › Configuration</p>
    <label>Callback URL <input readonly value="<?= h($webhookUrl) ?>" onclick="this.select()"></label>
    <label>Verify token <input readonly value="<?= h((string)cfg('webhook_verify_token')) ?>" onclick="this.select()"></label>
    <p class="muted small">Then subscribe the <b>messages</b> field.</p>
  </div>
  <?php endif; ?>
</div>

<?php
$team = rows("SELECT id, name, email, role, last_login_at FROM users WHERE workspace_id = ? AND role <> 'superadmin' ORDER BY role = 'owner' DESC, name", [$ws]);
$seatLim = plan_limit($wsRow, 'seats');
$atSeatLim = !is_superadmin() && $seatLim !== null && count($team) >= $seatLim;
?>
<div class="card" style="margin-top:16px">
  <div class="toolbar" style="margin-bottom:10px">
    <div>
      <h3 style="margin:0">Team logins</h3>
      <span class="muted small" style="align-self:center;margin-left:8px"><?= count($team) ?> of <?= fmt_limit($seatLim) ?> seats used</span>
    </div>
    <?php if (!$atSeatLim): ?><button type="button" class="btn sm" onclick="LW.toggle('add-seat')">+ Add team member</button><?php endif; ?>
  </div>
  <?php if ($atSeatLim): ?>
    <p class="muted small">Your plan includes <?= (int)$seatLim ?> team logins. <a href="billing.php">Upgrade</a> to add more agents.</p>
  <?php else: ?>
    <form method="post" class="grid4 hidden" id="add-seat" style="margin-bottom:14px">
      <?= csrf_field() ?><input type="hidden" name="action" value="team_add">
      <label>Name <input name="name" required placeholder="Priya Sharma"></label>
      <label>Email <input name="email" type="email" required placeholder="priya@company.com"></label>
      <label>Role <select name="role"><option value="agent">Agent (inbox, leads, contacts)</option><option value="owner">Owner (full workspace access)</option></select></label>
      <button class="btn primary">Create login</button>
    </form>
  <?php endif; ?>
  <table class="tbl">
    <tr><th>Name</th><th>Email</th><th>Role</th><th>Last login</th><th></th></tr>
    <?php foreach ($team as $tm): ?>
      <tr>
        <td><b><?= h($tm['name']) ?></b></td>
        <td><?= h($tm['email']) ?></td>
        <td><span class="tag"><?= h(ucfirst($tm['role'])) ?></span></td>
        <td class="muted small"><?= $tm['last_login_at'] ? date('d M Y, h:i a', strtotime($tm['last_login_at'])) : 'Never' ?></td>
        <td style="text-align:right">
          <?php if ((int)$tm['id'] !== (int)$u['id']): ?>
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="uid" value="<?= $tm['id'] ?>">
              <button name="action" value="team_remove" class="btn sm danger" onclick="return confirm('Remove this team login?')">Remove</button></form>
          <?php else: ?><span class="muted small">You</span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$team): ?><tr><td colspan="5" class="muted pad">No team logins in this workspace yet.</td></tr><?php endif; ?>
  </table>
</div>
<?php endif; ?>

<?php
$script = '';
if (cfg('embedded_signup_config_id') && $canManage) {
    $script = '<script async defer crossorigin="anonymous" src="https://connect.facebook.net/en_US/sdk.js"></script>
<script>LW.embeddedSignup(' . json_encode(['appId' => (string)cfg('meta_app_id'), 'configId' => (string)cfg('embedded_signup_config_id'), 'version' => (string)cfg('graph_version')]) . ');</script>';
}
layout_end($script);

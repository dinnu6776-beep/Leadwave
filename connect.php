<?php
declare(strict_types=1);
/* Self-serve onboarding: a new trial owner connects their own WhatsApp number via Embedded Signup. */
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
$u = require_login();
$ws = require_ws();
$canManage = in_array($u['role'], ['superadmin', 'owner'], true);
$acct = wa_account($ws);
$wsRow = current_ws();
$help = wa_link('Hi, I started a LeadWave trial for ' . ($wsRow['name'] ?? 'my business') . ' and need help connecting my WhatsApp number.');

layout_start('Connect WhatsApp', 'settings');
?>
<div class="card onboard" style="max-width:760px">
  <h3>Connect your WhatsApp number</h3>
  <?php if ($acct): ?>
    <p>Your number <b><?= h((string)($acct['display_phone'] ?? $acct['phone_number_id'])) ?></b> is connected. You're ready to send and receive messages.</p>
    <p><a class="btn primary" href="dashboard.php">Go to dashboard</a> <a class="btn" href="templates.php">Create a message template</a></p>
  <?php elseif (!$canManage): ?>
    <p class="muted">Only the account owner can connect the WhatsApp number. Ask them to log in and open this page.</p>
  <?php elseif (!cfg('embedded_signup_config_id')): ?>
    <p class="muted">Self-serve connection isn't switched on yet. <a href="<?= h($help) ?>" target="_blank" rel="noopener">Message us on WhatsApp</a> and we'll connect it for you.</p>
  <?php else: ?>
    <p class="muted">Takes about 3 minutes. You'll log in with Facebook in a pop-up and Meta will walk you through it.</p>
    <h4 style="margin:18px 0 6px">Before you start, have these ready</h4>
    <ol class="ob-steps">
      <li><div><b>Your Facebook login</b><span class="muted small">The account that manages your business on Facebook. If you don't have a Meta business portfolio yet, you can create one inside the pop-up.</span></div></li>
      <li><div><b>A phone number for WhatsApp</b><span class="muted small">A mobile or landline number that can receive an SMS or call for the code. If it's on the WhatsApp or WhatsApp Business app now, delete that account first (WhatsApp › Settings › Account › Delete account).</span></div></li>
      <li><div><b>Your business name and website</b><span class="muted small">The display name customers will see on WhatsApp. It should match your business name.</span></div></li>
    </ol>
    <p style="margin:20px 0 6px"><button class="btn primary" id="es-btn">Connect WhatsApp with Facebook</button></p>
    <p id="es-status" class="muted small"></p>
    <p class="muted small" style="margin-top:18px">Stuck? <a href="<?= h($help) ?>" target="_blank" rel="noopener">Message us on WhatsApp</a> and we'll do it with you. You can also <a href="dashboard.php">skip for now</a> and connect later from Settings.</p>
  <?php endif; ?>
</div>
<?php
$script = '';
if (!$acct && $canManage && cfg('embedded_signup_config_id')) {
    $script = '<script async defer crossorigin="anonymous" src="https://connect.facebook.net/en_US/sdk.js"></script>
<script>LW.embeddedSignup(' . json_encode(['appId' => (string)cfg('meta_app_id'), 'configId' => (string)cfg('embedded_signup_config_id'), 'version' => (string)cfg('graph_version'), 'next' => 'connect.php']) . ');</script>';
}
layout_end($script);

<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require_login();
$ws = require_ws();
$accts = wa_accounts($ws);
$templates = $accts ? rows("SELECT id, wa_account_id, name, language, body_text, param_count, header_format, header_media_url FROM templates WHERE workspace_id = ? AND status = 'APPROVED' ORDER BY name", [$ws]) : [];
$agents = rows("SELECT id, name, role FROM users WHERE workspace_id = ? AND role <> 'superadmin' ORDER BY name", [$ws]);
$workflows = rows("SELECT id, name FROM workflows WHERE workspace_id = ? AND status IN ('live','test') ORDER BY name", [$ws]);

layout_start('Inbox', 'inbox');
if (!$accts) { no_number_notice(); layout_end(); exit; }
?>
<div class="inbox" id="inbox" data-open="<?= (int)($_GET['c'] ?? 0) ?>">
  <div class="ilist">
    <div class="ifilters">
      <?php if (count($accts) > 1): ?>
        <select id="iacct">
          <option value="0">All WhatsApp numbers</option>
          <?php foreach ($accts as $a): ?><option value="<?= $a['id'] ?>"><?= h(($a['verified_name'] ?: 'Number') . ' · ' . $a['display_phone']) ?></option><?php endforeach; ?>
        </select>
      <?php endif; ?>
      <input type="search" id="isearch" placeholder="Search name or number">
      <div class="seg" id="ifilter">
        <button data-f="all" class="on">All</button><button data-f="unread">Unread</button><button data-f="ads">From ads</button>
      </div>
    </div>
    <div id="convs" class="convs"><p class="muted pad">Loading…</p></div>
  </div>

  <div class="ithread" id="thread">
    <div class="empty slim"><h3>Pick a chat</h3><p>New WhatsApp messages appear here automatically.</p></div>
  </div>

  <button type="button" class="btn lw-contact-toggle" aria-controls="detail" aria-expanded="false" id="lw-contact-toggle">Contact details</button>
  <div class="idetail" id="detail" role="region" aria-label="Contact details"></div>
</div>

<template id="tpl-picker">
  <div class="tpl-pick">
    <select id="tpl-sel">
      <option value="">Choose an approved template…</option>
      <?php foreach ($templates as $t):
        $hf = in_array((string)$t['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true) ? (string)$t['header_format'] : ''; ?>
        <option value="<?= $t['id'] ?>" data-acct="<?= (int)$t['wa_account_id'] ?>" data-body="<?= h($t['body_text']) ?>" data-params="<?= (int)$t['param_count'] ?>" data-kind="<?= h($hf) ?>" data-url="<?= h((string)($t['header_media_url'] ?? '')) ?>"><?= h($t['name']) ?> (<?= h($t['language']) ?>)<?= $hf ? ' · ' . strtolower($hf) : '' ?></option>
      <?php endforeach; ?>
    </select>
    <div id="tpl-params"></div>
    <div class="tpl-preview" id="tpl-preview"></div>
    <p class="small err-t hidden" id="tpl-attmiss" style="margin:0">This template needs a header file. Upload it on the <a href="templates.php">Templates page</a> first.</p>
    <button class="btn primary" id="tpl-send" disabled>Send template</button>
    <?php if (!$templates): ?><p class="muted">No approved templates yet. <a href="templates.php">Create one</a>.</p><?php endif; ?>
  </div>
</template>
<?php
$detailScript = <<<'HTML'
<script>
  const detailToggle = document.getElementById('lw-contact-toggle');
  if (detailToggle) detailToggle.addEventListener('click', () => {
    const expanded = document.getElementById('inbox').classList.toggle('lw-details-open');
    detailToggle.setAttribute('aria-expanded', String(expanded));
    detailToggle.textContent = expanded ? 'Hide contact details' : 'Contact details';
  });
</script>
HTML;
layout_end('<script>LW.inbox(' . json_encode(LEAD_STAGES) . ', ' . json_encode($agents) . ', ' . json_encode($workflows) . ', ' . json_encode(JUNK_REASONS) . ');</script>' . $detailScript);

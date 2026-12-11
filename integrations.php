<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
$u = require_login();
$wsId = require_ws();
$ws = current_ws();
$canManage = in_array($u['role'], ['superadmin', 'owner'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$canManage) { flash('Only the workspace owner can update integrations and rules.', 'err'); redirect('integrations.php'); }
    $section = $_POST['section'] ?? '';

    if ($section === 'hours') {
        $tz = in_array($_POST['timezone'] ?? '', timezone_identifiers_list(), true) ? (string)$_POST['timezone'] : 'Asia/Kolkata';
        $bh = [];
        foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as $d) {
            $bh[$d] = [
                'open' => !empty($_POST["bh_{$d}_open"]) ? 1 : 0,
                'start' => preg_match('/^\d{2}:\d{2}$/', (string)($_POST["bh_{$d}_start"] ?? '')) ? $_POST["bh_{$d}_start"] : '09:30',
                'end' => preg_match('/^\d{2}:\d{2}$/', (string)($_POST["bh_{$d}_end"] ?? '')) ? $_POST["bh_{$d}_end"] : '19:30',
            ];
        }
        $sumHour = ($_POST['owner_summary_hour'] ?? '') === '' ? null : max(0, min(23, (int)$_POST['owner_summary_hour']));
        q('UPDATE workspaces SET timezone = ?, business_hours_json = ?, holidays_json = ?, away_message = ?,
             assignment_mode = ?, freq_cap_days = ?, daily_auto_cap = ?, free_shipping_threshold = ?, shipping_fee = ?,
             rep_alert_phone = ?, owner_summary_phone = ?, owner_summary_hour = ? WHERE id = ?', [
            $tz,
            json_encode($bh),
            mb_substr(trim((string)($_POST['holidays'] ?? '')), 0, 2000) ?: null,
            mb_substr(trim((string)($_POST['away_message'] ?? '')), 0, 1000) ?: null,
            ($_POST['assignment_mode'] ?? '') === 'round_robin' ? 'round_robin' : 'manual',
            max(0, min(90, (int)($_POST['freq_cap_days'] ?? 7))),
            max(1, min(100, (int)($_POST['daily_auto_cap'] ?? 10))),
            max(0, (float)($_POST['free_shipping_threshold'] ?? 999)),
            max(0, (float)($_POST['shipping_fee'] ?? 60)),
            ($_POST['rep_alert_phone'] ?? '') !== '' ? normalize_phone((string)$_POST['rep_alert_phone']) : null,
            ($_POST['owner_summary_phone'] ?? '') !== '' ? normalize_phone((string)$_POST['owner_summary_phone']) : null,
            $sumHour,
            $wsId,
        ]);
        flash('Business hours, safety caps and commerce settings saved.');
        redirect('integrations.php');
    }

    if ($section === 'razorpay') {
        $cur = row('SELECT * FROM workspace_integrations WHERE workspace_id = ?', [$wsId]);
        $keyId = mb_substr(trim((string)($_POST['razorpay_key_id'] ?? '')), 0, 80) ?: null;
        $keySec = trim((string)($_POST['razorpay_key_secret'] ?? ''));
        $whSec = trim((string)($_POST['razorpay_webhook_secret'] ?? ''));
        $cod = !empty($_POST['cod_enabled']) ? 1 : 0;
        $secEnc = $keySec !== '' ? enc($keySec) : ($cur['razorpay_key_secret_enc'] ?? null);
        $whEnc = $whSec !== '' ? enc($whSec) : ($cur['razorpay_webhook_secret_enc'] ?? null);
        q('INSERT INTO workspace_integrations (workspace_id, razorpay_key_id, razorpay_key_secret_enc, razorpay_webhook_secret_enc, cod_enabled, updated_at)
           VALUES (?,?,?,?,?,NOW())
           ON DUPLICATE KEY UPDATE razorpay_key_id = VALUES(razorpay_key_id), razorpay_key_secret_enc = VALUES(razorpay_key_secret_enc),
             razorpay_webhook_secret_enc = VALUES(razorpay_webhook_secret_enc), cod_enabled = VALUES(cod_enabled), updated_at = NOW()',
            [$wsId, $keyId, $secEnc, $whEnc, $cod]);
        flash('Razorpay & payment preferences saved.');
        redirect('integrations.php');
    }

    if ($section === 'sheets') {
        $url = mb_substr(trim((string)($_POST['sheets_webhook_url'] ?? '')), 0, 500) ?: null;
        if ($url && sheets_webhook_provider($url) === null) { flash('Use a supported Google Apps Script, Make, or Zapier HTTPS webhook.', 'err'); redirect('integrations.php'); }
        $leadsMap = trim((string)($_POST['sheets_leads_map_json'] ?? '')) ?: null;
        $ordersMap = trim((string)($_POST['sheets_orders_map_json'] ?? '')) ?: null;
        if (sheets_column_map((string)$leadsMap) === null || sheets_column_map((string)$ordersMap) === null) {
            flash('Each column map must be a JSON object mapping column names to field names.', 'err');
            redirect('integrations.php');
        }
        q('INSERT INTO workspace_integrations (workspace_id, sheets_webhook_url, sheets_leads_map_json, sheets_orders_map_json, updated_at)
           VALUES (?,?,?,?,NOW())
           ON DUPLICATE KEY UPDATE sheets_webhook_url = VALUES(sheets_webhook_url), sheets_leads_map_json = VALUES(sheets_leads_map_json),
             sheets_orders_map_json = VALUES(sheets_orders_map_json), updated_at = NOW()',
            [$wsId, $url, $leadsMap, $ordersMap]);
        if (($_POST['do'] ?? '') === 'test' && $url) {
            $res = sheets_sync_row($wsId, 'leads', [
                'date' => date('Y-m-d H:i:s'), 'name' => 'Test Lead', 'phone' => '+919876543210',
                'customer_type' => 'B2B', 'city' => 'Hyderabad', 'campaign' => 'Test Campaign', 'notes' => 'LeadWave connection check',
            ], $url);
            $res['ok'] ? flash('Saved and sent a test row to Google Sheets!') : flash('Saved, but test sync failed: ' . $res['error'], 'warn');
        } else {
            flash('Google Sheets sync settings saved.');
        }
        redirect('integrations.php');
    }

    if ($section === 'meta_ads') {
        $cur = row('SELECT * FROM workspace_integrations WHERE workspace_id = ?', [$wsId]);
        $tok = trim((string)($_POST['meta_ads_token'] ?? ''));
        $tokEnc = $tok !== '' ? enc($tok) : ($cur['meta_ads_token_enc'] ?? null);
        $dsId = preg_replace('/\D+/', '', (string)($_POST['meta_dataset_id'] ?? '')) ?: null;
        $capi = !empty($_POST['meta_capi_enabled']) ? 1 : 0;
        q('INSERT INTO workspace_integrations (workspace_id, meta_ads_token_enc, meta_dataset_id, meta_capi_enabled, updated_at)
           VALUES (?,?,?,?,NOW())
           ON DUPLICATE KEY UPDATE meta_ads_token_enc = VALUES(meta_ads_token_enc), meta_dataset_id = VALUES(meta_dataset_id),
             meta_capi_enabled = VALUES(meta_capi_enabled), updated_at = NOW()',
            [$wsId, $tokEnc, $dsId, $capi]);
        flash('Meta Ads attribution & Conversions API settings saved.');
        redirect('integrations.php');
    }

    if ($section === 'marketio') {
        $cur = row('SELECT * FROM workspace_integrations WHERE workspace_id = ?', [$wsId]) ?: [];
        $url = trim((string)($_POST['marketio_url'] ?? ''));
        $key = trim((string)($_POST['marketio_key'] ?? ''));
        $client = trim((string)($_POST['marketio_client_id'] ?? ''));
        $enabled = !empty($_POST['marketio_enabled']) ? 1 : 0;
        if ($url !== '' && !marketio_endpoint($url)) { flash('Enter the Marketio address starting with https://, for example https://marketio.quickinsightsolutions.com', 'err'); redirect('integrations.php'); }
        if ($key !== '' && !marketio_key_ok($key)) { flash('That key does not look like a Marketio key. Copy the whole key that starts with mk_live_ from Marketio.', 'err'); redirect('integrations.php'); }
        if ($client !== '' && !marketio_client_id_ok($client)) { flash('The Marketio client ID can use letters, digits and _ . : - only.', 'err'); redirect('integrations.php'); }
        $keyEnc = $key !== '' ? enc($key) : ($cur['marketio_key_enc'] ?? null);
        if ($enabled && ($url === '' || !$keyEnc)) { flash('Add the Marketio address and key before turning on sending.', 'err'); redirect('integrations.php'); }
        // The first time sending is turned on, start from now, or from 30 days back if the owner asked for it.
        $since = $cur['marketio_since'] ?? null;
        if ($enabled && !$since) {
            $since = date('Y-m-d H:i:s', !empty($_POST['marketio_backfill']) ? strtotime('-' . OUTCOME_BACKFILL_DAYS . ' days') : time());
        }
        q('INSERT INTO workspace_integrations (workspace_id, marketio_url, marketio_key_enc, marketio_client_id, marketio_enabled, marketio_since, marketio_retry_at, marketio_fail_count, updated_at)
           VALUES (?,?,?,?,?,?,NULL,0,NOW())
           ON DUPLICATE KEY UPDATE marketio_url = VALUES(marketio_url), marketio_key_enc = VALUES(marketio_key_enc), marketio_client_id = VALUES(marketio_client_id),
             marketio_enabled = VALUES(marketio_enabled), marketio_since = VALUES(marketio_since), marketio_retry_at = NULL, marketio_fail_count = 0, updated_at = NOW()',
            [$wsId, $url ?: null, $keyEnc, $client ?: null, $enabled, $since]);
        flash($enabled ? 'Marketio settings saved. Ad leads go to Marketio within a minute of each stage change.' : 'Marketio settings saved. Sending is off.');
        redirect('integrations.php');
    }

    if ($section === 'rate_card' && is_superadmin()) {
        q("INSERT INTO rate_cards (country, currency, marketing_rate, utility_rate, authentication_rate, service_rate, free_service_monthly, updated_at)
           VALUES ('IN', 'INR', ?, ?, ?, ?, ?, NOW())
           ON DUPLICATE KEY UPDATE marketing_rate = VALUES(marketing_rate), utility_rate = VALUES(utility_rate),
             authentication_rate = VALUES(authentication_rate), service_rate = VALUES(service_rate),
             free_service_monthly = VALUES(free_service_monthly), updated_at = NOW()", [
            max(0, (float)$_POST['marketing_rate']),
            max(0, (float)$_POST['utility_rate']),
            max(0, (float)$_POST['authentication_rate']),
            max(0, (float)$_POST['service_rate']),
            max(0, (int)$_POST['free_service_monthly']),
        ]);
        flash('India (INR) WhatsApp rate card updated.');
        redirect('integrations.php');
    }
}

$ws = current_ws();
$int = ws_integrations($wsId);
$bh = json_decode((string)($ws['business_hours_json'] ?? ''), true) ?: default_business_hours();
$rc = rate_card('IN');
$rzpWebhook = rtrim((string)cfg('base_url', 'https://leadswave.digital'), '/') . '/webhook_razorpay.php?ws=' . $wsId;
$dayNames = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

layout_start('Integrations & rules', 'integrations');
?>
<div class="grid2">
  <form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="section" value="hours">
    <h3>Business hours, caps &amp; alerts</h3>
    <div class="grid2">
      <label>Time zone
        <select name="timezone">
          <?php foreach (['Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Europe/London', 'America/New_York', 'UTC'] as $tz): ?>
            <option value="<?= $tz ?>" <?= ($ws['timezone'] ?? 'Asia/Kolkata') === $tz ? 'selected' : '' ?>><?= $tz ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>New chat assignment
        <select name="assignment_mode">
          <option value="manual" <?= ($ws['assignment_mode'] ?? '') !== 'round_robin' ? 'selected' : '' ?>>Manual</option>
          <option value="round_robin" <?= ($ws['assignment_mode'] ?? '') === 'round_robin' ? 'selected' : '' ?>>Round-robin across team</option>
        </select>
      </label>
    </div>

    <table class="tbl" style="margin:8px 0 12px">
      <tr><th>Day</th><th>Open</th><th>Start</th><th>End</th></tr>
      <?php foreach ($dayNames as $dk => $dlabel): $row = $bh[$dk] ?? ['open' => 1, 'start' => '09:30', 'end' => '19:30']; ?>
        <tr>
          <td><?= $dlabel ?></td>
          <td><input type="checkbox" name="bh_<?= $dk ?>_open" value="1" <?= !empty($row['open']) ? 'checked' : '' ?> style="width:auto"></td>
          <td><input type="time" name="bh_<?= $dk ?>_start" value="<?= h($row['start'] ?? '09:30') ?>" style="padding:4px 6px"></td>
          <td><input type="time" name="bh_<?= $dk ?>_end" value="<?= h($row['end'] ?? '19:30') ?>" style="padding:4px 6px"></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <label>Holidays (YYYY-MM-DD, comma or line separated)
      <input name="holidays" value="<?= h($ws['holidays_json'] ?? '') ?>" placeholder="2027-01-26, 2027-03-10">
    </label>
    <label>After-hours away message (leave empty to disable)
      <textarea name="away_message" rows="2" placeholder="Thanks for messaging us! Our team is offline right now and will reply first thing in the morning."><?= h($ws['away_message'] ?? '') ?></textarea>
    </label>

    <div class="grid2">
      <label>Marketing frequency cap (days)
        <input type="number" name="freq_cap_days" min="0" max="90" value="<?= (int)($ws['freq_cap_days'] ?? 7) ?>">
      </label>
      <label>Max automated messages / contact / day
        <input type="number" name="daily_auto_cap" min="1" max="100" value="<?= (int)($ws['daily_auto_cap'] ?? 10) ?>">
      </label>
      <label>Free-delivery threshold (₹)
        <input type="number" name="free_shipping_threshold" min="0" step="1" value="<?= (float)($ws['free_shipping_threshold'] ?? 999) ?>">
      </label>
      <label>Delivery fee below threshold (₹)
        <input type="number" name="shipping_fee" min="0" step="1" value="<?= (float)($ws['shipping_fee'] ?? 60) ?>">
      </label>
      <label>Sales rep alert WhatsApp number
        <input name="rep_alert_phone" value="<?= h($ws['rep_alert_phone'] ?? '') ?>" placeholder="91 98765 43210">
      </label>
      <label>Morning owner summary WhatsApp &amp; hour
        <div class="url-copy">
          <input name="owner_summary_phone" value="<?= h($ws['owner_summary_phone'] ?? '') ?>" placeholder="91 98765 43210">
          <input type="number" name="owner_summary_hour" min="0" max="23" value="<?= h((string)($ws['owner_summary_hour'] ?? '')) ?>" placeholder="8 (8 AM)" style="max-width:95px">
        </div>
      </label>
    </div>
    <button class="btn primary">Save rules &amp; hours</button>
  </form>

  <div>
    <form method="post" class="card">
      <?= csrf_field() ?><input type="hidden" name="section" value="razorpay">
      <h3>Razorpay Payment Links &amp; COD</h3>
      <p class="muted small">Creates UPI/Card payment links inside order workflows and auto-confirms orders via webhook.</p>
      <label>Razorpay Key ID <input name="razorpay_key_id" value="<?= h($int['razorpay_key_id'] ?? '') ?>" placeholder="rzp_live_..."></label>
      <label>Razorpay Key Secret <input type="password" name="razorpay_key_secret" placeholder="<?= !empty($int['razorpay_key_secret']) ? '•••••••• (saved — enter to replace)' : 'Enter Key Secret' ?>"></label>
      <label>Webhook Secret <input type="password" name="razorpay_webhook_secret" placeholder="<?= !empty($int['razorpay_webhook_secret']) ? '•••••••• (saved — enter to replace)' : 'Enter Webhook Secret' ?>"></label>
      <label>Razorpay Webhook URL (subscribe to <code>payment_link.paid</code> &amp; <code>payment_link.expired</code>)
        <input readonly value="<?= h($rzpWebhook) ?>" onclick="this.select()">
      </label>
      <label class="check"><input type="checkbox" name="cod_enabled" value="1" <?= ($int['cod_enabled'] ?? 1) ? 'checked' : '' ?>> Allow Cash on Delivery (COD) option in order flows</label>
      <button class="btn primary">Save payment settings</button>
    </form>

    <form method="post" class="card">
      <?= csrf_field() ?><input type="hidden" name="section" value="sheets">
      <h3>Google Sheets Sync</h3>
      <p class="muted small">Exports mapped columns only. If a column map is blank, LeadWave exports the default lead or order fields.</p>
      <label>Google Apps Script, Make, or Zapier webhook URL
        <input name="sheets_webhook_url" value="<?= h($int['sheets_webhook_url'] ?? '') ?>" placeholder="https://script.google.com/macros/s/.../exec">
      </label>
      <details style="margin-bottom:10px"><summary class="small muted" style="cursor:pointer">1-minute Google Sheet setup script (click to copy)</summary>
        <pre>function doPost(e) {
  var d = JSON.parse(e.postData.contents);
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var sh = ss.getSheetByName(d.sheet) || ss.insertSheet(d.sheet);
  var keys = Object.keys(d.row);
  if (sh.getLastRow() === 0) sh.appendRow(keys);
  sh.appendRow(keys.map(function(k){ return d.row[k]; }));
  return ContentService.createTextOutput("OK");
}</pre>
      </details>
      <label>Leads column map JSON (optional)
        <input name="sheets_leads_map_json" value="<?= h($int['sheets_leads_map_json'] ?? '') ?>" placeholder='{"Date":"date","Name":"name","Phone":"phone","City":"city","Campaign":"campaign"}'>
      </label>
      <label>Orders column map JSON (optional)
        <input name="sheets_orders_map_json" value="<?= h($int['sheets_orders_map_json'] ?? '') ?>" placeholder='{"Order":"order_number","Customer":"name","Total":"total","Payment":"payment_status","Address":"address"}'>
      </label>
      <div style="display:flex;gap:8px">
        <button class="btn primary" name="do" value="save">Save Sheets sync</button>
        <button class="btn" name="do" value="test">Save &amp; send test row</button>
      </div>
    </form>

    <form method="post" class="card">
      <?= csrf_field() ?><input type="hidden" name="section" value="meta_ads">
      <h3>Meta Ads Attribution &amp; Conversions API (CAPI)</h3>
      <p class="muted small">Optional: resolves Click-to-WhatsApp Ad IDs into Campaign &amp; Ad Set names and sends Purchase / Qualified Lead events back to Meta Ads Manager.</p>
      <label>Meta Dataset / Pixel ID <input name="meta_dataset_id" value="<?= h($int['meta_dataset_id'] ?? '') ?>" placeholder="123456789012345"></label>
      <label>Marketing API Access Token (<code>ads_read</code>) <input type="password" name="meta_ads_token" placeholder="<?= !empty($int['meta_ads_token']) ? '•••••••• (saved — enter to replace)' : 'EAAG...' ?>"></label>
      <label class="check"><input type="checkbox" name="meta_capi_enabled" value="1" <?= !empty($int['meta_capi_enabled']) ? 'checked' : '' ?>> Send Order &amp; Qualified Lead events to Meta CAPI</label>
      <button class="btn primary">Save Meta Ads settings</button>
    </form>

    <?php $mioPending = !empty($int['marketio_enabled']) ? outcome_pending_count($wsId, $int['marketio_since'] ?? null) : 0; ?>
    <form method="post" class="card">
      <?= csrf_field() ?><input type="hidden" name="section" value="marketio">
      <h3>Marketio lead outcomes</h3>
      <p class="muted small">Sends each ad lead's stage (New, Qualified, Site visit, Won, Junk and the rest) to Marketio, so it can show cost per qualified lead and cost per sale. Phone numbers are sent only as a one-way hash.</p>
      <label>Marketio address <input name="marketio_url" value="<?= h($int['marketio_url'] ?? '') ?>" placeholder="https://marketio.quickinsightsolutions.com"></label>
      <label>LeadWave key from Marketio (Lead outcomes page) <input type="password" name="marketio_key" autocomplete="off" placeholder="<?= !empty($int['marketio_key_enc']) ? '•••••••• (saved — enter to replace)' : 'mk_live_...' ?>"></label>
      <label>Marketio client ID for this workspace <input name="marketio_client_id" value="<?= h($int['marketio_client_id'] ?? '') ?>" placeholder="Shown next to the client in Marketio"></label>
      <label class="check"><input type="checkbox" name="marketio_enabled" value="1" <?= !empty($int['marketio_enabled']) ? 'checked' : '' ?>> Send ad lead stages to Marketio</label>
      <?php if (empty($int['marketio_since'])): ?>
        <label class="check"><input type="checkbox" name="marketio_backfill" value="1"> Also send ad leads from the last <?= OUTCOME_BACKFILL_DAYS ?> days</label>
      <?php endif; ?>
      <?php if (!empty($int['marketio_enabled'])): ?>
        <p class="small">
          <?= $int['marketio_last_ok_at'] ? 'Last sent ' . h(time_ago($int['marketio_last_ok_at'])) . '.' : 'Nothing sent yet.' ?>
          <?= $mioPending ? (int)$mioPending . ' lead update(s) waiting.' : 'Nothing waiting.' ?>
          <?php if (!empty($int['marketio_retry_at'])): ?>Next try <?= h(date('d M H:i', strtotime((string)$int['marketio_retry_at']))) ?>.<?php endif; ?>
        </p>
        <?php if (!empty($int['marketio_last_error'])): ?><p class="small err-t"><?= h($int['marketio_last_error']) ?></p><?php endif; ?>
      <?php endif; ?>
      <button class="btn primary">Save Marketio settings</button>
    </form>

    <?php if (is_superadmin()): ?>
    <form method="post" class="card">
      <?= csrf_field() ?><input type="hidden" name="section" value="rate_card">
      <h3>India (INR) Meta Rate Card (Admin)</h3>
      <p class="muted small">Used across workspaces for broadcast cost estimates and MTD Meta spend forecasts.</p>
      <div class="grid2">
        <label>Marketing (₹/msg) <input type="number" step="0.0001" name="marketing_rate" value="<?= (float)$rc['marketing_rate'] ?>"></label>
        <label>Utility (₹/msg) <input type="number" step="0.0001" name="utility_rate" value="<?= (float)$rc['utility_rate'] ?>"></label>
        <label>Authentication (₹/msg) <input type="number" step="0.0001" name="authentication_rate" value="<?= (float)$rc['authentication_rate'] ?>"></label>
        <label>Service after free tier (₹/msg) <input type="number" step="0.0001" name="service_rate" value="<?= (float)$rc['service_rate'] ?>"></label>
      </div>
      <label>Free service messages / number / month <input type="number" name="free_service_monthly" value="<?= (int)$rc['free_service_monthly'] ?>"></label>
      <button class="btn primary">Update rate card</button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php layout_end();

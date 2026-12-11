<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
$u = require_login();
$wsId = require_ws();
$ws = current_ws();
$accts = wa_accounts($wsId);
$acct = wa_account($wsId, isset($_GET['a']) ? (int)$_GET['a'] : (isset($_POST['wa_account_id']) ? (int)$_POST['wa_account_id'] : null));

if ($acct && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $backUrl = 'broadcasts.php' . (count($accts) > 1 ? '?a=' . (int)$acct['id'] : '');

    if ($action === 'create') {
        $tpl = row("SELECT * FROM templates WHERE id = ? AND wa_account_id = ? AND status = 'APPROVED'", [(int)($_POST['template_id'] ?? 0), $acct['id']]);
        if (!$tpl) { flash('Pick an approved template.', 'err'); redirect($backUrl); }
        if (in_array(strtoupper((string)($tpl['header_format'] ?? '')), ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && empty($tpl['header_media_url'])) {
            flash('This template needs a header file. Upload it on the Templates page before sending.', 'err');
            redirect($backUrl);
        }
        $varMap = array_slice(array_map('trim', (array)($_POST['params'] ?? [])), 0, (int)$tpl['param_count']);
        if (count(array_filter($varMap, 'strlen')) < (int)$tpl['param_count']) {
            flash('Map or fill in every template variable.', 'err');
            redirect($backUrl);
        }

        $segId = (int)($_POST['segment_id'] ?? 0);
        $filter = [];
        if ($segId > 0) {
            $seg = row('SELECT filter_json FROM segments WHERE id = ? AND workspace_id = ?', [$segId, $wsId]);
            if ($seg) $filter = json_decode((string)$seg['filter_json'], true) ?: [];
        } else {
            $filter = [
                'tag' => trim((string)($_POST['tag'] ?? '')),
                'customer_type' => trim((string)($_POST['customer_type'] ?? '')),
                'source' => trim((string)($_POST['source'] ?? '')),
                'city' => trim((string)($_POST['city'] ?? '')),
                'order_rule' => trim((string)($_POST['order_rule'] ?? '')),
                'order_days' => max(1, (int)($_POST['order_days'] ?? 30)),
            ];
        }

        $skipSent = !empty($_POST['skip_sent']);
        $limit = max(0, (int)($_POST['limit'] ?? 0));
        $eval = evaluate_broadcast_audience($wsId, $filter, $tpl, $skipSent, $limit);
        $ids = $eval['eligible_ids'];
        if (!$eval['eligible_count']) {
            flash('No eligible opted-in contacts remain after applying opt-in, frequency cap and duplicate filters.', 'warn');
            redirect($backUrl);
        }

        // Parse optional schedule in workspace timezone
        $schedAt = null;
        $sendMode = (string)($_POST['send_mode'] ?? 'now');
        if ($sendMode === 'later' && !empty($_POST['scheduled_at'])) {
            try {
                $tz = new DateTimeZone(!empty($ws['timezone']) ? (string)$ws['timezone'] : 'Asia/Kolkata');
                $dt = new DateTime((string)$_POST['scheduled_at'], $tz);
                $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
                if ($dt->getTimestamp() > time() + 30) $schedAt = $dt->format('Y-m-d H:i:s');
            } catch (Throwable $e) {}
        }

        if ($sendMode === 'later' && $schedAt === null) {
            flash('Choose a future send date and time.', 'err');
            redirect($backUrl);
        }

        $cat = strtolower((string)($tpl['category'] ?? 'marketing'));
        $rc = rate_card('IN');
        $rate = $cat === 'utility' ? (float)$rc['utility_rate'] : ($cat === 'authentication' ? (float)$rc['authentication_rate'] : (float)$rc['marketing_rate']);
        $estCost = round($eval['eligible_count'] * $rate, 2);

        $replyWf = !empty($_POST['reply_workflow_id']) ? (int)$_POST['reply_workflow_id'] : null;
        if ($replyWf !== null && !val("SELECT id FROM workflows WHERE id = ? AND workspace_id = ? AND status IN ('live','test')", [$replyWf, $wsId])) {
            flash('Choose a workflow from this workspace.', 'err');
            redirect($backUrl);
        }
        $replyKw = trim((string)($_POST['reply_keyword'] ?? '')) ?: null;
        $status = $schedAt ? 'scheduled' : 'sending';
        $campName = trim((string)($_POST['name'] ?? '')) ?: ($tpl['name'] . ' · ' . date('d M'));

        $dailyLim = (int)($acct['messaging_limit'] ?? 250);
        $allowanceToday = acct_daily_allowance_left($acct);
        db()->beginTransaction();
        try {
            q('INSERT INTO broadcasts (workspace_id, wa_account_id, name, template_id, segment_id, filter_json, params_json, var_map_json,
                 audience_tag, status, scheduled_at, total, excluded_optout, excluded_freq, estimated_cost_inr, reply_workflow_id, reply_keyword, created_by)
               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
                $wsId, $acct['id'], mb_substr($campName, 0, 150), $tpl['id'], $segId ?: null,
                json_encode($filter, JSON_UNESCAPED_UNICODE),
                json_encode($varMap, JSON_UNESCAPED_UNICODE),
                json_encode($varMap, JSON_UNESCAPED_UNICODE),
                !empty($filter['tag']) ? $filter['tag'] : null,
                $status, $schedAt, $eval['eligible_count'], $eval['removed_no_optin'], $eval['removed_freq_cap'], $estCost,
                $replyWf, $replyKw, $u['id'],
            ]);
            $bid = (int)db()->lastInsertId();

            $startDate = $schedAt ? substr($schedAt, 0, 10) : date('Y-m-d');
            $rowsSql = [];
            $inserted = 0;
            foreach ($ids as $cid) {
                $sDay = $startDate;
                ++$inserted;
                $rowsSql[] = "($bid," . (int)$cid . ",'$sDay')";
                if (count($rowsSql) >= 400) {
                    db()->exec('INSERT INTO broadcast_recipients (broadcast_id, contact_id, scheduled_day) VALUES ' . implode(',', $rowsSql));
                    $rowsSql = [];
                }
            }
            if ($rowsSql) {
                db()->exec('INSERT INTO broadcast_recipients (broadcast_id, contact_id, scheduled_day) VALUES ' . implode(',', $rowsSql));
            }
            if (!$inserted) throw new RuntimeException('Audience is no longer eligible');
            q('UPDATE broadcasts SET total=?, estimated_cost_inr=? WHERE id=?', [$inserted, round($inserted*$rate,2), $bid]);
            $eval['eligible_count'] = $inserted;
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            error_log('LeadWave campaign creation failed: ' . get_class($e));
            flash('The campaign could not be saved. No messages were queued. Please try again.', 'err');
            redirect($backUrl);
        }

        if (!$schedAt) {
            $overflow = ($dailyLim > 0 && $allowanceToday !== null && $eval['eligible_count'] > $allowanceToday) ? ($eval['eligible_count'] - $allowanceToday) : 0;
            flash("Campaign \"$campName\" started (" . $eval['eligible_count'] . " recipients" . ($overflow > 0 ? "; $overflow subject to your $dailyLim/day limit" : '') . "). The background worker sends it automatically.");
        } else {
            flash("Campaign \"$campName\" scheduled for " . date('d M Y, h:i a', strtotime($schedAt)) . " (" . $eval['eligible_count'] . " recipients).");
        }
        redirect($backUrl);
    }

    if ($action === 'cancel') {
        $bid = (int)$_POST['id'];
        q("UPDATE broadcasts SET status = 'cancelled', finished_at = NOW() WHERE id = ? AND workspace_id = ? AND status IN ('scheduled','sending','paused')", [$bid, $wsId]);
        q("UPDATE outbound_queue SET status = 'cancelled' WHERE broadcast_id = ? AND workspace_id = ? AND status = 'queued'", [$bid, $wsId]);
        flash('Campaign cancelled.');
        redirect($backUrl);
    }

    if ($action === 'resume') {
        $bid = (int)$_POST['id'];
        q("DELETE FROM outbound_queue WHERE broadcast_id = ? AND workspace_id = ? AND status = 'cancelled'", [$bid, $wsId]);
        q("UPDATE broadcasts SET status = 'sending' WHERE id = ? AND workspace_id = ? AND status = 'paused'", [$bid, $wsId]);
        flash('Campaign resumed.');
        redirect($backUrl);
    }
}

layout_start('Broadcasts', 'broadcasts');
if (!$acct) { no_number_notice(); layout_end(); exit; }

$templates = rows("SELECT id, name, language, body_text, param_count, category, header_format, header_media_url FROM templates WHERE wa_account_id = ? AND status = 'APPROVED' ORDER BY name", [$acct['id']]);
$segments = rows('SELECT id, name FROM segments WHERE workspace_id = ? ORDER BY name', [$wsId]);
$workflows = rows("SELECT id, name FROM workflows WHERE workspace_id = ? AND status IN ('live','test') ORDER BY name", [$wsId]);
$tags = [];
foreach (rows('SELECT tags FROM contacts WHERE workspace_id = ? AND opted_in = 1 AND tags IS NOT NULL', [$wsId]) as $r) {
    foreach (explode(',', (string)$r['tags']) as $t) if (($t = trim($t)) !== '') $tags[$t] = ($tags[$t] ?? 0) + 1;
}
ksort($tags);

$allowance = acct_daily_allowance_left($acct);
$dailyLim = (int)($acct['messaging_limit'] ?? 250);
$preSeg = (int)($_GET['seg'] ?? 0);

$list = rows('SELECT b.*, COALESCE(t.name, "Deleted template") AS tpl, COALESCE(t.category, "MARKETING") AS tpl_cat,
    (SELECT COUNT(*) FROM broadcast_recipients r JOIN messages m ON m.wamid = r.wamid WHERE r.broadcast_id = b.id AND m.status IN ("delivered","read")) AS delivc,
    (SELECT COUNT(*) FROM broadcast_recipients r JOIN messages m ON m.wamid = r.wamid WHERE r.broadcast_id = b.id AND m.status = "read") AS readc,
    (SELECT COUNT(*) FROM orders o WHERE o.broadcast_id = b.id AND o.payment_status IN ("paid","cod_pending")) AS ordersc,
    (SELECT COALESCE(SUM(o.total),0) FROM orders o WHERE o.broadcast_id = b.id AND o.payment_status IN ("paid","cod_pending")) AS orders_val
    FROM broadcasts b LEFT JOIN templates t ON t.id = b.template_id WHERE b.workspace_id = ? ORDER BY b.id DESC LIMIT 40', [$wsId]);
?>
<div class="toolbar">
  <span class="muted">
    Number: <b><?= h($acct['display_phone'] ?: $acct['phone_number_id']) ?></b> ·
    Quality: <b><?= h($acct['quality_rating'] ?: 'GREEN') ?></b> ·
    24h limit: <b><?= $dailyLim > 0 ? number_format((int)$allowance) . ' left of ' . number_format($dailyLim) : 'Unlimited' ?></b> ·
    Freq cap: <b><?= (int)($ws['freq_cap_days'] ?? 7) ?>d</b>
  </span>
  <div>
    <a class="btn" href="segments.php">Manage segments (<?= count($segments) ?>)</a>
  </div>
</div>

<div class="grid2">
  <div class="card">
    <h3>New campaign broadcast</h3>
    <?php if (count($accts) > 1): ?>
      <label>Send from WhatsApp number
        <select id="bc-acct" onchange="location.href='broadcasts.php?a='+this.value">
          <?php foreach ($accts as $a): ?><option value="<?= $a['id'] ?>" <?= (int)$a['id'] === (int)$acct['id'] ? 'selected' : '' ?>><?= h(($a['verified_name'] ?: 'Number') . ' · ' . $a['display_phone']) ?></option><?php endforeach; ?>
        </select>
      </label>
    <?php endif; ?>

    <?php if (!$templates): ?>
      <p class="muted">You need an approved template first. <a href="templates.php?a=<?= (int)$acct['id'] ?>">Create or sync templates</a>.</p>
    <?php else: ?>
    <form method="post" id="bc-form">
      <?= csrf_field() ?><input type="hidden" name="action" value="create"><input type="hidden" name="wa_account_id" id="bc-wa-id" value="<?= $acct['id'] ?>">
      <ol id="lw-campaign-steps" class="lw-campaign-steps" aria-label="Campaign steps" hidden>
        <li>Audience</li><li>Message</li><li>Review &amp; schedule</li>
      </ol>
      <section data-campaign-step aria-labelledby="lw-audience-heading">
      <h4 id="lw-audience-heading" tabindex="-1">Audience</h4>
      <label>Campaign name <input name="name" placeholder="Ramzan Spice Bundles – B2C Past Buyers"></label>

      <div class="grid2">
        <label>Audience source
          <select name="segment_id" id="bc-seg">
            <option value="0">Custom audience filter below</option>
            <?php foreach ($segments as $sg): ?><option value="<?= $sg['id'] ?>" <?= $preSeg === (int)$sg['id'] ? 'selected' : '' ?>>Saved segment: <?= h($sg['name']) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>Max recipients (optional)
          <input type="number" name="limit" id="bc-limit" min="0" step="1" placeholder="All eligible">
        </label>
      </div>

      <div id="bc-inline-filters" class="<?= $preSeg ? 'hidden' : '' ?>" style="background:#f8fafb;border:1px solid var(--line);border-radius:8px;padding:10px;margin-bottom:10px">
        <div class="grid2">
          <label>Has tag
            <select name="tag" id="bc-tag">
              <option value="">Any tag</option>
              <?php foreach ($tags as $t => $n): ?><option value="<?= h($t) ?>"><?= h($t) ?> (<?= $n ?>)</option><?php endforeach; ?>
            </select>
          </label>
          <label>Customer type
            <select name="customer_type" id="bc-ctype">
              <option value="">All (B2C &amp; B2B)</option>
              <option value="b2c">B2C (Household)</option>
              <option value="b2b">B2B (Business / Wholesale)</option>
            </select>
          </label>
          <label>Lead source
            <select name="source" id="bc-source">
              <option value="">Any source</option>
              <option value="ctwa_ad">Click-to-WhatsApp Ad</option>
              <option value="landing_page">Landing page</option>
              <option value="inbound">Inbound chat</option>
              <option value="import">CSV import</option>
            </select>
          </label>
          <label>City <input name="city" id="bc-city" placeholder="Any city"></label>
        </div>
        <label style="margin-bottom:0">Order history
          <select name="order_rule" id="bc-ordrule">
            <option value="">Any</option>
            <option value="past_buyers">Past buyers (1+ orders)</option>
            <option value="never_ordered">Leads who never ordered</option>
            <option value="inactive_over">No order in over 30 days</option>
          </select>
        </label>
      </div>

      </section>
      <section data-campaign-step aria-labelledby="lw-message-heading">
      <h4 id="lw-message-heading" tabindex="-1">Message</h4>
      <label>Approved template
        <select name="template_id" id="bc-tpl" required>
          <option value="">Choose an approved template…</option>
          <?php foreach ($templates as $t):
            $hf = in_array($t['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true) ? $t['header_format'] : '';
            $hl = ['IMAGE' => 'image', 'VIDEO' => 'video', 'DOCUMENT' => 'PDF'][$hf] ?? ''; ?>
            <option value="<?= $t['id'] ?>" data-body="<?= h($t['body_text']) ?>" data-params="<?= (int)$t['param_count'] ?>" data-cat="<?= h($t['category']) ?>" data-kind="<?= h($hf) ?>" data-url="<?= $hf && $t['header_media_url'] ? h((string)$t['header_media_url']) : '' ?>"><?= h($t['name']) ?> · <?= h(strtoupper((string)$t['category'])) ?><?= $hf ? ' · with ' . $hl : '' ?></option>
          <?php endforeach; ?>
        </select>
      </label>

      <div id="bc-params"></div>
      <p class="muted small" style="margin-top:0">Map variables with tokens: <code>{first_name}</code>, <code>{full_name}</code>, <code>{city}</code>, <code>{pincode}</code>, <code>{ad_name}</code>, <code>{custom.field}</code> or static text.</p>

      <label class="check"><input type="checkbox" name="skip_sent" id="bc-skipsent" value="1" checked> Skip contacts who already received this template</label>

      <p class="small err-t" id="bc-attmiss" hidden>This template needs a header file. Upload it on the <a href="templates.php?a=<?= (int)$acct['id'] ?>">Templates page</a> before sending.</p>
      </section>
      <section data-campaign-step aria-labelledby="lw-review-heading">
      <h4 id="lw-review-heading" tabindex="-1">Review &amp; schedule</h4>
      <div class="grid2" style="margin-top:10px">
        <label>When to send
          <select name="send_mode" id="bc-mode" onchange="document.getElementById('bc-sched-wrap').classList.toggle('hidden',this.value!=='later')">
            <option value="now">Send immediately (throttled)</option>
            <option value="later">Schedule date &amp; time (<?= h($ws['timezone'] ?? 'Asia/Kolkata') ?>)</option>
          </select>
        </label>
        <label id="bc-sched-wrap" class="hidden">Scheduled date &amp; time
          <input type="datetime-local" name="scheduled_at" aria-describedby="lw-campaign-time" min="<?= date('Y-m-d\TH:i') ?>">
        </label>
      </div>

      <?php if ($workflows): ?>
      <div class="grid2">
        <label>When recipient replies, start workflow
          <select name="reply_workflow_id">
            <option value="">None (open in Inbox only)</option>
            <?php foreach ($workflows as $wf): ?><option value="<?= $wf['id'] ?>"><?= h($wf['name']) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>Only if reply matches keyword (optional)
          <input name="reply_keyword" placeholder="e.g. ORDER (blank = any reply)">
        </label>
      </div>
      <?php endif; ?>

      <div class="card" id="bc-est" style="background:#f4fbfa;border-color:#bfe5df;padding:12px;margin:10px 0">
        <div class="small" id="bc-est-body">Select a template to calculate eligible opted-in audience, automatic exclusions, pacing and INR cost estimate.</div>
      </div>

      <p class="muted small" id="lw-campaign-time" aria-live="polite"></p>
      <div id="bc-samples"></div>


      <button class="btn primary block" id="bc-submit">Confirm &amp; launch campaign</button>
      </section>
      <div id="lw-campaign-nav" class="lw-campaign-nav" hidden>
        <button class="btn" type="button" id="lw-campaign-back">Back</button>
        <button class="btn primary" type="button" id="lw-campaign-next">Continue to message</button>
      </div>
    </form>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3>Campaigns &amp; analytics</h3>
    <?php if (!$list): ?><p class="muted">No broadcasts yet.</p><?php endif; ?>
    <?php foreach ($list as $b):
        $pct = $b['total'] ? round(($b['sent'] + $b['failed']) * 100 / $b['total']) : 0; ?>
      <div class="bc-row" data-id="<?= $b['id'] ?>" data-status="<?= h($b['status']) ?>">
        <div style="display:flex;justify-content:space-between;gap:8px;align-items:start">
          <div>
            <b><?= h($b['name']) ?></b>
            <small class="muted"><?= h($b['tpl']) ?> (<?= h(strtolower((string)$b['tpl_cat'])) ?>) ·
              <?= $b['scheduled_at'] && $b['status'] === 'scheduled' ? 'Scheduled ' . date('d M, h:i a', strtotime($b['scheduled_at'])) : date('d M, h:i a', strtotime($b['created_at'])) ?>
            </small>
          </div>
          <span class="status s-<?= h($b['status'] === 'scheduled' ? 'pending' : $b['status']) ?>"><?= h($b['status']) ?></span>
        </div>
        <div class="progress"><i class="bc-bar" style="width:<?= $pct ?>%"></i></div>
        <div class="bc-nums">
          <span><b class="bc-sent"><?= (int)$b['sent'] ?></b>/<?= (int)$b['total'] ?> sent</span> ·
          <span><span class="bc-deliv"><?= (int)$b['delivc'] ?></span> delivered</span> ·
          <span><span class="bc-read"><?= (int)$b['readc'] ?></span> read</span> ·
          <span><?= (int)$b['replied'] ?> replied</span> ·
          <?php if ((int)$b['optouts'] > 0): ?><span class="err-t"><?= (int)$b['optouts'] ?> STOP</span> · <?php endif; ?>
          <span class="err-t bc-fail-wrap <?= (int)$b['failed'] > 0 ? '' : 'hidden' ?>"><span class="bc-failed"><?= (int)$b['failed'] ?></span> failed · </span>
          <span>Est. ₹<?= number_format((float)$b['estimated_cost_inr'], 2) ?></span>
          <?php if ((int)$b['ordersc'] > 0): ?> · <b style="color:var(--ok)"><?= (int)$b['ordersc'] ?> orders (<?= inr($b['orders_val']) ?>)</b><?php endif; ?>
        </div>
        <?php if ((int)$b['excluded_optout'] > 0 || (int)$b['excluded_freq'] > 0): ?>
          <div class="small muted" style="margin-top:3px">Auto-removed: <?= (int)$b['excluded_optout'] ?> unopted/STOP, <?= (int)$b['excluded_freq'] ?> frequency-capped</div>
        <?php endif; ?>
        <?php if (in_array($b['status'], ['scheduled', 'sending', 'paused'], true)): ?>
          <div style="margin-top:6px">
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="wa_account_id" value="<?= $acct['id'] ?>">
              <?php if ($b['status'] === 'paused'): ?><button name="action" value="resume" class="btn sm primary">Resume</button><?php endif; ?>
              <button name="action" value="cancel" class="btn sm danger" onclick="return confirm('Cancel this campaign?')">Cancel</button>
            </form>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<script>
(function(){
  const csrf = document.querySelector('meta[name=csrf]')?.content || '';
  const tplSel = document.getElementById('bc-tpl');
  if (!tplSel) return;
  const segSel = document.getElementById('bc-seg');
  const inlineBox = document.getElementById('bc-inline-filters');
  const paramsBox = document.getElementById('bc-params');
  const estBox = document.getElementById('bc-est-body');
  const samplesBox = document.getElementById('bc-samples');
  const attMiss = document.getElementById('bc-attmiss');
  const submitBtn = document.getElementById('bc-submit');
  const form = document.getElementById('bc-form');
  const sections = [...form.querySelectorAll('[data-campaign-step]')];
  const steps = document.getElementById('lw-campaign-steps');
  const stepNav = document.getElementById('lw-campaign-nav');
  const previous = document.getElementById('lw-campaign-back');
  const next = document.getElementById('lw-campaign-next');
  const mode = document.getElementById('bc-mode');
  const scheduled = form.elements.scheduled_at;
  const timeSummary = document.getElementById('lw-campaign-time');
  let step = 0;

  function updateTime() {
    scheduled.required = mode.value === 'later';
    timeSummary.textContent = scheduled.required
      ? (scheduled.value ? 'Scheduled send: ' + scheduled.value.replace('T', ' ') + ' in your workspace time zone.' : 'Choose a send date and time.')
      : 'Send time: As soon as the campaign is queued.';
  }

  function showStep(index, focus = true) {
    step = index;
    sections.forEach((section, i) => { section.hidden = i !== step; });
    [...steps.children].forEach((item, i) => {
      if (i === step) item.setAttribute('aria-current', 'step');
      else item.removeAttribute('aria-current');
    });
    previous.hidden = step === 0;
    next.hidden = step === 2;
    next.textContent = step === 0 ? 'Continue to message' : 'Review & schedule';
    if (step === 2) refreshPreview();
    if (focus) sections[step].querySelector('h4').focus();
  }

  function advance() {
    const invalid = [...sections[step].querySelectorAll('input, select')].find(field => !field.checkValidity());
    if (invalid) { invalid.reportValidity(); return; }
    if (step === 1 && !attMiss.hidden) { attMiss.scrollIntoView({block:'nearest'}); return; }
    showStep(step + 1);
  }

  steps.hidden = stepNav.hidden = false;
  next.addEventListener('click', advance);
  previous.addEventListener('click', () => showStep(step - 1));
  mode.addEventListener('change', updateTime);
  scheduled.addEventListener('input', updateTime);
  form.addEventListener('submit', event => {
    if (step < 2) { event.preventDefault(); advance(); return; }
    if (!confirm('Confirm and queue this campaign?')) event.preventDefault();
  });
  form.addEventListener('invalid', event => {
    const index = sections.findIndex(section => section.contains(event.target));
    if (index >= 0 && index !== step) showStep(index, false);
  }, true);
  updateTime();


  segSel.addEventListener('change', () => {
    inlineBox.classList.toggle('hidden', +segSel.value > 0);
    refreshPreview();
  });

  function buildVarInputs() {
    const o = tplSel.selectedOptions[0];
    const n = o ? +(o.dataset.params || 0) : 0;
    const miss = !!(o && o.value && o.dataset.kind && !o.dataset.url);
    attMiss.hidden = !miss;
    submitBtn.disabled = miss;
    paramsBox.innerHTML = '';
    for (let i = 1; i <= n; i++) {
      const row = document.createElement('label');
      row.textContent = 'Variable {{' + i + '}} ';
      const inp = document.createElement('input');
      inp.name = 'params[]';
      inp.required = true;
      inp.value = '';
      inp.placeholder = i === 1 ? 'e.g. {first_name} or "dental clinics in Hyderabad"' : 'e.g. {city} or offer text';
      inp.addEventListener('input', debouncedPreview);
      row.appendChild(inp);
      paramsBox.appendChild(row);
    }
    refreshPreview();
  }

  let timer = null;
  let previewVersion = 0;
  function debouncedPreview() { clearTimeout(timer); timer = setTimeout(refreshPreview, 300); }

  async function refreshPreview() {
    const version = ++previewVersion;
    const o = tplSel.selectedOptions[0];
    const vars = [...paramsBox.querySelectorAll('input')].map(i => i.value);
    const payload = {
      wa_account_id: +document.getElementById('bc-wa-id').value,
      template_id: o && o.value ? +o.value : 0,
      segment_id: +segSel.value || 0,
      skip_sent: document.getElementById('bc-skipsent').checked ? 1 : 0,
      limit: +(document.getElementById('bc-limit').value || 0),
      vars,
      filter: {
        tag: document.getElementById('bc-tag')?.value || '',
        customer_type: document.getElementById('bc-ctype')?.value || '',
        source: document.getElementById('bc-source')?.value || '',
        city: document.getElementById('bc-city')?.value || '',
        order_rule: document.getElementById('bc-ordrule')?.value || '',
      }
    };
    const r = await fetch('api/broadcast_preview.php', {
      method: 'POST', credentials: 'same-origin',
      headers: {'Content-Type': 'application/json', 'X-CSRF': csrf},
      body: JSON.stringify(payload)
    }).then(x => x.json()).catch(() => null);
    if (version !== previewVersion) return;
    if (!r || !r.ok) { estBox.textContent = "Couldn’t load the audience estimate. Check your connection and update a field to retry."; samplesBox.replaceChildren(); return; }

    let html = `<b>Eligible opted-in audience: ${r.eligible_count.toLocaleString()}</b> (of ${r.matched_total.toLocaleString()} matching)`
      + `<br><span class="muted">Removed automatically: ${r.removed_no_optin} without opt-in/STOP · ${r.removed_freq_cap} frequency-capped · ${r.removed_already_sent} already sent</span>`;
    if (o && o.value) {
      html += `<br><b>Estimated at India list rates, before free-window adjustments: ₹${r.estimated_cost_inr.toFixed(2)}</b> (${r.category} @ ₹${r.unit_rate_inr}/msg)`;
    }
    if (r.queued_overflow > 0) {
      html += `<br><span style="color:var(--warn)"><b>Throttling notice:</b> ${r.send_today} send in today's window; remaining ${r.queued_overflow} automatically queued for subsequent day(s) within your ${r.daily_limit}/day limit.</span>`;
    }
    estBox.innerHTML = html;

    if (r.previews && r.previews.length) {
      samplesBox.innerHTML = '<p class="muted small" style="margin:6px 0 4px"><b>Preview on ' + r.previews.length + ' real contact(s):</b></p>'
        + r.previews.map(p => `<div class="phone" style="padding:10px;min-height:0;margin:4px 0"><small class="muted" style="margin-bottom:4px">${p.contact.replace(/</g,'&lt;')}</small><div class="bubble in" style="padding-bottom:8px">${p.text.replace(/&/g,'&amp;').replace(/</g,'&lt;')}</div></div>`).join('');
    } else {
      samplesBox.innerHTML = '';
    }
  }

  tplSel.addEventListener('change', buildVarInputs);
  ['bc-limit', 'bc-skipsent', 'bc-tag', 'bc-ctype', 'bc-source', 'bc-city', 'bc-ordrule'].forEach(id => {
    document.getElementById(id)?.addEventListener('change', refreshPreview);
    document.getElementById(id)?.addEventListener('input', debouncedPreview);
  });
  buildVarInputs();
  showStep(0, false);
})();

// Live progress ticker whenever any broadcast on the page is currently 'sending'
(function(){
  const csrf = document.querySelector('meta[name=csrf]')?.content || '';
  let busy = false;
  async function tick() {
    if (busy || document.hidden) return;
    if (!document.querySelector('.bc-row[data-status="sending"]')) return;
    busy = true;
    try {
      const r = await fetch('api/broadcast_tick.php', {
        method: 'POST', credentials: 'same-origin',
        headers: {'Content-Type': 'application/json', 'X-CSRF': csrf},
        body: '{}'
      }).then(x => x.json());
      if (r && r.campaigns) {
        r.campaigns.forEach(c => {
          const row = document.querySelector(`.bc-row[data-id="${c.id}"]`);
          if (!row) return;
          row.dataset.status = c.status;
          const stBadge = row.querySelector('.status');
          if (stBadge) { stBadge.textContent = c.status; stBadge.className = 'status s-' + (c.status === 'scheduled' ? 'pending' : c.status); }
          const pct = c.total ? Math.round(((+c.sent) + (+c.failed)) * 100 / (+c.total)) : 0;
          const bar = row.querySelector('.bc-bar'); if (bar) bar.style.width = pct + '%';
          const sEl = row.querySelector('.bc-sent'); if (sEl) sEl.textContent = c.sent;
          const dEl = row.querySelector('.bc-deliv'); if (dEl) dEl.textContent = c.delivc;
          const rEl = row.querySelector('.bc-read'); if (rEl) rEl.textContent = c.readc;
          const fWrap = row.querySelector('.bc-fail-wrap'), fEl = row.querySelector('.bc-failed');
          if (fWrap && fEl) { fEl.textContent = c.failed; fWrap.classList.toggle('hidden', +c.failed === 0); }
        });
      }
    } catch (e) {}
    busy = false;
  }
  if (document.querySelector('.bc-row[data-status="sending"]')) {
    tick();
    setInterval(tick, 3500);
  }
})();
</script>
<?php layout_end();

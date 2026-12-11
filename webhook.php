<?php
declare(strict_types=1);
/*
 * WhatsApp Cloud API webhook (Phase 2).
 * Handles:
 * - Signature verification and acknowledgement after the event is committed
 * - Inbound text, media, interactive buttons/lists, WhatsApp Flows (nfm_reply), and native Catalog carts (order)
 * - 72-hour Click-to-WhatsApp Free Entry Point window + optional Meta Ads Campaign/Ad Set enrichment
 * - Immediate STOP opt-out across contacts, broadcasts & active workflows + consent audit log
 * - Instant Workflow & Automation dispatch, Broadcast reply attribution, Round-Robin & After-hours away replies
 * - Delivery/Read statuses + Meta pricing object (billable / category) tracking
 */
require __DIR__ . '/lib/bootstrap.php';

// 1) Verification handshake
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode = $_GET['hub_mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? '';
    if ($mode === 'subscribe' && hash_equals((string)cfg('webhook_verify_token'), (string)$token)) {
        header('Content-Type: text/plain');
        echo $_GET['hub_challenge'] ?? '';
        exit;
    }
    http_response_code(403);
    exit('Forbidden');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

// 2) Signature check (X-Hub-Signature-256 = sha256 HMAC of raw body with app secret)
$raw = file_get_contents('php://input') ?: '';
$sig = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
$expected = 'sha256=' . hash_hmac('sha256', $raw, (string)cfg('meta_app_secret'));
$sigOk = $sig !== '' && hash_equals($expected, $sig);

if (!$sigOk || (string)cfg('meta_app_secret') === '') {
    http_response_code(401);
    exit('Bad signature');
}

try {
    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) throw new JsonException('Invalid webhook envelope');
} catch (JsonException $e) {
    http_response_code(400);
    exit('Invalid payload');
}

$logId = null;
try {
    q('INSERT INTO webhook_log (signature_ok, body) VALUES (1, ?)', [mb_substr($raw, 0, 60000)]);
    $logId = (int)db()->lastInsertId();
    if (random_int(1, 50) === 1) {
        try {
            q('DELETE FROM webhook_log WHERE received_at < DATE_SUB(NOW(), INTERVAL 14 DAY)');
        } catch (Throwable $e) {
            error_log('LeadWave webhook log cleanup failed.');
        }
    }
    $failure = null;
    foreach ($payload['entry'] ?? [] as $entry) {
        foreach ($entry['changes'] ?? [] as $change) {
            if (($change['field'] ?? '') !== 'messages') continue;
            try {
                handle_value($change['value'] ?? [], $failure);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }
    }
    if ($failure !== null) throw $failure;
} catch (Throwable $e) {
    http_response_code(503);
    if ($logId !== null) {
        try {
            q('UPDATE webhook_log SET error_text = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 500), $logId]);
        } catch (Throwable $logError) {
            error_log('LeadWave could not record webhook processing failure.');
        }
    }
    exit('Please retry');
}

header('Content-Type: text/plain');
echo 'OK';

function handle_value(array $v, ?Throwable &$failure): void
{
    $phoneId = $v['metadata']['phone_number_id'] ?? '';
    $acct = row('SELECT * FROM wa_accounts WHERE phone_number_id = ?', [$phoneId]);
    if (!$acct) return;
    $ws = (int)$acct['workspace_id'];

    $names = [];
    foreach ($v['contacts'] ?? [] as $c) $names[$c['wa_id'] ?? ''] = $c['profile']['name'] ?? null;

    foreach ($v['messages'] ?? [] as $m) {
        commit_webhook_event(fn() => handle_message($ws, $acct, $m, $names), $failure);
    }
    foreach ($v['statuses'] ?? [] as $s) {
        commit_webhook_event(fn() => handle_status((int)$acct['id'], $s), $failure);
    }
}

function commit_webhook_event(callable $handle, ?Throwable &$failure): void
{
    db()->beginTransaction();
    try {
        $handle();
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        $failure ??= $e;
    }
}

function handle_message(int $ws, array $acct, array $m, array $names): void
{
    $from = (string)($m['from'] ?? '');
    $wamid = (string)($m['id'] ?? '');
    if ($from === '' || $wamid === '') return;
    if (val('SELECT id FROM messages WHERE wamid = ?', [$wamid])) return; // duplicate delivery

    $referral = $m['referral'] ?? null;
    $isNewContact = !val('SELECT id FROM contacts WHERE workspace_id = ? AND wa_id = ?', [$ws, $from]);
    $contactId = upsert_contact($ws, $from, $names[$from] ?? null, $referral ? 'ctwa_ad' : 'inbound');
    $conv = get_conversation($ws, (int)$acct['id'], $contactId);
    $wsRow = row('SELECT * FROM workspaces WHERE id = ?', [$ws]) ?: [];

    $type = (string)($m['type'] ?? 'text');
    $nfmReply = $m['interactive']['nfm_reply']['response_json'] ?? null;
    $body = match ($type) {
        'text' => $m['text']['body'] ?? '',
        'button' => $m['button']['text'] ?? '',
        'interactive' => $nfmReply
            ? ('📋 Form submitted: ' . implode(', ', array_filter(array_map(fn($k, $v) => in_array($k, ['flow_token', 'flow_kind'], true) ? '' : "$k: $v", array_keys(json_decode((string)$nfmReply, true) ?: []), array_values(json_decode((string)$nfmReply, true) ?: [])))))
            : ($m['interactive']['button_reply']['title'] ?? ($m['interactive']['list_reply']['title'] ?? '')),
        'order' => '🛍️ Cart submitted (' . count($m['order']['product_items'] ?? []) . ' item(s))',
        'image', 'video', 'document' => $m[$type]['caption'] ?? ($m[$type]['filename'] ?? ''),
        'audio' => !empty($m['audio']['voice']) ? 'Voice note' : 'Audio',
        'sticker' => 'Sticker',
        'location' => trim(($m['location']['name'] ?? '') . ' ' . ($m['location']['latitude'] ?? '') . ',' . ($m['location']['longitude'] ?? '')),
        'reaction' => $m['reaction']['emoji'] ?? '',
        default => '',
    };
    $ts = isset($m['timestamp']) ? date('Y-m-d H:i:s', (int)$m['timestamp']) : date('Y-m-d H:i:s');
    $origMime = isset($m[$type]['mime_type']) ? mb_substr((string)$m[$type]['mime_type'], 0, 100) : null;
    $origFile = isset($m[$type]['filename']) ? mb_substr((string)$m[$type]['filename'], 0, 255) : null;

    q('INSERT INTO messages (conversation_id, direction, type, body, wamid, status, media_mime, media_filename, payload, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$conv['id'], 'in', $type, $body, $wamid, 'received', $origMime, $origFile, json_encode($m, JSON_UNESCAPED_UNICODE), $ts]);
    $msgId = (int)db()->lastInsertId();

    q('UPDATE conversations SET
        last_preview = IF(last_message_at IS NULL OR last_message_at <= ?, ?, last_preview),
        last_message_at = GREATEST(COALESCE(last_message_at, ?), ?),
        last_inbound_at = GREATEST(COALESCE(last_inbound_at, ?), ?),
        unread = unread + 1 WHERE id = ?',
        [$ts, preview_of($type, $body), $ts, $ts, $ts, $ts, $conv['id']]);

    // Round-robin auto-assignment for unassigned chats if enabled
    if (empty($conv['assigned_user_id']) && ($wsRow['assignment_mode'] ?? '') === 'round_robin') {
        assign_conversation($ws, (int)$conv['id']);
    }

    // Eagerly cache inbound customer media
    if (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true) && !empty($m[$type]['id'])) {
        try { fetch_and_cache_inbound_media($ws, $acct, $msgId, (string)$m[$type]['id'], $origFile); } catch (Throwable $e) {}
    }

    // Click-to-WhatsApp ad referral: open 72-hour Free Entry Point window & enrich Campaign/Ad Set tags
    $isCtwaEntry = false;
    if ($referral) {
        $isCtwaEntry = true;
        $adSourceId = mb_substr((string)($referral['source_id'] ?? ''), 0, 60);
        $adHeadline = mb_substr((string)($referral['headline'] ?? ''), 0, 255);
        // Open 72h CTWA Free Entry Point window from entry/reply
        q('UPDATE conversations SET fep_expires_at = DATE_ADD(NOW(), INTERVAL 72 HOUR) WHERE id = ?', [$conv['id']]);
        if (empty($conv['ad_source_id'])) {
            q('UPDATE conversations SET ad_source_type = ?, ad_source_id = ?, ad_source_url = ?, ad_headline = ?, ad_body = ?, ctwa_clid = ? WHERE id = ?', [
                mb_substr((string)($referral['source_type'] ?? ''), 0, 30),
                $adSourceId,
                mb_substr((string)($referral['source_url'] ?? ''), 0, 500),
                $adHeadline,
                (string)($referral['body'] ?? ''),
                mb_substr((string)($referral['ctwa_clid'] ?? ''), 0, 255),
                $conv['id'],
            ]);
        }
        if ($adSourceId !== '') {
            modify_contact_tag($contactId, 'ad:' . $adSourceId, true);
            $enriched = enrich_ctwa_ad($ws, $adSourceId);
            if ($enriched) {
                q('UPDATE contacts SET ad_campaign_name = COALESCE(?, ad_campaign_name), ad_set_name = COALESCE(?, ad_set_name), ad_name = COALESCE(?, ad_name) WHERE id = ?',
                    [$enriched['campaign_name'], $enriched['adset_name'], $enriched['ad_name'], $contactId]);
                if (!empty($enriched['campaign_name'])) modify_contact_tag($contactId, 'campaign:' . mb_substr($enriched['campaign_name'], 0, 40), true);
            }
        }
    }

    // Immediate STOP / Opt-out handling: end all workflows, mark opted_out, increment broadcast optouts, log audit
    if (($type === 'text' || $type === 'button') && preg_match('/^\s*(stop|unsubscribe|opt ?out)\s*$/i', $body)) {
        record_consent($ws, $contactId, false, 'WhatsApp STOP reply', $body);
        workflow_stop_all_for_contact($ws, $contactId, 'stopped');
        $recentBr = row(
            "SELECT r.id, r.broadcast_id FROM broadcast_recipients r JOIN broadcasts b ON b.id = r.broadcast_id
             WHERE b.workspace_id = ? AND r.contact_id = ? AND r.status = 'sent' AND b.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
             ORDER BY r.id DESC LIMIT 1",
            [$ws, $contactId]
        );
        if ($recentBr) q('UPDATE broadcasts SET optouts = optouts + 1 WHERE id = ?', [$recentBr['broadcast_id']]);
        automation_log($ws, null, $contactId, 'stop_received', 'ok', 'Marked opted out and ended active workflows');
        return;
    }

    q("UPDATE contacts SET opt_in_source = COALESCE(opt_in_source, 'started chat') WHERE id = ?", [$contactId]);

    // Refresh contact & conv after enrichments
    $contact = row('SELECT * FROM contacts WHERE id = ?', [$contactId]) ?: [];
    $conv = row('SELECT * FROM conversations WHERE id = ?', [$conv['id']]) ?: $conv;

    // Persist standalone WhatsApp Flow submission fields even if outside an active workflow
    if ($nfmReply && empty($conv['active_workflow_run_id'])) {
        $ans = json_decode((string)$nfmReply, true) ?: [];
        apply_flow_answers_to_contact($ws, $contactId, $ans);
        $contact = row('SELECT * FROM contacts WHERE id = ?', [$contactId]) ?: $contact;
    }

    // Broadcast reply attribution + optional Broadcast Reply Workflow trigger
    $recentBcRec = row(
        "SELECT r.id AS rid, b.id AS bid, b.reply_workflow_id, b.reply_keyword
         FROM broadcast_recipients r JOIN broadcasts b ON b.id = r.broadcast_id
         WHERE b.workspace_id = ? AND r.contact_id = ? AND r.status = 'sent' AND b.created_at >= DATE_SUB(NOW(), INTERVAL 72 HOUR)
         ORDER BY r.id DESC LIMIT 1",
        [$ws, $contactId]
    );
    if ($recentBcRec) {
        $marked = q('UPDATE broadcast_recipients SET replied_at = NOW() WHERE id = ? AND replied_at IS NULL', [$recentBcRec['rid']])->rowCount();
        if ($marked) q('UPDATE broadcasts SET replied = replied + 1 WHERE id = ?', [$recentBcRec['bid']]);
        if (!empty($recentBcRec['reply_workflow_id']) && empty($conv['active_workflow_run_id'])) {
            $rkw = trim((string)($recentBcRec['reply_keyword'] ?? ''));
            if ($rkw === '' || text_matches_keywords($body, $rkw)) {
                $bwf = row('SELECT * FROM workflows WHERE id = ? AND workspace_id = ?', [(int)$recentBcRec['reply_workflow_id'], $ws]);
                if ($bwf) {
                    workflow_start($ws, $bwf, $acct, $conv, $contact);
                    return;
                }
            }
        }
    }

    // 1) Continue active workflow run if conversation is currently in one
    if (!empty($conv['active_workflow_run_id'])) {
        if (workflow_handle_inbound($ws, $acct, $conv, $contact, $m, $body)) return;
    }

    // 2) Native WhatsApp Catalog cart submitted outside an active workflow -> create cart & start B2C order flow or prompt address
    if ($type === 'order' && !empty($m['order']['product_items'])) {
        $added = [];
        foreach ($m['order']['product_items'] as $pi) {
            $sku = (string)($pi['product_retailer_id'] ?? 'ITEM');
            $prod = row('SELECT name, price FROM products WHERE workspace_id = ? AND sku = ?', [$ws, $sku]);
            $added[] = ['sku' => $sku, 'name' => $prod['name'] ?? $sku, 'qty' => max(1, (int)($pi['quantity'] ?? 1)), 'price' => (float)($pi['item_price'] ?? ($prod['price'] ?? 0))];
        }
        cart_merge_items($ws, (int)$conv['id'], $contactId, $added, false);
        $flows = rows("SELECT * FROM workflows WHERE workspace_id = ? AND kind = 'b2c_order'
            AND status IN ('live','test') ORDER BY (status = 'test') DESC, id", [$ws]);
        foreach ($flows as $flow) {
            if (workflow_start($ws, $flow, $acct, $conv, $contact)) return;
        }
    }

    // 3) Check Click-to-WhatsApp Ad Lead workflows & automations first (including pre-filled ad greeting text)
    $trimmedBody = trim($body);
    if ($isCtwaEntry) {
        $adText = trim(($conv['ad_headline'] ?? '') . ' ' . ($conv['ad_body'] ?? '') . ' ' . ($conv['ad_source_id'] ?? '') . ' ' . ($contact['ad_campaign_name'] ?? '') . ' ' . ($contact['ad_set_name'] ?? '') . ' ' . $trimmedBody);
        $startedWf = workflow_match_and_start($ws, $acct, $conv, $contact, 'ctwa_ad', $adText);
        automation_fire_event($ws, 'ctwa_lead', $contact, ['acct' => $acct, 'conv' => $conv, 'text' => $trimmedBody]);
        if ($startedWf || val('SELECT active_workflow_run_id FROM conversations WHERE id = ?', [$conv['id']])) return;
    }

    // 4) Check Keyword workflows & automations (using phrase-contains scoring)
    if ($trimmedBody !== '') {
        if (workflow_match_and_start($ws, $acct, $conv, $contact, 'keyword', $trimmedBody)) return;
        if (automation_fire_event($ws, 'keyword', $contact, ['text' => $trimmedBody, 'acct' => $acct, 'conv' => $conv]) > 0) return;
    }

    // 5) Outside business hours away message (at most once every 12h per conversation)
    if (!empty($wsRow['away_message']) && !is_business_open($wsRow)) {
        $recentlySent = !empty($conv['away_sent_at']) && (time() - strtotime((string)$conv['away_sent_at'])) < 43200;
        if (!$recentlySent) {
            q('UPDATE conversations SET away_sent_at = NOW() WHERE id = ?', [$conv['id']]);
            queue_send([
                'workspace_id' => $ws,
                'wa_account_id' => (int)$acct['id'],
                'contact_id' => $contactId,
                'conversation_id' => (int)$conv['id'],
                'idempotency_key' => 'away-' . $conv['id'] . '-' . floor(time() / 43200),
                'priority' => 2,
                'msg_type' => 'text',
                'payload' => ['body' => (string)$wsRow['away_message']],
                'category' => 'service',
            ]);
            process_outbound_queue(5, 8);
            automation_log($ws, null, $contactId, 'after_hours', 'ok', 'Sent away message outside business hours');
        }
    }
}

function handle_status(int $acctId, array $s): void
{
    $wamid = (string)($s['id'] ?? '');
    $status = (string)($s['status'] ?? '');
    $rank = ['sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];
    if ($wamid === '' || !isset($rank[$status])) return;

    $cur = row('SELECT id, status FROM messages WHERE wamid = ? FOR UPDATE', [$wamid]);
    if (!$cur) {
        // Meta may report delivery before the sender commits the outbound row.
        // Bound the retry window because this number may also send outside LeadWave.
        $timestamp = (int)($s['timestamp'] ?? 0);
        if ($timestamp >= time() - 600 && $timestamp <= time() + 60) {
            throw new RuntimeException('Message receipt arrived before its outbound row; retry requested.');
        }
        return;
    }

    $err = null;
    if (!empty($s['errors'][0])) {
        $e = $s['errors'][0];
        $err = mb_substr(trim(($e['title'] ?? '') . ' ' . ($e['error_data']['details'] ?? '')) . ' (' . ($e['code'] ?? '') . ')', 0, 500);
    }

    // Capture exact Meta billing category & billable flag when delivered/sent
    $pricing = $s['pricing'] ?? null;
    if (is_array($pricing) && (isset($pricing['billable']) || isset($pricing['type']))) {
        $billable = isset($pricing['billable']) ? (int)(bool)$pricing['billable'] : (int)($pricing['type'] === 'regular');
        $pcat = strtolower((string)($pricing['category'] ?? 'service'));
        $cost = $billable ? estimate_msg_cost($acctId, $pcat, null, $s['recipient_id'] ?? null) : 0.0;
        q('UPDATE messages SET billable = ?, pricing_category = ?, estimated_cost_inr = ? WHERE wamid = ?', [$billable, $pcat, $cost, $wamid]);
    }

    if ($rank[$status] <= ($rank[$cur['status']] ?? 0)) return;
    q('UPDATE messages SET status = ?, error_text = ? WHERE id = ?', [$status, $err, $cur['id']]);
    if ($status === 'failed') {
        $br = row('SELECT id, broadcast_id, status FROM broadcast_recipients WHERE wamid = ? FOR UPDATE', [$wamid]);
        if ($br && $br['status'] !== 'failed') {
            q("UPDATE broadcast_recipients SET status = 'failed', error_text = ? WHERE id = ?", [$err, $br['id']]);
            q('UPDATE broadcasts SET failed = failed + 1, sent = GREATEST(0, sent - 1) WHERE id = ?', [$br['broadcast_id']]);
        }
    } elseif ($cur['status'] === 'failed' && in_array($status, ['delivered', 'read'], true)) {
        q("UPDATE broadcasts b JOIN broadcast_recipients r ON r.broadcast_id = b.id
            SET b.failed = GREATEST(0, b.failed - 1), b.sent = b.sent + 1, r.status = 'sent', r.error_text = NULL
            WHERE r.wamid = ? AND r.status = 'failed'", [$wamid]);
    }
}

<?php
declare(strict_types=1);

/*
 * Event & Scheduled Automations Engine + One-Click Client Starter Pack (lib/AutomationEngine.php)
 */

function automation_log(int $wsId, ?int $autoId, ?int $contactId, string $trigger, string $result, ?string $detail = null): void
{
    try {
        q('INSERT INTO automation_logs (workspace_id, automation_id, contact_id, trigger_type, result, detail) VALUES (?,?,?,?,?,?)', [
            $wsId, $autoId, $contactId, mb_substr($trigger, 0, 40), $result, $detail ? mb_substr($detail, 0, 500) : null,
        ]);
    } catch (Throwable $e) {}
}

/** Fire event-driven automations ('ctwa_lead', 'keyword', 'tag_added', 'payment_received', 'payment_failed', 'order_status'). */
function automation_fire_event(int $wsId, string $triggerType, array $contact, array $ctx = []): int
{
    if (!empty($ctx['_from_automation'])) return 0; // Loop guard: an automation cannot recursively trigger another automation
    $rules = rows('SELECT * FROM automations WHERE workspace_id = ? AND is_active = 1 AND trigger_type = ? ORDER BY id ASC', [$wsId, $triggerType]);
    if (!$rules) return 0;

    $acct = $ctx['acct'] ?? wa_account($wsId);
    $ws = row('SELECT * FROM workspaces WHERE id = ?', [$wsId]) ?: [];
    $executed = 0;

    foreach ($rules as $rule) {
        $rid = (int)$rule['id'];
        $tcfg = json_decode((string)($rule['trigger_config_json'] ?? ''), true) ?: [];
        $cond = json_decode((string)($rule['conditions_json'] ?? ''), true) ?: [];
        $acfg = json_decode((string)($rule['action_config_json'] ?? ''), true) ?: [];

        // Match trigger specifics
        if ($triggerType === 'keyword' && !empty($tcfg['keywords'])) {
            $inText = trim((string)($ctx['text'] ?? ''));
            if (!text_matches_keywords($inText, (string)$tcfg['keywords'])) continue;
        }
        if ($triggerType === 'ctwa_lead' && !empty($tcfg['keywords'])) {
            $adText = trim(($ctx['conv']['ad_headline'] ?? '') . ' ' . ($ctx['conv']['ad_source_id'] ?? '') . ' ' . ($ctx['text'] ?? ''));
            $kwStr = (string)$tcfg['keywords'];
            if (!text_matches_keywords($adText, $kwStr)) {
                $subHit = false;
                foreach (explode(',', $kwStr) as $rawKw) {
                    $kw = trim($rawKw);
                    if ($kw !== '' && stripos($adText, $kw) !== false) { $subHit = true; break; }
                }
                if (!$subHit) continue;
            }
        }
        if ($triggerType === 'order_status' && !empty($tcfg['order_status'])) {
            if (($ctx['order']['order_status'] ?? '') !== $tcfg['order_status']) continue;
        }
        if ($triggerType === 'tag_added' && !empty($tcfg['tag'])) {
            if (strcasecmp((string)($ctx['tag'] ?? ''), (string)$tcfg['tag']) !== 0) continue;
        }

        // Optional conditions (customer_type, required_tag)
        if (!empty($cond['customer_type']) && ($contact['customer_type'] ?? '') !== $cond['customer_type']) {
            automation_log($wsId, $rid, (int)$contact['id'], $triggerType, 'skipped', 'Customer type condition not met');
            continue;
        }
        if (!empty($cond['has_tag'])) {
            $tags = array_map('trim', explode(',', (string)($contact['tags'] ?? '')));
            if (!in_array($cond['has_tag'], $tags, true)) continue;
        }

        $act = (string)$rule['action_type'];
        $conv = $acct ? ($ctx['conv'] ?? get_conversation($wsId, (int)$acct['id'], (int)$contact['id'])) : null;

        // Support multi-action chains (acfg.actions = [{type, ...}, ...]) as well as single-action rules
        $stepsToRun = (!empty($acfg['actions']) && is_array($acfg['actions']))
            ? $acfg['actions']
            : [array_merge($acfg, ['type' => $act])];

        try {
            foreach ($stepsToRun as $stepIdx => $scfg) {
                $sAct = (string)($scfg['type'] ?? $act);
                if ($sAct === 'start_workflow' && $acct && $conv && !empty($scfg['workflow_id'])) {
                    $wf = row('SELECT * FROM workflows WHERE id = ? AND workspace_id = ?', [(int)$scfg['workflow_id'], $wsId]);
                    if ($wf) {
                        workflow_start($wsId, $wf, $acct, $conv, $contact);
                        automation_log($wsId, $rid, (int)$contact['id'], $triggerType, 'ok', 'Started flow: ' . $wf['name']);
                    }
                } elseif ($sAct === 'send_template' && $acct && $conv && !empty($scfg['template_id'])) {
                    $tpl = row("SELECT * FROM templates WHERE id = ? AND status = 'APPROVED'", [(int)$scfg['template_id']]);
                    if ($tpl) {
                        $extra = [];
                        if (!empty($ctx['order'])) {
                            $extra['{order_number}'] = (string)$ctx['order']['order_number'];
                            $extra['{order_total}'] = '₹' . number_format((float)$ctx['order']['total'], 0);
                            $extra['{order_status}'] = ucfirst((string)$ctx['order']['order_status']);
                        }
                        $varsList = is_array($scfg['vars'] ?? null)
                            ? $scfg['vars']
                            : array_filter(array_map('trim', explode('|', (string)($scfg['vars'] ?? '{first_name}'))));
                        $params = resolve_template_vars($varsList ?: ['{first_name}'], $contact, $extra);
                        queue_send([
                            'workspace_id' => $wsId,
                            'wa_account_id' => (int)$acct['id'],
                            'contact_id' => (int)$contact['id'],
                            'conversation_id' => (int)$conv['id'],
                            'idempotency_key' => 'auto-' . $rid . '-' . $stepIdx . '-' . $contact['id'] . '-' . floor(time() / 60),
                            'priority' => 2,
                            'msg_type' => 'template',
                            'payload' => [
                                'template_id' => (int)$tpl['id'],
                                'template' => template_payload($tpl, $params),
                                'display_body' => template_display_body($tpl, $params),
                                'template_name' => $tpl['name'],
                            ],
                            'category' => strtolower((string)($tpl['category'] ?: 'utility')),
                            'automation_id' => $rid,
                        ]);
                        process_outbound_queue(5, 8);
                        automation_log($wsId, $rid, (int)$contact['id'], $triggerType, 'ok', 'Sent template: ' . $tpl['name']);
                    }
                } elseif ($sAct === 'send_text' && $acct && $conv && !empty($scfg['text'])) {
                    $extra = [];
                    if (!empty($ctx['order'])) {
                        $extra['{order_number}'] = (string)$ctx['order']['order_number'];
                        $extra['{order_total}'] = '₹' . number_format((float)$ctx['order']['total'], 0);
                        $extra['{order_status}'] = ucfirst((string)$ctx['order']['order_status']);
                    }
                    $msg = resolve_template_vars([(string)$scfg['text']], $contact, $extra)[0];
                    queue_send([
                        'workspace_id' => $wsId,
                        'wa_account_id' => (int)$acct['id'],
                        'contact_id' => (int)$contact['id'],
                        'conversation_id' => (int)$conv['id'],
                        'idempotency_key' => 'autotxt-' . $rid . '-' . $stepIdx . '-' . $contact['id'] . '-' . floor(time() / 60),
                        'priority' => 2,
                        'msg_type' => 'text',
                        'payload' => ['body' => $msg],
                        'fallback_template_id' => !empty($scfg['fallback_template_id']) ? (int)$scfg['fallback_template_id'] : null,
                        'fallback_params' => ['{first_name}'],
                        'category' => 'service',
                        'automation_id' => $rid,
                    ]);
                    process_outbound_queue(5, 8);
                    automation_log($wsId, $rid, (int)$contact['id'], $triggerType, 'ok', 'Sent message');
                } elseif ($sAct === 'add_tag' && !empty($scfg['tag'])) {
                    modify_contact_tag((int)$contact['id'], (string)$scfg['tag'], true);
                    automation_log($wsId, $rid, (int)$contact['id'], $triggerType, 'ok', 'Added tag: ' . $scfg['tag']);
                } elseif ($sAct === 'assign_agent' && $conv) {
                    $uid = assign_conversation($wsId, (int)$conv['id'], !empty($scfg['user_id']) ? (int)$scfg['user_id'] : null);
                    automation_log($wsId, $rid, (int)$contact['id'], $triggerType, 'ok', 'Assigned chat to user #' . (int)$uid);
                } elseif ($sAct === 'alert_rep' && $acct && $conv) {
                    send_rep_whatsapp_alert($ws, $acct, $contact, $conv, (string)($scfg['note'] ?? "Triggered by {$rule['name']}"));
                    automation_log($wsId, $rid, (int)$contact['id'], $triggerType, 'ok', 'Sent WhatsApp rep alert');
                } elseif ($sAct === 'sync_sheets') {
                    $cf = contact_custom($contact);
                    $res = sheets_sync_row($wsId, $scfg['sheet'] ?? 'leads', array_merge([
                        'date' => date('Y-m-d H:i:s'),
                        'name' => $contact['name'] ?? '',
                        'phone' => '+' . $contact['wa_id'],
                        'city' => $contact['city'] ?? '',
                        'customer_type' => strtoupper((string)($contact['customer_type'] ?? '')),
                        'tags' => $contact['tags'] ?? '',
                        'ad_source_id' => $conv['ad_source_id'] ?? '',
                        'ad_headline' => $conv['ad_headline'] ?? '',
                        'campaign' => $contact['ad_campaign_name'] ?? '',
                        'adset' => $contact['ad_set_name'] ?? '',
                    ], $cf));
                    automation_log($wsId, $rid, (int)$contact['id'], $triggerType, $res['ok'] ? 'ok' : 'failed', $res['ok'] ? 'Synced row to Google Sheets' : $res['error']);
                }
            }

            q('UPDATE automations SET runs_count = runs_count + 1, last_run_at = NOW() WHERE id = ?', [$rid]);
            $executed++;
        } catch (Throwable $e) {
            automation_log($wsId, $rid, (int)$contact['id'], $triggerType, 'failed', $e->getMessage());
        }
    }

    return $executed;
}

/**
 * Cron-driven automations (runs every minute via cli/worker.php):
 * 1. Abandoned-cart 2h and 24h recovery nudges (stops immediately if ordered or opted out)
 * 2. Timed follow-up drips (e.g. Day 2 & Day 5 B2B no-reply follow-ups)
 * 3. Daily morning owner summary on WhatsApp
 */
function automation_tick_cron(): array
{
    $counts = ['cart_2h' => 0, 'cart_24h' => 0, 'flow_2h' => 0, 'flow_24h' => 0, 'drips' => 0, 'summaries' => 0];

    // 1A) 2-hour abandoned cart reminder (inside open 24h window)
    $carts2h = rows(
        "SELECT ct.*, c.wa_id, c.name, c.opted_in, cv.wa_account_id, cv.last_inbound_at
         FROM carts ct JOIN contacts c ON c.id = ct.contact_id JOIN conversations cv ON cv.id = ct.conversation_id
         WHERE ct.status = 'active' AND ct.subtotal > 0 AND ct.reminded_2h_at IS NULL
           AND ct.updated_at <= DATE_SUB(NOW(), INTERVAL 2 HOUR)
           AND ct.updated_at >= DATE_SUB(NOW(), INTERVAL 22 HOUR)
         LIMIT 25"
    );
    foreach ($carts2h as $cart) {
        q('UPDATE carts SET reminded_2h_at = NOW() WHERE id = ?', [$cart['id']]);
        if (empty($cart['opted_in'])) {
            automation_log((int)$cart['workspace_id'], null, (int)$cart['contact_id'], 'inactivity_2h', 'skipped', 'Contact opted out');
            continue;
        }
        // Skip if contact already completed an order after cart update
        $recentOrd = val('SELECT id FROM orders WHERE contact_id = ? AND created_at >= ?', [$cart['contact_id'], $cart['updated_at']]);
        if ($recentOrd) { q("UPDATE carts SET status = 'checked_out' WHERE id = ?", [$cart['id']]); continue; }

        $acct = wa_account((int)$cart['workspace_id'], (int)$cart['wa_account_id']);
        if (!$acct) continue;
        $first = trim(explode(' ', (string)$cart['name'])[0] ?? '') ?: 'there';
        $msg = "Hi $first! Your basket (₹" . number_format((float)$cart['subtotal'], 0) . ") is still saved and ready. Reply *ORDER* or tap Checkout above if you'd like us to dispatch it today!";
        queue_send([
            'workspace_id' => (int)$cart['workspace_id'],
            'wa_account_id' => (int)$acct['id'],
            'contact_id' => (int)$cart['contact_id'],
            'conversation_id' => (int)$cart['conversation_id'],
            'idempotency_key' => 'cart2h-' . $cart['id'] . '-' . strtotime((string)$cart['updated_at']),
            'priority' => 4,
            'msg_type' => 'text',
            'payload' => ['body' => $msg],
            'category' => 'marketing',
        ]);
        automation_log((int)$cart['workspace_id'], null, (int)$cart['contact_id'], 'inactivity_2h', 'ok', 'Queued 2h cart recovery reminder');
        $counts['cart_2h']++;
    }

    // 1B) 24-hour final cart reminder (falls back to approved cart/followup template when 24h window closes)
    $carts24h = rows(
        "SELECT ct.*, c.wa_id, c.name, c.opted_in, cv.wa_account_id, cv.last_inbound_at
         FROM carts ct JOIN contacts c ON c.id = ct.contact_id JOIN conversations cv ON cv.id = ct.conversation_id
         WHERE ct.status = 'active' AND ct.subtotal > 0 AND ct.reminded_2h_at IS NOT NULL AND ct.reminded_24h_at IS NULL
           AND ct.updated_at <= DATE_SUB(NOW(), INTERVAL 23 HOUR)
           AND ct.updated_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR)
         LIMIT 25"
    );
    foreach ($carts24h as $cart) {
        q("UPDATE carts SET reminded_24h_at = NOW(), status = 'abandoned' WHERE id = ?", [$cart['id']]);
        if (empty($cart['opted_in'])) continue;
        $recentOrd = val('SELECT id FROM orders WHERE contact_id = ? AND created_at >= ?', [$cart['contact_id'], $cart['updated_at']]);
        if ($recentOrd) continue;

        $acct = wa_account((int)$cart['workspace_id'], (int)$cart['wa_account_id']);
        if (!$acct) continue;
        $fbTpl = row("SELECT id FROM templates WHERE wa_account_id = ? AND status = 'APPROVED' AND (name LIKE '%cart%' OR name LIKE '%order%' OR name LIKE '%followup%') LIMIT 1", [$acct['id']]);
        $first = trim(explode(' ', (string)$cart['name'])[0] ?? '') ?: 'there';
        queue_send([
            'workspace_id' => (int)$cart['workspace_id'],
            'wa_account_id' => (int)$acct['id'],
            'contact_id' => (int)$cart['contact_id'],
            'conversation_id' => (int)$cart['conversation_id'],
            'idempotency_key' => 'cart24h-' . $cart['id'] . '-' . strtotime((string)$cart['updated_at']),
            'priority' => 5,
            'msg_type' => 'text',
            'payload' => ['body' => "Hi $first, last reminder—your items (₹" . number_format((float)$cart['subtotal'], 0) . ") are still reserved. Reply *ORDER* anytime to complete checkout!"],
            'fallback_template_id' => $fbTpl ? (int)$fbTpl['id'] : null,
            'fallback_params' => [$first],
            'category' => 'marketing',
        ]);
        automation_log((int)$cart['workspace_id'], null, (int)$cart['contact_id'], 'inactivity_24h', 'ok', 'Queued 24h final cart recovery reminder');
        $counts['cart_24h']++;
    }

    // 1C) 2-hour quiet-chat reminder for mid-flow conversations without a saved cart
    $flows2h = rows(
        "SELECT wr.*, wf.kind AS wf_kind, wf.name AS wf_name, c.wa_id, c.name, c.opted_in, c.opted_out_at, cv.wa_account_id, cv.last_inbound_at
         FROM workflow_runs wr
         JOIN workflows wf ON wf.id = wr.workflow_id
         JOIN contacts c ON c.id = wr.contact_id
         JOIN conversations cv ON cv.id = wr.conversation_id
         WHERE wr.status IN ('waiting_reply','waiting_flow','waiting_payment')
           AND wr.reminded_2h_at IS NULL
           AND wr.updated_at <= DATE_SUB(NOW(), INTERVAL 2 HOUR)
           AND wr.updated_at >= DATE_SUB(NOW(), INTERVAL 22 HOUR)
           AND (cv.bot_paused_until IS NULL OR cv.bot_paused_until <= NOW())
         LIMIT 25"
    );
    foreach ($flows2h as $run) {
        q('UPDATE workflow_runs SET reminded_2h_at = NOW() WHERE id = ?', [$run['id']]);
        if (!empty($run['opted_out_at']) || !window_open($run['last_inbound_at'])) continue;
        if (!empty($run['last_inbound_at']) && strtotime((string)$run['last_inbound_at']) > time() - 7200) continue;
        $recentOrd = val('SELECT id FROM orders WHERE contact_id = ? AND created_at >= ?', [$run['contact_id'], $run['started_at']]);
        if ($recentOrd) continue;
        $hasActiveCart = val("SELECT id FROM carts WHERE conversation_id = ? AND status = 'active' AND subtotal > 0", [$run['conversation_id']]);
        if ($hasActiveCart) continue;

        $acct = wa_account((int)$run['workspace_id'], (int)$run['wa_account_id']);
        if (!$acct) continue;
        $first = trim(explode(' ', (string)$run['name'])[0] ?? '') ?: 'there';
        if ($run['status'] === 'waiting_payment') {
            $msg = "Hi $first! Just checking in—your order is ready to confirm. Tap *Pay Online (UPI)* or *Cash on Delivery* above anytime, or reply here if you need help!";
        } elseif (($run['wf_kind'] ?? '') === 'b2b_lead') {
            $msg = "Hi $first! Still exploring bulk pricing or our wholesale rate card? Reply with your requirements anytime and our team will assist right away.";
        } else {
            $msg = "Hi $first! Just checking in—if you'd like to continue where we left off, tap an option above or reply here anytime!";
        }
        queue_send([
            'workspace_id' => (int)$run['workspace_id'],
            'wa_account_id' => (int)$acct['id'],
            'contact_id' => (int)$run['contact_id'],
            'conversation_id' => (int)$run['conversation_id'],
            'idempotency_key' => 'flow2h-' . $run['id'],
            'priority' => 4,
            'msg_type' => 'text',
            'payload' => ['body' => $msg],
            'category' => 'service',
            'workflow_run_id' => (int)$run['id'],
        ]);
        automation_log((int)$run['workspace_id'], null, (int)$run['contact_id'], 'flow_inactivity_2h', 'ok', 'Sent 2h quiet-chat reminder (' . ($run['wf_name'] ?? 'flow') . ')');
        $counts['flow_2h']++;
    }

    // 1D) 24-hour final quiet-chat reminder (falls back to approved template when 24h window closes)
    $flows24h = rows(
        "SELECT wr.*, wf.kind AS wf_kind, wf.name AS wf_name, c.wa_id, c.name, c.opted_in, c.opted_out_at, cv.wa_account_id, cv.last_inbound_at
         FROM workflow_runs wr
         JOIN workflows wf ON wf.id = wr.workflow_id
         JOIN contacts c ON c.id = wr.contact_id
         JOIN conversations cv ON cv.id = wr.conversation_id
         WHERE wr.status IN ('waiting_reply','waiting_flow','waiting_payment')
           AND wr.reminded_2h_at IS NOT NULL
           AND wr.reminded_24h_at IS NULL
           AND wr.updated_at <= DATE_SUB(NOW(), INTERVAL 23 HOUR)
           AND wr.updated_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR)
           AND (cv.bot_paused_until IS NULL OR cv.bot_paused_until <= NOW())
         LIMIT 25"
    );
    foreach ($flows24h as $run) {
        q('UPDATE workflow_runs SET reminded_24h_at = NOW() WHERE id = ?', [$run['id']]);
        if (empty($run['opted_in']) || !empty($run['opted_out_at'])) continue;
        if (!empty($run['last_inbound_at']) && strtotime((string)$run['last_inbound_at']) > strtotime((string)$run['reminded_2h_at'])) continue;
        $recentOrd = val('SELECT id FROM orders WHERE contact_id = ? AND created_at >= ?', [$run['contact_id'], $run['started_at']]);
        if ($recentOrd) continue;
        $recentCart = val("SELECT id FROM carts WHERE conversation_id = ? AND status IN ('active','abandoned') AND subtotal > 0 AND updated_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR)", [$run['conversation_id']]);
        if ($recentCart) continue;

        $acct = wa_account((int)$run['workspace_id'], (int)$run['wa_account_id']);
        if (!$acct) continue;
        $fbTpl = row("SELECT id FROM templates WHERE wa_account_id = ? AND status = 'APPROVED' AND (name LIKE '%followup%' OR name LIKE '%reminder%' OR name LIKE '%cart%' OR name LIKE '%order%') LIMIT 1", [$acct['id']]);
        if (!window_open($run['last_inbound_at']) && !$fbTpl) continue;

        $first = trim(explode(' ', (string)$run['name'])[0] ?? '') ?: 'there';
        queue_send([
            'workspace_id' => (int)$run['workspace_id'],
            'wa_account_id' => (int)$acct['id'],
            'contact_id' => (int)$run['contact_id'],
            'conversation_id' => (int)$run['conversation_id'],
            'idempotency_key' => 'flow24h-' . $run['id'],
            'priority' => 5,
            'msg_type' => 'text',
            'payload' => ['body' => "Hi $first, quick follow-up in case you'd still like assistance with your enquiry—reply anytime and we'll pick right up!"],
            'fallback_template_id' => $fbTpl ? (int)$fbTpl['id'] : null,
            'fallback_params' => [$first],
            'category' => 'marketing',
            'workflow_run_id' => (int)$run['id'],
        ]);
        automation_log((int)$run['workspace_id'], null, (int)$run['contact_id'], 'flow_inactivity_24h', 'ok', 'Queued 24h final quiet-chat reminder (' . ($run['wf_name'] ?? 'flow') . ')');
        $counts['flow_24h']++;
    }

    // 2) Drip follow-up rules (trigger_type = 'drip_day', e.g. Day 2 & Day 5 B2B follow-ups if no reply & no order)
    $drips = rows("SELECT * FROM automations WHERE is_active = 1 AND trigger_type = 'drip_day'");
    foreach ($drips as $dr) {
        $wsId = (int)$dr['workspace_id'];
        $tcfg = json_decode((string)($dr['trigger_config_json'] ?? ''), true) ?: [];
        $acfg = json_decode((string)($dr['action_config_json'] ?? ''), true) ?: [];
        $days = max(1, (int)($tcfg['days'] ?? 2));
        $ctype = (string)($tcfg['customer_type'] ?? '');
        $acct = wa_account($wsId);
        if (!$acct) continue;

        $sql = "SELECT c.*, cv.id AS conv_id, cv.last_inbound_at
                FROM contacts c JOIN conversations cv ON cv.contact_id = c.id AND cv.wa_account_id = ?
                WHERE c.workspace_id = ? AND c.opted_in = 1 AND c.last_order_at IS NULL
                  AND cv.created_at <= DATE_SUB(NOW(), INTERVAL $days DAY)
                  AND cv.created_at >= DATE_SUB(NOW(), INTERVAL " . ($days + 2) . " DAY)
                  AND (cv.last_inbound_at IS NULL OR cv.last_inbound_at <= DATE_SUB(NOW(), INTERVAL " . max(1, $days - 1) . " DAY))";
        $p = [$acct['id'], $wsId];
        if (in_array($ctype, ['b2c', 'b2b'], true)) { $sql .= ' AND c.customer_type = ?'; $p[] = $ctype; }
        $sql .= ' LIMIT 25';

        foreach (rows($sql, $p) as $ct) {
            $idem = 'drip-' . $dr['id'] . '-c-' . $ct['id'];
            if (val('SELECT id FROM outbound_queue WHERE idempotency_key = ?', [$idem])) continue;
            $tplId = !empty($acfg['template_id']) ? (int)$acfg['template_id'] : null;
            $text = resolve_template_vars([(string)($acfg['text'] ?? 'Hi {first_name}, checking in on your enquiry—let us know if you need samples or pricing!')], $ct)[0];
            $qid = queue_send([
                'workspace_id' => $wsId,
                'wa_account_id' => (int)$acct['id'],
                'contact_id' => (int)$ct['id'],
                'conversation_id' => (int)$ct['conv_id'],
                'idempotency_key' => $idem,
                'priority' => 6,
                'msg_type' => 'text',
                'payload' => ['body' => $text],
                'fallback_template_id' => $tplId,
                'fallback_params' => ['{first_name}'],
                'category' => 'marketing',
                'automation_id' => (int)$dr['id'],
            ]);
            if ($qid) {
                q('UPDATE automations SET runs_count = runs_count + 1, last_run_at = NOW() WHERE id = ?', [$dr['id']]);
                automation_log($wsId, (int)$dr['id'], (int)$ct['id'], 'drip_day', 'ok', "Queued Day $days follow-up");
                $counts['drips']++;
            }
        }
    }

    // 3) Daily morning owner summary
    $wsList = rows("SELECT * FROM workspaces WHERE status = 'active' AND owner_summary_phone IS NOT NULL AND owner_summary_hour IS NOT NULL");
    foreach ($wsList as $ws) {
        $tz = new DateTimeZone(!empty($ws['timezone']) ? (string)$ws['timezone'] : 'Asia/Kolkata');
        $now = new DateTime('now', $tz);
        $today = $now->format('Y-m-d');
        if ($ws['owner_summary_last_sent'] === $today || (int)$now->format('G') < (int)$ws['owner_summary_hour']) continue;

        $wsId = (int)$ws['id'];
        $acct = wa_account($wsId);
        if (!$acct) continue;

        q('UPDATE workspaces SET owner_summary_last_sent = ? WHERE id = ?', [$today, $wsId]);
        $newLeads = (int)val('SELECT COUNT(*) FROM conversations WHERE workspace_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)', [$wsId]);
        $ordRow = row("SELECT COUNT(*) AS cnt, COALESCE(SUM(total),0) AS rev FROM orders WHERE workspace_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND payment_status IN ('paid','cod_pending')", [$wsId]);
        $unread = (int)val('SELECT COUNT(*) FROM conversations WHERE workspace_id = ? AND unread > 0', [$wsId]);

        $ownerPhone = normalize_phone((string)$ws['owner_summary_phone']);
        $ownerCid = upsert_contact($wsId, $ownerPhone, 'Workspace Owner', 'manual');
        $ownerConv = get_conversation($wsId, (int)$acct['id'], $ownerCid);
        $summary = "☀️ *Daily Summary — {$ws['name']}*\n"
                 . "• New chats (24h): *{$newLeads}*\n"
                 . "• Confirmed orders (24h): *" . (int)$ordRow['cnt'] . "* (₹" . number_format((float)$ordRow['rev'], 0) . ")\n"
                 . "• Unanswered chats waiting: *{$unread}*";
        $fbTpl = row("SELECT id FROM templates WHERE wa_account_id = ? AND status = 'APPROVED' AND name LIKE '%summary%' LIMIT 1", [$acct['id']]);
        queue_send([
            'workspace_id' => $wsId,
            'wa_account_id' => (int)$acct['id'],
            'contact_id' => $ownerCid,
            'conversation_id' => (int)$ownerConv['id'],
            'idempotency_key' => "summary-$wsId-$today",
            'priority' => 3,
            'msg_type' => 'text',
            'payload' => ['body' => $summary],
            'fallback_template_id' => $fbTpl ? (int)$fbTpl['id'] : null,
            'fallback_params' => [$ws['name'], (string)$newLeads, (string)(int)$ordRow['cnt'], number_format((float)$ordRow['rev'], 0), (string)$unread],
            'category' => 'utility',
        ]);
        automation_log($wsId, null, $ownerCid, 'schedule', 'ok', 'Sent morning owner summary');
        $counts['summaries']++;
    }

    return $counts;
}

/** One-Click Starter Pack: installs B2C & B2B Flows, WhatsApp Forms, Business Hours & Standing Automations for a workspace. */
function install_workspace_starter_pack(int $wsId): array
{
    $created = [];
    $acct = wa_account($wsId);

    // 1) Default business hours + away message if unset
    $ws = row('SELECT * FROM workspaces WHERE id = ?', [$wsId]);
    if ($ws && empty($ws['business_hours_json'])) {
        q('UPDATE workspaces SET business_hours_json = ?, away_message = COALESCE(away_message, ?), assignment_mode = ? WHERE id = ?', [
            json_encode(default_business_hours()),
            'Thanks for messaging us! Our team is currently outside working hours (9:30 AM – 7:30 PM) and will reply first thing in the morning.',
            'round_robin',
            $wsId,
        ]);
        $created[] = 'Business hours & away message';
    }

    // 2) WhatsApp Flows (Address & B2B Qualifier)
    foreach (['address', 'b2b_qualifier'] as $kind) {
        if (!val('SELECT id FROM wa_flows WHERE workspace_id = ? AND kind = ?', [$wsId, $kind])) {
            $p = preset_wa_flow_json($kind);
            q('INSERT INTO wa_flows (workspace_id, wa_account_id, name, kind, status, flow_json, field_map_json, cta_text, body_text) VALUES (?,?,?,?,?,?,?,?,?)', [
                $wsId, $acct['id'] ?? null, $p['name'], $kind, 'draft',
                json_encode($p['json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($p['field_map'], JSON_UNESCAPED_UNICODE), $p['cta'], $p['body'],
            ]);
            $created[] = "Form: {$p['name']}";
        }
    }

    // 3) Flow A (B2C Order) & Flow B (B2B Wholesale)
    $wfIds = [];
    foreach (['b2c_order', 'b2b_enquiry'] as $pk) {
        $def = workflow_preset_definition($pk);
        $existing = val('SELECT id FROM workflows WHERE workspace_id = ? AND kind = ?', [$wsId, $def['kind']]);
        if (!$existing) {
            q('INSERT INTO workflows (workspace_id, name, kind, trigger_type, trigger_value, draft_steps_json, published_version, status, updated_at)
               VALUES (?,?,?,?,?,?,1,"live",NOW())', [
                $wsId, $def['name'], $def['kind'], $def['trigger_type'], $def['trigger_value'],
                json_encode($def['steps'], JSON_UNESCAPED_UNICODE),
            ]);
            $wid = (int)db()->lastInsertId();
            q('INSERT INTO workflow_versions (workflow_id, version, steps_json) VALUES (?,1,?)', [$wid, json_encode($def['steps'], JSON_UNESCAPED_UNICODE)]);
            $wfIds[$pk] = $wid;
            $created[] = $def['name'];
        } else {
            $wfIds[$pk] = (int)$existing;
        }
    }

    // 4) Standing Automation Rules
    if (!(int)val('SELECT COUNT(*) FROM automations WHERE workspace_id = ?', [$wsId])) {
        $starterRules = [
            ['CTWA Ad Lead → Sync to Google Sheets & Start B2C Greeting', 'ctwa_lead', [], 'start_workflow', ['workflow_id' => $wfIds['b2c_order']]],
            ['CTWA Ad Lead → Append Row to Leads Sheet', 'ctwa_lead', [], 'sync_sheets', ['sheet' => 'leads']],
            ['Keyword PRICE / RATE → Start B2B Wholesale Flow', 'keyword', ['keywords' => 'PRICE, RATES'], 'start_workflow', ['workflow_id' => $wfIds['b2b_enquiry']]],
            ['B2B Follow-Up Drip — Day 2 (No Reply)', 'drip_day', ['days' => 2, 'customer_type' => 'b2b'], 'send_text', ['text' => 'Hi {first_name}, following up on the wholesale rate card we shared—would you like us to send a sample pack to {city}?']],
            ['B2B Follow-Up Drip — Day 5 (Final Check-in)', 'drip_day', ['days' => 5, 'customer_type' => 'b2b'], 'send_text', ['text' => 'Hi {first_name}, just checking if you need custom bulk pricing for upcoming orders. Reply anytime and our B2B team will help!']],
            ['Order Shipped → Notify Customer on WhatsApp', 'order_status', ['order_status' => 'shipped'], 'send_text', ['text' => '🚚 Great news, {first_name}! Your order *{order_number}* ({order_total}) has been shipped and is on its way to you.']],
            ['Order Delivered → Thank Customer', 'order_status', ['order_status' => 'delivered'], 'send_text', ['text' => '✅ Your order *{order_number}* has been delivered! Thank you for choosing us—reply *ORDER* anytime you need a refill.']],
        ];
        foreach ($starterRules as [$rname, $trig, $tcfg, $act, $acfg]) {
            q('INSERT INTO automations (workspace_id, name, trigger_type, trigger_config_json, action_type, action_config_json, is_active) VALUES (?,?,?,?,?,?,1)', [
                $wsId, $rname, $trig, json_encode($tcfg), $act, json_encode($acfg, JSON_UNESCAPED_UNICODE),
            ]);
        }
        $created[] = count($starterRules) . ' standing automation rules';
    }

    return $created;
}

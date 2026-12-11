<?php
declare(strict_types=1);

/*
 * Visual Workflow Runtime Engine (lib/WorkflowEngine.php)
 * Executes multi-step conversational journeys with version isolation, test-number mode,
 * 24h window fallback, catalog/cart handling, WhatsApp Flows (with automatic chat fallback),
 * Razorpay/COD checkout, Google Sheets + CAPI sync, gentle re-prompting, and human handoff.
 */

function workflow_steps_for_run(array $run): array
{
    $ver = (int)($run['version'] ?? 0);
    if ($ver > 0) {
        $vjson = val('SELECT steps_json FROM workflow_versions WHERE workflow_id = ? AND version = ?', [$run['workflow_id'], $ver]);
        if ($vjson) return json_decode((string)$vjson, true) ?: [];
    }
    $djson = val('SELECT draft_steps_json FROM workflows WHERE id = ?', [$run['workflow_id']]);
    return json_decode((string)$djson, true) ?: [];
}

function workflow_find_step(array $steps, ?string $stepId): ?array
{
    if (!$steps) return null;
    if ($stepId === null || $stepId === '') return $steps[0] ?? null;
    foreach ($steps as $s) {
        if (($s['id'] ?? '') === $stepId) return $s;
    }
    return null;
}

function workflow_stat_inc(int $wfId, string $stepId, string $col): void
{
    if (!in_array($col, ['entered', 'completed', 'dropped'], true) || $stepId === '') return;
    try {
        q("INSERT INTO workflow_step_stats (workflow_id, step_id, $col) VALUES (?, ?, 1)
           ON DUPLICATE KEY UPDATE $col = $col + 1", [$wfId, $stepId]);
    } catch (Throwable $e) {}
}

/** Stop all active workflow runs for a contact (used on STOP opt-out or human handoff). */
function workflow_stop_all_for_contact(int $wsId, int $contactId, string $reason = 'stopped'): void
{
    $active = rows("SELECT * FROM workflow_runs WHERE workspace_id = ? AND contact_id = ? AND status IN ('running','waiting_reply','waiting_flow','waiting_payment','waiting_timer')", [$wsId, $contactId]);
    foreach ($active as $r) {
        if (!empty($r['current_step_id'])) workflow_stat_inc((int)$r['workflow_id'], (string)$r['current_step_id'], 'dropped');
        q("UPDATE workflow_runs SET status = ?, finished_at = NOW(), updated_at = NOW() WHERE id = ?", [$reason, $r['id']]);
        q('UPDATE conversations SET active_workflow_run_id = NULL WHERE id = ? AND active_workflow_run_id = ?', [$r['conversation_id'], $r['id']]);
    }
}

/** Start a workflow for a conversation (respects test_phone mode & prevents duplicate concurrent runs). */
function workflow_start(int $wsId, array $wf, array $acct, array $conv, array $contact, array $initState = []): ?int
{
    // Respect human handoff pause unless manually triggered
    if (!empty($conv['bot_paused_until']) && strtotime((string)$conv['bot_paused_until']) > time() && empty($initState['force'])) {
        return null;
    }
    // Test mode: only run for the configured test phone number
    if (($wf['status'] ?? '') === 'test') {
        $tp = normalize_phone((string)($wf['test_phone'] ?? ''));
        if ($tp === '' || normalize_phone((string)$contact['wa_id']) !== $tp) return null;
    } elseif (($wf['status'] ?? '') !== 'live' && empty($initState['force'])) {
        return null;
    }

    // End any previous active run on this conversation so person is only in one conversation flow at a time
    workflow_stop_all_for_contact($wsId, (int)$contact['id'], 'stopped');

    $ver = ($wf['status'] === 'live' && (int)$wf['published_version'] > 0) ? (int)$wf['published_version'] : 0;
    $steps = $ver > 0
        ? (json_decode((string)val('SELECT steps_json FROM workflow_versions WHERE workflow_id = ? AND version = ?', [$wf['id'], $ver]), true) ?: [])
        : (json_decode((string)$wf['draft_steps_json'], true) ?: []);
    if (!$steps) return null;

    $firstId = (string)($steps[0]['id'] ?? 's1');
    q('INSERT INTO workflow_runs (workspace_id, workflow_id, version, contact_id, conversation_id, current_step_id, state_json, status)
       VALUES (?,?,?,?,?,?,?,?)',
        [$wsId, $wf['id'], $ver, $contact['id'], $conv['id'], $firstId, json_encode($initState, JSON_UNESCAPED_UNICODE), 'running']);
    $runId = (int)db()->lastInsertId();

    q('UPDATE workflows SET entries_count = entries_count + 1 WHERE id = ?', [$wf['id']]);
    q('UPDATE conversations SET active_workflow_run_id = ? WHERE id = ?', [$runId, $conv['id']]);

    workflow_advance($runId, $acct);
    return $runId;
}

/** Format dynamic tokens inside workflow step text ({first_name}, {ad_headline}, {cart_total}, etc.). */
function workflow_render_text(string $tpl, array $ws, array $conv, array $contact): string
{
    $cart = cart_get((int)$ws['id'], (int)$conv['id'], (int)$contact['id']);
    $pricing = cart_pricing($ws, (float)$cart['subtotal']);
    $extra = [
        '{ad_headline}' => (string)($conv['ad_headline'] ?: 'our special offer'),
        '{cart_subtotal}' => '₹' . number_format($pricing['subtotal'], 0),
        '{cart_total}' => '₹' . number_format($pricing['total'], 0),
        '{free_shipping_threshold}' => '₹' . number_format($pricing['threshold'], 0),
        '{below_free_shipping}' => '₹' . number_format($pricing['below_by'], 0),
        '{brand}' => (string)($ws['name'] ?? 'our store'),
    ];
    $res = resolve_template_vars([$tpl], $contact, $extra);
    return $res[0] ?? $tpl;
}

/** Immediate helper to send an interactive/text message cleanly via Queue + instant flush. */
function workflow_dispatch_now(int $wsId, array $acct, array $conv, array $contact, int $runId, string $msgType, array $payload, ?int $fbTplId = null, array $fbParams = []): void
{
    queue_send([
        'workspace_id' => $wsId,
        'wa_account_id' => (int)$acct['id'],
        'contact_id' => (int)$contact['id'],
        'conversation_id' => (int)$conv['id'],
        'idempotency_key' => 'wfr-' . $runId . '-' . bin2hex(random_bytes(6)),
        'priority' => 1,
        'msg_type' => $msgType,
        'payload' => $payload,
        'fallback_template_id' => $fbTplId,
        'fallback_params' => $fbParams,
        'category' => $msgType === 'template' ? 'utility' : 'service',
        'workflow_run_id' => $runId,
    ]);
    process_outbound_queue(10, 12);
}

/** Send internal WhatsApp alert to assigned rep or configured rep_alert_phone (uses Utility template if 24h closed). */
function send_rep_whatsapp_alert(array $ws, array $acct, array $contact, array $conv, string $summaryText): void
{
    $repPhone = normalize_phone((string)($ws['rep_alert_phone'] ?? ''));
    if ($repPhone === '' || strlen($repPhone) < 10) return;
    $wsId = (int)$ws['id'];
    $repContactId = upsert_contact($wsId, $repPhone, 'Sales Rep', 'manual');
    $repConv = get_conversation($wsId, (int)$acct['id'], $repContactId);
    $chatUrl = rtrim((string)cfg('base_url', 'https://leadswave.digital'), '/') . '/inbox.php?c=' . $conv['id'];
    $fullMsg = "🔔 *New Lead Handoff*\nLead: " . ($contact['name'] ?: '+' . $contact['wa_id']) . " (+" . $contact['wa_id'] . ")\n"
             . $summaryText . "\nOpen chat: $chatUrl";

    $fbTpl = row("SELECT id FROM templates WHERE wa_account_id = ? AND status = 'APPROVED' AND name LIKE '%alert%' LIMIT 1", [$acct['id']]);
    queue_send([
        'workspace_id' => $wsId,
        'wa_account_id' => (int)$acct['id'],
        'contact_id' => $repContactId,
        'conversation_id' => (int)$repConv['id'],
        'idempotency_key' => 'rep-alert-' . $conv['id'] . '-' . time(),
        'priority' => 2,
        'msg_type' => 'text',
        'payload' => ['body' => $fullMsg],
        'fallback_template_id' => $fbTpl ? (int)$fbTpl['id'] : null,
        'fallback_params' => [$contact['name'] ?: ('+' . $contact['wa_id']), mb_substr($summaryText, 0, 120)],
        'category' => 'utility',
    ]);
    process_outbound_queue(5, 8);
}

/** Execute steps sequentially from current_step_id until a waiting step or completion is reached. */
function workflow_advance(int $runId, ?array $acct = null): void
{
    $guard = 0;
    while ($guard++ < 25) {
        $run = row('SELECT * FROM workflow_runs WHERE id = ?', [$runId]);
        if (!$run || !in_array($run['status'], ['running'], true)) return;

        $wsId = (int)$run['workspace_id'];
        $ws = row('SELECT * FROM workspaces WHERE id = ?', [$wsId]);
        $conv = row('SELECT * FROM conversations WHERE id = ?', [$run['conversation_id']]);
        $contact = row('SELECT * FROM contacts WHERE id = ?', [$run['contact_id']]);
        if (!$ws || !$conv || !$contact) return;
        $acct = $acct ?: wa_account($wsId, (int)$conv['wa_account_id']);
        if (!$acct) return;

        $steps = workflow_steps_for_run($run);
        $step = workflow_find_step($steps, $run['current_step_id']);
        if (!$step) {
            q("UPDATE workflow_runs SET status = 'completed', finished_at = NOW(), updated_at = NOW() WHERE id = ?", [$runId]);
            q('UPDATE workflows SET completions_count = completions_count + 1 WHERE id = ?', [$run['workflow_id']]);
            q('UPDATE conversations SET active_workflow_run_id = NULL WHERE id = ? AND active_workflow_run_id = ?', [$conv['id'], $runId]);
            return;
        }

        $sid = (string)$step['id'];
        $stype = (string)($step['type'] ?? 'send_message');
        $state = json_decode((string)($run['state_json'] ?? ''), true) ?: [];
        workflow_stat_inc((int)$run['workflow_id'], $sid, 'entered');

        if ($stype === 'send_message') {
            $text = workflow_render_text((string)($step['text'] ?? ''), $ws, $conv, $contact);
            $tplId = !empty($step['template_id']) ? (int)$step['template_id'] : null;
            $mediaUrl = trim((string)($step['media_url'] ?? ''));

            if ($tplId && !window_open($conv['last_inbound_at'])) {
                $tpl = row("SELECT * FROM templates WHERE id = ? AND status = 'APPROVED'", [$tplId]);
                if ($tpl) {
                    $params = resolve_template_vars((array)($step['template_params'] ?? ['{first_name}']), $contact);
                    workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'template', [
                        'template_id' => (int)$tpl['id'],
                        'template' => template_payload($tpl, $params),
                        'display_body' => template_display_body($tpl, $params),
                        'template_name' => $tpl['name'],
                    ]);
                }
            } else {
                // Resolve local /uploads/ files to send natively via Meta Media API (avoids Hostinger 403 link blocks)
                $localMedia = null;
                if ($mediaUrl !== '') {
                    $baseUrl = rtrim((string)cfg('base_url', 'https://leadswave.digital'), '/');
                    $candidatePath = str_starts_with($mediaUrl, $baseUrl . '/')
                        ? substr($mediaUrl, strlen($baseUrl))
                        : $mediaUrl;
                    $parsedPath = (string)parse_url($candidatePath, PHP_URL_PATH);
                    if (str_starts_with($parsedPath, '/uploads/')) {
                        $relPath = ltrim($parsedPath, '/');
                        $uploadsRoot = realpath(LW_ROOT . '/uploads');
                        $realFile = realpath(LW_ROOT . '/' . $relPath);
                        if ($uploadsRoot && $realFile && is_file($realFile) && str_starts_with($realFile, $uploadsRoot . DIRECTORY_SEPARATOR)) {
                            $ext = strtolower(pathinfo($realFile, PATHINFO_EXTENSION));
                            $mediaMap = [
                                'jpg' => ['image', 'image/jpeg'], 'jpeg' => ['image', 'image/jpeg'],
                                'png' => ['image', 'image/png'], 'webp' => ['image', 'image/webp'],
                                'mp4' => ['video', 'video/mp4'], 'pdf' => ['document', 'application/pdf'],
                            ];
                            if (isset($mediaMap[$ext])) {
                                $localMedia = [
                                    'media_path' => $relPath,
                                    'kind' => $mediaMap[$ext][0],
                                    'mime' => $mediaMap[$ext][1],
                                    'filename' => basename($realFile),
                                ];
                            }
                        }
                    }
                }

                if ($localMedia) {
                    $caption = $text;
                    if (mb_strlen($text) > 1024) {
                        workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', ['body' => $text], $tplId, ['{first_name}']);
                        $caption = '';
                    }
                    workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'media', [
                        'media_path' => $localMedia['media_path'],
                        'kind' => $localMedia['kind'],
                        'mime' => $localMedia['mime'],
                        'filename' => $localMedia['filename'],
                        'caption' => $caption,
                        'display_body' => $caption !== '' ? $caption : $localMedia['filename'],
                    ], $tplId, ['{first_name}']);
                } else {
                    if ($mediaUrl !== '') {
                        $url = str_starts_with($mediaUrl, '/')
                            ? rtrim((string)cfg('base_url', 'https://leadswave.digital'), '/') . $mediaUrl
                            : $mediaUrl;
                        $text = trim($text . "\n📄 " . $url);
                    }
                    workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', ['body' => $text], $tplId, ['{first_name}']);
                }
            }
            workflow_stat_inc((int)$run['workflow_id'], $sid, 'completed');
            workflow_move_next($runId, $step['next'] ?? null);
            continue;
        }

        if ($stype === 'buttons') {
            $body = workflow_render_text((string)($step['text'] ?? 'Choose an option:'), $ws, $conv, $contact);
            $choices = array_values(array_filter((array)($step['choices'] ?? []), fn($c) => trim((string)($c['title'] ?? '')) !== ''));
            if (count($choices) <= 3) {
                $btns = [];
                foreach ($choices as $idx => $ch) {
                    $btns[] = ['type' => 'reply', 'reply' => ['id' => 'wfbtn:' . $idx, 'title' => mb_substr(trim((string)$ch['title']), 0, 20)]];
                }
                $interactive = ['type' => 'button', 'body' => ['text' => $body], 'action' => ['buttons' => $btns]];
            } else {
                $rows = [];
                foreach (array_slice($choices, 0, 10) as $idx => $ch) {
                    $rows[] = ['id' => 'wfbtn:' . $idx, 'title' => mb_substr(trim((string)$ch['title']), 0, 24), 'description' => mb_substr(trim((string)($ch['desc'] ?? '')), 0, 72)];
                }
                $interactive = ['type' => 'list', 'body' => ['text' => $body], 'action' => ['button' => mb_substr((string)($step['button_label'] ?? 'Select option'), 0, 20), 'sections' => [['title' => 'Options', 'rows' => $rows]]]];
            }
            workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'interactive', ['interactive' => $interactive, 'display_body' => $body]);
            q("UPDATE workflow_runs SET status = 'waiting_reply', reprompt_count = 0, updated_at = NOW() WHERE id = ?", [$runId]);
            return;
        }

        if ($stype === 'catalog') {
            $catPayload = build_catalog_interactive(
                $wsId,
                $acct,
                workflow_render_text((string)($step['text'] ?? ''), $ws, $conv, $contact),
                trim((string)($step['category'] ?? ''))
            );
            if ($catPayload) {
                workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'interactive', $catPayload);
                q("UPDATE workflow_runs SET status = 'waiting_reply', reprompt_count = 0, updated_at = NOW() WHERE id = ?", [$runId]);
                return;
            }
            // No products configured yet: skip gracefully
            workflow_move_next($runId, $step['next'] ?? null);
            continue;
        }

        if ($stype === 'wa_flow') {
            $flowRow = !empty($step['flow_id'])
                ? row('SELECT * FROM wa_flows WHERE id = ? AND workspace_id = ?', [(int)$step['flow_id'], $wsId])
                : row('SELECT * FROM wa_flows WHERE workspace_id = ? AND kind = ? ORDER BY id DESC LIMIT 1', [$wsId, $step['flow_kind'] ?? 'address']);

            if ($flowRow && !empty($flowRow['meta_flow_id'])) {
                $body = workflow_render_text((string)($step['text'] ?: ($flowRow['body_text'] ?: 'Please fill in the short form below:')), $ws, $conv, $contact);
                $flowJson = json_decode((string)$flowRow['flow_json'], true) ?: [];
                $firstScreen = (string)($flowJson['screens'][0]['id'] ?? 'ADDRESS');
                $interactive = [
                    'type' => 'flow',
                    'body' => ['text' => $body],
                    'action' => [
                        'name' => 'flow',
                        'parameters' => [
                            'flow_message_version' => '3',
                            'flow_token' => 'wf_' . $flowRow['id'] . '_' . $runId,
                            'flow_id' => (string)$flowRow['meta_flow_id'],
                            'flow_cta' => mb_substr((string)($flowRow['cta_text'] ?: 'Open form'), 0, 30),
                            'flow_action' => 'navigate',
                            'mode' => $flowRow['status'] === 'published' ? 'published' : 'draft',
                            'flow_action_payload' => ['screen' => $firstScreen],
                        ],
                    ],
                ];
                workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'interactive', ['interactive' => $interactive, 'display_body' => "📋 Form: {$flowRow['name']}\n$body"]);
                q("UPDATE workflow_runs SET status = 'waiting_flow', updated_at = NOW() WHERE id = ?", [$runId]);
                return;
            }

            // Automatic graceful chat fallback when Meta Flow isn't published on WABA yet!
            $kind = $flowRow['kind'] ?? ($step['flow_kind'] ?? 'address');
            $fallbackQueue = $kind === 'b2b_qualifier'
                ? [
                    ['field' => 'custom.business_type', 'q' => 'What type of business do you run (e.g. Kirana store, Restaurant, Caterer, Wholesaler) and in which city?'],
                    ['field' => 'custom.products_needed', 'q' => 'Which products and pack sizes are you looking for?'],
                    ['field' => 'custom.monthly_volume', 'q' => 'What is your approximate monthly requirement (in kg or ₹)?'],
                ]
                : [
                    ['field' => 'name', 'q' => 'Please share your *Full Name* for delivery:'],
                    ['field' => 'address', 'q' => 'Please share your *House/Flat, Street & Area*:'],
                    ['field' => 'pincode', 'q' => 'Please enter your *6-digit Pincode*:'],
                ];
            if ($kind === 'b2b_qualifier') q("UPDATE contacts SET customer_type = 'b2b' WHERE id = ?", [$contact['id']]);
            $firstQ = array_shift($fallbackQueue);
            $state['fallback_questions'] = $fallbackQueue;
            $state['current_field'] = $firstQ['field'];
            workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', ['body' => $firstQ['q']]);
            q("UPDATE workflow_runs SET status = 'waiting_flow', state_json = ?, updated_at = NOW() WHERE id = ?",
                [json_encode($state, JSON_UNESCAPED_UNICODE), $runId]);
            return;
        }

        if ($stype === 'question') {
            $prompt = workflow_render_text((string)($step['text'] ?? 'Please type your answer:'), $ws, $conv, $contact);
            workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', ['body' => $prompt]);
            q("UPDATE workflow_runs SET status = 'waiting_reply', reprompt_count = 0, updated_at = NOW() WHERE id = ?", [$runId]);
            return;
        }

        if ($stype === 'wait') {
            $mins = max(1, (int)($step['wait_minutes'] ?? 120));
            q("UPDATE workflow_runs SET status = 'waiting_timer', resume_at = DATE_ADD(NOW(), INTERVAL $mins MINUTE), updated_at = NOW() WHERE id = ?", [$runId]);
            return;
        }

        if ($stype === 'condition') {
            $pass = workflow_eval_condition($step, $ws, $conv, $contact);
            workflow_stat_inc((int)$run['workflow_id'], $sid, 'completed');
            workflow_move_next($runId, $pass ? ($step['true_next'] ?? null) : ($step['false_next'] ?? null));
            continue;
        }

        if ($stype === 'tag_update') {
            if (!empty($step['add_tag'])) modify_contact_tag((int)$contact['id'], (string)$step['add_tag'], true);
            if (!empty($step['remove_tag'])) modify_contact_tag((int)$contact['id'], (string)$step['remove_tag'], false);
            if (!empty($step['customer_type']) && in_array($step['customer_type'], ['b2c', 'b2b'], true)) {
                q('UPDATE contacts SET customer_type = ? WHERE id = ?', [$step['customer_type'], $contact['id']]);
            }
            if (!empty($step['lead_stage']) && isset(LEAD_STAGES[$step['lead_stage']])) {
                q('UPDATE conversations SET lead_stage = ? WHERE id = ?', [$step['lead_stage'], $conv['id']]);
            }
            workflow_stat_inc((int)$run['workflow_id'], $sid, 'completed');
            workflow_move_next($runId, $step['next'] ?? null);
            continue;
        }

        if ($stype === 'payment_link') {
            $int = ws_integrations($wsId);
            $hasRzp = !empty($int['razorpay_key_id']) && !empty($int['razorpay_key_secret']);
            $codOk = ($int['cod_enabled'] ?? 1) == 1;
            $cart = cart_get($wsId, (int)$conv['id'], (int)$contact['id']);
            $pricing = cart_pricing($ws, (float)$cart['subtotal']);
            $summary = cart_summary_lines($cart['items'], $pricing);

            $btns = [];
            if ($hasRzp) $btns[] = ['type' => 'reply', 'reply' => ['id' => 'pay:razorpay', 'title' => 'Pay Online (UPI)']];
            if ($codOk) $btns[] = ['type' => 'reply', 'reply' => ['id' => 'pay:cod', 'title' => 'Cash on Delivery']];
            if (!$btns) $btns[] = ['type' => 'reply', 'reply' => ['id' => 'pay:cod', 'title' => 'Confirm Order']];

            $interactive = [
                'type' => 'button',
                'body' => ['text' => "🧾 *Order Summary*\n$summary\n\nHow would you like to complete your order?"],
                'action' => ['buttons' => $btns],
            ];
            workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'interactive', ['interactive' => $interactive, 'display_body' => "🧾 Order Summary\n$summary"]);
            q("UPDATE workflow_runs SET status = 'waiting_payment', updated_at = NOW() WHERE id = ?", [$runId]);
            return;
        }

        if ($stype === 'connect') {
            $kind = ($step['sheet_kind'] ?? 'leads') === 'orders' ? 'orders' : 'leads';
            $cf = contact_custom($contact);
            $rowPayload = array_merge([
                'date' => date('Y-m-d H:i:s'),
                'name' => $contact['name'] ?? '',
                'phone' => '+' . $contact['wa_id'],
                'email' => $contact['email'] ?? '',
                'city' => $contact['city'] ?? '',
                'pincode' => $contact['pincode'] ?? '',
                'customer_type' => strtoupper((string)($contact['customer_type'] ?? '')),
                'tags' => $contact['tags'] ?? '',
                'ad_source_id' => $conv['ad_source_id'] ?? '',
                'ad_headline' => $conv['ad_headline'] ?? '',
                'campaign' => $contact['ad_campaign_name'] ?? '',
                'adset' => $contact['ad_set_name'] ?? '',
            ], $cf);
            sheets_sync_row($wsId, $kind, $rowPayload, !empty($step['webhook_url']) ? (string)$step['webhook_url'] : null);
            if (!empty($step['capi_lead'])) {
                meta_capi_event($wsId, 'LeadSubmitted', $contact, $conv['ctwa_clid'] ?? null, null);
                q("UPDATE conversations SET lead_stage = IF(lead_stage IN ('new','contacted'), 'qualified', lead_stage) WHERE id = ?", [$conv['id']]);
            }
            workflow_stat_inc((int)$run['workflow_id'], $sid, 'completed');
            workflow_move_next($runId, $step['next'] ?? null);
            continue;
        }

        if ($stype === 'handoff') {
            $agentId = !empty($step['assign_user_id']) ? (int)$step['assign_user_id'] : null;
            assign_conversation($wsId, (int)$conv['id'], $agentId);
            q('UPDATE conversations SET bot_paused_until = DATE_ADD(NOW(), INTERVAL 24 HOUR), active_workflow_run_id = NULL WHERE id = ?', [$conv['id']]);
            if (!empty($step['text'])) {
                workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', ['body' => workflow_render_text((string)$step['text'], $ws, $conv, $contact)]);
            }
            $cf = contact_custom($contact);
            $summaryParts = [];
            foreach ($cf as $k => $v) if ($v !== '') $summaryParts[] = "$k: $v";
            if (!empty($contact['city'])) $summaryParts[] = 'City: ' . $contact['city'];
            send_rep_whatsapp_alert($ws, $acct, $contact, $conv, implode(' · ', $summaryParts) ?: 'Requested human assistance');

            workflow_stat_inc((int)$run['workflow_id'], $sid, 'completed');
            q('UPDATE workflows SET handoffs_count = handoffs_count + 1 WHERE id = ?', [$run['workflow_id']]);
            q("UPDATE workflow_runs SET status = 'handed_off', finished_at = NOW(), updated_at = NOW() WHERE id = ?", [$runId]);
            return;
        }

        // Unknown step type fallback
        workflow_move_next($runId, $step['next'] ?? null);
    }
}

function workflow_move_next(int $runId, ?string $nextStepId): void
{
    if (!$nextStepId || $nextStepId === 'END') {
        $run = row('SELECT workflow_id, conversation_id FROM workflow_runs WHERE id = ?', [$runId]);
        q("UPDATE workflow_runs SET status = 'completed', current_step_id = NULL, finished_at = NOW(), updated_at = NOW() WHERE id = ?", [$runId]);
        if ($run) {
            q('UPDATE workflows SET completions_count = completions_count + 1 WHERE id = ?', [$run['workflow_id']]);
            q('UPDATE conversations SET active_workflow_run_id = NULL WHERE id = ? AND active_workflow_run_id = ?', [$run['conversation_id'], $runId]);
        }
        return;
    }
    q("UPDATE workflow_runs SET current_step_id = ?, status = 'running', reprompt_count = 0, updated_at = NOW() WHERE id = ?", [$nextStepId, $runId]);
}

function workflow_eval_condition(array $step, array $ws, array $conv, array $contact): bool
{
    $field = (string)($step['field'] ?? 'cart_subtotal');
    $op = (string)($step['operator'] ?? '>=');
    $target = trim((string)($step['value'] ?? ''));

    if ($field === 'business_open') return is_business_open($ws);

    $actual = match ($field) {
        'cart_subtotal' => (string)cart_get((int)$ws['id'], (int)$conv['id'], (int)$contact['id'])['subtotal'],
        'customer_type' => (string)($contact['customer_type'] ?? ''),
        'city' => (string)($contact['city'] ?? ''),
        'pincode' => (string)($contact['pincode'] ?? ''),
        'tags' => (string)($contact['tags'] ?? ''),
        'ad_headline' => (string)($conv['ad_headline'] ?? ''),
        default => (string)(contact_custom($contact)[$field] ?? ''),
    };

    return match ($op) {
        '>=' => (float)$actual >= (float)$target,
        '<' => (float)$actual < (float)$target,
        '=' => strcasecmp(trim($actual), $target) === 0,
        '!=' => strcasecmp(trim($actual), $target) !== 0,
        'starts_with' => str_starts_with(strtolower(trim($actual)), strtolower($target)),
        default => stripos($actual, $target) !== false, // contains
    };
}

/** Handle an inbound WhatsApp message when the conversation has an active workflow run. Returns true if consumed. */
function workflow_handle_inbound(int $wsId, array $acct, array $conv, array $contact, array $m, string $body): bool
{
    $run = !empty($conv['active_workflow_run_id'])
        ? row("SELECT * FROM workflow_runs WHERE id = ? AND status IN ('waiting_reply','waiting_flow','waiting_payment','waiting_timer')", [$conv['active_workflow_run_id']])
        : null;
    if (!$run) return false;

    $ws = row('SELECT * FROM workspaces WHERE id = ?', [$wsId]) ?: [];
    $steps = workflow_steps_for_run($run);
    $step = workflow_find_step($steps, $run['current_step_id']);
    if (!$step) return false;

    $runId = (int)$run['id'];
    $stype = (string)($step['type'] ?? '');
    $msgType = (string)($m['type'] ?? 'text');
    $btnId = (string)($m['interactive']['button_reply']['id'] ?? ($m['interactive']['list_reply']['id'] ?? ''));

    // Global escape hatch: typing AGENT / HUMAN hands off immediately
    if ($msgType === 'text' && preg_match('/^\s*(agent|human|talk to us|support)\s*$/i', $body)) {
        assign_conversation($wsId, (int)$conv['id']);
        q('UPDATE conversations SET bot_paused_until = DATE_ADD(NOW(), INTERVAL 24 HOUR), active_workflow_run_id = NULL WHERE id = ?', [$conv['id']]);
        workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', ['body' => 'Connecting you with our team right away. Someone will reply shortly!']);
        send_rep_whatsapp_alert($ws, $acct, $contact, $conv, 'Customer requested a human agent');
        q('UPDATE workflows SET handoffs_count = handoffs_count + 1 WHERE id = ?', [$run['workflow_id']]);
        q("UPDATE workflow_runs SET status = 'handed_off', finished_at = NOW(), updated_at = NOW() WHERE id = ?", [$runId]);
        return true;
    }

    // 1) Waiting timer interrupted early by customer reply
    if ($run['status'] === 'waiting_timer') {
        workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
        if (!empty($step['stop_on_reply'])) {
            workflow_move_next($runId, 'END');
            return false; // Let normal inbox/keyword handler see their reply
        }
        workflow_move_next($runId, $step['reply_next'] ?? ($step['next'] ?? null));
        workflow_advance($runId, $acct);
        return true;
    }

    // 2) Waiting for WhatsApp Flow (nfm_reply OR chat fallback questions)
    if ($run['status'] === 'waiting_flow') {
        $nfmJson = $m['interactive']['nfm_reply']['response_json'] ?? null;
        if ($nfmJson) {
            $ans = json_decode((string)$nfmJson, true) ?: [];
            apply_flow_answers_to_contact($wsId, (int)$contact['id'], $ans);
            workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
            workflow_move_next($runId, $step['next'] ?? null);
            workflow_advance($runId, $acct);
            return true;
        }
        $state = json_decode((string)($run['state_json'] ?? ''), true) ?: [];
        if (!empty($state['current_field']) && trim($body) !== '') {
            $fld = (string)$state['current_field'];
            $key = str_starts_with($fld, 'custom.') ? substr($fld, 7) : $fld;
            set_contact_custom((int)$contact['id'], [$key => trim($body)]);
            $queue = (array)($state['fallback_questions'] ?? []);
            if ($queue) {
                $nextQ = array_shift($queue);
                $state['fallback_questions'] = $queue;
                $state['current_field'] = $nextQ['field'];
                workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', ['body' => $nextQ['q']]);
                q('UPDATE workflow_runs SET state_json = ?, updated_at = NOW() WHERE id = ?', [json_encode($state, JSON_UNESCAPED_UNICODE), $runId]);
                return true;
            }
            unset($state['current_field'], $state['fallback_questions']);
            q('UPDATE workflow_runs SET state_json = ? WHERE id = ?', [json_encode($state, JSON_UNESCAPED_UNICODE), $runId]);
            workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
            workflow_move_next($runId, $step['next'] ?? null);
            workflow_advance($runId, $acct);
            return true;
        }
    }

    // 3) Catalog selection (native WhatsApp 'order' cart OR built-in 'addprod:<sku>' list item)
    if ($stype === 'catalog') {
        $addedItems = [];
        if ($msgType === 'order' && !empty($m['order']['product_items'])) {
            foreach ($m['order']['product_items'] as $pi) {
                $sku = (string)($pi['product_retailer_id'] ?? 'ITEM');
                $prod = row('SELECT name, price FROM products WHERE workspace_id = ? AND sku = ?', [$wsId, $sku]);
                $addedItems[] = [
                    'sku' => $sku,
                    'name' => $prod['name'] ?? $sku,
                    'qty' => max(1, (int)($pi['quantity'] ?? 1)),
                    'price' => (float)($pi['item_price'] ?? ($prod['price'] ?? 0)),
                ];
            }
        } elseif (str_starts_with($btnId, 'addprod:')) {
            $sku = substr($btnId, 8);
            $prod = row('SELECT * FROM products WHERE workspace_id = ? AND sku = ?', [$wsId, $sku]);
            if ($prod) $addedItems[] = ['sku' => $prod['sku'], 'name' => $prod['name'], 'qty' => 1, 'price' => (float)$prod['price']];
        } elseif ($btnId === 'cart:checkout') {
            workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
            workflow_move_next($runId, $step['next'] ?? null);
            workflow_advance($runId, $acct);
            return true;
        } elseif ($btnId === 'cart:more') {
            $catPayload = build_catalog_interactive($wsId, $acct, 'Select another item to add to your basket:');
            if ($catPayload) workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'interactive', $catPayload);
            return true;
        }

        if ($addedItems) {
            $cart = cart_merge_items($wsId, (int)$conv['id'], (int)$contact['id'], $addedItems, false);
            $pricing = cart_pricing($ws, (float)$cart['subtotal']);
            $msg = "🛒 *Added to your basket!*\n" . cart_summary_lines($cart['items'], $pricing);
            $buttons = [
                ['type' => 'reply', 'reply' => ['id' => 'cart:checkout', 'title' => 'Proceed to Checkout']],
                ['type' => 'reply', 'reply' => ['id' => 'cart:more', 'title' => 'Add More Items']],
            ];
            if ($pricing['below_by'] > 0) {
                $msg .= "\n\n💡 *Free-delivery tip:* Add ₹" . number_format($pricing['below_by'], 0) . " more to get *FREE delivery* (orders ₹" . number_format($pricing['threshold'], 0) . "+)!";
                $addon = suggest_addon_product($wsId, (float)$pricing['below_by'], $cart['items']);
                if ($addon) {
                    $msg .= "\nPopular add-on: *{$addon['name']}* (₹" . number_format((float)$addon['price'], 0) . ") — tap below to add in 1 tap:";
                    $buttons[] = ['type' => 'reply', 'reply' => ['id' => 'addprod:' . $addon['sku'], 'title' => mb_substr('+ ' . $addon['name'], 0, 20)]];
                }
            }
            $interactive = [
                'type' => 'button',
                'body' => ['text' => $msg],
                'action' => ['buttons' => $buttons],
            ];
            workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'interactive', ['interactive' => $interactive, 'display_body' => $msg]);
            return true;
        }
    }

    // 4) Payment step choice (Razorpay online link vs Cash on Delivery)
    if ($run['status'] === 'waiting_payment') {
        if ($btnId === 'pay:cod' || preg_match('/^\s*cod\s*$/i', $body)) {
            $freshContact = row('SELECT * FROM contacts WHERE id = ?', [$contact['id']]) ?: $contact;
            $ord = create_order_from_cart($wsId, $conv, $freshContact, 'cod');
            if ($ord) {
                $msg = "✅ *Order Confirmed (Cash on Delivery)!*\nOrder *#{$ord['order_number']}* · Total: *₹" . number_format((float)$ord['total'], 0) . "*\nWe will notify you on WhatsApp once your order is packed and shipped.";
                workflow_dispatch_now($wsId, $acct, $conv, $freshContact, $runId, 'text', ['body' => $msg]);
            }
            workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
            workflow_move_next($runId, $step['next'] ?? null);
            workflow_advance($runId, $acct);
            return true;
        }
        if ($btnId === 'pay:razorpay') {
            $freshContact = row('SELECT * FROM contacts WHERE id = ?', [$contact['id']]) ?: $contact;
            $ord = create_order_from_cart($wsId, $conv, $freshContact, 'razorpay');
            if ($ord) {
                $pl = razorpay_create_link($wsId, $ord, $freshContact);
                if ($pl['ok']) {
                    $msg = "💳 *Pay securely via UPI / GPay / PhonePe / Card*\nOrder *#{$ord['order_number']}* · Amount: *₹" . number_format((float)$ord['total'], 0) . "*\n\n👉 " . $pl['url'] . "\n\nYour order confirms automatically the moment payment completes!";
                    workflow_dispatch_now($wsId, $acct, $conv, $freshContact, $runId, 'text', ['body' => $msg]);
                    // Stay in waiting_payment until webhook_razorpay.php marks it paid
                    return true;
                }
                workflow_dispatch_now($wsId, $acct, $conv, $freshContact, $runId, 'text', ['body' => "We couldn't generate an online payment link right now (" . $pl['error'] . "). Our team will assist you shortly."]);
            }
            return true;
        }
    }

    // 5) Free-text Question step
    if ($stype === 'question' && trim($body) !== '') {
        $saveField = trim((string)($step['save_field'] ?? 'notes'));
        $key = str_starts_with($saveField, 'custom.') ? substr($saveField, 7) : $saveField;
        set_contact_custom((int)$contact['id'], [$key => trim($body)]);
        workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
        workflow_move_next($runId, $step['next'] ?? null);
        workflow_advance($runId, $acct);
        return true;
    }

    // 6) Buttons / Lists branch matching + gentle 1-time re-prompt before human handoff
    if ($stype === 'buttons') {
        $choices = array_values((array)($step['choices'] ?? []));
        $matched = null;
        if (preg_match('/^wfbtn:(\d+)$/', $btnId, $bm) && isset($choices[(int)$bm[1]])) {
            $matched = $choices[(int)$bm[1]];
        } else {
            foreach ($choices as $ch) {
                if (strcasecmp(trim($body), trim((string)($ch['title'] ?? ''))) === 0) {
                    $matched = $ch;
                    break;
                }
            }
        }
        if ($matched) {
            workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
            workflow_move_next($runId, $matched['next'] ?? ($step['next'] ?? null));
            workflow_advance($runId, $acct);
            return true;
        }

        // Gentle re-prompt once, then hand off to human!
        if ((int)$run['reprompt_count'] === 0) {
            q('UPDATE workflow_runs SET reprompt_count = 1, updated_at = NOW() WHERE id = ?', [$runId]);
            workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', [
                'body' => "Please tap one of the options above so I can guide you quickly, or reply *AGENT* to chat with our team.",
            ]);
            return true;
        }
        assign_conversation($wsId, (int)$conv['id']);
        q('UPDATE conversations SET bot_paused_until = DATE_ADD(NOW(), INTERVAL 24 HOUR), active_workflow_run_id = NULL WHERE id = ?', [$conv['id']]);
        workflow_dispatch_now($wsId, $acct, $conv, $contact, $runId, 'text', ['body' => "Thanks for your message! I've handed this chat to a team member who will reply shortly."]);
        send_rep_whatsapp_alert($ws, $acct, $contact, $conv, 'Unmatched reply in workflow: "' . mb_substr($body, 0, 100) . '"');
        q('UPDATE workflows SET handoffs_count = handoffs_count + 1 WHERE id = ?', [$run['workflow_id']]);
        q("UPDATE workflow_runs SET status = 'handed_off', finished_at = NOW(), updated_at = NOW() WHERE id = ?", [$runId]);
        return true;
    }

    return false;
}

/** Resume a workflow waiting for Razorpay payment once webhook_razorpay.php confirms payment. */
function workflow_resume_on_payment(int $wsId, int $convId, array $order): void
{
    $run = row("SELECT * FROM workflow_runs WHERE workspace_id = ? AND conversation_id = ? AND status = 'waiting_payment' ORDER BY id DESC LIMIT 1", [$wsId, $convId]);
    if (!$run) return;
    $steps = workflow_steps_for_run($run);
    $step = workflow_find_step($steps, $run['current_step_id']);
    if ($step) workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
    workflow_move_next((int)$run['id'], $step['next'] ?? 'END');
    workflow_advance((int)$run['id']);
}

/** Resume due Wait-step timers (called every minute by cli/worker.php). */
function workflow_tick_timers(): int
{
    $due = rows("SELECT * FROM workflow_runs WHERE status = 'waiting_timer' AND resume_at <= NOW() ORDER BY id ASC LIMIT 50");
    foreach ($due as $run) {
        $steps = workflow_steps_for_run($run);
        $step = workflow_find_step($steps, $run['current_step_id']);
        if ($step) workflow_stat_inc((int)$run['workflow_id'], (string)$step['id'], 'completed');
        workflow_move_next((int)$run['id'], $step['next'] ?? 'END');
        workflow_advance((int)$run['id']);
    }
    return count($due);
}

/** Match and start the highest-scoring live/test workflow for an incoming trigger ('ctwa_ad' | 'keyword' | 'broadcast_reply'). */
function workflow_match_and_start(int $wsId, array $acct, array $conv, array $contact, string $triggerType, string $inputValue = ''): bool
{
    $candidates = rows("SELECT * FROM workflows WHERE workspace_id = ? AND trigger_type = ? AND status IN ('live','test') ORDER BY id ASC", [$wsId, $triggerType]);
    $scored = [];
    foreach ($candidates as $wf) {
        $tv = trim((string)($wf['trigger_value'] ?? ''));
        if ($tv === '') {
            $score = 1;
        } elseif ($triggerType === 'keyword') {
            $score = keyword_match_score($inputValue, $tv);
        } else {
            $score = keyword_match_score($inputValue, $tv);
            if ($score === 0 && trim($inputValue) !== '') {
                foreach (explode(',', $tv) as $rawKw) {
                    $kw = trim($rawKw);
                    if ($kw !== '' && stripos($inputValue, $kw) !== false) {
                        $score += mb_strlen($kw);
                    }
                }
            }
        }
        if ($score > 0) {
            $scored[] = ['score' => $score, 'id' => (int)$wf['id'], 'wf' => $wf];
        }
    }
    usort($scored, fn($a, $b) => $b['score'] !== $a['score'] ? $b['score'] <=> $a['score'] : $a['id'] <=> $b['id']);
    foreach ($scored as $cand) {
        if (workflow_start($wsId, $cand['wf'], $acct, $conv, $contact) !== null) return true;
    }
    return false;
}

/** Built-in reusable starter workflows (Flow A: B2C Order Journey & Flow B: B2B Wholesale Qualifier). */
function workflow_preset_definition(string $preset): array
{
    if ($preset === 'b2b_enquiry') {
        return [
            'name' => 'Flow B: B2B Wholesale Enquiry & Rate Card',
            'kind' => 'b2b_lead',
            'trigger_type' => 'keyword',
            'trigger_value' => 'WHOLESALE, BULK, B2B, RATE CARD',
            'steps' => [
                ['id' => 's1', 'type' => 'tag_update', 'label' => 'Mark contact as B2B', 'customer_type' => 'b2b', 'add_tag' => 'b2b-enquiry', 'next' => 's2'],
                ['id' => 's2', 'type' => 'wa_flow', 'label' => 'B2B Qualifier Form (Business, City, Products, Volume)', 'flow_kind' => 'b2b_qualifier', 'text' => 'Welcome to our Wholesale Desk! Share your business details below to get our latest bulk rate card and sample kit:', 'next' => 's3'],
                ['id' => 's3', 'type' => 'send_message', 'label' => 'Send Rate Card & Sample Kit Offer', 'text' => "Thank you, {first_name}! Here is our wholesale pricing summary. Our B2B specialist can also arrange a sample kit for your business in {city}.", 'media_url' => '', 'next' => 's4'],
                ['id' => 's4', 'type' => 'connect', 'label' => 'Sync Lead to Google Sheets & Meta CAPI', 'sheet_kind' => 'leads', 'capi_lead' => 1, 'next' => 's5'],
                ['id' => 's5', 'type' => 'handoff', 'label' => 'Assign & Alert B2B Sales Rep on WhatsApp', 'text' => 'Our wholesale account manager has your requirements and will reach out shortly.', 'next' => 'END'],
            ],
        ];
    }

    // Default: Flow A — B2C Catalog, Free-Delivery Nudge, Address Flow & Razorpay/COD Order
    return [
        'name' => 'Flow A: B2C Catalog Order & Checkout',
        'kind' => 'b2c_order',
        'trigger_type' => 'keyword',
        'trigger_value' => 'ORDER, SHOP, MENU, CATALOG, HI',
        'steps' => [
            [
                'id' => 's1', 'type' => 'buttons', 'label' => 'Source-aware Greeting & Menu',
                'text' => "Hi {first_name}! Welcome to *{brand}*. Thanks for reaching out about {ad_headline}.\nHow can we help you today?",
                'choices' => [
                    ['title' => 'Shop Products', 'next' => 's2'],
                    ['title' => 'Today\'s Offers', 'next' => 's_offers'],
                    ['title' => 'Talk to Us', 'next' => 's_human'],
                ],
                'next' => 's2',
            ],
            ['id' => 's_offers', 'type' => 'send_message', 'label' => 'Show Offers + Free Delivery Info', 'text' => "🎉 Orders of *{free_shipping_threshold}* or above get *FREE doorstep delivery*! Browse our fresh range below:", 'next' => 's2'],
            ['id' => 's2', 'type' => 'catalog', 'label' => 'Interactive Product Catalog & Basket Nudge', 'text' => 'Tap below to browse items and add them to your basket:', 'next' => 's3'],
            ['id' => 's3', 'type' => 'wa_flow', 'label' => 'Collect Delivery Address & Pincode', 'flow_kind' => 'address', 'text' => 'Great choice! Please enter your delivery address and pincode:', 'next' => 's4'],
            ['id' => 's4', 'type' => 'payment_link', 'label' => 'Razorpay UPI Link or Cash on Delivery', 'next' => 'END'],
            ['id' => 's_human', 'type' => 'handoff', 'label' => 'Hand off to Support Team', 'text' => 'Sure! Connecting you with a team member right away.', 'next' => 'END'],
        ],
    ];
}

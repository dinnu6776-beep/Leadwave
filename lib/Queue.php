<?php
declare(strict_types=1);

/*
 * Outbound Send Queue (lib/Queue.php)
 * Central throttled, window-aware, idempotent dispatcher for broadcasts, workflows, and automations.
 * Respects:
 * - 24h Customer Service Window (falls back to approved template when closed)
 * - Per-WABA 24h messaging_limit (250, 2,000, 10,000, etc.)
 * - Workspace marketing frequency cap (default 1 marketing broadcast per 7 days)
 * - Workspace daily automated message cap per contact (loop guard)
 * - Quality-rating circuit breaker (pauses broadcasts if quality drops to RED)
 * - Atomic worker locking & idempotency_key deduplication (safe across crashes/overlapping crons)
 */

function queue_send(array $job): ?int
{
    $wsId = (int)$job['workspace_id'];
    $acctId = (int)$job['wa_account_id'];
    $contactId = (int)$job['contact_id'];
    $idem = mb_substr((string)($job['idempotency_key'] ?? ('q-' . bin2hex(random_bytes(12)))), 0, 120);

    $st = q('INSERT IGNORE INTO outbound_queue
        (workspace_id, wa_account_id, contact_id, conversation_id, idempotency_key, priority, channel_mode, msg_type,
         payload_json, fallback_template_id, fallback_params_json, category, broadcast_id, broadcast_recipient_id,
         workflow_run_id, automation_id, status, run_at, max_attempts)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
        $wsId, $acctId, $contactId,
        !empty($job['conversation_id']) ? (int)$job['conversation_id'] : null,
        $idem,
        (int)($job['priority'] ?? 5),
        (string)($job['channel_mode'] ?? 'auto'),
        (string)($job['msg_type'] ?? 'text'),
        json_encode($job['payload'] ?? [], JSON_UNESCAPED_UNICODE),
        !empty($job['fallback_template_id']) ? (int)$job['fallback_template_id'] : null,
        !empty($job['fallback_params']) ? json_encode($job['fallback_params'], JSON_UNESCAPED_UNICODE) : null,
        strtolower((string)($job['category'] ?? 'service')),
        !empty($job['broadcast_id']) ? (int)$job['broadcast_id'] : null,
        !empty($job['broadcast_recipient_id']) ? (int)$job['broadcast_recipient_id'] : null,
        !empty($job['workflow_run_id']) ? (int)$job['workflow_run_id'] : null,
        !empty($job['automation_id']) ? (int)$job['automation_id'] : null,
        'queued',
        $job['run_at'] ?? date('Y-m-d H:i:s'),
        (int)($job['max_attempts'] ?? 3),
    ]);
    return $st->rowCount() ? (int)db()->lastInsertId() : null;
}

/** Remaining business-initiated template sends allowed in the current 24h rolling window (null = unlimited). */
function acct_daily_allowance_left(array $acct): ?int
{
    $lim = (int)($acct['messaging_limit'] ?? 250);
    if ($lim <= 0) return null; // 0 = UNLIMITED
    $used = quota_recipient_count($acct);
    return max(0, $lim - $used);
}

/** Include accepted sends and dispatch attempts with an unresolved outcome. */
function quota_recipient_count(array $acct, ?string $phone = null): int
{
    $scope = !empty($acct['portfolio_id']) ? 'a.portfolio_id = :scope' : 'a.waba_id = :scope';
    $params = ['scope' => $acct['portfolio_id'] ?: $acct['waba_id']];
    $recipient = '';
    if ($phone !== null) {
        $recipient = ' AND ct.wa_id = :phone';
        $params['phone'] = $phone;
    }
    return (int)val("SELECT COUNT(DISTINCT wa_id) FROM (
        SELECT ct.wa_id FROM messages m JOIN conversations c ON c.id=m.conversation_id
        JOIN contacts ct ON ct.id=c.contact_id JOIN wa_accounts a ON a.id=c.wa_account_id
        WHERE $scope $recipient AND m.direction='out' AND m.type='template' AND COALESCE(m.status,'') <> 'failed'
        AND m.created_at >= NOW()-INTERVAL 24 HOUR AND NOT EXISTS
            (SELECT 1 FROM messages inbound WHERE inbound.conversation_id=c.id AND inbound.direction='in'
             AND inbound.created_at BETWEEN m.created_at-INTERVAL 24 HOUR AND m.created_at)
        UNION ALL
        SELECT ct.wa_id FROM outbound_queue q JOIN contacts ct ON ct.id=q.contact_id JOIN wa_accounts a ON a.id=q.wa_account_id
        WHERE $scope $recipient AND q.locked_at >= NOW()-INTERVAL 24 HOUR AND q.worker_id LIKE 'dispatch:%'
        AND (q.msg_type='template' OR q.fallback_template_id IS NOT NULL)
        AND (q.status='processing' OR q.error_text LIKE 'Delivery uncertain:%')
    ) recent", $params);
}

/** Promote scheduled broadcasts that are due into outbound_queue, pacing overflow across subsequent days. */
function queue_due_broadcasts(): int
{
    $due = rows("SELECT * FROM broadcasts WHERE status IN ('scheduled', 'sending') AND (scheduled_at IS NULL OR scheduled_at <= NOW()) ORDER BY id ASC LIMIT 10");
    $enqueued = 0;
    foreach ($due as $b) {
        $wsId = (int)$b['workspace_id'];
        $acct = wa_account($wsId, (int)$b['wa_account_id']);
        $tpl = row('SELECT * FROM templates WHERE id = ?', [$b['template_id']]);
        if (!$acct || !$tpl) {
            q("UPDATE broadcasts SET status = 'cancelled', finished_at = NOW() WHERE id = ?", [$b['id']]);
            continue;
        }
        // Quality guard: pause campaign if account quality dropped to RED
        if (strtoupper((string)($acct['quality_rating'] ?? '')) === 'RED') {
            q("UPDATE broadcasts SET status = 'paused' WHERE id = ? AND status IN ('scheduled','sending')", [$b['id']]);
            continue;
        }
        if ($b['status'] === 'scheduled') {
            $started = q("UPDATE broadcasts SET status = 'sending' WHERE id = ? AND status = 'scheduled'", [$b['id']]);
            if ($started->rowCount() !== 1) continue;
        }

        $batchSize = 200;
        $varMap = json_decode((string)($b['var_map_json'] ?: $b['params_json']), true) ?: [];
        $recs = rows(
            "SELECT r.id AS rid, r.contact_id, c.*
             FROM broadcast_recipients r JOIN contacts c ON c.id = r.contact_id AND c.workspace_id = ?
             WHERE r.broadcast_id = ? AND r.status = 'pending'
               AND (r.scheduled_day IS NULL OR r.scheduled_day <= CURDATE())
               AND NOT EXISTS (SELECT 1 FROM outbound_queue oq WHERE oq.broadcast_recipient_id = r.id AND oq.status <> 'cancelled')
             ORDER BY r.id ASC LIMIT $batchSize",
            [$wsId, $b['id']]
        );

        foreach ($recs as $r) {
            if (empty($r['opted_in'])) {
                q("UPDATE broadcast_recipients SET status = 'failed', error_text = 'Contact opted out before send' WHERE id = ?", [$r['rid']]);
                q('UPDATE broadcasts SET failed = failed + 1 WHERE id = ?', [$b['id']]);
                continue;
            }
            $params = resolve_template_vars($varMap, $r);
            $conv = get_conversation($wsId, (int)$acct['id'], (int)$r['contact_id']);
            $qid = queue_send([
                'workspace_id' => $wsId,
                'wa_account_id' => (int)$acct['id'],
                'contact_id' => (int)$r['contact_id'],
                'conversation_id' => (int)$conv['id'],
                'idempotency_key' => 'bc-' . $b['id'] . '-r-' . $r['rid'],
                'priority' => 8, // Lower priority than live interactive chats (priority 1-3)
                'channel_mode' => 'template',
                'msg_type' => 'template',
                'payload' => [
                    'template_id' => (int)$tpl['id'],
                    'template' => template_payload($tpl, $params),
                    'display_body' => template_display_body($tpl, $params),
                    'template_name' => $tpl['name'],
                ],
                'category' => strtolower((string)($tpl['category'] ?: 'marketing')),
                'broadcast_id' => (int)$b['id'],
                'broadcast_recipient_id' => (int)$r['rid'],
            ]);
            if ($qid) $enqueued++;
        }
    }
    return $enqueued;
}

/** Process due items from outbound_queue safely with atomic worker locking. */
function process_outbound_queue(int $maxItems = 40, int $maxSeconds = 45): array
{
    $workerId = substr(gethostname() . '-' . getmypid() . '-' . bin2hex(random_bytes(3)), 0, 40);
    $stats = ['sent' => 0, 'failed' => 0, 'retried' => 0, 'throttled' => 0];
    $started = microtime(true);

    // A webhook transaction must commit its queue writes before anything is sent.
    if (db()->inTransaction()) return $stats;

    // An expired claim that reached Meta may already have been delivered.
    $ambiguous = rows("SELECT * FROM outbound_queue WHERE status = 'processing'
        AND worker_id LIKE 'dispatch:%' AND locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
        ORDER BY id LIMIT 100");
    foreach ($ambiguous as $job) {
        db()->beginTransaction();
        try {
            $expired = val("SELECT id FROM outbound_queue WHERE id = ? AND status = 'processing'
                AND worker_id = ? AND locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE) FOR UPDATE",
                [$job['id'], $job['worker_id']]);
            if ($expired) {
                mark_queue_failed($job, 'Delivery uncertain: worker interrupted. Verify before resending.', true);
                $stats['failed']++;
            }
            db()->commit();
        } catch (Throwable $e) {
            db()->rollBack();
            throw $e;
        }
    }

    // A worker that only reserved a job has not yet attempted delivery.
    q("UPDATE outbound_queue SET status = 'queued', worker_id = NULL, locked_at = NULL
       WHERE status = 'processing' AND locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
       AND wamid IS NULL AND (worker_id IS NULL OR worker_id NOT LIKE 'dispatch:%')");

    // Claim a batch atomically
    q("UPDATE outbound_queue SET status = 'processing', worker_id = ?, locked_at = NOW()
       WHERE status = 'queued' AND run_at <= NOW()
       ORDER BY priority ASC, id ASC LIMIT $maxItems", [$workerId]);

    $jobs = rows("SELECT * FROM outbound_queue WHERE status = 'processing' AND worker_id = ? ORDER BY priority ASC, id ASC", [$workerId]);
    $acctCache = [];
    $wsCache = [];

    foreach ($jobs as $job) {
        if (microtime(true) - $started > $maxSeconds) {
            // Release unclaimed time-exceeded items back to queued
            q("UPDATE outbound_queue SET status = 'queued', worker_id = NULL, locked_at = NULL WHERE id = ? AND status = 'processing' AND worker_id = ?", [$job['id'], $workerId]);
            continue;
        }

        $wsId = (int)$job['workspace_id'];
        $acctId = (int)$job['wa_account_id'];
        $ws = $wsCache[$wsId] ??= row('SELECT * FROM workspaces WHERE id = ?', [$wsId]);
        $acct = $acctCache["$wsId:$acctId"] ??= row('SELECT * FROM wa_accounts WHERE id = ? AND workspace_id = ?', [$acctId, $wsId]);
        $contact = row('SELECT * FROM contacts WHERE id = ? AND workspace_id = ?', [$job['contact_id'], $wsId]);

        if (!$ws || !$acct || !$contact || ($ws['status'] ?? '') === 'paused') {
            mark_queue_failed($job, 'Workspace paused or account/contact missing', true);
            $stats['failed']++;
            continue;
        }

        // Honour STOP / opt-out immediately for marketing & broadcast messages
        if (($job['category'] === 'marketing' || !empty($job['broadcast_id'])) && empty($contact['opted_in'])) {
            mark_queue_failed($job, 'Skipped: contact opted out', true);
            $stats['failed']++;
            continue;
        }

        // Daily automated message loop guard per contact (excludes manual inbox sends)
        $dailyCap = max(1, (int)($ws['daily_auto_cap'] ?? 10));
        if (empty($job['broadcast_id'])) {
            $sentToday = (int)val(
                "SELECT COUNT(*) FROM outbound_queue WHERE workspace_id = ? AND contact_id = ? AND status = 'sent'
                 AND broadcast_id IS NULL AND run_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)",
                [$wsId, $contact['id']]
            );
            if ($sentToday >= $dailyCap) {
                mark_queue_failed($job, "Skipped: daily automated cap ($dailyCap) reached for contact", true);
                $stats['failed']++;
                continue;
            }
        }

        // Quality guard for broadcasts
        if (!empty($job['broadcast_id']) && strtoupper((string)($acct['quality_rating'] ?? '')) === 'RED') {
            q("UPDATE broadcasts SET status = 'paused' WHERE id = ? AND status IN ('scheduled','sending')", [$job['broadcast_id']]);
            q("UPDATE outbound_queue SET status = 'queued', worker_id = NULL, locked_at = NULL, run_at = DATE_ADD(NOW(), INTERVAL 6 HOUR) WHERE id = ?", [$job['id']]);
            $stats['throttled']++;
            continue;
        }

        $conv = !empty($job['conversation_id'])
            ? (row('SELECT * FROM conversations WHERE id = ? AND workspace_id = ? AND wa_account_id = ? AND contact_id = ?',
                [$job['conversation_id'], $wsId, $acctId, $contact['id']]) ?: get_conversation($wsId, $acctId, (int)$contact['id']))
            : get_conversation($wsId, $acctId, (int)$contact['id']);

        $payload = json_decode((string)$job['payload_json'], true) ?: [];
        $msgType = (string)$job['msg_type'];
        $category = (string)$job['category'];
        $winOpen = window_open($conv['last_inbound_at'] ?? null);

        // Automatic 24h window fallback to approved template when window is closed
        if ($msgType !== 'template' && !$winOpen) {
            if (!empty($job['fallback_template_id'])) {
                $fbTpl = row("SELECT * FROM templates WHERE id = ? AND wa_account_id = ? AND status = 'APPROVED'", [(int)$job['fallback_template_id'], $acctId]);
                if ($fbTpl) {
                    $fbSpecs = json_decode((string)$job['fallback_params_json'], true) ?: [];
                    $fbParams = resolve_template_vars($fbSpecs, $contact);
                    $msgType = 'template';
                    $category = strtolower((string)($fbTpl['category'] ?: 'utility'));
                    $payload = [
                        'template_id' => (int)$fbTpl['id'],
                        'template' => template_payload($fbTpl, $fbParams),
                        'display_body' => template_display_body($fbTpl, $fbParams),
                        'template_name' => $fbTpl['name'],
                    ];
                } else {
                    mark_queue_failed($job, '24h window closed and fallback template not approved', true);
                    $stats['failed']++;
                    continue;
                }
            } else {
                mark_queue_failed($job, '24h customer service window is closed', true);
                $stats['failed']++;
                continue;
            }
        }

        $g = graph_for($acct);
        $to = (string)$contact['wa_id'];
        $displayBody = '';
        $loggedType = $msgType;
        $loggedMedia = null;

        if (($category === 'marketing' || str_starts_with($job['idempotency_key'], 'cart2h-') || !empty($job['broadcast_id'])) &&
            !val('SELECT opted_in FROM contacts WHERE id = ? AND workspace_id = ?', [$contact['id'], $wsId])) {
            mark_queue_failed($job, 'Skipped: contact opted out', true);
            $stats['failed']++;
            continue;
        }
        $dispatchId = substr('dispatch:' . $workerId, 0, 40);
        $quotaLock = null;
        if ($msgType === 'template' && !$winOpen && (int)$acct['messaging_limit'] > 0) {
            $quotaLock = 'lw-quota-' . substr(hash('sha256', $acct['portfolio_id'] ?: $acct['waba_id']), 0, 48);
            if (!(int)val('SELECT GET_LOCK(?,2)', [$quotaLock])) {
                q("UPDATE outbound_queue SET status='queued',worker_id=NULL,locked_at=NULL WHERE id=? AND worker_id=?", [$job['id'],$workerId]);
                continue;
            }
        }
        try {
            if ($quotaLock && acct_daily_allowance_left($acct) === 0 && !quota_recipient_count($acct,$to)) {
                q("UPDATE outbound_queue SET status='queued',worker_id=NULL,locked_at=NULL,run_at=NOW()+INTERVAL 15 MINUTE WHERE id=? AND worker_id=?", [$job['id'],$workerId]);
                ++$stats['throttled'];
                continue;
            }
            $claimed = q("UPDATE outbound_queue oq LEFT JOIN broadcasts b ON b.id = oq.broadcast_id AND b.workspace_id = oq.workspace_id AND b.wa_account_id = oq.wa_account_id
                SET oq.worker_id = ?, oq.locked_at = NOW()
                WHERE oq.id = ? AND oq.worker_id = ? AND oq.status = 'processing'
                  AND (oq.broadcast_id IS NULL OR b.status = 'sending')", [$dispatchId, $job['id'], $workerId]);
        } finally {
            if ($quotaLock) val('SELECT RELEASE_LOCK(?)', [$quotaLock]);
        }
        if ($claimed->rowCount() !== 1) {
            q("UPDATE outbound_queue oq LEFT JOIN broadcasts b ON b.id = oq.broadcast_id AND b.workspace_id = oq.workspace_id AND b.wa_account_id = oq.wa_account_id
                SET oq.status = IF(b.status = 'paused', 'queued', 'cancelled'),
                    oq.worker_id = NULL, oq.locked_at = NULL,
                    oq.run_at = IF(b.status = 'paused', DATE_ADD(NOW(), INTERVAL 1 MINUTE), oq.run_at)
                WHERE oq.id = ? AND oq.worker_id = ? AND oq.status = 'processing'
                  AND oq.broadcast_id IS NOT NULL AND (b.id IS NULL OR b.status <> 'sending')",
                [$job['id'], $workerId]);
            continue;
        }

        if ($msgType === 'template') {
            $res = $g->sendTemplate($acct['phone_number_id'], $to, $payload['template'] ?? []);
            $displayBody = (string)($payload['display_body'] ?? '[Template]');
        } elseif ($msgType === 'interactive') {
            $res = $g->sendInteractive($acct['phone_number_id'], $to, $payload['interactive'] ?? []);
            $displayBody = (string)($payload['display_body'] ?? '[Interactive menu]');
        } elseif ($msgType === 'media') {
            $relPath = ltrim((string)($payload['media_path'] ?? ''), '/');
            $kind = in_array($payload['kind'] ?? '', ['image', 'video', 'document', 'audio'], true)
                ? (string)$payload['kind']
                : 'document';
            $mime = (string)($payload['mime'] ?? 'application/pdf');
            $fileName = basename((string)($payload['filename'] ?? ($relPath !== '' ? $relPath : 'file')));
            $caption = mb_substr(trim((string)($payload['caption'] ?? '')), 0, 1024);
            $displayBody = $caption !== '' ? $caption : ($kind === 'document' ? $fileName : "[$kind]");

            $uploadsRoot = realpath(LW_ROOT . '/uploads');
            $realFile = $relPath !== '' ? realpath(LW_ROOT . '/' . $relPath) : false;
            if (!$uploadsRoot || !$realFile || !is_file($realFile) || !str_starts_with($realFile, $uploadsRoot . DIRECTORY_SEPARATOR)) {
                $res = ['ok' => false, 'status' => 404, 'data' => ['error' => ['code' => 100]], 'error' => 'Attached media file no longer exists on server'];
            } else {
                // Upload directly to Meta Media API to avoid Hostinger HTTP 403 firewall blocks
                $up = $g->uploadMedia($acct['phone_number_id'], $realFile, $mime, $fileName);
                if ($up['ok'] && !empty($up['data']['id'])) {
                    $res = $g->sendMedia($acct['phone_number_id'], $to, $kind, (string)$up['data']['id'], $caption, $fileName);
                    $loggedType = $kind;
                    $loggedMedia = ['path' => $relPath, 'mime' => $mime, 'filename' => $fileName];
                } else {
                    $res = $up;
                }
            }
        } else {
            $displayBody = (string)($payload['body'] ?? '');
            $res = $g->sendText($acct['phone_number_id'], $to, $displayBody);
        }

        $wamid = $res['data']['messages'][0]['id'] ?? null;
        if (!$wamid && ($res['ok'] || (int)$res['status'] === 0 || (int)$res['status'] >= 500)) {
            db()->beginTransaction();
            try {
                mark_queue_failed($job, 'Delivery uncertain: Meta did not confirm receipt. Verify before resending.', true);
                db()->commit();
            } catch (Throwable $e) {
                db()->rollBack();
                throw $e;
            }
            $stats['failed']++;
            continue;
        }
        if ($wamid) {
            db()->beginTransaction();
            try {
                $estCost = estimate_msg_cost($acctId, $category, $conv, $to);
                $mid = log_outbound($conv, $loggedType, $displayBody, $wamid, null, null, $payload, $loggedMedia);
                q('UPDATE messages SET pricing_category = ?, estimated_cost_inr = ?, billable = ?, broadcast_id = ?, workflow_id = ? WHERE id = ?', [
                    $category, $estCost, $estCost === null ? null : (int)($estCost > 0),
                    $job['broadcast_id'] ?: null,
                    $job['workflow_run_id'] ? val('SELECT workflow_id FROM workflow_runs WHERE id = ?', [$job['workflow_run_id']]) : null,
                    $mid,
                ]);
                q("UPDATE outbound_queue SET status = 'sent', attempts = attempts + 1, wamid = ? WHERE id = ?", [$wamid, $job['id']]);
                if ($category === 'marketing') {
                    q('UPDATE contacts SET last_marketing_at = NOW() WHERE id = ?', [$contact['id']]);
                }
                if (!empty($job['broadcast_recipient_id'])) {
                    q("UPDATE broadcast_recipients SET status = 'sent', wamid = ?, attempts = attempts + 1 WHERE id = ?", [$wamid, $job['broadcast_recipient_id']]);
                    q('UPDATE broadcasts SET sent = sent + 1 WHERE id = ?', [$job['broadcast_id']]);
                    finalize_broadcast_if_complete((int)$job['broadcast_id']);
                }
                db()->commit();
            } catch (Throwable $e) {
                db()->rollBack();
                throw $e;
            }
            $stats['sent']++;
        } else {
            $errCode = (int)($res['data']['error']['code'] ?? 0);
            $permanent = in_array($errCode, [131026, 131051, 132000, 132001, 132012, 100], true);
            $attempts = (int)$job['attempts'] + 1;
            if ($errCode === 131053 && !empty($payload['template_id'])) {
                // Cached Meta media_id expired or invalid: clear so next retry uploads fresh media_id
                q('UPDATE templates SET header_media_id = NULL, header_media_uploaded_at = NULL WHERE id = ?', [(int)$payload['template_id']]);
            }
            if ($errCode === 131026) {
                // Recipient not on WhatsApp or blocked: flag contact so future sends skip cleanly
                modify_contact_tag((int)$contact['id'], 'invalid-whatsapp', true);
            }
            if (in_array($errCode, [190, 131042, 131031], true) && !empty($job['broadcast_id'])) {
                // Account-level token/billing block: pause campaign
                q("UPDATE broadcasts SET status = 'paused' WHERE id = ? AND status IN ('scheduled','sending')", [$job['broadcast_id']]);
            }
            if (!$permanent && $attempts < (int)$job['max_attempts']) {
                $backoffMin = $attempts === 1 ? 5 : 30;
                q("UPDATE outbound_queue SET status = 'queued', attempts = ?, worker_id = NULL, locked_at = NULL,
                   error_text = ?, run_at = DATE_ADD(NOW(), INTERVAL $backoffMin MINUTE) WHERE id = ?",
                    [$attempts, mb_substr((string)$res['error'], 0, 500), $job['id']]);
                $stats['retried']++;
            } else {
                log_outbound($conv, $loggedType, $displayBody, null, $res['error'], null, $payload, $loggedMedia);
                mark_queue_failed($job, (string)$res['error'], true);
                $stats['failed']++;
            }
        }
    }

    return $stats;
}

function mark_queue_failed(array $job, string $err, bool $final): void
{
    $err = mb_substr($err, 0, 500);
    q("UPDATE outbound_queue SET status = 'failed', attempts = attempts + 1, error_text = ? WHERE id = ?", [$err, $job['id']]);
    if ($final && !empty($job['broadcast_recipient_id'])) {
        q("UPDATE broadcast_recipients SET status = 'failed', error_text = ?, attempts = attempts + 1 WHERE id = ?", [$err, $job['broadcast_recipient_id']]);
        q('UPDATE broadcasts SET failed = failed + 1 WHERE id = ?', [$job['broadcast_id']]);
        finalize_broadcast_if_complete((int)$job['broadcast_id']);
    }
}

function finalize_broadcast_if_complete(int $broadcastId): void
{
    $left = (int)val("SELECT COUNT(*) FROM broadcast_recipients WHERE broadcast_id = ? AND status = 'pending'", [$broadcastId]);
    $inQueue = (int)val("SELECT COUNT(*) FROM outbound_queue WHERE broadcast_id = ? AND status IN ('queued','processing')", [$broadcastId]);
    if ($left === 0 && $inQueue === 0) {
        q("UPDATE broadcasts SET status = 'done', finished_at = NOW() WHERE id = ? AND status = 'sending'", [$broadcastId]);
    }
}

<?php
declare(strict_types=1);
/*
 * LeadWave Phase 2 Background Worker (Hostinger 1-minute Cron)
 * Schedule in Hostinger hPanel > Advanced > Cron Jobs:
 *   * * * * * /opt/alt/php83/usr/bin/php /home/u884223778/domains/leadswave.digital/public_html/cli/worker.php >/dev/null 2>&1
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/lib/bootstrap.php';
if (is_file(LW_ROOT . '/lib/Segments.php')) require_once LW_ROOT . '/lib/Segments.php';
if (is_file(LW_ROOT . '/lib/Commerce.php')) require_once LW_ROOT . '/lib/Commerce.php';
if (is_file(LW_ROOT . '/lib/WorkflowEngine.php')) require_once LW_ROOT . '/lib/WorkflowEngine.php';
if (is_file(LW_ROOT . '/lib/AutomationEngine.php')) require_once LW_ROOT . '/lib/AutomationEngine.php';

$t0 = microtime(true);
$out = [];
require_once LW_ROOT . '/lib/WebhookJobs.php';
try {
    process_webhooks();
} catch (Throwable $e) {
    error_log('LeadWave webhook worker: ' . $e->getMessage());
}


// Send changed ad lead stages to Marketio (one request per connected workspace)
try {
    $out['marketio_outcomes'] = outcome_sync_all();
} catch (Throwable $e) {
    $out['marketio_err'] = $e->getMessage();
}

// 1) Refresh account quality rating & live messaging limit from Meta once every ~2 hours
if ((int)date('i') === 7 && ((int)date('G') % 2 === 0)) {
    foreach (rows('SELECT a.* FROM wa_accounts a JOIN workspaces w ON w.id = a.workspace_id WHERE w.status = "active"') as $acct) {
        try {
            $business = graph_for($acct)->call('GET', $acct['waba_id'], ['fields'=>'owner_business_info,whatsapp_business_manager_messaging_limit']);
            $portfolio = $business['data']['owner_business_info']['id'] ?? null;
            $tier = $business['data']['whatsapp_business_manager_messaging_limit'] ?? null;
            if ($portfolio) q('UPDATE wa_accounts SET portfolio_id=? WHERE id=?', [$portfolio,$acct['id']]);
            if ($tier && $tier !== 'UNTIERED') {
                $acct['messaging_limit'] = Graph::tierToLimit($tier);
                q('UPDATE wa_accounts SET messaging_limit=? WHERE id=?', [$acct['messaging_limit'],$acct['id']]);
            }
            $info = graph_for($acct)->phoneInfo($acct['phone_number_id']);
            if ($info['ok']) {
                $lim = !$tier && isset($info['data']['messaging_limit_tier']) ? Graph::tierToLimit((string)$info['data']['messaging_limit_tier']) : (int)$acct['messaging_limit'];
                q('UPDATE wa_accounts SET display_phone = COALESCE(?, display_phone), verified_name = COALESCE(?, verified_name), quality_rating = COALESCE(?, quality_rating), messaging_limit = ? WHERE id = ?', [
                    $info['data']['display_phone_number'] ?? null,
                    $info['data']['verified_name'] ?? null,
                    $info['data']['quality_rating'] ?? null,
                    $lim,
                    $acct['id'],
                ]);
            }
        } catch (Throwable $e) {}
    }
}

// 2) Enqueue due scheduled/sending broadcast batches (paced to live messaging limits)
try {
    $out['broadcast_enqueued'] = queue_due_broadcasts();
} catch (Throwable $e) {
    $out['broadcast_err'] = $e->getMessage();
}

// 3) Resume waiting workflow timers (Wait steps)
if (function_exists('workflow_tick_timers')) {
    try {
        $out['workflow_timers'] = workflow_tick_timers();
    } catch (Throwable $e) {
        $out['workflow_err'] = $e->getMessage();
    }
}

// 4) Run scheduled & inactivity automations (2h/24h cart drop-off, Day 2/5 B2B drips, morning owner summary)
if (function_exists('automation_tick_cron')) {
    try {
        $out['automations'] = automation_tick_cron();
    } catch (Throwable $e) {
        $out['automation_err'] = $e->getMessage();
    }
}

// 5) Dispatch outbound_queue items with atomic row locking & exponential backoff
try {
    $out['queue'] = process_outbound_queue(45, 42);
} catch (Throwable $e) {
    $out['queue_err'] = $e->getMessage();
}

$out['elapsed_ms'] = (int)round((microtime(true) - $t0) * 1000);
if (in_array('--verbose', $argv ?? [], true)) {
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}

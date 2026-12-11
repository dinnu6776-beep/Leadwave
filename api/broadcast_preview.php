<?php
declare(strict_types=1);
/* Live AJAX preview for Broadcasts: audience counts, exclusions, cost estimate, limit pacing & 3-contact message previews. */
require dirname(__DIR__) . '/lib/bootstrap.php';
require_login();
$wsId = require_ws();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
csrf_check();
session_write_close();

$in = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
$acct = wa_account($wsId, !empty($in['wa_account_id']) ? (int)$in['wa_account_id'] : null);
if (!$acct) json_out(['error' => 'No WhatsApp number connected'], 400);

$tpl = !empty($in['template_id'])
    ? row("SELECT * FROM templates WHERE id = ? AND wa_account_id = ? AND status = 'APPROVED'", [(int)$in['template_id'], $acct['id']])
    : null;

$filter = [];
if (!empty($in['segment_id'])) {
    $seg = row('SELECT filter_json FROM segments WHERE id = ? AND workspace_id = ?', [(int)$in['segment_id'], $wsId]);
    if ($seg) $filter = json_decode((string)$seg['filter_json'], true) ?: [];
} else {
    $filter = (array)($in['filter'] ?? []);
}

$skipSent = !empty($in['skip_sent']);
$limit = max(0, (int)($in['limit'] ?? 0));
$eval = evaluate_broadcast_audience($wsId, $filter, $tpl, $skipSent, $limit);
$count = $eval['eligible_count'];

$cat = strtolower((string)($tpl['category'] ?? 'marketing'));
$rc = rate_card('IN');
$unitRate = $cat === 'utility' ? (float)$rc['utility_rate'] : ($cat === 'authentication' ? (float)$rc['authentication_rate'] : (float)$rc['marketing_rate']);
$totalCost = round($count * $unitRate, 2);

$allowance = acct_daily_allowance_left($acct);
$dailyLimit = (int)($acct['messaging_limit'] ?? 250);
$sendToday = $allowance === null ? $count : min($count, $allowance);
$queuedOverflow = max(0, $count - $sendToday);

$varSpecs = array_map('strval', (array)($in['vars'] ?? []));
$previews = [];
if ($tpl) {
    foreach ($eval['sample_contacts'] as $sc) {
        $resolved = resolve_template_vars(array_slice($varSpecs, 0, (int)$tpl['param_count']), $sc);
        $previews[] = [
            'contact' => ($sc['name'] ?: '+' . $sc['wa_id']) . ($sc['city'] ? ' · ' . $sc['city'] : ''),
            'text' => template_display_body($tpl, $resolved),
        ];
    }
}

json_out([
    'ok' => true,
    'matched_total' => $eval['matched_total'],
    'removed_no_optin' => $eval['removed_no_optin'],
    'removed_freq_cap' => $eval['removed_freq_cap'],
    'removed_already_sent' => $eval['removed_already_sent'],
    'eligible_count' => $count,
    'category' => strtoupper($cat),
    'unit_rate_inr' => $unitRate,
    'estimated_cost_inr' => $totalCost,
    'daily_limit' => $dailyLimit,
    'allowance_left' => $allowance,
    'send_today' => $sendToday,
    'queued_overflow' => $queuedOverflow,
    'previews' => $previews,
]);

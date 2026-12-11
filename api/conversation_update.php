<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require_login();
$ws = require_ws();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
csrf_check();
session_write_close();

$in = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
$conv = row('SELECT * FROM conversations WHERE id = ? AND workspace_id = ?', [(int)($in['c'] ?? 0), $ws]);
if (!$conv) json_out(['error' => 'Chat not found'], 404);

if (isset($in['lead_stage'])) {
    if (!isset(LEAD_STAGES[$in['lead_stage']])) json_out(['error' => 'Unknown stage'], 400);
    // The junk reason only means something while the lead is junk.
    q('UPDATE conversations SET lead_stage = ?, junk_reason = IF(? = \'junk\', junk_reason, NULL) WHERE id = ?', [$in['lead_stage'], $in['lead_stage'], $conv['id']]);
}
if (array_key_exists('junk_reason', $in)) {
    $r = (string)($in['junk_reason'] ?? '');
    if ($r !== '' && !isset(JUNK_REASONS[$r])) json_out(['error' => 'Unknown junk reason'], 400);
    q("UPDATE conversations SET junk_reason = ? WHERE id = ? AND lead_stage = 'junk'", [$r === '' ? null : $r, $conv['id']]);
}
if (array_key_exists('lead_value', $in)) {
    $v = $in['lead_value'] === '' || $in['lead_value'] === null ? null : (float)$in['lead_value'];
    q('UPDATE conversations SET lead_value = ? WHERE id = ?', [$v, $conv['id']]);
}
if (array_key_exists('assigned_user_id', $in)) {
    $uid = (int)$in['assigned_user_id'];
    $validUid = $uid > 0 && val('SELECT id FROM users WHERE id = ? AND workspace_id = ?', [$uid, $ws]) ? $uid : null;
    q('UPDATE conversations SET assigned_user_id = ? WHERE id = ?', [$validUid, $conv['id']]);
}
if (array_key_exists('bot_paused', $in)) {
    if ($in['bot_paused']) {
        workflow_stop_all_for_contact($ws, (int)$conv['contact_id'], 'handed_off');
        q('UPDATE conversations SET bot_paused_until = DATE_ADD(NOW(), INTERVAL 24 HOUR) WHERE id = ?', [$conv['id']]);
    } else {
        q('UPDATE conversations SET bot_paused_until = NULL WHERE id = ?', [$conv['id']]);
    }
}
if (!empty($in['start_workflow_id'])) {
    $wf = row('SELECT * FROM workflows WHERE id = ? AND workspace_id = ?', [(int)$in['start_workflow_id'], $ws]);
    $acct = wa_account($ws, (int)$conv['wa_account_id']);
    $contact = row('SELECT * FROM contacts WHERE id = ?', [$conv['contact_id']]);
    if ($wf && $acct && $contact) {
        q('UPDATE conversations SET bot_paused_until = NULL WHERE id = ?', [$conv['id']]);
        workflow_start($ws, $wf, $acct, $conv, $contact, ['force' => true]);
    }
}
$contactFields = [];
foreach (['name', 'email', 'tags', 'notes', 'city', 'customer_type'] as $k) {
    if (array_key_exists($k, $in)) {
        if ($k === 'customer_type' && !in_array($in[$k], ['unknown', 'b2c', 'b2b'], true)) continue;
        $contactFields[$k] = mb_substr(trim((string)$in[$k]), 0, $k === 'notes' ? 5000 : 190);
    }
}
if (array_key_exists('opted_in', $in)) {
    record_consent($ws, (int)$conv['contact_id'], (bool)$in['opted_in'], $in['opted_in'] ? 'agent confirmed in chat' : 'agent opted out in chat');
}
if ($contactFields) {
    $sets = implode(', ', array_map(fn($k) => "$k = :$k", array_keys($contactFields)));
    q("UPDATE contacts SET $sets WHERE id = :id", $contactFields + ['id' => $conv['contact_id']]);
}
json_out(['ok' => true]);

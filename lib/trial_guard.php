<?php
declare(strict_types=1);

/*
 * Trial guard and client label (QuickInsight's own LeadWave workspace is the "home" workspace).
 *
 * Called from require_ws() in lib/functions.php for every non-superadmin page load:
 *  1. Once per session, the client is saved as a contact in the home workspace with the
 *     "LeadWave clients" label (plus "Trial" while on the free trial).
 *  2. When the 14-day trial has ended, the client gets one WhatsApp message (template
 *     lw_trial_ended) asking them to subscribe via +91 90597 46776, and is labelled
 *     "Trial expired". require_ws() then sends them to billing.php as before.
 *
 * Never throws: any failure is logged and the page carries on.
 */

const LW_CLIENT_LABEL = 'LeadWave clients';
const LW_TRIAL_LABEL = 'Trial';
const LW_EXPIRED_LABEL = 'Trial expired';
const LW_TRIAL_TEMPLATE = 'lw_trial_ended';

function lw_home_ws(): int
{
    return (int)cfg('lw_home_workspace_id', 1);
}

function lw_add_tags(int $ws, int $contactId, array $add, array $remove = []): void
{
    $cur = (string)val('SELECT tags FROM contacts WHERE id = ? AND workspace_id = ?', [$contactId, $ws]);
    $have = array_values(array_filter(array_map('trim', explode(',', $cur)), 'strlen'));
    $lower = array_map('mb_strtolower', $have);
    foreach ($add as $t) {
        if (!in_array(mb_strtolower($t), $lower, true)) { $have[] = $t; $lower[] = mb_strtolower($t); }
    }
    if ($remove) {
        $rm = array_map('mb_strtolower', $remove);
        $have = array_values(array_filter($have, static fn($t) => !in_array(mb_strtolower($t), $rm, true)));
    }
    q('UPDATE contacts SET tags = ? WHERE id = ? AND workspace_id = ?', [mb_substr(implode(', ', $have), 0, 255), $contactId, $ws]);
}

/** Save a client workspace as a labelled contact in the home workspace. Returns the contact id or 0. */
function lw_label_client(array $w): int
{
    $home = lw_home_ws();
    if ((int)$w['id'] === $home) return 0;
    $phone = preg_replace('/\D+/', '', (string)($w['phone'] ?? ''));
    if (strlen($phone) === 10) $phone = '91' . $phone;
    if (strlen($phone) < 8) return 0;
    $owner = (string)val("SELECT name FROM users WHERE workspace_id = ? AND role = 'owner' ORDER BY id LIMIT 1", [(int)$w['id']]);
    $name = trim($owner) !== '' ? trim($owner) . ' (' . $w['name'] . ')' : (string)$w['name'];
    $cid = upsert_contact($home, $phone, mb_substr($name, 0, 120), 'leadwave_signup');
    $isTrial = ($w['plan'] ?? '') === 'trial';
    $add = [LW_CLIENT_LABEL];
    $remove = [];
    if ($isTrial && !trial_expired($w)) $add[] = LW_TRIAL_LABEL;
    if ($isTrial && trial_expired($w)) { $add[] = LW_EXPIRED_LABEL; $remove[] = LW_TRIAL_LABEL; }
    if (!$isTrial) $remove = [LW_TRIAL_LABEL, LW_EXPIRED_LABEL];
    lw_add_tags($home, $cid, $add, $remove);
    return $cid;
}

/** Send the one-time "trial ended" WhatsApp message. */
function lw_send_trial_notice(array $w, int $contactId): void
{
    $home = lw_home_ws();
    q('CREATE TABLE IF NOT EXISTS lw_trial_notices (
        workspace_id INT UNSIGNED NOT NULL PRIMARY KEY,
        phone VARCHAR(32) NULL,
        status VARCHAR(20) NOT NULL,
        error_text VARCHAR(255) NULL,
        sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    if (row('SELECT workspace_id FROM lw_trial_notices WHERE workspace_id = ?', [(int)$w['id']])) return;

    $acct = wa_account($home);
    if (!$acct) return;
    $tpl = row("SELECT * FROM templates WHERE wa_account_id = ? AND name = ? AND UPPER(COALESCE(status, '')) = 'APPROVED' ORDER BY id LIMIT 1",
        [(int)$acct['id'], LW_TRIAL_TEMPLATE]);
    if (!$tpl) return; // template not approved yet: try again on the next visit

    $phone = (string)val('SELECT wa_id FROM contacts WHERE id = ? AND workspace_id = ?', [$contactId, $home]);
    if ($phone === '') return;

    // Claim first so two tabs opening at once cannot send twice.
    $claim = q('INSERT IGNORE INTO lw_trial_notices (workspace_id, phone, status) VALUES (?, ?, ?)', [(int)$w['id'], $phone, 'sending']);
    if ($claim->rowCount() !== 1) return;

    $owner = (string)val("SELECT name FROM users WHERE workspace_id = ? AND role = 'owner' ORDER BY id LIMIT 1", [(int)$w['id']]);
    $first = trim(explode(' ', trim($owner) !== '' ? trim($owner) : 'there')[0]) ?: 'there';
    $biz = trim((string)$w['name']) ?: 'your business';

    $res = graph_for($acct)->sendTemplate((string)$acct['phone_number_id'], $phone, [
        'name' => LW_TRIAL_TEMPLATE,
        'language' => ['code' => (string)($tpl['language'] ?: 'en')],
        'components' => [[
            'type' => 'body',
            'parameters' => [['type' => 'text', 'text' => $first], ['type' => 'text', 'text' => $biz]],
        ]],
    ]);
    $wamid = $res['data']['messages'][0]['id'] ?? null;
    $err = $res['ok'] ? null : mb_substr((string)$res['error'], 0, 250);
    $body = "Hi $first, your 14-day LeadWave free trial for $biz has ended.\n\nYour contacts, chats and settings are saved. To subscribe and switch your account back on, reply to this message or call us at +91 90597 46776.";

    try {
        $conv = get_conversation($home, (int)$acct['id'], $contactId);
        log_outbound($conv, 'template', $body, $wamid, $err, null);
    } catch (Throwable $e) {
        error_log('[trial_guard] log: ' . $e->getMessage());
    }
    q('UPDATE lw_trial_notices SET status = ?, error_text = ? WHERE workspace_id = ?', [$err ? 'failed' : 'sent', $err, (int)$w['id']]);

    if (function_exists('notify_admin')) {
        notify_admin('Trial ended: ' . $biz, "Workspace: $biz (#{$w['id']})\nWhatsApp: +$phone\nTrial-ended message: " . ($err ? "FAILED - $err" : 'sent'));
    }
}

/** Entry point from require_ws(). */
function lw_trial_guard(?array $w): void
{
    try {
        if (!$w || (int)$w['id'] === lw_home_ws()) return;
        $expired = trial_expired($w);
        $key = 'lw_labelled_' . (int)$w['id'] . '_' . ($expired ? 'x' : (string)($w['plan'] ?? ''));
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION[$key]) && !$expired) return;
        $cid = lw_label_client($w);
        if (session_status() === PHP_SESSION_ACTIVE) $_SESSION[$key] = 1;
        if ($expired && $cid) lw_send_trial_notice($w, $cid);
    } catch (Throwable $e) {
        error_log('[trial_guard] ' . $e->getMessage());
    }
}

/** Label every client workspace now (run once from CLI). Returns how many were labelled. */
function lw_label_all_clients(): int
{
    $n = 0;
    foreach (rows('SELECT * FROM workspaces WHERE id <> ?', [lw_home_ws()]) as $w) {
        try { if (lw_label_client($w)) $n++; } catch (Throwable $e) { error_log('[trial_guard] ' . $e->getMessage()); }
    }
    return $n;
}

<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require_login();
$ws = require_ws();
session_write_close();

$cid = (int)($_GET['c'] ?? 0);
$conv = row('SELECT c.*, ct.name, ct.wa_id, ct.email, ct.tags, ct.city, ct.customer_type, ct.opted_in, ct.notes, ct.source, ct.id AS contact_id,
    a.phone_number_id, a.display_phone
    FROM conversations c JOIN contacts ct ON ct.id = c.contact_id JOIN wa_accounts a ON a.id = c.wa_account_id
    WHERE c.id = ? AND c.workspace_id = ?', [$cid, $ws]);
if (!$conv) json_out(['error' => 'Chat not found'], 404);

$after = (int)($_GET['after'] ?? 0);
$msgs = rows('SELECT m.id, m.direction, m.type, m.body, m.status, m.error_text, m.media_path, m.media_mime, m.media_filename, m.payload, m.created_at, u.name AS agent
    FROM messages m LEFT JOIN users u ON u.id = m.sent_by_user_id
    WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id ASC LIMIT 500', [$cid, $after]);
foreach ($msgs as &$m) {
    $m['time'] = date('d M, h:i a', strtotime($m['created_at']));
    $type = (string)$m['type'];
    $m['media'] = null;
    $m['loc'] = null;
    if (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
        $hasMedia = !empty($m['media_path']);
        $fname = (string)($m['media_filename'] ?? '');
        if (!$hasMedia && !empty($m['payload'])) {
            $pl = json_decode((string)$m['payload'], true) ?: [];
            $hasMedia = !empty($pl[$type]['id']);
            if ($fname === '' && !empty($pl[$type]['filename'])) $fname = (string)$pl[$type]['filename'];
        }
        if ($hasMedia) {
            $m['media'] = [
                'kind' => $type === 'sticker' ? 'image' : $type,
                'url' => 'api/media.php?m=' . (int)$m['id'],
                'filename' => $fname ?: ucfirst($type),
                'mime' => (string)($m['media_mime'] ?? ''),
            ];
        }
    } elseif ($type === 'location' && !empty($m['payload'])) {
        $pl = json_decode((string)$m['payload'], true) ?: [];
        if (isset($pl['location']['latitude'], $pl['location']['longitude'])) {
            $m['loc'] = [
                'lat' => (float)$pl['location']['latitude'],
                'lng' => (float)$pl['location']['longitude'],
                'name' => (string)($pl['location']['name'] ?? ($pl['location']['address'] ?? 'Shared location')),
            ];
        }
    }
    unset($m['media_path'], $m['media_mime'], $m['media_filename'], $m['payload']);
}
unset($m);

// mark as read (in LeadWave and blue ticks on WhatsApp)
if ((int)$conv['unread'] > 0) {
    q('UPDATE conversations SET unread = 0 WHERE id = ?', [$cid]);
    $lastIn = row("SELECT wamid FROM messages WHERE conversation_id = ? AND direction = 'in' ORDER BY id DESC LIMIT 1", [$cid]);
    $acct = wa_account($ws, (int)$conv['wa_account_id']);
    if ($lastIn && $acct) graph_for($acct)->markRead($acct['phone_number_id'], $lastIn['wamid']);
}

// the latest status of already-loaded outbound messages (ticks update live)
$statuses = [];
if ($after > 0) {
    foreach (rows("SELECT id, status, error_text FROM messages WHERE conversation_id = ? AND direction = 'out' AND id <= ? ORDER BY id DESC LIMIT 50", [$cid, $after]) as $s) {
        $statuses[$s['id']] = ['status' => $s['status'], 'error' => $s['error_text']];
    }
}

$windowLeft = $conv['last_inbound_at'] ? max(0, 86400 - (time() - strtotime($conv['last_inbound_at']))) : 0;
$fepLeft = !empty($conv['fep_expires_at']) ? max(0, strtotime((string)$conv['fep_expires_at']) - time()) : 0;
$botPaused = !empty($conv['bot_paused_until']) && strtotime((string)$conv['bot_paused_until']) > time();
json_out([
    'conv' => [
        'id' => (int)$conv['id'], 'wa_account_id' => (int)$conv['wa_account_id'],
        'assigned_user_id' => $conv['assigned_user_id'] ? (int)$conv['assigned_user_id'] : 0,
        'bot_paused' => $botPaused,
        'label' => $conv['name'] ?: '+' . $conv['wa_id'], 'name' => $conv['name'],
        'wa_id' => $conv['wa_id'], 'email' => $conv['email'], 'tags' => $conv['tags'], 'notes' => $conv['notes'],
        'city' => $conv['city'] ?? '', 'customer_type' => $conv['customer_type'] ?? 'unknown',
        'opted_in' => (bool)$conv['opted_in'], 'source' => $conv['source'], 'contact_id' => (int)$conv['contact_id'],
        'lead_stage' => $conv['lead_stage'], 'lead_value' => $conv['lead_value'], 'junk_reason' => $conv['junk_reason'] ?? null,
        'window_open' => $windowLeft > 0, 'window_left_h' => round($windowLeft / 3600, 1),
        'fep_open' => $fepLeft > 0, 'fep_left_h' => round($fepLeft / 3600, 1),
        'ad' => $conv['ad_source_id'] ? [
            'type' => $conv['ad_source_type'], 'id' => $conv['ad_source_id'], 'url' => $conv['ad_source_url'],
            'headline' => $conv['ad_headline'], 'body' => $conv['ad_body'],
        ] : null,
        'via' => $conv['display_phone'],
    ],
    'messages' => $msgs,
    'statuses' => (object)$statuses,
]);

<?php
declare(strict_types=1);
/*
 * Send a message.
 * POST JSON: {c: conversationId} or {contact_id, wa_account_id?} plus
 *   {type:"text", body:"..."}  (only inside the 24h window)
 *   {type:"template", template_id, params:["..",".."]}
 * POST multipart/form-data: c, type="media", caption?, file (only inside the 24h window)
 */
require dirname(__DIR__) . '/lib/bootstrap.php';
$u = require_login();
$ws = require_ws();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
csrf_check();
session_write_close();

$isMultipart = str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
$in = $isMultipart ? $_POST : (json_decode(file_get_contents('php://input') ?: '[]', true) ?: []);

if (!empty($in['c'])) {
    $conv = row('SELECT * FROM conversations WHERE id = ? AND workspace_id = ?', [(int)$in['c'], $ws]);
    if (!$conv) json_out(['error' => 'Chat not found'], 404);
    $acct = wa_account($ws, (int)$conv['wa_account_id']);
} elseif (!empty($in['contact_id'])) {
    $contact = row('SELECT * FROM contacts WHERE id = ? AND workspace_id = ?', [(int)$in['contact_id'], $ws]);
    if (!$contact) json_out(['error' => 'Contact not found'], 404);
    $acct = wa_account($ws, !empty($in['wa_account_id']) ? (int)$in['wa_account_id'] : null);
    if (!$acct) json_out(['error' => 'Connect a WhatsApp number first'], 400);
    $conv = get_conversation($ws, (int)$acct['id'], (int)$contact['id']);
} else {
    json_out(['error' => 'Missing chat'], 400);
}
if (!$acct) json_out(['error' => 'WhatsApp account not found'], 404);

$to = (string)val('SELECT wa_id FROM contacts WHERE id = ?', [$conv['contact_id']]);
$g = graph_for($acct);

if (($in['type'] ?? '') === 'text') {
    $body = trim((string)($in['body'] ?? ''));
    if ($body === '') json_out(['error' => 'Type a message'], 400);
    if (mb_strlen($body) > 4096) json_out(['error' => 'Message is too long (4096 characters max)'], 400);
    if (!window_open($conv['last_inbound_at'])) {
        json_out(['error' => 'The 24-hour reply window is closed. Send an approved template instead.'], 400);
    }
    $res = $g->sendText($acct['phone_number_id'], $to, $body);
    $mid = log_outbound($conv, 'text', $body, $res['data']['messages'][0]['id'] ?? null, $res['error'], (int)$u['id']);
    json_out(['ok' => $res['ok'], 'error' => $res['error'], 'id' => $mid], $res['ok'] ? 200 : 502);
}

if (($in['type'] ?? '') === 'media') {
    if (!window_open($conv['last_inbound_at'])) {
        json_out(['error' => 'The 24-hour reply window is closed. Send an approved template instead.'], 400);
    }
    $f = $_FILES['file'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json_out(['error' => 'Choose a valid file to send (up to 16 MB).'], 400);
    }
    $caption = mb_substr(trim((string)($in['caption'] ?? '')), 0, 1024);
    $origName = basename((string)($f['name'] ?? 'attachment'));
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $rules = [
        'jpg' => ['image/jpeg', 5 << 20, 'image'], 'jpeg' => ['image/jpeg', 5 << 20, 'image'],
        'png' => ['image/png', 5 << 20, 'image'], 'webp' => ['image/webp', 5 << 20, 'image'],
        'mp4' => ['video/mp4', 16 << 20, 'video'],
        'mp3' => ['audio/mpeg', 16 << 20, 'audio'], 'ogg' => ['audio/ogg', 16 << 20, 'audio'], 'm4a' => ['audio/mp4', 16 << 20, 'audio'],
        'pdf' => ['application/pdf', 16 << 20, 'document'],
        'doc' => ['application/msword', 16 << 20, 'document'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 16 << 20, 'document'],
        'xls' => ['application/vnd.ms-excel', 16 << 20, 'document'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 16 << 20, 'document'],
        'csv' => ['text/csv', 16 << 20, 'document'], 'txt' => ['text/plain', 16 << 20, 'document'],
    ];
    $rule = $rules[$ext] ?? null;
    if (!$rule) json_out(['error' => 'Unsupported file type. Allowed: JPG, PNG, WebP, MP4, MP3/OGG/M4A, PDF, DOC/DOCX, XLS/XLSX, CSV, TXT.'], 400);
    if ($f['size'] > $rule[1]) json_out(['error' => 'File is too large (images max 5 MB; videos, audio and documents max 16 MB).'], 400);

    $mime = $rule[0];
    $kind = $rule[2];
    $dir = ensure_private_media_dir($ws);
    $stored = 'out-' . time() . '-' . bin2hex(random_bytes(6)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
    $absPath = "$dir/$stored";
    if (!move_uploaded_file($f['tmp_name'], $absPath)) json_out(['error' => 'Could not save uploaded file.'], 500);

    $up = $g->uploadMedia($acct['phone_number_id'], $absPath, $mime, $origName);
    if (!$up['ok']) {
        @unlink($absPath);
        json_out(['error' => 'Meta rejected the file: ' . $up['error']], 502);
    }
    $res = $g->sendMedia($acct['phone_number_id'], $to, $kind, (string)$up['data']['id'], $caption, $origName);
    $displayBody = $caption !== '' ? $caption : ($kind === 'document' ? $origName : '');
    $mid = log_outbound($conv, $kind, $displayBody, $res['data']['messages'][0]['id'] ?? null, $res['error'], (int)$u['id'],
        ['media_id' => $up['data']['id']], ['path' => "uploads/media/$ws/$stored", 'mime' => $mime, 'filename' => $origName]);
    json_out(['ok' => $res['ok'], 'error' => $res['error'], 'id' => $mid], $res['ok'] ? 200 : 502);
}

if (($in['type'] ?? '') === 'template') {
    $tpl = row("SELECT * FROM templates WHERE id = ? AND wa_account_id = ? AND status = 'APPROVED'", [(int)($in['template_id'] ?? 0), $acct['id']]);
    if (!$tpl) json_out(['error' => 'Pick an approved template for this WhatsApp number'], 400);
    if (in_array(strtoupper((string)($tpl['header_format'] ?? '')), ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && empty($tpl['header_media_url'])) {
        json_out(['error' => 'This template requires a header file. Upload it on the Templates page first.'], 400);
    }
    $params = array_map('strval', array_slice((array)($in['params'] ?? []), 0, (int)$tpl['param_count']));
    if (count($params) < (int)$tpl['param_count'] || in_array('', array_map('trim', $params), true)) {
        json_out(['error' => 'Fill in every template variable'], 400);
    }
    $res = $g->sendTemplate($acct['phone_number_id'], $to, template_payload($tpl, $params));
    $shown = template_display_body($tpl, $params);
    $mid = log_outbound($conv, 'template', $shown, $res['data']['messages'][0]['id'] ?? null, $res['error'], (int)$u['id'], ['template' => $tpl['name']]);
    json_out(['ok' => $res['ok'], 'error' => $res['error'], 'id' => $mid, 'c' => (int)$conv['id']], $res['ok'] ? 200 : 502);
}

json_out(['error' => 'Unknown message type'], 400);

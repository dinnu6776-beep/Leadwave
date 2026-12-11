<?php
declare(strict_types=1);
/*
 * Authenticated, workspace-scoped chat media streamer.
 * Serves cached inbound/outbound files from uploads/media/<ws>/, or lazily fetches
 * from Meta Graph API for older inbound messages whose media hasn't been cached yet.
 */
require dirname(__DIR__) . '/lib/bootstrap.php';
require_login();
$ws = require_ws();
session_write_close();

$mid = (int)($_GET['m'] ?? 0);
if ($mid <= 0) { http_response_code(400); exit('Bad request'); }

$m = row('SELECT m.id, m.type, m.media_path, m.media_mime, m.media_filename, m.payload, c.wa_account_id
    FROM messages m JOIN conversations c ON c.id = m.conversation_id
    WHERE m.id = ? AND c.workspace_id = ?', [$mid, $ws]);
if (!$m) { http_response_code(404); exit('Not found'); }

$relPath = (string)($m['media_path'] ?? '');
$mime = (string)($m['media_mime'] ?? '');
$filename = (string)($m['media_filename'] ?? '');

$absPath = $relPath !== '' ? LW_ROOT . '/' . ltrim($relPath, '/') : '';
if ($absPath === '' || !is_file($absPath)) {
    // Lazy fallback: fetch from Meta Graph API using media ID in stored webhook payload
    $payload = json_decode((string)($m['payload'] ?? ''), true) ?: [];
    $type = (string)$m['type'];
    $mediaId = (string)($payload[$type]['id'] ?? '');
    $acct = wa_account($ws, (int)$m['wa_account_id']);
    if ($mediaId === '' || !$acct) { http_response_code(404); exit('Media unavailable'); }
    $cached = fetch_and_cache_inbound_media($ws, $acct, (int)$m['id'], $mediaId, $filename ?: ($payload[$type]['filename'] ?? null));
    if (!$cached) { http_response_code(502); exit('Could not retrieve media from WhatsApp (it may have expired)'); }
    $absPath = LW_ROOT . '/' . ltrim($cached['path'], '/');
    $mime = $cached['mime'];
    $filename = $cached['filename'];
}

$uploadsRoot = realpath(LW_ROOT . '/uploads');
$realFile = realpath($absPath);
if (!$uploadsRoot || !$realFile || !str_starts_with($realFile, $uploadsRoot . DIRECTORY_SEPARATOR)) {
    http_response_code(403);
    exit('Forbidden');
}

if ($mime === '' && function_exists('mime_content_type')) $mime = (string)mime_content_type($realFile);
$mime = strtolower(trim(explode(';', $mime)[0])) ?: 'application/octet-stream';
$safeName = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $filename ?: basename($realFile));

$inlineOk = str_starts_with($mime, 'image/') || str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/') || $mime === 'application/pdf';
$disp = ((!empty($_GET['dl']) || !$inlineOk) ? 'attachment' : 'inline') . '; filename="' . $safeName . '"';

header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; media-src \'self\'; style-src \'unsafe-inline\'');
header('Cache-Control: private, max-age=86400');
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($realFile));
header('Content-Disposition: ' . $disp);
readfile($realFile);

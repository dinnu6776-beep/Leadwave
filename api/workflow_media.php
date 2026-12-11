<?php
declare(strict_types=1);
/*
 * Upload PDF, Image, or Video attachments directly from Flow Studio (api/workflow_media.php).
 * Files are saved under /uploads/tpl/<ws>-<rand>/ and delivered natively via Meta Media API.
 */
require dirname(__DIR__) . '/lib/bootstrap.php';
require_login();
$wsId = require_ws();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
csrf_check();
session_write_close();

$f = $_FILES['file'] ?? null;
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    json_out(['error' => 'Choose a PDF, image, or MP4 file to upload.'], 400);
}
if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    json_out(['error' => 'Upload failed — file may exceed server upload limit.'], 400);
}

$origName = basename((string)($f['name'] ?? 'attachment'));
$ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
$rules = [
    'jpg'  => ['image/jpeg',      5 << 20,  'image',    ['image/jpeg', 'image/pjpeg']],
    'jpeg' => ['image/jpeg',      5 << 20,  'image',    ['image/jpeg', 'image/pjpeg']],
    'png'  => ['image/png',       5 << 20,  'image',    ['image/png']],
    'webp' => ['image/webp',      5 << 20,  'image',    ['image/webp']],
    'mp4'  => ['video/mp4',       16 << 20, 'video',    ['video/mp4', 'application/mp4']],
    'pdf'  => ['application/pdf', 16 << 20, 'document', ['application/pdf']],
];
$rule = $rules[$ext] ?? null;
if (!$rule) {
    json_out(['error' => 'Unsupported file type. Allowed: PDF, JPG, PNG, WebP, or MP4.'], 400);
}
if ((int)($f['size'] ?? 0) > $rule[1]) {
    json_out(['error' => 'File too large (images max 5 MB; PDFs & MP4 videos max 16 MB).'], 400);
}

if (function_exists('mime_content_type')) {
    $detected = strtolower(trim(explode(';', (string)mime_content_type($f['tmp_name']))[0]));
    if ($detected !== '' && !in_array($detected, $rule[3], true)) {
        json_out(['error' => 'File contents do not match the .' . $ext . ' extension.'], 400);
    }
}

$sub = $wsId . '-' . bin2hex(random_bytes(8));
$dir = LW_ROOT . '/uploads/tpl/' . $sub;
if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
    json_out(['error' => 'Could not prepare upload folder.'], 500);
}
$base = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($origName, PATHINFO_FILENAME)), '._-') ?: 'file';
$name = mb_substr($base, 0, 80) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
$absPath = "$dir/$name";
if (!move_uploaded_file($f['tmp_name'], $absPath)) {
    json_out(['error' => 'Could not save uploaded file.'], 500);
}

json_out([
    'ok' => true,
    'url' => "/uploads/tpl/$sub/$name",
    'filename' => $name,
    'kind' => $rule[2],
    'mime' => $rule[0],
]);

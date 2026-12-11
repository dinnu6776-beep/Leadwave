<?php
 declare(strict_types=1);
// Legacy progress endpoint. All sends go through the shared outbound queue.
require dirname(__DIR__) . '/lib/bootstrap.php';
require_login();
$ws = require_ws();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
csrf_check();

$bid = (int)($_GET['id'] ?? 0);
$progress = row('SELECT sent, failed, total, status FROM broadcasts WHERE id = ? AND workspace_id = ?', [$bid, $ws]);
if (!$progress) json_out(['error' => 'Broadcast not found'], 404);
json_out(['done' => $progress['status'] !== 'sending'] + $progress);

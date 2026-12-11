<?php
declare(strict_types=1);
// Read-only campaign progress. The scheduled worker dispatches messages.
require dirname(__DIR__) . '/lib/bootstrap.php';
require_login();
$wsId = require_ws();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
csrf_check();
session_write_close();

$rows = rows('SELECT b.id, b.status, b.total, b.sent, b.failed, b.replied, b.optouts,
    (SELECT COUNT(*) FROM broadcast_recipients r JOIN messages m ON m.wamid = r.wamid WHERE r.broadcast_id = b.id AND m.status IN ("delivered","read")) AS delivc,
    (SELECT COUNT(*) FROM broadcast_recipients r JOIN messages m ON m.wamid = r.wamid WHERE r.broadcast_id = b.id AND m.status = "read") AS readc
    FROM broadcasts b WHERE b.workspace_id = ? ORDER BY b.id DESC LIMIT 20', [$wsId]);

json_out(['ok' => true, 'campaigns' => $rows]);

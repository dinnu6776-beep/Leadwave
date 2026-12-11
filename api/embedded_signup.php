<?php
declare(strict_types=1);
/* Finishes Embedded Signup: exchanges the code, subscribes the app and registers the number. */
require dirname(__DIR__) . '/lib/bootstrap.php';
require_once dirname(__DIR__) . '/lib/site.php';
$u = require_login();
$ws = require_ws();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
csrf_check();
if (!in_array($u['role'], ['superadmin', 'owner'], true)) json_out(['error' => 'Only the account owner can connect a number'], 403);

$in = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
$code = (string)($in['code'] ?? '');
$waba = preg_replace('/\D/', '', (string)($in['waba_id'] ?? ''));
$phone = preg_replace('/\D/', '', (string)($in['phone_number_id'] ?? ''));
if (!$code || !$waba || !$phone) json_out(['error' => 'Signup did not finish. Please try again.'], 400);

$ex = Graph::exchangeCode($code);
if (!$ex['ok']) json_out(['error' => 'Could not get access from Meta: ' . $ex['error']], 502);
$token = $ex['data']['access_token'];
$g = new Graph($token);

$sub = $g->subscribeApp($waba);
$pin = (string)random_int(100000, 999999);
$reg = $g->registerPhone($phone, $pin); // fails harmlessly if already registered
$info = $g->phoneInfo($phone);

try {
    q('INSERT INTO wa_accounts (workspace_id, waba_id, phone_number_id, display_phone, verified_name, quality_rating, access_token_enc, connected_via) VALUES (?,?,?,?,?,?,?,?)', [
        $ws, $waba, $phone, $info['data']['display_phone_number'] ?? null, $info['data']['verified_name'] ?? null,
        $info['data']['quality_rating'] ?? null, enc($token), 'embedded_signup',
    ]);
} catch (PDOException $e) {
    q('UPDATE wa_accounts SET access_token_enc = ?, waba_id = ?, connected_via = ? WHERE phone_number_id = ? AND workspace_id = ?', [enc($token), $waba, 'embedded_signup', $phone, $ws]);
}

$wsName = (string)val('SELECT name FROM workspaces WHERE id = ?', [$ws]);
notify_admin('Number connected: ' . $wsName, 'Workspace: ' . $wsName . ' (#' . $ws . ")\nNumber: " . ($info['data']['display_phone_number'] ?? $phone) . "\nVerified name: " . ($info['data']['verified_name'] ?? '-') . "\nWABA: $waba\nWebhook subscribed: " . ($sub['ok'] ? 'yes' : 'NO - ' . $sub['error']));

json_out([
    'ok' => true,
    'number' => $info['data']['display_phone_number'] ?? $phone,
    'warnings' => array_values(array_filter([
        $sub['ok'] ? null : 'Webhook subscription: ' . $sub['error'],
        $reg['ok'] ? null : (str_contains((string)$reg['error'], 'already') ? null : 'Number registration: ' . $reg['error']),
    ])),
    'pin' => $reg['ok'] ? $pin : null,
]);

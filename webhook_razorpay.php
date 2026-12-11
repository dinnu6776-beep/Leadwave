<?php
declare(strict_types=1);
/*
 * Razorpay Webhook Endpoint: /webhook_razorpay.php?ws=<workspace_id>
 * Verifies X-Razorpay-Signature against the workspace's encrypted webhook secret,
 * updates order payment status, sends WhatsApp confirmation, cancels cart drop-off timers,
 * syncs to Google Sheets, and triggers payment automations.
 */
require __DIR__ . '/lib/bootstrap.php';
if (is_file(__DIR__ . '/lib/WorkflowEngine.php')) require_once __DIR__ . '/lib/WorkflowEngine.php';
if (is_file(__DIR__ . '/lib/AutomationEngine.php')) require_once __DIR__ . '/lib/AutomationEngine.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('POST only'); }

$wsId = (int)($_GET['ws'] ?? 0);
$raw = file_get_contents('php://input') ?: '';
$sig = (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');

if ($wsId <= 0 || $raw === '' || $sig === '') { http_response_code(400); exit('Bad request'); }
$int = ws_integrations($wsId);
$secret = (string)($int['razorpay_webhook_secret'] ?? '');
if ($secret === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), $sig)) {
    http_response_code(401);
    exit('Invalid signature');
}

require_once __DIR__ . '/lib/WebhookJobs.php';
$payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
$key = $wsId . ':' . ($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? hash('sha256', $raw));
webhook_job('razorpay', $key, ['ws' => $wsId, 'payload' => $payload]);
echo 'OK';

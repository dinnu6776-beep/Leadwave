<?php
declare(strict_types=1);

function webhook_job(string $kind, string $key, array $body): void
{
    q("INSERT INTO webhook_jobs (event_key, kind, body) VALUES (?,?,?)
       ON DUPLICATE KEY UPDATE event_key = VALUES(event_key)",
       [hash('sha256', $kind . ':' . $key), $kind, json_encode($body, JSON_THROW_ON_ERROR)]);
}

function apply_payment_event(int $wsId, array $payload): void
{
    $event = $payload['event'] ?? '';
    $plink = $payload['payload']['payment_link']['entity'] ?? [];
    $payment = $payload['payload']['payment']['entity'] ?? [];

    $plinkId = (string)($plink['id'] ?? '');
    $orderIdNote = (int)($plink['notes']['order_id'] ?? 0);

    $order = $plinkId !== ''
        ? row('SELECT * FROM orders WHERE workspace_id = ? AND razorpay_plink_id = ? FOR UPDATE', [$wsId, $plinkId])
        : ($orderIdNote > 0 ? row('SELECT * FROM orders WHERE workspace_id = ? AND id = ? FOR UPDATE', [$wsId, $orderIdNote]) : null);

    if (!$order && $plinkId !== '' && in_array($event, ['payment_link.paid','payment_link.expired','payment_link.cancelled'], true)) {
        throw new RuntimeException('Payment link has no matching order');
    }
    if (!$order) return;
    if ($event === 'payment_link.paid' && $order['payment_status'] !== 'paid') {
        $payId = (string)($payment['id'] ?? '');
        q("UPDATE orders SET payment_status = 'paid', order_status = IF(order_status = 'new', 'confirmed', order_status), razorpay_payment_id = ?, updated_at = NOW() WHERE id = ?",
            [$payId ?: null, $order['id']]);
        webhook_job('paid_effects', (string)$order['id'], ['ws' => $wsId, 'order' => $order['id']]);
    } elseif (in_array($event, ['payment_link.expired', 'payment_link.cancelled'], true) && $order['payment_status'] === 'pending') {
        q("UPDATE orders SET payment_status = 'failed', updated_at = NOW() WHERE id = ?", [$order['id']]);
        webhook_job('failed_effects', (string)$order['id'], ['ws' => $wsId, 'order' => $order['id']]);
    }
}

function payment_effects(string $kind, int $wsId, int $orderId): void
{
    $order = row('SELECT * FROM orders WHERE workspace_id = ? AND id = ?', [$wsId, $orderId]);
    if (!$order) throw new RuntimeException('Missing payment order');
    $contact = row('SELECT * FROM contacts WHERE workspace_id = ? AND id = ?', [$wsId, $order['contact_id']]);
    if (!$contact) throw new RuntimeException('Missing payment contact');
    if ($kind === 'failed_effects') {
        automation_fire_event($wsId, 'payment_failed', $contact, ['order' => $order]);
        return;
    }
    $conv = $order['conversation_id'] ? row('SELECT * FROM conversations WHERE id = ? AND workspace_id = ? AND contact_id = ?', [$order['conversation_id'], $wsId, $contact['id']]) : null;
    if ($order['conversation_id'] && !$conv) throw new RuntimeException('Order conversation unavailable');
    $acct = wa_account($wsId, $conv ? (int)$conv['wa_account_id'] : null);
    $fresh = row('SELECT * FROM orders WHERE id = ?', [$order['id']]) ?: $order;
    finalize_confirmed_order($wsId, $fresh, $contact);

    // Send confirmation on WhatsApp
    if ($acct) {
        $conv ??= get_conversation($wsId, (int)$acct['id'], (int)$contact['id']);
        $receipt = !empty($acct['receipt_template_id']) ? row("SELECT id FROM templates WHERE id = ? AND wa_account_id = ? AND status = 'APPROVED' AND category = 'UTILITY'", [$acct['receipt_template_id'], $acct['id']]) : null;
        $msg = "✅ *Payment received!* Thank you, " . ($order['customer_name'] ?: ($contact['name'] ?: 'there')) . ".\n"
             . "Order *#{$order['order_number']}* (₹" . number_format((float)$order['total'], 2) . ") is confirmed and being prepared for dispatch.";
        queue_send([
            'workspace_id' => $wsId,
            'wa_account_id' => (int)$acct['id'],
            'contact_id' => (int)$contact['id'],
            'conversation_id' => (int)$conv['id'],
            'idempotency_key' => 'rzp-paid-' . $order['id'],
            'priority' => 1,
            'fallback_template_id' => $receipt['id'] ?? null,
            'fallback_params' => [(string)$order['order_number'], number_format((float)$order['total'], 2, '.', '')],
            'msg_type' => 'text',
            'payload' => ['body' => $msg],
            'category' => 'service',
        ]);


        if (function_exists('workflow_resume_on_payment')) {
            workflow_resume_on_payment($wsId, (int)$conv['id'], $fresh);
        }
    }

    if (function_exists('automation_fire_event')) {
        automation_fire_event($wsId, 'payment_received', $contact, ['order' => $fresh]);
    }
}

function process_webhooks(): void
{
    // A single consumer preserves receipt order. Connection loss releases the lock.
    if (!(int)val("SELECT GET_LOCK('leadwave_webhook_worker',0)")) return;
    try {
        q("UPDATE webhook_jobs SET state = 'review', error_text = 'Interrupted during external side effects'
           WHERE state = 'working'");
        foreach (rows("SELECT * FROM webhook_jobs WHERE state = 'pending' ORDER BY id LIMIT 100") as $job) {
            try {
                $data = json_decode($job['body'], true, 512, JSON_THROW_ON_ERROR);
                if ($job['kind'] === 'razorpay') {
                    db()->beginTransaction();
                    apply_payment_event((int)$data['ws'], $data['payload']);
                } else {
                    q("UPDATE webhook_jobs SET state = 'working' WHERE id = ?", [$job['id']]);
                    payment_effects($job['kind'], (int)$data['ws'], (int)$data['order']);
                }
                q("UPDATE webhook_jobs SET state = 'done', body = '{}' WHERE id = ?", [$job['id']]);
                if (db()->inTransaction()) db()->commit();
            } catch (Throwable $e) {
                if (db()->inTransaction()) db()->rollBack();
                q("UPDATE webhook_jobs SET state = 'review', error_text = ? WHERE id = ?",
                    [mb_substr($e->getMessage(),0,500), $job['id']]);
            }
        }
        q("DELETE FROM webhook_jobs WHERE state = 'done' AND updated_at < NOW() - INTERVAL 30 DAY LIMIT 500");
    } finally {
        val("SELECT RELEASE_LOCK('leadwave_webhook_worker')");
    }
}

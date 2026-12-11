<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

require dirname(__DIR__) . '/lib/bootstrap.php';

$mode = $argv[1] ?? '--audit';
if (!in_array($mode, ['--audit', '--apply', '--explain'], true)) {
    fwrite(STDERR, "Usage: php cli/database_integrity.php [--audit|--explain|--apply]\n");
    exit(2);
}

if ($mode === '--explain') {
    $queries = [
        'claim due jobs' => "SELECT id FROM outbound_queue WHERE status = 'queued' AND run_at <= NOW() ORDER BY priority, id LIMIT 40",
        'find expired claims' => "SELECT id FROM outbound_queue WHERE status = 'processing' AND locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE) ORDER BY id LIMIT 100",
        'job lookup by recipient' => 'SELECT id FROM outbound_queue WHERE broadcast_recipient_id = 1 LIMIT 1',
        'campaign queue status' => "SELECT COUNT(*) FROM outbound_queue WHERE broadcast_id = 1 AND status IN ('queued','processing')",
    ];
    foreach ($queries as $label => $sql) {
        echo $label, ': ', json_encode(rows('EXPLAIN ' . $sql), JSON_UNESCAPED_SLASHES), PHP_EOL;
    }
    exit;
}

$checks = [
    'duplicate campaign-contact pairs' => '
        SELECT COUNT(*) FROM (
          SELECT broadcast_id, contact_id FROM broadcast_recipients GROUP BY broadcast_id, contact_id HAVING COUNT(*) > 1
        ) duplicates',
    'conversation / number mismatches' => '
        SELECT COUNT(*) FROM conversations c LEFT JOIN wa_accounts a ON a.id = c.wa_account_id AND a.workspace_id = c.workspace_id
        WHERE a.id IS NULL',
    'conversation / contact mismatches' => '
        SELECT COUNT(*) FROM conversations c LEFT JOIN contacts t ON t.id = c.contact_id AND t.workspace_id = c.workspace_id
        WHERE t.id IS NULL',
    'order / contact mismatches' => '
        SELECT COUNT(*) FROM orders o LEFT JOIN contacts c ON c.id = o.contact_id AND c.workspace_id = o.workspace_id
        WHERE o.contact_id IS NOT NULL AND c.id IS NULL',
    'campaign / recipient contact mismatches' => '
        SELECT COUNT(*) FROM broadcast_recipients r JOIN broadcasts b ON b.id = r.broadcast_id
        LEFT JOIN contacts c ON c.id = r.contact_id AND c.workspace_id = b.workspace_id WHERE c.id IS NULL',
    'active queue / contact mismatches' => "
        SELECT COUNT(*) FROM outbound_queue q LEFT JOIN contacts c ON c.id = q.contact_id AND c.workspace_id = q.workspace_id
        WHERE q.status IN ('queued','processing') AND c.id IS NULL",
    'active queue / number mismatches' => "
        SELECT COUNT(*) FROM outbound_queue q LEFT JOIN wa_accounts a ON a.id = q.wa_account_id AND a.workspace_id = q.workspace_id
        WHERE q.status IN ('queued','processing') AND a.id IS NULL",
    'active queue / campaign mismatches' => "
        SELECT COUNT(*) FROM outbound_queue q LEFT JOIN broadcasts b
          ON b.id = q.broadcast_id AND b.workspace_id = q.workspace_id AND b.wa_account_id = q.wa_account_id
        WHERE q.status IN ('queued','processing') AND q.broadcast_id IS NOT NULL AND b.id IS NULL",
    'campaign total differs from stored recipients' => '
        SELECT COUNT(*) FROM broadcasts b LEFT JOIN (
          SELECT broadcast_id, COUNT(*) AS recipient_count FROM broadcast_recipients GROUP BY broadcast_id
        ) r ON r.broadcast_id = b.id WHERE b.total <> COALESCE(r.recipient_count, 0)',
];

$lock = 'leadwave:integrity:' . substr(hash('sha256', (string)cfg('db_name')), 0, 32);
if ($mode === '--apply' && (int)val('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
    fwrite(STDERR, "Another integrity migration is in progress.\n");
    exit(1);
}

$exitCode = 0;
try {
    $results = [];
    foreach ($checks as $label => $sql) {
        $results[$label] = (int)val($sql);
        printf("%s: %d\n", $label, $results[$label]);
    }

    if ($mode === '--apply') {
        $required = array_slice($results, 0, 4);
        if (array_sum($required) > 0) {
            throw new RuntimeException('Resolve duplicate recipient and tenant relationship findings before applying constraints.');
        }
        $hasIndex = static fn(string $table, string $index): bool => (bool)val(
            'SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1', [$table, $index]);
        $foreignKey = static fn(string $table, string $name): ?array => row(
            'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?', [$table, $name]);

        $oldOrderKey = $foreignKey('orders', 'fk_ord_ct');
        $newOrderKey = $foreignKey('orders', 'fk_ord_ws_contact');
        if (!$oldOrderKey && !$newOrderKey) throw new RuntimeException('Review the existing orders/contact constraint before applying.');
        if ($newOrderKey && !in_array($newOrderKey['DELETE_RULE'], ['RESTRICT', 'NO ACTION'], true)) {
            throw new RuntimeException('The existing order retention constraint has an unexpected delete rule.');
        }

        foreach ([
            ['broadcast_recipients', 'uniq_br_campaign_contact', 'broadcast_id, contact_id'],
            ['contacts', 'uniq_contacts_workspace_id', 'workspace_id, id'],
            ['wa_accounts', 'uniq_wa_workspace_id', 'workspace_id, id'],
        ] as [$table, $name, $columns]) {
            if (!$hasIndex($table, $name)) {
                db()->exec("ALTER TABLE `$table` ADD UNIQUE KEY `$name` ($columns)");
                echo "Added $table.$name\n";
            }
        }

        if (!$foreignKey('conversations', 'fk_conv_ws_contact')) {
            db()->exec('ALTER TABLE conversations ADD CONSTRAINT fk_conv_ws_contact
                FOREIGN KEY (workspace_id, contact_id) REFERENCES contacts (workspace_id, id) ON DELETE CASCADE');
            echo "Added conversations.fk_conv_ws_contact\n";
        }
        if (!$foreignKey('conversations', 'fk_conv_ws_account')) {
            db()->exec('ALTER TABLE conversations ADD CONSTRAINT fk_conv_ws_account
                FOREIGN KEY (workspace_id, wa_account_id) REFERENCES wa_accounts (workspace_id, id) ON DELETE CASCADE');
            echo "Added conversations.fk_conv_ws_account\n";
        }
        if (!$newOrderKey) {
            db()->exec('ALTER TABLE orders DROP FOREIGN KEY fk_ord_ct,
                ADD CONSTRAINT fk_ord_ws_contact FOREIGN KEY (workspace_id, contact_id)
                REFERENCES contacts (workspace_id, id) ON DELETE RESTRICT');
            echo "Added orders.fk_ord_ws_contact and removed cascading contact deletion\n";
        } elseif ($oldOrderKey) {
            db()->exec('ALTER TABLE orders DROP FOREIGN KEY fk_ord_ct');
            echo "Removed cascading contact deletion from orders\n";
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    if ($mode === '--apply') val('SELECT RELEASE_LOCK(?)', [$lock]);
}
exit($exitCode);

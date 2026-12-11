<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/migrate.php';
require_login();
require_superadmin();

try {
    $log = lw_migrate();
    $msg = $log ? implode("\n", $log) : 'Database is already up to date.';
} catch (Throwable $e) {
    $msg = 'Upgrade failed: ' . $e->getMessage();
}
header('Content-Type: text/plain; charset=utf-8');
echo $msg, "\n";
